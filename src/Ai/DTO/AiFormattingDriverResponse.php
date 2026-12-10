<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable raw driver response returned by ConditionalFormattingAiDriver::proposeFormattingRules() prior to PHP validation.
 */
final readonly class AiFormattingDriverResponse
{
    /**
     * @param  list<array<string, mixed>>  $proposedRules
     * @param  list<string>  $ambiguities
     */
    public function __construct(
        public array $proposedRules,
        public string $explanation,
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
            'proposed_rules' => $this->proposedRules,
            'explanation' => $this->explanation,
            'confidence' => $this->confidence,
            'ambiguities' => $this->ambiguities,
            'usage' => $this->usage?->toArray(),
            'model' => $this->model,
        ];
    }
}
