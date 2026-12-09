<?php

declare(strict_types=1);

namespace Tabula\Exceptions;

use Throwable;

/**
 * Thrown when approving or rejecting an export request that has already been resolved or expired (HTTP 409).
 */
final class ExportApprovalConflictException extends ExportGovernanceException
{
    public function __construct(
        ?string $message = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct(
            message: $message ?? trans('tabula::tabula.errors.export_approval_already_resolved'),
            errorCode: 'export_approval_already_resolved',
            statusCode: 409,
            previous: $previous,
        );
    }
}
