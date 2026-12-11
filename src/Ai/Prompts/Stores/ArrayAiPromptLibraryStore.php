<?php

declare(strict_types=1);

namespace Tabula\Ai\Prompts\Stores;

use Carbon\CarbonImmutable;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tabula\Ai\Prompts\AiPromptLibraryManager;
use Tabula\Ai\Prompts\AiPromptTemplateData;
use Tabula\Contracts\AiPromptLibraryStore;
use Tabula\Security\UnauthorizedMessageResolver;

/**
 * In-memory prompt library store enforcing full tenant, table, owner, and team visibility isolation.
 */
final class ArrayAiPromptLibraryStore implements AiPromptLibraryStore
{
    /** @var array<string, array{table_name: string, tenant_scope: ?string, template: AiPromptTemplateData}> */
    private array $records = [];

    public function __construct(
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
        $tenantScope = $this->resolveTenantScope($request);
        $userTeamIds = null;
        $results = [];

        foreach ($this->records as $entry) {
            if ($entry['table_name'] !== $tableName || $entry['tenant_scope'] !== $tenantScope) {
                continue;
            }

            if (! PromptStoreSupport::isTemplateVisibleToActor($entry['template'], $user, $ownerType, $ownerId, $userTeamIds)) {
                continue;
            }

            $results[] = $entry['template'];
        }

        return $results;
    }

    public function findTemplate(Request $request, string $tableName, string $templateId): ?AiPromptTemplateData
    {
        $owner = PromptStoreSupport::resolveActorOrSessionOwner($request);
        $user = $request->user();

        if ($owner === null || ! isset($this->records[$templateId])) {
            return null;
        }

        $entry = $this->records[$templateId];
        $tenantScope = $this->resolveTenantScope($request);

        if ($entry['table_name'] !== $tableName || $entry['tenant_scope'] !== $tenantScope) {
            return null;
        }

        [$ownerType, $ownerId] = $owner;
        $userTeamIds = null;

        return PromptStoreSupport::isTemplateVisibleToActor($entry['template'], $user, $ownerType, $ownerId, $userTeamIds)
            ? $entry['template']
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
        $tenantScope = $this->resolveTenantScope($request);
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

        $this->records[$id] = [
            'table_name' => $tableName,
            'tenant_scope' => $tenantScope,
            'template' => $stored,
        ];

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

        $tenantScope = $this->resolveTenantScope($request);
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

        $this->records[$templateId] = [
            'table_name' => $tableName,
            'tenant_scope' => $tenantScope,
            'template' => $updated,
        ];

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

        unset($this->records[$templateId]);
    }

    public function countOwnedTemplates(Request $request, string $tableName): int
    {
        $owner = PromptStoreSupport::resolveActorOrSessionOwner($request);

        if ($owner === null) {
            return 0;
        }

        [$ownerType, $ownerId] = $owner;
        $tenantScope = $this->resolveTenantScope($request);
        $count = 0;

        foreach ($this->records as $entry) {
            if ($entry['table_name'] === $tableName
                && $entry['tenant_scope'] === $tenantScope
                && $entry['template']->ownerType === $ownerType
                && $entry['template']->ownerId === $ownerId) {
                $count++;
            }
        }

        return $count;
    }

    public function countSharedTemplates(Request $request, string $tableName): int
    {
        $tenantScope = $this->resolveTenantScope($request);
        $count = 0;

        foreach ($this->records as $entry) {
            if ($entry['table_name'] === $tableName
                && $entry['tenant_scope'] === $tenantScope
                && $entry['template']->scope === 'team') {
                $count++;
            }
        }

        return $count;
    }

    public function clear(): void
    {
        $this->records = [];
    }

    private function resolveTenantScope(Request $request): ?string
    {
        if ($this->scopeResolver !== null) {
            return PromptStoreSupport::resolveTenantScope($request, $this->scopeResolver);
        }

        $container = Container::getInstance();

        if ($container->bound(AiPromptLibraryManager::class)) {
            return $container->make(AiPromptLibraryManager::class)->resolveTenantScope($request);
        }

        return null;
    }
}
