<?php

declare(strict_types=1);

namespace Tabula\Ai\Prompts;

/**
 * Immutable readonly DTO representing both code-defined and persisted AI prompt templates.
 */
final readonly class AiPromptTemplateData
{
    /**
     * @param  'code'|'stored'  $source
     * @param  'code'|'personal'|'team'  $scope
     * @param  'query'|'summarize'  $target
     * @param  'merge'|'replace'|null  $mergeMode
     * @param  list<array<string, mixed>>  $parameters
     * @param  list<string>|null  $visibleToRoles
     * @param  list<string>|null  $sharedWithUsers
     * @param  list<string>|null  $sharedWithTeams
     */
    public function __construct(
        public string $id,
        public string $title,
        public string $template,
        public string $target = 'query',
        public ?string $description = null,
        public ?string $category = null,
        public ?string $mergeMode = null,
        public array $parameters = [],
        public string $source = 'stored',
        public string $scope = 'personal',
        public bool $isPinned = false,
        public bool $canEdit = false,
        public bool $canDelete = false,
        public ?string $ownerType = null,
        public ?string $ownerId = null,
        public ?string $ownerName = null,
        public ?string $tenantScope = null,
        public ?array $visibleToRoles = null,
        public ?array $sharedWithUsers = null,
        public ?array $sharedWithTeams = null,
        public ?string $createdAt = null,
        public ?string $updatedAt = null,
    ) {}

    public function withPermissions(bool $canEdit, bool $canDelete): self
    {
        return new self(
            id: $this->id,
            title: $this->title,
            template: $this->template,
            target: $this->target,
            description: $this->description,
            category: $this->category,
            mergeMode: $this->mergeMode,
            parameters: $this->parameters,
            source: $this->source,
            scope: $this->scope,
            isPinned: $this->isPinned,
            canEdit: $canEdit,
            canDelete: $canDelete,
            ownerType: $this->ownerType,
            ownerId: $this->ownerId,
            ownerName: $this->ownerName,
            tenantScope: $this->tenantScope,
            visibleToRoles: $this->visibleToRoles,
            sharedWithUsers: $this->sharedWithUsers,
            sharedWithTeams: $this->sharedWithTeams,
            createdAt: $this->createdAt,
            updatedAt: $this->updatedAt,
        );
    }

    /**
     * @param  list<array<string, mixed>>  $parameters
     */
    public function withParameters(array $parameters): self
    {
        return new self(
            id: $this->id,
            title: $this->title,
            template: $this->template,
            target: $this->target,
            description: $this->description,
            category: $this->category,
            mergeMode: $this->mergeMode,
            parameters: $parameters,
            source: $this->source,
            scope: $this->scope,
            isPinned: $this->isPinned,
            canEdit: $this->canEdit,
            canDelete: $this->canDelete,
            ownerType: $this->ownerType,
            ownerId: $this->ownerId,
            ownerName: $this->ownerName,
            tenantScope: $this->tenantScope,
            visibleToRoles: $this->visibleToRoles,
            sharedWithUsers: $this->sharedWithUsers,
            sharedWithTeams: $this->sharedWithTeams,
            createdAt: $this->createdAt,
            updatedAt: $this->updatedAt,
        );
    }

    /**
     * Serialize for HTTP wire output without exposing internal owner/tenant keys or targeting lists to non-editors.
     *
     * @return array<string, mixed>
     */
    public function toWireArray(): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'description' => $this->description,
            'category' => $this->category,
            'target' => $this->target,
            'template' => $this->template,
            'merge_mode' => $this->target === 'summarize' ? null : $this->mergeMode,
            'parameters' => $this->parameters,
            'source' => $this->source,
            'scope' => $this->scope,
            'is_pinned' => $this->isPinned,
            'can_edit' => $this->canEdit,
            'can_delete' => $this->canDelete,
            'owner_name' => $this->source === 'code' ? null : $this->ownerName,
            'visible_to_roles' => $this->canEdit ? $this->visibleToRoles : null,
            'shared_with_teams' => $this->canEdit ? $this->sharedWithTeams : null,
            'shared_with_users' => $this->canEdit ? $this->sharedWithUsers : null,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];
    }
}
