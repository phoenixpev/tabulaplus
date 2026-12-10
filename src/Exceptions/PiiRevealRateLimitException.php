<?php

declare(strict_types=1);

namespace Tabula\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Raised when a fail-closed break-glass PII reveal rate limiter is unavailable or misconfigured.
 */
final class PiiRevealRateLimitException extends RuntimeException
{
    public static function unavailable(?Throwable $previous = null): self
    {
        return new self(
            message: 'Break-glass PII reveal rate limiter is temporarily unavailable.',
            previous: $previous,
        );
    }
}
