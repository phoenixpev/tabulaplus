<?php

declare(strict_types=1);

namespace Tabula\Exceptions;

use RuntimeException;

/**
 * Thrown when a tb_dr_... dry-run impact token fails verification, structure checks, or has expired.
 */
final class InvalidDryRunTokenException extends RuntimeException
{
    /**
     * @param  array<string, mixed>|null  $tokenPayload
     */
    private function __construct(
        string $message,
        public readonly int $httpStatus = 403,
        public readonly string $errorCode = 'invalid_impact_token',
        public readonly ?array $tokenPayload = null,
    ) {
        parent::__construct($message);
    }

    public static function malformed(): self
    {
        return new self('The provided dry-run impact token is malformed.', 403, 'invalid_impact_token');
    }

    public static function verificationFailed(): self
    {
        return new self('The provided dry-run impact token failed signature or scope verification.', 403, 'invalid_impact_token');
    }

    /**
     * @param  array<string, mixed>|null  $tokenPayload
     */
    public static function expired(?array $tokenPayload = null): self
    {
        return new self(
            trans('tabula::tabula.dry_run.errors.preview_expired'),
            409,
            'preview_expired',
            $tokenPayload,
        );
    }

    public static function missingApplicationKey(): self
    {
        return new self('Cannot sign dry-run impact token without a configured application encryption key.', 403, 'invalid_impact_token');
    }
}
