<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\Dispatchable;
use Tabula\Approvals\ApprovalRequestData;
use Tabula\Approvals\ApprovalStepData;

/**
 * Dispatched when an approval request is rejected at a stage.
 */
final readonly class ApprovalStageRejected
{
    use Dispatchable;

    public function __construct(
        public Model $model,
        public ApprovalRequestData $approvalRequest,
        public ApprovalStepData $step,
    ) {}
}
