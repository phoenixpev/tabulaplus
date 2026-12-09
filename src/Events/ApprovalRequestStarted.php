<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\Dispatchable;
use Tabula\Approvals\ApprovalRequestData;
use Tabula\Approvals\ApprovalStage;

/**
 * Dispatched when a multi-stage approval chain begins on an initial stage.
 */
final readonly class ApprovalRequestStarted
{
    use Dispatchable;

    public function __construct(
        public Model $model,
        public ApprovalRequestData $approvalRequest,
        public ?ApprovalStage $initialStage = null,
        public mixed $actor = null,
    ) {}
}
