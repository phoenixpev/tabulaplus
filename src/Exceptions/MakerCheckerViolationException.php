<?php

declare(strict_types=1);

namespace Tabula\Exceptions;

use Illuminate\Auth\Access\AuthorizationException;
use Tabula\Approvals\MakerCheckerResult;

/**
 * Thrown when a user violates four-eyes maker-checker segregation without an authorized break-glass override.
 */
final class MakerCheckerViolationException extends AuthorizationException
{
    public function __construct(
        string $message = 'You cannot approve or transition a record you created or modified.',
        public readonly ?MakerCheckerResult $result = null,
        public readonly string $errorCode = 'maker_checker_violation',
    ) {
        parent::__construct($message);
    }

    public static function fromResult(MakerCheckerResult $result): self
    {
        return new self(
            message: $result->reason ?? trans('tabula::tabula.approvals.maker_checker_denied'),
            result: $result,
            errorCode: 'maker_checker_violation',
        );
    }
}
