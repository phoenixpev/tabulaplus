<?php

declare(strict_types=1);

namespace Tabula\Security\BreakGlass;

use Carbon\CarbonImmutable;
use Tabula\Contracts\PiiRevealRateLimiter;

/**
 * Deterministic fixed-window in-memory PiiRevealRateLimiter for unit and feature tests.
 */
final class ArrayPiiRevealRateLimiter implements PiiRevealRateLimiter
{
    /** @var array<string, int> */
    private array $counters = [];

    public function attempt(PiiRevealQuotaContext $context): PiiRevealQuotaStatus
    {
        [$key, $retryAfter, $resetAt] = $this->resolveWindow($context);
        $used = $this->counters[$key] ?? 0;

        if ($context->maxReveals <= 0 || $used >= $context->maxReveals) {
            return new PiiRevealQuotaStatus(
                allowed: false,
                limit: max(0, $context->maxReveals),
                remaining: 0,
                retryAfter: $retryAfter,
                resetAt: $resetAt,
                scope: $context->scope,
            );
        }

        $newUsed = $used + 1;
        $this->counters[$key] = $newUsed;

        return new PiiRevealQuotaStatus(
            allowed: true,
            limit: $context->maxReveals,
            remaining: max(0, $context->maxReveals - $newUsed),
            retryAfter: null,
            resetAt: $resetAt,
            scope: $context->scope,
        );
    }

    public function status(PiiRevealQuotaContext $context): PiiRevealQuotaStatus
    {
        [$key, $retryAfter, $resetAt] = $this->resolveWindow($context);
        $used = $this->counters[$key] ?? 0;
        $allowed = $context->maxReveals > 0 && $used < $context->maxReveals;

        return new PiiRevealQuotaStatus(
            allowed: $allowed,
            limit: max(0, $context->maxReveals),
            remaining: max(0, $context->maxReveals - $used),
            retryAfter: $allowed ? null : $retryAfter,
            resetAt: $resetAt,
            scope: $context->scope,
        );
    }

    public function clear(): void
    {
        $this->counters = [];
    }

    /**
     * @return array{0: string, 1: int, 2: string}
     */
    private function resolveWindow(PiiRevealQuotaContext $context): array
    {
        $decay = max(1, $context->decaySeconds);
        $nowTs = CarbonImmutable::now('UTC')->getTimestamp();
        $windowIndex = intdiv($nowTs, $decay);
        $windowEnd = ($windowIndex + 1) * $decay;
        $retryAfter = max(1, $windowEnd - $nowTs);
        $resetAt = CarbonImmutable::createFromTimestampUTC($windowEnd)->toIso8601ZuluString();

        return [$context->subjectKey().":{$decay}:{$windowIndex}", $retryAfter, $resetAt];
    }
}
