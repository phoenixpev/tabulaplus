<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

use stdClass;

/**
 * Immutable validated Saved View proposal returned to the HTTP layer and frontend preview modal.
 */
final readonly class AiSavedViewProposal
{
    /**
     * @param  'create'|'update'  $operation
     * @param  array{view_id: string, name: string, reason: 'preset'|'locked'|'not_owner'}|null  $blockedTarget
     * @param  array<string, mixed>  $statePatch
     * @param  array<string, mixed>  $uiPatch
     * @param  array<string, mixed>  $proposedState
     * @param  list<array{type: string, key: string, label: string, value_label: string}>  $appliedChips
     * @param  list<array{type: string, key: string, label: string, value_label: string}>  $columnChips
     * @param  array{can_share: bool, can_lock: bool}  $permissions
     * @param  array{used: int, max: int, remaining: int}  $quota
     * @param  list<string>  $ambiguities
     * @param  list<string>  $droppedFields
     * @param  list<string>  $warnings
     * @param  list<array<string, mixed>>  $formattingRules
     * @param  list<array{type: string, key: string, label: string, value_label: string}>  $formattingChips
     * @param  list<array{index: int, name: ?string, reason: string}>  $formattingDroppedRules
     */
    public function __construct(
        public string $proposalId,
        public string $schemaHash,
        public string $operation,
        public ?string $targetViewId,
        public bool $convertedFromUpdate,
        public ?array $blockedTarget,
        public ?string $duplicateSourceViewId,
        public string $name,
        public ?string $group,
        public bool $isShared,
        public bool $isDefault,
        public bool $isPinned,
        public bool $isLocked,
        public array $statePatch,
        public array $uiPatch,
        public array $proposedState,
        public array $appliedChips,
        public array $columnChips,
        public array $permissions,
        public array $quota,
        public string $explanation,
        public float $confidence,
        public array $ambiguities,
        public array $droppedFields,
        public array $warnings,
        public bool $cached,
        public ?AiTokenUsage $usage = null,
        public array $formattingRules = [],
        public string $formattingMergeMode = 'merge',
        public array $formattingChips = [],
        public array $formattingDroppedRules = [],
    ) {}

    public function withCached(bool $cached): self
    {
        return new self(
            proposalId: $this->proposalId,
            schemaHash: $this->schemaHash,
            operation: $this->operation,
            targetViewId: $this->targetViewId,
            convertedFromUpdate: $this->convertedFromUpdate,
            blockedTarget: $this->blockedTarget,
            duplicateSourceViewId: $this->duplicateSourceViewId,
            name: $this->name,
            group: $this->group,
            isShared: $this->isShared,
            isDefault: $this->isDefault,
            isPinned: $this->isPinned,
            isLocked: $this->isLocked,
            statePatch: $this->statePatch,
            uiPatch: $this->uiPatch,
            proposedState: $this->proposedState,
            appliedChips: $this->appliedChips,
            columnChips: $this->columnChips,
            permissions: $this->permissions,
            quota: $this->quota,
            explanation: $this->explanation,
            confidence: $this->confidence,
            ambiguities: $this->ambiguities,
            droppedFields: $this->droppedFields,
            warnings: $this->warnings,
            cached: $cached,
            usage: $this->usage,
            formattingRules: $this->formattingRules,
            formattingMergeMode: $this->formattingMergeMode,
            formattingChips: $this->formattingChips,
            formattingDroppedRules: $this->formattingDroppedRules,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $payload = [
            'proposal_id' => $this->proposalId,
            'schema_hash' => $this->schemaHash,
            'operation' => $this->operation,
            'target_view_id' => $this->targetViewId,
            'converted_from_update' => $this->convertedFromUpdate,
            'blocked_target' => $this->blockedTarget,
            'duplicate_source_view_id' => $this->duplicateSourceViewId,
            'name' => $this->name,
            'group' => $this->group,
            'is_shared' => $this->isShared,
            'is_default' => $this->isDefault,
            'is_pinned' => $this->isPinned,
            'is_locked' => $this->isLocked,
            'state_patch' => $this->statePatch,
            'ui_patch' => $this->uiPatch,
            'proposed_state' => $this->proposedState,
            'applied_chips' => $this->appliedChips,
            'column_chips' => $this->columnChips,
            'permissions' => $this->permissions,
            'quota' => $this->quota,
            'explanation' => $this->explanation,
            'confidence' => $this->confidence,
            'ambiguities' => $this->ambiguities,
            'dropped_fields' => $this->droppedFields,
            'warnings' => $this->warnings,
            'cached' => $this->cached,
        ];

        if ($this->formattingRules !== [] || $this->formattingChips !== [] || $this->formattingDroppedRules !== []) {
            $payload['formatting_rules'] = $this->formattingRules;
            $payload['formatting_merge_mode'] = $this->formattingMergeMode;
            $payload['formatting_chips'] = $this->formattingChips;
            $payload['formatting_dropped_rules'] = $this->formattingDroppedRules;
        }

        return $payload;
    }

    /**
     * Serialize for JSON wire responses so empty patch objects encode as {} rather than [].
     *
     * @return array<string, mixed>
     */
    public function toWireArray(): array
    {
        $wire = $this->toArray();

        if ($wire['state_patch'] === []) {
            $wire['state_patch'] = new stdClass;
        }

        if ($wire['ui_patch'] === []) {
            $wire['ui_patch'] = new stdClass;
        }

        return $wire;
    }
}
