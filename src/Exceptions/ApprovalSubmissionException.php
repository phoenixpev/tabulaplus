<?php

declare(strict_types=1);

namespace Tabula\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Thrown when an approval submission or withdrawal fails validation, eligibility, URL safety, or external driver I/O.
 */
final class ApprovalSubmissionException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $errorCode = 'submission_failed',
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 422, $previous);
    }

    public static function externalDriverError(string $message, ?Throwable $previous = null): self
    {
        return new self(
            message: $message !== '' ? $message : trans('tabula::tabula.approvals.external_driver_error'),
            errorCode: 'external_driver_error',
            previous: $previous,
        );
    }

    public static function alreadySubmitted(?string $message = null): self
    {
        return new self(
            message: $message ?? trans('tabula::tabula.approvals.already_submitted'),
            errorCode: 'already_submitted',
        );
    }

    public static function invalidExternalUrl(string $url): self
    {
        return new self(
            message: trans('tabula::tabula.approvals.invalid_external_url')." ({$url})",
            errorCode: 'invalid_external_url',
        );
    }

    public static function ineligible(?string $message = null): self
    {
        return new self(
            message: $message ?? trans('tabula::tabula.approvals.ineligible'),
            errorCode: 'ineligible',
        );
    }

    public static function failed(string $message, string $errorCode = 'submission_failed'): self
    {
        return new self($message, $errorCode);
    }
}
