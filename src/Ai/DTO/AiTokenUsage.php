<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable AI token and estimated cost telemetry value object.
 */
final readonly class AiTokenUsage
{
    public function __construct(
        public int $inputTokens,
        public int $outputTokens,
        public int $totalTokens,
        public ?float $estimatedCostUsd = null,
    ) {}

    /**
     * @return array{input_tokens: int, output_tokens: int, total_tokens: int, estimated_cost_usd: float|null}
     */
    public function toArray(): array
    {
        return [
            'input_tokens' => $this->inputTokens,
            'output_tokens' => $this->outputTokens,
            'total_tokens' => $this->totalTokens,
            'estimated_cost_usd' => $this->estimatedCostUsd,
        ];
    }
}
