<?php

declare(strict_types=1);

namespace Tabula\Ai\Prompts\Stores;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tabula\Ai\Prompts\AiPromptTemplateData;
use Tabula\Contracts\AiPromptLibraryStore;
use Tabula\Security\UnauthorizedMessageResolver;
use Throwable;
use WeakMap;

/**
 * Optional SQL-backed prompt library store with Octane-safe WeakMap memoization,
 * strict tenant/table/owner isolation, role/team/user sharing, and guest write denial.
 */
final class DatabaseAiPromptLibraryStore implements AiPromptLibraryStore
{
    /** @var WeakMap<Request, array<string, list<AiPromptTemplateData>>>|null */
    private static ?WeakMap $requestCache = null;

    public function __construct(
        private readonly ?string $connection = null,
        private readonly string $table = 'tabula_ai_prompt_templates',
        private readonly mixed $scopeResolver = null,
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

    public function isWritable(): bool
    {
        return true;
    }

    public function listTemplates(Request $request, string $tableName): array
    {
        $user = $request->user();
        $owner = PromptStoreSupport::resolveAuthenticatedOwner($request);

        if ($user === null || $owner === null) {
            return [];
        }

        [$ownerType, $ownerId] = $owner;
        $tenantScope = PromptStoreSupport::resolveTenantScope($request, $this->scopeResolver);

        self::$requestCache ??= new WeakMap;
        $cacheKey = $this->cachePrefix($tableName)."{$ownerType}:{$ownerId}\0".($tenantScope ?? '');
        $bucket = self::$requestCache[$request] ?? [];

        if (array_key_exists($cacheKey, $bucket)) {
            return $bucket[$cacheKey];
        }

        $query = $this->db()->table($this->table)
            ->where('table_name', $tableName);
        $this->applyTenantScope($query, $tenantScope);

        $query->where(static function (Builder $nested) use ($ownerType, $ownerId): void {
            $nested->where(static function (Builder $own) use ($ownerType, $ownerId): void {
                $own->where('owner_type', $ownerType)
                    ->where('owner_id', $ownerId);
            })->orWhere('scope', 'team');
        });

        $rows = $query->orderBy('created_at')->orderBy('id')->get();
        $templates = [];
        $userTeamIds = null;

        foreach ($rows as $row) {
            $dto = $this->hydrateRow($row);

            if (! PromptStoreSupport::isTemplateVisibleToActor($dto, $user, $ownerType, $ownerId, $userTeamIds)) {
                continue;
            }

            $templates[] = $dto;
        }

        $bucket = self::$requestCache[$request] ?? [];
        $bucket[$cacheKey] = $templates;
        self::$requestCache[$request] = $bucket;

        return $templates;
    }

    public function findTemplate(Request $request, string $tableName, string $templateId): ?AiPromptTemplateData
    {
        $user = $request->user();
        $owner = PromptStoreSupport::resolveAuthenticatedOwner($request);

        if ($user === null || $owner === null || $templateId === '') {
            return null;
        }

        [$ownerType, $ownerId] = $owner;
        $tenantScope = PromptStoreSupport::resolveTenantScope($request, $this->scopeResolver);

        $query = $this->db()->table($this->table)
            ->where('id', $templateId)
            ->where('table_name', $tableName);
        $this->applyTenantScope($query, $tenantScope);
        $row = $query->first();

        if ($row === null) {
            return null;
        }

        $dto = $this->hydrateRow($row);
        $userTeamIds = null;

        return PromptStoreSupport::isTemplateVisibleToActor($dto, $user, $ownerType, $ownerId, $userTeamIds)
            ? $dto
            : null;
    }

    public function createTemplate(Request $request, string $tableName, AiPromptTemplateData $template): AiPromptTemplateData
    {
        $user = $request->user();
        $owner = PromptStoreSupport::resolveAuthenticatedOwner($request);

        if ($user === null || $owner === null) {
            throw UnauthorizedMessageResolver::exception($request, 'manage AI prompt templates');
        }

        [$ownerType, $ownerId, $ownerName] = $owner;
        $tenantScope = PromptStoreSupport::resolveTenantScope($request, $this->scopeResolver);
        $id = $template->id !== '' ? $template->id : (string) Str::ulid();
        $scope = $template->scope === 'team' ? 'team' : 'personal';
        $target = $template->target === 'summarize' ? 'summarize' : 'query';
        $mergeMode = $target === 'summarize' ? null : $template->mergeMode;
        $now = CarbonImmutable::now('UTC');
        $isoNow = $now->toIso8601ZuluString();

        $roles = $scope === 'team' ? $template->visibleToRoles : null;
        $users = $scope === 'team' ? $template->sharedWithUsers : null;
        $teams = $scope === 'team' ? $template->sharedWithTeams : null;

        $this->db()->transaction(function () use (
            $id,
            $tableName,
            $ownerType,
            $ownerId,
            $ownerName,
            $tenantScope,
            $scope,
            $target,
            $mergeMode,
            $template,
            $roles,
            $users,
            $teams,
            $now,
        ): void {
            $this->db()->table($this->table)->insert([
                'id' => $id,
                'table_name' => $tableName,
                'owner_type' => $ownerType,
                'owner_id' => $ownerId,
                'owner_name' => $ownerName,
                'tenant_scope' => $tenantScope,
                'scope' => $scope,
                'target' => $target,
                'title' => $template->title,
                'description' => $template->description,
                'category' => $template->category,
                'merge_mode' => $mergeMode,
                'template' => $template->template,
                'parameters' => json_encode($template->parameters, JSON_THROW_ON_ERROR),
                'is_pinned' => $template->isPinned,
                'visible_to_roles' => $this->encodeNullableJson($roles),
                'shared_with_users' => $this->encodeNullableJson($users),
                'shared_with_teams' => $this->encodeNullableJson($teams),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });

        $this->invalidateRequestCache($request, $tableName);

        return new AiPromptTemplateData(
            id: $id,
            title: $template->title,
            template: $template->template,
            target: $target,
            description: $template->description,
            category: $template->category,
            mergeMode: $mergeMode,
            parameters: $template->parameters,
            source: 'stored',
            scope: $scope,
            isPinned: $template->isPinned,
            canEdit: false,
            canDelete: false,
            ownerType: $ownerType,
            ownerId: $ownerId,
            ownerName: $ownerName,
            tenantScope: $tenantScope,
            visibleToRoles: $roles,
            sharedWithUsers: $users,
            sharedWithTeams: $teams,
            createdAt: $isoNow,
            updatedAt: $isoNow,
        );
    }

    public function updateTemplate(Request $request, string $tableName, string $templateId, AiPromptTemplateData $template): AiPromptTemplateData
    {
        $user = $request->user();
        $owner = PromptStoreSupport::resolveAuthenticatedOwner($request);

        if ($user === null || $owner === null) {
            throw UnauthorizedMessageResolver::exception($request, 'manage AI prompt templates');
        }

        [$ownerType, $ownerId] = $owner;
        $tenantScope = PromptStoreSupport::resolveTenantScope($request, $this->scopeResolver);
        $scope = $template->scope === 'team' ? 'team' : 'personal';
        $target = $template->target === 'summarize' ? 'summarize' : 'query';
        $mergeMode = $target === 'summarize' ? null : $template->mergeMode;
        $roles = $scope === 'team' ? $template->visibleToRoles : null;
        $users = $scope === 'team' ? $template->sharedWithUsers : null;
        $teams = $scope === 'team' ? $template->sharedWithTeams : null;
        $now = CarbonImmutable::now('UTC');
        $isoNow = $now->toIso8601ZuluString();

        $existingDto = $this->db()->transaction(function () use (
            $tableName,
            $templateId,
            $tenantScope,
            $user,
            $ownerType,
            $ownerId,
            $scope,
            $target,
            $mergeMode,
            $template,
            $roles,
            $users,
            $teams,
            $now,
        ): AiPromptTemplateData {
            $lookup = $this->db()->table($this->table)
                ->where('id', $templateId)
                ->where('table_name', $tableName);
            $this->applyTenantScope($lookup, $tenantScope);
            $existing = $lookup->lockForUpdate()->first();

            if ($existing === null) {
                throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
            }

            $existingDto = $this->hydrateRow($existing);
            $userTeamIds = null;

            if (! PromptStoreSupport::isTemplateVisibleToActor($existingDto, $user, $ownerType, $ownerId, $userTeamIds)) {
                throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
            }

            $this->db()->table($this->table)
                ->where('id', $templateId)
                ->where('table_name', $tableName)
                ->update([
                    'scope' => $scope,
                    'target' => $target,
                    'title' => $template->title,
                    'description' => $template->description,
                    'category' => $template->category,
                    'merge_mode' => $mergeMode,
                    'template' => $template->template,
                    'parameters' => json_encode($template->parameters, JSON_THROW_ON_ERROR),
                    'is_pinned' => $template->isPinned,
                    'visible_to_roles' => $this->encodeNullableJson($roles),
                    'shared_with_users' => $this->encodeNullableJson($users),
                    'shared_with_teams' => $this->encodeNullableJson($teams),
                    'updated_at' => $now,
                ]);

            return $existingDto;
        });

        $this->invalidateRequestCache($request, $tableName);

        return new AiPromptTemplateData(
            id: $existingDto->id,
            title: $template->title,
            template: $template->template,
            target: $target,
            description: $template->description,
            category: $template->category,
            mergeMode: $mergeMode,
            parameters: $template->parameters,
            source: 'stored',
            scope: $scope,
            isPinned: $template->isPinned,
            canEdit: false,
            canDelete: false,
            ownerType: $existingDto->ownerType,
            ownerId: $existingDto->ownerId,
            ownerName: $existingDto->ownerName,
            tenantScope: $existingDto->tenantScope,
            visibleToRoles: $roles,
            sharedWithUsers: $users,
            sharedWithTeams: $teams,
            createdAt: $existingDto->createdAt,
            updatedAt: $isoNow,
        );
    }

    public function deleteTemplate(Request $request, string $tableName, string $templateId): void
    {
        $user = $request->user();
        $owner = PromptStoreSupport::resolveAuthenticatedOwner($request);

        if ($user === null || $owner === null) {
            throw UnauthorizedMessageResolver::exception($request, 'manage AI prompt templates');
        }

        [$ownerType, $ownerId] = $owner;
        $tenantScope = PromptStoreSupport::resolveTenantScope($request, $this->scopeResolver);

        $this->db()->transaction(function () use ($tableName, $templateId, $tenantScope, $user, $ownerType, $ownerId): void {
            $lookup = $this->db()->table($this->table)
                ->where('id', $templateId)
                ->where('table_name', $tableName);
            $this->applyTenantScope($lookup, $tenantScope);
            $existing = $lookup->lockForUpdate()->first();

            if ($existing === null) {
                throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
            }

            $dto = $this->hydrateRow($existing);
            $userTeamIds = null;

            if (! PromptStoreSupport::isTemplateVisibleToActor($dto, $user, $ownerType, $ownerId, $userTeamIds)) {
                throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
            }

            $deleteQuery = $this->db()->table($this->table)
                ->where('id', $templateId)
                ->where('table_name', $tableName);
            $this->applyTenantScope($deleteQuery, $tenantScope);
            $deleteQuery->delete();
        });

        $this->invalidateRequestCache($request, $tableName);
    }

    public function countOwnedTemplates(Request $request, string $tableName): int
    {
        $user = $request->user();
        $owner = PromptStoreSupport::resolveAuthenticatedOwner($request);

        if ($user === null || $owner === null) {
            return 0;
        }

        [$ownerType, $ownerId] = $owner;
        $tenantScope = PromptStoreSupport::resolveTenantScope($request, $this->scopeResolver);

        $query = $this->db()->table($this->table)
            ->where('table_name', $tableName)
            ->where('owner_type', $ownerType)
            ->where('owner_id', $ownerId);
        $this->applyTenantScope($query, $tenantScope);

        return $query->count();
    }

    public function countSharedTemplates(Request $request, string $tableName): int
    {
        $tenantScope = PromptStoreSupport::resolveTenantScope($request, $this->scopeResolver);

        $query = $this->db()->table($this->table)
            ->where('table_name', $tableName)
            ->where('scope', 'team');
        $this->applyTenantScope($query, $tenantScope);

        return $query->count();
    }

    private function applyTenantScope(Builder $query, ?string $tenantScope): void
    {
        if ($tenantScope === null) {
            $query->whereNull('tenant_scope');
        } else {
            $query->where('tenant_scope', $tenantScope);
        }
    }

    private function cachePrefix(string $tableName): string
    {
        return ($this->connection ?? '')."\0".$this->table."\0{$tableName}\0";
    }

    private function invalidateRequestCache(Request $request, string $tableName): void
    {
        if (self::$requestCache === null || ! isset(self::$requestCache[$request])) {
            return;
        }

        $prefix = $this->cachePrefix($tableName);
        $bucket = self::$requestCache[$request];

        foreach (array_keys($bucket) as $key) {
            if (str_starts_with($key, $prefix)) {
                unset($bucket[$key]);
            }
        }

        if ($bucket === []) {
            unset(self::$requestCache[$request]);
        } else {
            self::$requestCache[$request] = $bucket;
        }
    }

    private function hydrateRow(object $row): AiPromptTemplateData
    {
        $parameters = $this->decodeJson($row->parameters ?? null);
        $target = ($row->target ?? 'query') === 'summarize' ? 'summarize' : 'query';
        $scope = ($row->scope ?? 'personal') === 'team' ? 'team' : 'personal';
        $mergeMode = $row->merge_mode ?? null;

        if ($target === 'summarize' || ! in_array($mergeMode, ['merge', 'replace'], true)) {
            $mergeMode = null;
        }

        return new AiPromptTemplateData(
            id: (string) $row->id,
            title: (string) $row->title,
            template: (string) $row->template,
            target: $target,
            description: is_string($row->description ?? null) ? $row->description : null,
            category: is_string($row->category ?? null) ? $row->category : null,
            mergeMode: $mergeMode,
            parameters: is_array($parameters) ? array_values($parameters) : [],
            source: 'stored',
            scope: $scope,
            isPinned: (bool) ($row->is_pinned ?? false),
            canEdit: false,
            canDelete: false,
            ownerType: is_string($row->owner_type ?? null) ? $row->owner_type : null,
            ownerId: is_string($row->owner_id ?? null) ? $row->owner_id : null,
            ownerName: is_string($row->owner_name ?? null) ? $row->owner_name : null,
            tenantScope: is_string($row->tenant_scope ?? null) ? $row->tenant_scope : null,
            visibleToRoles: PromptStoreSupport::normalizeNullableStringList($this->decodeJson($row->visible_to_roles ?? null)),
            sharedWithUsers: PromptStoreSupport::normalizeNullableStringList($this->decodeJson($row->shared_with_users ?? null)),
            sharedWithTeams: PromptStoreSupport::normalizeNullableStringList($this->decodeJson($row->shared_with_teams ?? null)),
            createdAt: $this->formatTimestamp($row->created_at ?? null),
            updatedAt: $this->formatTimestamp($row->updated_at ?? null),
        );
    }

    private function formatTimestamp(mixed $value): ?string
    {
        if (! is_string($value) && ! $value instanceof \DateTimeInterface) {
            return null;
        }

        if ($value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->utc()->toIso8601ZuluString();
        } catch (Throwable) {
            return is_string($value) ? $value : null;
        }
    }

    private function decodeJson(mixed $value): mixed
    {
        if (is_array($value)) {
            return $value;
        }

        if (! is_string($value) || $value === '') {
            return null;
        }

        $decoded = json_decode($value, true);

        return json_last_error() === JSON_ERROR_NONE ? $decoded : null;
    }

    /**
     * @param  list<string>|null  $values
     */
    private function encodeNullableJson(?array $values): ?string
    {
        if ($values === null || $values === []) {
            return null;
        }

        return json_encode(array_values($values), JSON_THROW_ON_ERROR);
    }

    private function db(): ConnectionInterface
    {
        return DB::connection($this->connection);
    }
}
