<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\Dispatchable;
use Tabula\Approvals\ApprovalRequestData;
use Tabula\Approvals\ApprovalStepData;

/**
 * Dispatched when a conditional stage's when() predicate evaluates false and is skipped.
 */
final readonly class ApprovalStageSkipped
{
    use Dispatchable;

    public function __construct(
        public Model $model,
        public ApprovalRequestData $approvalRequest,
        public string $stageKey,
        public string $stageLabel,
        public ?ApprovalStepData $step = null,
    ) {}
}
