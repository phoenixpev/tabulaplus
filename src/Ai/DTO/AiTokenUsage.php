<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

use Tabula\Ai\AiTokenBudgetConfig;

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
        public int $thoughtTokens = 0,
        public int $cachedTokens = 0,
        public bool $estimated = false,
    ) {}

    public function billableTokens(AiTokenBudgetConfig $config): int
    {
        if ($config->getWeightingMode() === 'weighted') {
            $nonCachedInput = max(0, $this->inputTokens - $this->cachedTokens);
            $weighted = ($nonCachedInput * $config->getInputWeight())
                + ($this->cachedTokens * $config->getCachedWeight())
                + ($this->outputTokens * $config->getOutputWeight())
                + ($this->thoughtTokens * $config->getThoughtWeight());

            return max(0, (int) ceil($weighted));
        }

        if ($this->totalTokens > 0) {
            return $this->totalTokens;
        }

        return max(0, $this->inputTokens + $this->outputTokens + $this->thoughtTokens);
    }

    /**
     * @return array{
     *     input_tokens: int,
     *     output_tokens: int,
     *     total_tokens: int,
     *     thought_tokens: int,
     *     cached_tokens: int,
     *     estimated_cost_usd: float|null,
     *     estimated: bool
     * }
     */
    public function toArray(): array
    {
        return [
            'input_tokens' => $this->inputTokens,
            'output_tokens' => $this->outputTokens,
            'total_tokens' => $this->totalTokens,
            'thought_tokens' => $this->thoughtTokens,
            'cached_tokens' => $this->cachedTokens,
            'estimated_cost_usd' => $this->estimatedCostUsd,
            'estimated' => $this->estimated,
        ];
    }
}
