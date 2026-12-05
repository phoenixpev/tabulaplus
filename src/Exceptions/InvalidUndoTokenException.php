<?php

declare(strict_types=1);

namespace Tabula\Exceptions;

use RuntimeException;

/**
 * Thrown when an undo token is missing, expired, already consumed, or belongs to a different actor/table.
 */
final class InvalidUndoTokenException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $httpStatus = 404,
    ) {
        parent::__construct($message);
    }

    public static function missingOrExpired(): self
    {
        return new self('Undo token is missing, expired, or has already been used.', 404);
    }

    public static function unauthorized(): self
    {
        return new self('Undo token does not belong to the active actor or table.', 403);
    }
}
