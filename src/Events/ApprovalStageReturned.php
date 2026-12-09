<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\Dispatchable;
use Tabula\Approvals\ApprovalRequestData;
use Tabula\Approvals\ApprovalStepData;

/**
 * Dispatched when an approval stage routes back to an earlier stage.
 */
final readonly class ApprovalStageReturned
{
    use Dispatchable;

    public function __construct(
        public Model $model,
        public ApprovalRequestData $approvalRequest,
        public ApprovalStepData $step,
        public string $fromStageKey,
        public string $toStageKey,
    ) {}
}
