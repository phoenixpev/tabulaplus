<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\Dispatchable;
use Tabula\Approvals\ApprovalRequestData;
use Tabula\Approvals\ApprovalStepData;

/**
 * Dispatched when a vote or stage approval is recorded in a multi-stage chain.
 */
final readonly class ApprovalStageApproved
{
    use Dispatchable;

    public function __construct(
        public Model $model,
        public ApprovalRequestData $approvalRequest,
        public ApprovalStepData $step,
        public bool $stageCompleted = false,
        public ?string $nextStageKey = null,
    ) {}
}
