<?php

declare(strict_types=1);

namespace Tabula\Ai\TokenBudgets;

use Carbon\CarbonImmutable;

/**
 * Immutable consumption snapshot for one AI token budget window.
 */
final readonly class AiTokenBudgetSnapshot
{
    public function __construct(
        public AiTokenBudgetScope $scope,
        public string $windowKey,
        public CarbonImmutable $resetAt,
        public int $usedTokens,
        public int $reservedTokens,
        public ?int $limitTokens,
        public int $promptTokens = 0,
        public int $completionTokens = 0,
        public int $totalTokens = 0,
        public int $thoughtTokens = 0,
        public int $cachedTokens = 0,
        public int $requestCount = 0,
    ) {}

    public function remainingTokens(): ?int
    {
        if ($this->limitTokens === null) {
            return null;
        }

        return max(0, $this->limitTokens - $this->usedTokens - $this->reservedTokens);
    }

    public function percentUsed(): ?float
    {
        if ($this->limitTokens === null || $this->limitTokens <= 0) {
            return null;
        }

        return round(($this->usedTokens / $this->limitTokens) * 100, 2);
    }
}
