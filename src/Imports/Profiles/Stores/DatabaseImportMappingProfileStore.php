<?php

declare(strict_types=1);

namespace Tabula\Imports\Profiles\Stores;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tabula\Contracts\ImportMappingProfileStore;
use Tabula\Enums\ImportMatchMode;
use Tabula\Enums\ImportProfileVisibility;
use Tabula\Imports\Profiles\ImportMappingProfileData;
use Tabula\Security\ActorResolver;
use Tabula\Security\UnauthorizedMessageResolver;
use WeakMap;

/**
 * Optional database-backed import mapping profile store with Octane-safe WeakMap memoization and strict tenant/actor isolation.
 */
final class DatabaseImportMappingProfileStore implements ImportMappingProfileStore
{
    /** @var WeakMap<Request, array<string, list<ImportMappingProfileData>>>|null */
    private static ?WeakMap $requestCache = null;

    /**
     * @param  (callable(Request): ?string)|null  $scopeResolver
     */
    public function __construct(
        private readonly ?string $connection = null,
        private readonly string $table = 'tabula_import_mapping_profiles',
        private readonly mixed $scopeResolver = null,
        private readonly ActorResolver $actorResolver = new ActorResolver,
    ) {}

    public static function flushRequestCache(?Request $request = null): void
    {
        if (self::$requestCache === null) {
            return;
        }

        if ($request === null) {
            self::$requestCache = null;

            return;
        }

        unset(self::$requestCache[$request]);
    }

    public function isServerBacked(): bool
    {
        return true;
    }

    public function tableExists(): bool
    {
        return Schema::connection($this->connection)->hasTable($this->table);
    }

    public function list(Request $request, string $tableName, ?string $tenantScope = null): array
    {
        if ($request->user() === null) {
            return [];
        }

        $actorId = $this->actorResolver->resolve($request);
        $scope = $this->resolveTenant($request, $tenantScope);

        self::$requestCache ??= new WeakMap;
        $cacheKey = "{$this->connection}:{$this->table}:{$tableName}:{$actorId}:".($scope ?? '');
        $bucket = self::$requestCache[$request] ?? [];

        if (array_key_exists($cacheKey, $bucket)) {
            return $bucket[$cacheKey];
        }

        $query = $this->db()->table($this->table)
            ->where('table_name', $tableName);
        $this->applyTenantScope($query, $scope);

        $query->where(static function (Builder $nested) use ($actorId): void {
            $nested->where('visibility', ImportProfileVisibility::Team->value)
                ->orWhere(static function (Builder $own) use ($actorId): void {
                    $own->where('visibility', ImportProfileVisibility::Personal->value)
                        ->where('owner_id', $actorId);
                });
        });

        $rows = $query->get();
        $profiles = [];

        foreach ($rows as $row) {
            $profiles[] = $this->hydrateRow($row);
        }

        usort($profiles, ImportMappingProfileData::compareStored(...));

        $bucket = self::$requestCache[$request] ?? [];
        $bucket[$cacheKey] = $profiles;
        self::$requestCache[$request] = $bucket;

        return $profiles;
    }

    public function find(Request $request, string $tableName, string $profileId, ?string $tenantScope = null): ?ImportMappingProfileData
    {
        if ($request->user() === null || $profileId === '') {
            return null;
        }

        $actorId = $this->actorResolver->resolve($request);
        $scope = $this->resolveTenant($request, $tenantScope);

        $query = $this->db()->table($this->table)
            ->where('id', $profileId)
            ->where('table_name', $tableName);
        $this->applyTenantScope($query, $scope);

        $row = $query->first();

        if ($row === null) {
            return null;
        }

        $profile = $this->hydrateRow($row);

        return $profile->isVisibleTo($tableName, $scope, $actorId) ? $profile : null;
    }

    public function findSystemById(string $tableName, string $profileId, ?string $tenantScope = null): ?ImportMappingProfileData
    {
        if ($profileId === '') {
            return null;
        }

        $query = $this->db()->table($this->table)
            ->where('id', $profileId)
            ->where('table_name', $tableName);
        $this->applyTenantScope($query, $tenantScope);

        $row = $query->first();

        return $row !== null ? $this->hydrateRow($row) : null;
    }

