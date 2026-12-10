<?php

declare(strict_types=1);

namespace Tabula\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Raised when a fail-closed break-glass PII reveal audit store fails to persist an audit record.
 */
final class PiiRevealAuditException extends RuntimeException
{
    public static function tableMissing(string $table): self
    {
        return new self("Break-glass PII reveal audit table [{$table}] does not exist.");
    }

    public static function writeFailed(string $target, ?Throwable $previous = null): self
    {
        return new self(
            message: "Failed to persist break-glass PII reveal audit record via [{$target}].",
            previous: $previous,
        );
    }
}
