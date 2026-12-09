<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

use Tabula\Ai\AiDecimalMath;
use Tabula\Ai\Enums\AiWhatIfOperation;
use Tabula\Query\TableQueryState;

/**
 * Authoritatively validated, normalized What-If simulation specification ready for live read-only computation.
 */
final readonly class AiWhatIfSpec
{
    /**
     * @param  'active_view'|'full_table'  $scopeApplication
     * @param  array<string, mixed>  $scopePatch
     * @param  list<array{type: string, key: string, label: string, value_label: string}>  $scopeChips
     * @param  list<string>  $ambiguities
     * @param  list<string>  $droppedFields
     */
    public function __construct(
        public string $targetColumn,
        public AiWhatIfOperation $operation,
        public string $valueDecimal,
        public ?string $clampMinDecimal,
        public ?string $clampMaxDecimal,
        public string $scopeApplication,
        public TableQueryState $baseState,
        public TableQueryState $affectedState,
        public array $scopePatch,
        public array $scopeChips,
        public ?string $groupBy,
        public string $scenarioLabel,
        public string $explanation,
        public float $confidence,
        public array $ambiguities,
        public array $droppedFields,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'target_column' => $this->targetColumn,
            'operation' => $this->operation->value,
            'value' => AiDecimalMath::toJsonNumber($this->valueDecimal),
            'clamp_min' => $this->clampMinDecimal !== null ? AiDecimalMath::toJsonNumber($this->clampMinDecimal) : null,
            'clamp_max' => $this->clampMaxDecimal !== null ? AiDecimalMath::toJsonNumber($this->clampMaxDecimal) : null,
            'scope_application' => $this->scopeApplication,
            'scope_patch' => $this->scopePatch,
            'scope_chips' => $this->scopeChips,
            'group_by' => $this->groupBy,
            'scenario_label' => $this->scenarioLabel,
        ];
    }
}
