<?php

declare(strict_types=1);

namespace Tabula\Ai\Prompts\Stores;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tabula\Ai\Prompts\AiPromptTemplateData;
use Tabula\Contracts\AiPromptLibraryStore;
use Tabula\Security\UnauthorizedMessageResolver;
use Tabula\Support\ContainerConfig;

/**
 * Zero-migration Laravel Cache prompt library store with table+tenant scoped indexes and configurable TTL.
 */
final class CacheAiPromptLibraryStore implements AiPromptLibraryStore
{
    public function __construct(
        private readonly ?string $cacheStore = null,
        private readonly ?int $ttlDays = 365,
        private readonly mixed $scopeResolver = null,
    ) {}

    public function isWritable(): bool
    {
        return true;
    }

    public function listTemplates(Request $request, string $tableName): array
    {
        $owner = PromptStoreSupport::resolveActorOrSessionOwner($request);
        $user = $request->user();

        if ($owner === null) {
            return [];
        }

        [$ownerType, $ownerId] = $owner;
        $tenantScope = PromptStoreSupport::resolveTenantScope($request, $this->scopeResolver);
        $userTeamIds = null;
        $results = [];

        foreach ($this->loadAllForScope($tableName, $tenantScope) as $dto) {
            if (! PromptStoreSupport::isTemplateVisibleToActor($dto, $user, $ownerType, $ownerId, $userTeamIds)) {
                continue;
            }

            $results[] = $dto;
        }

        return $results;
    }

    public function findTemplate(Request $request, string $tableName, string $templateId): ?AiPromptTemplateData
    {
        $owner = PromptStoreSupport::resolveActorOrSessionOwner($request);
        $user = $request->user();

        if ($owner === null || $templateId === '') {
            return null;
        }

        $tenantScope = PromptStoreSupport::resolveTenantScope($request, $this->scopeResolver);
        $record = $this->readRecord($tableName, $tenantScope, $templateId);

        if ($record === null) {
            return null;
        }

        [$ownerType, $ownerId] = $owner;
        $userTeamIds = null;

        return PromptStoreSupport::isTemplateVisibleToActor($record, $user, $ownerType, $ownerId, $userTeamIds)
            ? $record
            : null;
    }

    public function createTemplate(Request $request, string $tableName, AiPromptTemplateData $template): AiPromptTemplateData
    {
        $owner = PromptStoreSupport::resolveActorOrSessionOwner($request);

        if ($owner === null) {
            throw UnauthorizedMessageResolver::exception($request, 'manage AI prompt templates');
        }

        if ($template->scope === 'team' && $request->user() === null) {
            throw UnauthorizedMessageResolver::exception($request, 'manage AI prompt templates');
        }

        [$ownerType, $ownerId, $ownerName] = $owner;
        $tenantScope = PromptStoreSupport::resolveTenantScope($request, $this->scopeResolver);
        $id = $template->id !== '' ? $template->id : (string) Str::ulid();
        $now = CarbonImmutable::now('UTC')->toIso8601ZuluString();

        $stored = new AiPromptTemplateData(
            id: $id,
            title: $template->title,
            template: $template->template,
            target: $template->target,
            description: $template->description,
            category: $template->category,
            mergeMode: $template->target === 'summarize' ? null : $template->mergeMode,
            parameters: $template->parameters,
            source: 'stored',
            scope: $template->scope === 'team' ? 'team' : 'personal',
            isPinned: $template->isPinned,
            canEdit: false,
            canDelete: false,
            ownerType: $ownerType,
            ownerId: $ownerId,
            ownerName: $ownerName,
            tenantScope: $tenantScope,
            visibleToRoles: $template->scope === 'team' ? $template->visibleToRoles : null,
            sharedWithUsers: $template->scope === 'team' ? $template->sharedWithUsers : null,
            sharedWithTeams: $template->scope === 'team' ? $template->sharedWithTeams : null,
            createdAt: $now,
            updatedAt: $now,
        );

        $this->writeRecord($tableName, $tenantScope, $stored);

        return $stored;
    }

    public function updateTemplate(Request $request, string $tableName, string $templateId, AiPromptTemplateData $template): AiPromptTemplateData
    {
        $owner = PromptStoreSupport::resolveActorOrSessionOwner($request);

        if ($owner === null) {
            throw UnauthorizedMessageResolver::exception($request, 'manage AI prompt templates');
        }

        $existing = $this->findTemplate($request, $tableName, $templateId);

        if ($existing === null) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        if ($template->scope === 'team' && $request->user() === null) {
            throw UnauthorizedMessageResolver::exception($request, 'manage AI prompt templates');
        }

        $tenantScope = PromptStoreSupport::resolveTenantScope($request, $this->scopeResolver);
        $now = CarbonImmutable::now('UTC')->toIso8601ZuluString();

        $updated = new AiPromptTemplateData(
            id: $existing->id,
            title: $template->title,
            template: $template->template,
            target: $template->target,
            description: $template->description,
            category: $template->category,
            mergeMode: $template->target === 'summarize' ? null : $template->mergeMode,
            parameters: $template->parameters,
            source: 'stored',
            scope: $template->scope === 'team' ? 'team' : 'personal',
            isPinned: $template->isPinned,
            canEdit: false,
            canDelete: false,
            ownerType: $existing->ownerType,
            ownerId: $existing->ownerId,
            ownerName: $existing->ownerName,
            tenantScope: $existing->tenantScope,
            visibleToRoles: $template->scope === 'team' ? $template->visibleToRoles : null,
            sharedWithUsers: $template->scope === 'team' ? $template->sharedWithUsers : null,
            sharedWithTeams: $template->scope === 'team' ? $template->sharedWithTeams : null,
            createdAt: $existing->createdAt,
            updatedAt: $now,
        );

        $this->writeRecord($tableName, $tenantScope, $updated);

        return $updated;
    }

