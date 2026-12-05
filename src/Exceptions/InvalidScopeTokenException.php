<?php

declare(strict_types=1);

namespace Tabula\Exceptions;

use RuntimeException;

/**
 * Thrown when an encoded tb_sc_... sub-table scope token fails structural, depth, or HMAC-SIV verification.
 */
final class InvalidScopeTokenException extends RuntimeException
{
    public readonly int $httpStatus;

    private function __construct(string $message, int $httpStatus = 403)
    {
        parent::__construct($message);
        $this->httpStatus = $httpStatus;
    }

    public static function malformed(): self
    {
        return new self('The provided sub-table scope token is malformed.');
    }

    public static function verificationFailed(): self
    {
        return new self('The provided sub-table scope token failed signature or scope verification.');
    }

    public static function maxNestingDepthExceeded(int $maxDepth): self
    {
        return new self("Sub-table nesting depth cannot exceed {$maxDepth} level(s).");
    }

    public static function missingApplicationKey(): self
    {
        return new self('Cannot sign sub-table scope token without a configured application encryption key.');
    }
}