    public function listSystem(string $tableName, ?string $tenantScope = null, bool $teamOnly = true): array
    {
        $query = $this->db()->table($this->table)
            ->where('table_name', $tableName);
        $this->applyTenantScope($query, $tenantScope);

        if ($teamOnly) {
            $query->where('visibility', ImportProfileVisibility::Team->value);
        }

        $profiles = [];

        foreach ($query->get() as $row) {
            $profiles[] = $this->hydrateRow($row);
        }

        usort($profiles, ImportMappingProfileData::compareStored(...));

        return $profiles;
    }

    public function save(Request $request, string $tableName, ImportMappingProfileData $profile, ?string $tenantScope = null): ImportMappingProfileData
    {
        if ($request->user() === null) {
            throw UnauthorizedMessageResolver::exception($request, 'manage import mapping profiles');
        }

        $actorId = $this->actorResolver->resolve($request);
        $scope = $this->resolveTenant($request, $tenantScope);
        $now = CarbonImmutable::now('UTC');
        $nowSql = $now->format('Y-m-d H:i:s');

        $existingRow = null;

        if ($profile->id !== '') {
            $query = $this->db()->table($this->table)
                ->where('id', $profile->id)
                ->where('table_name', $tableName);
            $this->applyTenantScope($query, $scope);
            $existingRow = $query->first();
        }

        $existing = $existingRow !== null ? $this->hydrateRow($existingRow) : null;
        $id = $existing !== null ? $existing->id : (string) Str::ulid();
        $ownerId = $existing !== null && $existing->ownerId !== null ? $existing->ownerId : ($profile->ownerId ?? $actorId);
        $visibility = $profile->visibility === ImportProfileVisibility::Team
            ? ImportProfileVisibility::Team
            : ImportProfileVisibility::Personal;

        $headerSignature = $profile->headerSignature ?? ImportMappingProfileData::computeHeaderSignature(
            $profile->mapping,
            $profile->headerAliases,
            $profile->slotMappings,
        );

        $this->db()->transaction(function () use (
            $id,
            $tableName,
            $scope,
            $ownerId,
            $visibility,
            $profile,
            $headerSignature,
            $existing,
            $nowSql,
        ): void {
            if ($profile->isDefault) {
                $clearQuery = $this->db()->table($this->table)
                    ->where('id', '!=', $id)
                    ->where('table_name', $tableName)
                    ->where('visibility', $visibility->value)
                    ->where('is_default', true);
                $this->applyTenantScope($clearQuery, $scope);

                if ($ownerId === null) {
                    $clearQuery->whereNull('owner_id');
                } else {
                    $clearQuery->where('owner_id', $ownerId);
                }

                $clearQuery->update(['is_default' => false]);
            }

            $payload = [
                'table_name' => $tableName,
                'tenant_scope' => $scope,
                'owner_id' => $ownerId,
                'visibility' => $visibility->value,
                'name' => $profile->name,
                'description' => $profile->description,
                'header_signature' => $headerSignature,
                'mapping' => $this->encodeJson($profile->mapping),
                'header_aliases' => $this->encodeJson($profile->headerAliases),
                'slot_mappings' => $this->encodeJson($profile->slotMappings),
                'sheet_mappings' => $this->encodeJson($profile->sheetMappings),
                'transforms' => $this->encodeJson($profile->transforms),
                'column_defaults' => $this->encodeJson($profile->columnDefaults),
                'match_mode' => $profile->matchMode->value,
                'is_default' => $profile->isDefault,
                'updated_at' => $nowSql,
            ];

            if ($existing !== null) {
                $updateQuery = $this->db()->table($this->table)
                    ->where('id', $id)
                    ->where('table_name', $tableName);
                $this->applyTenantScope($updateQuery, $scope);
                $updateQuery->update($payload);
            } else {
                $payload['id'] = $id;
                $payload['created_at'] = $nowSql;
                $this->db()->table($this->table)->insert($payload);
            }
        });

        self::flushRequestCache($request);

        return new ImportMappingProfileData(
            id: $id,
            tableName: $tableName,
            name: $profile->name,
            description: $profile->description,
            visibility: $visibility,
            isDefault: $profile->isDefault,
            headerSignature: $headerSignature,
            mapping: $profile->mapping,
            headerAliases: $profile->headerAliases,
            slotMappings: $profile->slotMappings,
            sheetMappings: $profile->sheetMappings,
            transforms: $profile->transforms,
            columnDefaults: $profile->columnDefaults,
            matchMode: $profile->matchMode,
            ownerId: $ownerId,
            tenantScope: $scope,
            createdAt: $existing?->createdAt ?? $now,
            updatedAt: $now,
        );
    }

