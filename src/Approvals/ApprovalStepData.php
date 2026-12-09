<?php

declare(strict_types=1);

namespace Tabula\Approvals;

use Carbon\CarbonImmutable;

/**
 * Immutable audit trail step DTO persisted by ApprovalStore drivers.
 */
final readonly class ApprovalStepData
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public string $id,
        public string $approvalRequestId,
        public int $submissionAttempt,
        public string $stageKey,
        public string $stageLabel,
        public int $stageAttempt,
        public ApprovalDecision $decision,
        public ?string $actorType = null,
        public ?string $actorId = null,
        public ?string $actorLabel = null,
        public ?string $delegatedFromType = null,
        public ?string $delegatedFromId = null,
        public ?string $delegatedFromLabel = null,
        public bool $isBreakGlass = false,
        public ?string $breakGlassReason = null,
        public ?string $comment = null,
        public ?string $ipAddress = null,
        public array $meta = [],
        public CarbonImmutable $decidedAt = new CarbonImmutable,
    ) {}
}
