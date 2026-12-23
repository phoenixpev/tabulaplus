<?php

declare(strict_types=1);

namespace Tabula\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Thrown when an outbound URL violates SSRF, protocol, host, port, IP, or redirect policies.
 */
final class UnsafeOutboundUrlException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $reason = 'unsafe_url',
        int $code = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
