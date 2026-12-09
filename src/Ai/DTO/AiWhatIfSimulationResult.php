<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Complete wire-serializable read-only AI What-If simulation response envelope.
 */
final readonly class AiWhatIfSimulationResult
{
    /**
     * @param  'money'|'number'  $targetKind
     * @param  array{in_cents: bool, decimals: int, prefix: string|null, suffix: string|null, unit: string|null, locale: string|null}  $targetFormat
     * @param  array<string, mixed>  $spec
     * @param  'heterogeneous_currencies'|null  $combinedTotalOmittedReason
     * @param  list<AiWhatIfCurrencyResult>  $currencies
     * @param  array{key: string, label: string}|null  $groupBy
     * @param  'sql'|'chunked_php'  $executionMode
     * @param  list<string>  $ambiguities
     * @param  list<string>  $droppedFields
     * @param  array<string, mixed>  $handoffs
     */
    public function __construct(
        public string $simulationId,
        public bool $readOnly,
        public string $targetColumn,
        public string $targetColumnLabel,
        public string $targetKind,
        public array $targetFormat,
        public array $spec,
        public bool $multiCurrency,
        public ?string $combinedTotalOmittedReason,
        public ?AiWhatIfCurrencyResult $summary,
        public array $currencies,
        public ?array $groupBy,
        public bool $truncated,
        public int $evaluatedRows,
        public ?int $truncationCap,
        public string $executionMode,
        public string $scenarioLabel,
        public string $explanation,
        public float $confidence,
        public array $ambiguities,
        public array $droppedFields,
        public array $handoffs,
        public bool $cached,
        public string $computedAt,
        public ?AiTokenUsage $usage = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'simulation_id' => $this->simulationId,
            'read_only' => $this->readOnly,
            'target_column' => $this->targetColumn,
            'target_column_label' => $this->targetColumnLabel,
            'target_kind' => $this->targetKind,
            'target_format' => $this->targetFormat,
            'spec' => $this->spec,
            'multi_currency' => $this->multiCurrency,
            'combined_total_omitted_reason' => $this->combinedTotalOmittedReason,
            'summary' => $this->summary?->toArray(),
            'currencies' => array_map(
                static fn (AiWhatIfCurrencyResult $currency): array => $currency->toArray(),
                $this->currencies,
            ),
            'group_by' => $this->groupBy,
            'truncated' => $this->truncated,
            'evaluated_rows' => $this->evaluatedRows,
            'truncation_cap' => $this->truncationCap,
            'execution_mode' => $this->executionMode,
            'scenario_label' => $this->scenarioLabel,
            'explanation' => $this->explanation,
            'confidence' => $this->confidence,
            'ambiguities' => $this->ambiguities,
            'dropped_fields' => $this->droppedFields,
            'handoffs' => $this->handoffs,
            'cached' => $this->cached,
            'computed_at' => $this->computedAt,
        ];
    }
}
