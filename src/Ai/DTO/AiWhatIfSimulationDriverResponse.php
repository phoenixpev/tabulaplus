<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable raw driver response returned by TableAiSimulationDriver::proposeWhatIfSimulation() prior to PHP validation.
 */
final readonly class AiWhatIfSimulationDriverResponse
{
    /**
     * @param  array<string, mixed>  $scopePatch
     * @param  list<string>  $ambiguities
     */
    public function __construct(
        public string $targetColumn,
        public string $operation,
        public int|float $value,
        public int|float|null $clampMin = null,
        public int|float|null $clampMax = null,
        public string $scopeApplication = 'active_view',
        public array $scopePatch = [],
        public ?string $groupBy = null,
        public string $scenarioLabel = '',
        public string $explanation = '',
        public float $confidence = 1.0,
        public array $ambiguities = [],
        public ?AiTokenUsage $usage = null,
        public ?string $model = null,
        public bool $schemaFallback = false,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'target_column' => $this->targetColumn,
            'operation' => $this->operation,
            'value' => $this->value,
            'clamp_min' => $this->clampMin,
            'clamp_max' => $this->clampMax,
            'scope_application' => $this->scopeApplication,
            'scope_patch' => $this->scopePatch,
            'group_by' => $this->groupBy,
            'scenario_label' => $this->scenarioLabel,
            'explanation' => $this->explanation,
            'confidence' => $this->confidence,
            'ambiguities' => $this->ambiguities,
            'usage' => $this->usage?->toArray(),
            'model' => $this->model,
        ];
    }
}