    public function delete(Request $request, string $tableName, string $profileId, ?string $tenantScope = null): bool
    {
        if ($request->user() === null || $profileId === '') {
            return false;
        }

        $profile = $this->find($request, $tableName, $profileId, $tenantScope);

        if ($profile === null) {
            return false;
        }

        $scope = $this->resolveTenant($request, $tenantScope);
        $deleteQuery = $this->db()->table($this->table)
            ->where('id', $profileId)
            ->where('table_name', $tableName);
        $this->applyTenantScope($deleteQuery, $scope);

        $deleted = $deleteQuery->delete() > 0;

        self::flushRequestCache($request);

        return $deleted;
    }

    public function countOwned(Request $request, string $tableName, ?string $tenantScope = null): int
    {
        if ($request->user() === null) {
            return 0;
        }

        $actorId = $this->actorResolver->resolve($request);
        $scope = $this->resolveTenant($request, $tenantScope);

        $query = $this->db()->table($this->table)
            ->where('table_name', $tableName)
            ->where('owner_id', $actorId);
        $this->applyTenantScope($query, $scope);

        return (int) $query->count();
    }

    public function countTeam(string $tableName, ?string $tenantScope = null): int
    {
        $query = $this->db()->table($this->table)
            ->where('table_name', $tableName)
            ->where('visibility', ImportProfileVisibility::Team->value);
        $this->applyTenantScope($query, $tenantScope);

        return (int) $query->count();
    }

    public function recordUsage(string $profileId, CarbonImmutable $usedAt): void
    {
        // Migration schema is lean; no extra telemetry column mutations required.
    }

    private function db(): ConnectionInterface
    {
        return DB::connection($this->connection);
    }

    private function applyTenantScope(Builder $query, ?string $tenantScope): void
    {
        if ($tenantScope === null) {
            $query->whereNull('tenant_scope');
        } else {
            $query->where('tenant_scope', $tenantScope);
        }
    }

    private function resolveTenant(Request $request, ?string $tenantScope): ?string
    {
        if ($tenantScope !== null) {
            return $tenantScope;
        }

        if ($this->scopeResolver !== null) {
            $resolved = ($this->scopeResolver)($request);

            return is_string($resolved) && $resolved !== '' ? $resolved : null;
        }

        return null;
    }

    private function hydrateRow(object $row): ImportMappingProfileData
    {
        $visibility = ImportProfileVisibility::tryFrom((string) ($row->visibility ?? 'personal'))
            ?? ImportProfileVisibility::Personal;
        $matchMode = ImportMatchMode::tryFrom((string) ($row->match_mode ?? 'upsert'))
            ?? ImportMatchMode::Upsert;

        return new ImportMappingProfileData(
            id: (string) $row->id,
            tableName: (string) $row->table_name,
            name: (string) $row->name,
            description: is_string($row->description ?? null) ? $row->description : null,
            visibility: $visibility,
            isDefault: (bool) ($row->is_default ?? false),
            headerSignature: is_string($row->header_signature ?? null) && $row->header_signature !== ''
                ? $row->header_signature
                : null,
            mapping: $this->decodeJsonMap($row->mapping ?? null),
            headerAliases: $this->decodeJsonMap($row->header_aliases ?? null),
            slotMappings: $this->decodeJsonMap($row->slot_mappings ?? null),
            sheetMappings: $this->decodeJsonMap($row->sheet_mappings ?? null),
            transforms: $this->decodeJsonMap($row->transforms ?? null),
            columnDefaults: $this->decodeJsonMap($row->column_defaults ?? null),
            matchMode: $matchMode,
            ownerId: is_string($row->owner_id ?? null) && $row->owner_id !== '' ? $row->owner_id : null,
            tenantScope: is_string($row->tenant_scope ?? null) && $row->tenant_scope !== '' ? $row->tenant_scope : null,
            createdAt: $this->parseDbTimestamp($row->created_at ?? null),
            updatedAt: $this->parseDbTimestamp($row->updated_at ?? null),
        );
    }

    private function parseDbTimestamp(mixed $raw): ?CarbonImmutable
    {
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($raw, 'UTC');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  array<mixed>  $data
     */
    private function encodeJson(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<mixed>
     */
    private function decodeJsonMap(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }

        if (! is_string($raw) || $raw === '') {
            return [];
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

            return is_array($decoded) ? $decoded : [];
        } catch (\Throwable) {
            return [];
        }
    }
}
