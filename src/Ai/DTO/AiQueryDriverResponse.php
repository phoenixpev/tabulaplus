<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable raw driver response returned by TableAiDriver::translateQuery() prior to PHP validation.
 */
final readonly class AiQueryDriverResponse
{
    /**
     * @param  array<string, mixed>  $proposedState
     * @param  list<string>  $ambiguities
     * @param  array<string, mixed>|null  $proposedRowDrillDown
     * @param  array<string, mixed>|null  $chartProposal
     */
    public function __construct(
        public array $proposedState,
        public string $explanation,
        public float $confidence = 1.0,
        public array $ambiguities = [],
        public ?AiTokenUsage $usage = null,
        public ?string $model = null,
        public ?array $proposedRowDrillDown = null,
        public ?array $chartProposal = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $payload = [
            'proposed_state' => $this->proposedState,
            'explanation' => $this->explanation,
            'confidence' => $this->confidence,
            'ambiguities' => $this->ambiguities,
            'usage' => $this->usage?->toArray(),
            'model' => $this->model,
            'row_drill_down' => $this->proposedRowDrillDown,
        ];

        if ($this->chartProposal !== null) {
            $payload['chart_proposal'] = $this->chartProposal;
        }

        return $payload;
    }
}
