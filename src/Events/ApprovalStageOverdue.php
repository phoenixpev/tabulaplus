<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\Dispatchable;
use Tabula\Approvals\ApprovalRequestData;

/**
 * Dispatched when a pending approval stage passes its SLA deadline (at most once per stage attempt).
 */
final readonly class ApprovalStageOverdue
{
    use Dispatchable;

    public function __construct(
        public ApprovalRequestData $approvalRequest,
        public ?Model $model = null,
        public int $overdueSeconds = 0,
    ) {}
}
