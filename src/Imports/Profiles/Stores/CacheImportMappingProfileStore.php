<?php

declare(strict_types=1);

namespace Tabula\Imports\Profiles\Stores;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tabula\Contracts\ImportMappingProfileStore;
use Tabula\Enums\ImportProfileVisibility;
use Tabula\Imports\Profiles\ImportMappingProfileData;
use Tabula\Security\ActorResolver;
use Tabula\Support\ContainerConfig;
use Tabula\Support\IndexedCacheStore;

/**
 * Zero-migration Laravel Cache import mapping profile store backed by IndexedCacheStore.
 */
final class CacheImportMappingProfileStore implements ImportMappingProfileStore
{
    private const string INDEX_KEY = 'tabula:import_profiles:index';

    private const string ENTRY_PREFIX = 'tabula:import_profiles:entry:';

    private readonly IndexedCacheStore $store;

    /**
     * @param  (callable(Request): ?string)|null  $scopeResolver
     */
    public function __construct(
        private readonly ?string $cacheStore = null,
        private readonly int $ttlDays = 365,
        private readonly mixed $scopeResolver = null,
        private readonly ActorResolver $actorResolver = new ActorResolver,
    ) {
        $this->store = new IndexedCacheStore(
            indexKey: self::INDEX_KEY,
            entryPrefix: self::ENTRY_PREFIX,
            cacheStore: $cacheStore,
            indexMetaResolver: static fn (array $payload, CarbonImmutable $expiresAt): array => [
                'expires_at' => $expiresAt->toIso8601String(),
                'table_name' => (string) ($payload['table_name'] ?? ''),
                'tenant_scope' => $payload['tenant_scope'] ?? null,
                'owner_id' => $payload['owner_id'] ?? null,
                'visibility' => (string) ($payload['visibility'] ?? 'personal'),
            ],
        );
    }

    public function isServerBacked(): bool
    {
        return true;
    }

    public function list(Request $request, string $tableName, ?string $tenantScope = null): array
    {
        $actorId = $this->actorResolver->resolve($request);
        $scope = $this->resolveTenant($request, $tenantScope);
        $visible = [];

        foreach ($this->loadAllForScope($tableName, $scope) as $profile) {
            if ($profile->isVisibleTo($tableName, $scope, $actorId)) {
                $visible[] = $profile;
            }
        }

        usort($visible, ImportMappingProfileData::compareStored(...));

        return $visible;
    }

    public function find(Request $request, string $tableName, string $profileId, ?string $tenantScope = null): ?ImportMappingProfileData
    {
        $actorId = $this->actorResolver->resolve($request);
        $scope = $this->resolveTenant($request, $tenantScope);
        $raw = $profileId !== '' ? $this->store->get($profileId) : null;

        if (! is_array($raw)) {
            return null;
        }

        $profile = ImportMappingProfileData::fromStorageArray($raw);

        return $profile->isVisibleTo($tableName, $scope, $actorId) ? $profile : null;
    }

    public function findSystemById(string $tableName, string $profileId, ?string $tenantScope = null): ?ImportMappingProfileData
    {
        $raw = $profileId !== '' ? $this->store->get($profileId) : null;

        if (! is_array($raw)) {
            return null;
        }

        $profile = ImportMappingProfileData::fromStorageArray($raw);

        if ($profile->tableName !== $tableName || $profile->tenantScope !== $tenantScope) {
            return null;
        }

        return $profile;
    }

    public function listSystem(string $tableName, ?string $tenantScope = null, bool $teamOnly = true): array
    {
        $matching = [];

        foreach ($this->loadAllForScope($tableName, $tenantScope) as $profile) {
            if ($teamOnly && $profile->visibility !== ImportProfileVisibility::Team) {
                continue;
            }

            $matching[] = $profile;
        }

        usort($matching, ImportMappingProfileData::compareStored(...));

        return $matching;
    }

