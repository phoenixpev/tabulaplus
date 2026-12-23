<?php

declare(strict_types=1);

namespace Tabula\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Thrown when a storage drop path or filename template violates traversal, character, or token allowlist rules.
 */
final class UnsafeStoragePathException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $reason = 'unsafe_path',
        int $code = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
