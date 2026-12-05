<?php

declare(strict_types=1);

namespace Tabula\Exceptions;

use RuntimeException;

/**
 * Thrown when an encoded row key fails structural, length, or HMAC-SIV scope verification.
 */
final class InvalidRowKeyException extends RuntimeException
{
    public static function malformed(): self
    {
        return new self('The provided row key token is malformed.');
    }

    public static function verificationFailed(): self
    {
        return new self('The provided row key token failed signature or scope verification.');
    }

    public static function exceedsMaxLength(): self
    {
        return new self('Encoded row key token exceeds the 128-character limit.');
    }

    public static function missingApplicationKey(): self
    {
        return new self('Cannot encode row key without a configured application encryption key.');
    }
}
