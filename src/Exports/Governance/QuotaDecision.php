<?php

declare(strict_types=1);

namespace Tabula\Exports\Governance;

/**
 * Immutable result of an atomic export quota reservation check.
 */
final readonly class QuotaDecision
{
    public function __construct(
        public bool $allowed,
        public ?QuotaRule $violatedRule = null,
        public int $retryAfterSeconds = 0,
        public int $used = 0,
        public int $remaining = 0,
        public int $requested = 0,
        public ?string $resetAt = null,
    ) {}

    /**
     * @return array{
     *     scope: string,
     *     metric: string,
     *     window_seconds: int,
     *     limit: int,
     *     used: int,
     *     remaining: int,
     *     requested: int,
     *     reset_at: string|null,
     * }|array<string, mixed>
     */
    public function toQuotaPayload(): array
    {
        if ($this->violatedRule === null) {
            return [];
        }

        return [
            'scope' => $this->violatedRule->scope->value,
            'metric' => $this->violatedRule->metric,
            'window_seconds' => $this->violatedRule->windowSeconds,
            'limit' => $this->violatedRule->limit,
            'used' => $this->used,
            'remaining' => $this->remaining,
            'requested' => $this->requested,
            'reset_at' => $this->resetAt,
        ];
    }
}
