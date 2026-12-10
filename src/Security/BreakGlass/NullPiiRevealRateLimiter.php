<?php

declare(strict_types=1);

namespace Tabula\Security\BreakGlass;

use Tabula\Contracts\PiiRevealRateLimiter;

/**
 * Unlimited no-op PiiRevealRateLimiter when break-glass rate limiting is disabled.
 */
final class NullPiiRevealRateLimiter implements PiiRevealRateLimiter
{
    public function attempt(PiiRevealQuotaContext $context): PiiRevealQuotaStatus
    {
        return new PiiRevealQuotaStatus(
            allowed: true,
            limit: null,
            remaining: null,
            retryAfter: null,
            resetAt: null,
            scope: $context->scope,
        );
    }

    public function status(PiiRevealQuotaContext $context): PiiRevealQuotaStatus
    {
        return $this->attempt($context);
    }
}
