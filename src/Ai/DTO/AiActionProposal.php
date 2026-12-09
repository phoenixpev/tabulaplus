<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Validated, server-resolved AI action confirmation proposal returned to the confirmation modal.
 */
final readonly class AiActionProposal
{
    /**
     * @param  'row'|'bulk'  $scope
     * @param  list<array<string, mixed>>  $fields
     * @param  array<string, mixed>|null  $confirm
     * @param  'query'|'current_selection'|'context_row'  $targetMode
     * @param  'matching'|'keys'|'single_row'  $selectionMode
     * @param  list<string>  $ambiguities
     * @param  list<string>  $droppedFields
     * @param  array<string, mixed>  $inputValues
     * @param  list<string>  $checkedFields
     * @param  array<string, list<string>>  $inputErrors
     * @param  list<array{code: string, label: string, count: int}>  $skippedReasons
     * @param  list<array{key: string, label: string, value: mixed, format: 'number'|'money'|'text'|'percent', currency?: string, in_cents?: bool, tone?: 'neutral'|'info'|'warning'|'danger'}>  $impacts
     * @param  list<array{code: string, message: string}>  $warnings
     * @param  list<array{code: string, message: string}>  $blockers
     */
    public function __construct(
        public string $proposalId,
        public string $actionKey,
        public string $actionLabel,
        public ?string $actionDescription,
        public string $actionVariant,
        public string $scope,
        public bool $isBulkEdit,
        public array $fields,
        public ?array $confirm,
        public string $targetMode,
        public string $selectionMode,
        public string $explanation,
        public float $confidence,
        public array $ambiguities,
        public array $droppedFields,
        public array $inputValues,
        public array $checkedFields,
        public array $inputErrors,
        public bool $hasInputDependentRules,
        public bool $requiresDangerAck,
        public ?string $dangerConfirmPhrase,
        public bool $requiresRowChoice,
        public bool $canExecute,
        public bool $willQueue,
        public int $eligibleCount,
        public int $skippedCount,
        public array $skippedReasons,
        public array $impacts,
        public array $warnings,
        public array $blockers,
        public AiActionAffectedItemsPage $affectedItems,
        public string $aiActionToken,
        public ?string $impactToken,
        public string $expiresAt,
        public string $stateHash,
        public ?AiTokenUsage $usage = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'proposal_id' => $this->proposalId,
            'action_key' => $this->actionKey,
            'action_label' => $this->actionLabel,
            'action_description' => $this->actionDescription,
            'action_variant' => $this->actionVariant,
            'scope' => $this->scope,
            'is_bulk_edit' => $this->isBulkEdit,
            'fields' => $this->fields,
            'confirm' => $this->confirm,
            'target_mode' => $this->targetMode,
            'selection_mode' => $this->selectionMode,
            'explanation' => $this->explanation,
            'confidence' => $this->confidence,
            'ambiguities' => $this->ambiguities,
            'dropped_fields' => $this->droppedFields,
            'input_values' => $this->inputValues,
            'checked_fields' => $this->checkedFields,
            'input_errors' => $this->inputErrors,
            'has_input_dependent_rules' => $this->hasInputDependentRules,
            'requires_danger_ack' => $this->requiresDangerAck,
            'danger_confirm_phrase' => $this->dangerConfirmPhrase,
            'requires_row_choice' => $this->requiresRowChoice,
            'can_execute' => $this->canExecute,
            'will_queue' => $this->willQueue,
            'eligible_count' => $this->eligibleCount,
            'skipped_count' => $this->skippedCount,
            'skipped_reasons' => $this->skippedReasons,
            'impacts' => $this->impacts,
            'warnings' => $this->warnings,
            'blockers' => $this->blockers,
            'affected_items' => $this->affectedItems->toArray(),
            'ai_action_token' => $this->aiActionToken,
            'impact_token' => $this->impactToken,
            'expires_at' => $this->expiresAt,
            'state_hash' => $this->stateHash,
        ];
    }
}
