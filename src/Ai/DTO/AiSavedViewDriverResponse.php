<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable raw driver response returned by SupportsAiSavedViews::proposeSavedView() prior to PHP validation.
 */
final readonly class AiSavedViewDriverResponse
{
    /**
     * @param  'create'|'update'|string  $operation
     * @param  array<string, mixed>  $statePatch
     * @param  array<string, mixed>  $uiPatch
     * @param  list<string>  $ambiguities
     * @param  list<array<string, mixed>>  $formattingRules
     */
    public function __construct(
        public string $operation = 'create',
        public ?string $targetViewId = null,
        public ?string $name = null,
        public ?string $group = null,
        public ?bool $isShared = null,
        public ?bool $isDefault = null,
        public ?bool $isPinned = null,
        public ?bool $isLocked = null,
        public array $statePatch = [],
        public array $uiPatch = [],
        public string $explanation = '',
        public float $confidence = 1.0,
        public array $ambiguities = [],
        public ?AiTokenUsage $usage = null,
        public ?string $model = null,
        public bool $schemaFallback = false,
        public array $formattingRules = [],
        public ?string $formattingMergeMode = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'operation' => $this->operation,
            'target_view_id' => $this->targetViewId,
            'name' => $this->name,
            'group' => $this->group,
            'is_shared' => $this->isShared,
            'is_default' => $this->isDefault,
            'is_pinned' => $this->isPinned,
            'is_locked' => $this->isLocked,
            'state_patch' => $this->statePatch,
            'ui_patch' => $this->uiPatch,
            'explanation' => $this->explanation,
            'confidence' => $this->confidence,
            'ambiguities' => $this->ambiguities,
            'usage' => $this->usage?->toArray(),
            'model' => $this->model,
            'formatting_rules' => $this->formattingRules,
            'formatting_merge_mode' => $this->formattingMergeMode,
        ];
    }
}
