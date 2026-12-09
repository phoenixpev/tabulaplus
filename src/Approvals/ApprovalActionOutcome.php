<?php

declare(strict_types=1);

namespace Tabula\Approvals;

use Illuminate\Database\Eloquent\Model;

/**
 * Outcome returned by ApprovalEngine::recordDecision() summarizing stage/chain progression.
 */
final readonly class ApprovalActionOutcome
{
    public function __construct(
        public string $outcome,
        public Model $model,
        public ApprovalRequestData $request,
        public ApprovalStepData $step,
        public string $message,
        public ?string $previousStageKey = null,
        public ?string $nextStageKey = null,
    ) {}
}
