<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Tabula\Security\BreakGlass\PiiRevealQuotaContext;
use Tabula\Security\BreakGlass\PiiRevealQuotaStatus;

/**
 * Contract for swappable break-glass PII reveal rate limiters.
 */
interface PiiRevealRateLimiter
{
    public function attempt(PiiRevealQuotaContext $context): PiiRevealQuotaStatus;

    public function status(PiiRevealQuotaContext $context): PiiRevealQuotaStatus;
}