    public function deleteTemplate(Request $request, string $tableName, string $templateId): void
    {
        $owner = PromptStoreSupport::resolveActorOrSessionOwner($request);

        if ($owner === null) {
            throw UnauthorizedMessageResolver::exception($request, 'manage AI prompt templates');
        }

        $existing = $this->findTemplate($request, $tableName, $templateId);

        if ($existing === null) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        $tenantScope = PromptStoreSupport::resolveTenantScope($request, $this->scopeResolver);
        $cache = $this->cache();
        $cache->forget($this->entryKey($tableName, $tenantScope, $templateId));

        $indexKey = $this->indexKey($tableName, $tenantScope);
        $index = $cache->get($indexKey);

        if (is_array($index) && array_key_exists($templateId, $index)) {
            unset($index[$templateId]);
            $cache->forever($indexKey, $index);
        }
    }

    public function countOwnedTemplates(Request $request, string $tableName): int
    {
        $owner = PromptStoreSupport::resolveActorOrSessionOwner($request);

        if ($owner === null) {
            return 0;
        }

        [$ownerType, $ownerId] = $owner;
        $tenantScope = PromptStoreSupport::resolveTenantScope($request, $this->scopeResolver);
        $count = 0;

        foreach ($this->loadAllForScope($tableName, $tenantScope) as $dto) {
            if ($dto->ownerType === $ownerType && $dto->ownerId === $ownerId) {
                $count++;
            }
        }

        return $count;
    }

    public function countSharedTemplates(Request $request, string $tableName): int
    {
        $tenantScope = PromptStoreSupport::resolveTenantScope($request, $this->scopeResolver);
        $count = 0;

        foreach ($this->loadAllForScope($tableName, $tenantScope) as $dto) {
            if ($dto->scope === 'team') {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @return list<AiPromptTemplateData>
     */
    private function loadAllForScope(string $tableName, ?string $tenantScope): array
    {
        $cache = $this->cache();
        $indexKey = $this->indexKey($tableName, $tenantScope);
        $index = $cache->get($indexKey);

        if (! is_array($index) || $index === []) {
            return [];
        }

        $records = [];
        $remaining = [];
        $dirty = false;

        foreach (array_keys($index) as $id) {
            $idStr = (string) $id;
            $dto = $this->readRecord($tableName, $tenantScope, $idStr);

            if ($dto === null) {
                $dirty = true;

                continue;
            }

            $remaining[$idStr] = true;
            $records[] = $dto;
        }

        if ($dirty) {
            $cache->forever($indexKey, $remaining);
        }

        return $records;
    }

    private function readRecord(string $tableName, ?string $tenantScope, string $templateId): ?AiPromptTemplateData
    {
        $raw = $this->cache()->get($this->entryKey($tableName, $tenantScope, $templateId));

        if (! is_array($raw)) {
            return null;
        }

        if (($raw['table_name'] ?? null) !== $tableName || ($raw['tenant_scope'] ?? null) !== $tenantScope) {
            return null;
        }

        return PromptStoreSupport::fromStorageRecord($raw);
    }

    private function writeRecord(string $tableName, ?string $tenantScope, AiPromptTemplateData $template): void
    {
        $cache = $this->cache();
        $entryKey = $this->entryKey($tableName, $tenantScope, $template->id);
        $record = PromptStoreSupport::toStorageRecord($template, $tableName);

        if ($this->ttlDays === null) {
            $cache->forever($entryKey, $record);
        } else {
            $ttlSeconds = max(60, $this->ttlDays * 86400);
            $cache->put($entryKey, $record, $ttlSeconds);
        }

        $indexKey = $this->indexKey($tableName, $tenantScope);
        $index = $cache->get($indexKey);
        $entries = is_array($index) ? $index : [];
        $entries[$template->id] = true;
        $cache->forever($indexKey, $entries);
    }

    private function indexKey(string $tableName, ?string $tenantScope): string
    {
        $tenantHash = $tenantScope === null ? 'global' : sha1($tenantScope);

        return "tabula:ai:prompts:index:{$tableName}:{$tenantHash}";
    }

    private function entryKey(string $tableName, ?string $tenantScope, string $id): string
    {
        $tenantHash = $tenantScope === null ? 'global' : sha1($tenantScope);

        return "tabula:ai:prompts:entry:{$tableName}:{$tenantHash}:{$id}";
    }

    private function cache(): CacheRepository
    {
        return ContainerConfig::cacheStore($this->cacheStore);
    }
}
