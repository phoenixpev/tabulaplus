<?php

declare(strict_types=1);

namespace Tabula\Security\BreakGlass;

/**
 * Immutable quota decision and remaining allowance snapshot returned by PiiRevealRateLimiter drivers.
 */
final readonly class PiiRevealQuotaStatus
{
    public function __construct(
        public bool $allowed,
        public ?int $limit,
        public ?int $remaining,
        public ?int $retryAfter,
        public ?string $resetAt,
        public string $scope,
    ) {}

    /**
     * @return array{limit: int|null, remaining: int|null, reset_at: string|null, scope: string}
     */
    public function toArray(): array
    {
        return [
            'limit' => $this->limit,
            'remaining' => $this->remaining,
            'reset_at' => $this->resetAt,
            'scope' => $this->scope,
        ];
    }
}
