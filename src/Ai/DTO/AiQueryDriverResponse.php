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
     * @param  array<string, mixed>|null  $proposedPrefill
     */
    public function __construct(
        public array $proposedState,
        public string $explanation,
        public float $confidence = 1.0,
        public array $ambiguities = [],
        public ?AiTokenUsage $usage = null,
        public ?string $model = null,
        public ?string $responseLocale = null,
        public ?array $proposedPrefill = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [
            'proposed_state' => $this->proposedState,
            'explanation' => $this->explanation,
            'confidence' => $this->confidence,
            'ambiguities' => $this->ambiguities,
            'usage' => $this->usage?->toArray(),
            'model' => $this->model,
        ];

        if ($this->proposedPrefill !== null) {
            $data['proposed_prefill'] = $this->proposedPrefill;
        }

        if ($this->responseLocale !== null) {
            $data['response_locale'] = $this->responseLocale;
        }

        return $data;
    }
}