    public function save(Request $request, string $tableName, ImportMappingProfileData $profile, ?string $tenantScope = null): ImportMappingProfileData
    {
        $actorId = $this->actorResolver->resolve($request);
        $scope = $this->resolveTenant($request, $tenantScope);
        $now = CarbonImmutable::now('UTC');
        $expiresAt = $now->addDays(max(1, $this->ttlDays));

        $existingRaw = $profile->id !== '' ? $this->store->get($profile->id) : null;
        $existing = is_array($existingRaw) ? ImportMappingProfileData::fromStorageArray($existingRaw) : null;
        $id = $existing !== null ? $existing->id : (string) Str::ulid();
        $ownerId = $existing !== null && $existing->ownerId !== null ? $existing->ownerId : ($profile->ownerId ?? $actorId);

        if ($profile->isDefault) {
            foreach ($this->loadAllForScope($tableName, $scope) as $other) {
                if ($other->id !== $id
                    && $other->visibility === $profile->visibility
                    && $other->ownerId === $ownerId
                    && $other->isDefault) {
                    $cleared = $other->withSignature(isDefault: false, updatedAt: $now);
                    $this->store->put($cleared->id, $cleared->toStorageArray(), $expiresAt);
                }
            }
        }

        $stored = new ImportMappingProfileData(
            id: $id,
            tableName: $tableName,
            name: $profile->name,
            description: $profile->description,
            visibility: $profile->visibility,
            isDefault: $profile->isDefault,
            headerSignature: $profile->headerSignature ?? ImportMappingProfileData::computeHeaderSignature(
                $profile->mapping,
                $profile->headerAliases,
                $profile->slotMappings,
            ),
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

        $this->store->put($id, $stored->toStorageArray(), $expiresAt);

        return $stored;
    }

    public function delete(Request $request, string $tableName, string $profileId, ?string $tenantScope = null): bool
    {
        $profile = $this->find($request, $tableName, $profileId, $tenantScope);

        if ($profile === null) {
            return false;
        }

        $this->store->delete($profileId);

        return true;
    }

    public function countOwned(Request $request, string $tableName, ?string $tenantScope = null): int
    {
        $actorId = $this->actorResolver->resolve($request);
        $scope = $this->resolveTenant($request, $tenantScope);
        $count = 0;

        foreach ($this->loadAllForScope($tableName, $scope) as $profile) {
            if ($profile->ownerId === $actorId) {
                $count++;
            }
        }

        return $count;
    }

    public function countTeam(string $tableName, ?string $tenantScope = null): int
    {
        $count = 0;

        foreach ($this->loadAllForScope($tableName, $tenantScope) as $profile) {
            if ($profile->visibility === ImportProfileVisibility::Team) {
                $count++;
            }
        }

        return $count;
    }

    public function recordUsage(string $profileId, CarbonImmutable $usedAt): void
    {
        // Cache store omits telemetry writes unless an explicit update is needed.
    }

    public function pruneExpired(): int
    {
        return $this->store->pruneExpired();
    }

    /**
     * @return list<ImportMappingProfileData>
     */
    private function loadAllForScope(string $tableName, ?string $tenantScope): array
    {
        $cache = ContainerConfig::cacheStore($this->cacheStore);
        $index = $cache->get(self::INDEX_KEY);

        if (! is_array($index) || $index === []) {
            return [];
        }

        $results = [];

        foreach ($index as $id => $meta) {
            if (is_array($meta)) {
                if (($meta['table_name'] ?? null) !== $tableName) {
                    continue;
                }

                $metaScope = $meta['tenant_scope'] ?? null;

                if ($metaScope !== $tenantScope) {
                    continue;
                }
            }

            $raw = $this->store->get((string) $id);

            if (! is_array($raw)) {
                continue;
            }

            $dto = ImportMappingProfileData::fromStorageArray($raw);

            if ($dto->tableName === $tableName && $dto->tenantScope === $tenantScope) {
                $results[] = $dto;
            }
        }

        return $results;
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
}
