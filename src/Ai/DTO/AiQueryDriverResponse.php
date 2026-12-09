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
     * @param  array<string, mixed>  $uiPatch
     * @param  array<string, mixed>|null  $proposedRowPinning
     * @param  array<string, mixed>|null  $proposedCompareRows
     */
    public function __construct(
        public array $proposedState,
        public string $explanation,
        public float $confidence = 1.0,
        public array $ambiguities = [],
        public ?AiTokenUsage $usage = null,
        public ?string $model = null,
        public array $uiPatch = [],
        public ?array $proposedRowPinning = null,
        public ?array $proposedCompareRows = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $payload = [
            'proposed_state' => $this->proposedState,
            'proposed_row_pinning' => $this->proposedRowPinning,
            'explanation' => $this->explanation,
            'confidence' => $this->confidence,
            'ambiguities' => $this->ambiguities,
            'usage' => $this->usage?->toArray(),
            'model' => $this->model,
        ];

        if ($this->uiPatch !== []) {
            $payload['ui_patch'] = $this->uiPatch;
        }

        if ($this->proposedCompareRows !== null) {
            $payload['compare_rows'] = $this->proposedCompareRows;
        }

        return $payload;
    }
}
