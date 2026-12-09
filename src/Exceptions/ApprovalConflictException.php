<?php

declare(strict_types=1);

namespace Tabula\Exceptions;

use Illuminate\Database\Eloquent\Model;
use RuntimeException;
use Throwable;

/**
 * Thrown when an optimistic or pessimistic lock detects concurrent modification of an approval state.
 */
final class ApprovalConflictException extends RuntimeException
{
    public function __construct(
        string $message = 'This approval stage was already updated by another user.',
        public readonly ?Model $freshModel = null,
        public readonly string $errorCode = 'approval_state_conflict',
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 409, $previous);
    }

    public static function stateConflict(?Model $freshModel = null, ?string $message = null): self
    {
        return new self(
            message: $message ?? trans('tabula::tabula.approvals.already_decided'),
            freshModel: $freshModel,
            errorCode: 'approval_state_conflict',
        );
    }
}
