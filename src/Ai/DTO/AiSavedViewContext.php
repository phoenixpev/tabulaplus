<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable actor-scoped saved view context passed to AI drivers (never exposes owner IDs, sharing targets, or non-active view states).
 */
final readonly class AiSavedViewContext
{
    /**
     * @param  array<string, mixed>|null  $activeViewState
     * @param  list<array{id: string, name: string, group: ?string, is_preset: bool, is_shared: bool, is_locked: bool, can_edit: bool}>  $existingViews
     * @param  list<string>  $existingGroups
     * @param  list<string>|null  $pinnableColumns
     */
    public function __construct(
        public ?string $activeViewId,
        public ?array $activeViewState,
        public array $existingViews,
        public array $existingGroups,
        public bool $canShare,
        public bool $canLock,
        public bool $allowColumnVisibility,
        public bool $allowColumnOrdering,
        public bool $allowColumnPinning,
        public bool $allowColumnResizing,
        public int $ownedViewsCount,
        public int $maxViewsPerUser,
        public ?array $pinnableColumns = null,
        public bool $allowFormattingRules = false,
        public int $formattingMaxRules = 0,
        public string $formattingMergeMode = 'merge',
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'active_view_id' => $this->activeViewId,
            'active_view_state' => $this->activeViewState,
            'existing_views' => $this->existingViews,
            'existing_groups' => $this->existingGroups,
            'can_share' => $this->canShare,
            'can_lock' => $this->canLock,
            'allow_column_visibility' => $this->allowColumnVisibility,
            'allow_column_ordering' => $this->allowColumnOrdering,
            'allow_column_pinning' => $this->allowColumnPinning,
            'allow_column_resizing' => $this->allowColumnResizing,
            'owned_views_count' => $this->ownedViewsCount,
            'max_views_per_user' => $this->maxViewsPerUser,
            'allow_formatting_rules' => $this->allowFormattingRules,
            'formatting_max_rules' => $this->formattingMaxRules,
            'formatting_merge_mode' => $this->formattingMergeMode,
        ];
    }
}
