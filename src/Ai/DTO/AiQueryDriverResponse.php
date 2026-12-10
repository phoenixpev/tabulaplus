<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable raw driver response returned by TableAiDriver::translateQuery() prior to PHP validation.
 */
final readonly class AiQueryDriverResponse
{
    /** @var array<string, mixed> */
    public array $uiPatch;

    /** @var array<string, mixed>|null */
    public ?array $proposedRowPinning;

    /** @var array<string, mixed>|null */
    public ?array $proposedCompareRows;

    public ?string $responseLocale;

    /** @var array<string, mixed>|null */
    public ?array $proposedPrefill;

    /**
     * @param  array<string, mixed>  $proposedState
     * @param  list<string>  $ambiguities
     * @param  array<string, mixed>|string  $uiPatch
     * @param  array<string, mixed>|null  $proposedRowPinning
     * @param  array<string, mixed>|null  $proposedCompareRows
     * @param  array<string, mixed>|null  $proposedPrefill
     * @param  array<string, mixed>|null  $proposedRowDrillDown
     * @param  array<string, mixed>|null  $chartProposal
     * @param  list<array<string, mixed>>|null  $proposedClarifications
     */
    public function __construct(
        public array $proposedState,
        public string $explanation,
        public float $confidence = 1.0,
        public array $ambiguities = [],
        public ?AiTokenUsage $usage = null,
        public ?string $model = null,
        array|string $uiPatch = [],
        ?array $proposedRowPinning = null,
        ?array $proposedCompareRows = null,
        ?string $responseLocale = null,
        ?array $proposedPrefill = null,
        public ?array $proposedRowDrillDown = null,
        public ?array $chartProposal = null,
        public ?array $proposedClarifications = null,
        public bool $schemaFallback = false,
    ) {
        if (is_string($uiPatch)) {
            $this->uiPatch = [];
            $this->responseLocale = $responseLocale ?? ($uiPatch !== '' ? $uiPatch : null);
        } else {
            $this->uiPatch = $uiPatch;
            $this->responseLocale = $responseLocale;
        }

        $this->proposedRowPinning = $proposedRowPinning;
        $this->proposedCompareRows = $proposedCompareRows;
        $this->proposedPrefill = $proposedPrefill;
    }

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
            'row_drill_down' => $this->proposedRowDrillDown,
        ];

        if ($this->uiPatch !== []) {
            $payload['ui_patch'] = $this->uiPatch;
        }

        if ($this->proposedCompareRows !== null) {
            $payload['compare_rows'] = $this->proposedCompareRows;
        }

        if ($this->proposedPrefill !== null) {
            $payload['proposed_prefill'] = $this->proposedPrefill;
        }

        if ($this->responseLocale !== null) {
            $payload['response_locale'] = $this->responseLocale;
        }

        if ($this->chartProposal !== null) {
            $payload['chart_proposal'] = $this->chartProposal;
        }

        if ($this->proposedClarifications !== null) {
            $payload['clarifications'] = $this->proposedClarifications;
        }

        return $payload;
    }
}
