<?php

declare(strict_types=1);

namespace Tabula\Approvals;

use Carbon\CarbonImmutable;

/**
 * Immutable approval request DTO persisted by ApprovalStore drivers.
 */
final readonly class ApprovalRequestData
{
    /**
     * @param  array<string, mixed>  $meta
     * @param  list<ApprovalStepData>|null  $steps
     */
    public function __construct(
        public string $id,
        public string $chainKey,
        public string $subjectType,
        public string $subjectId,
        public ?string $tenantScope,
        public ApprovalStatus $status,
        public int $submissionAttempt = 1,
        public ?string $currentStageKey = null,
        public int $stageAttempt = 1,
        public int $quorumCurrent = 0,
        public int $quorumRequired = 1,
        public ?string $makerType = null,
        public ?string $makerId = null,
        public ?string $submittedByType = null,
        public ?string $submittedById = null,
        public ?string $submittedByLabel = null,
        public ?CarbonImmutable $submittedAt = null,
        public ?string $submissionNote = null,
        public ?string $externalDriver = null,
        public ?string $externalReferenceId = null,
        public ?string $externalReferenceUrl = null,
        public ?CarbonImmutable $stageStartedAt = null,
        public ?CarbonImmutable $stageDueAt = null,
        public ?CarbonImmutable $overdueNotifiedAt = null,
        public ?CarbonImmutable $completedAt = null,
        public int $version = 1,
        public array $meta = [],
        public ?array $steps = null,
    ) {}

    public function isPending(): bool
    {
        return $this->status === ApprovalStatus::Pending;
    }

    public function isTerminal(): bool
    {
        return $this->status !== ApprovalStatus::Pending;
    }

    public function isOverdue(?CarbonImmutable $now = null): bool
    {
        if (! $this->isPending() || $this->stageDueAt === null) {
            return false;
        }

        $now ??= CarbonImmutable::now('UTC');

        return $this->stageDueAt->lte($now);
    }

    public function overdueSeconds(?CarbonImmutable $now = null): int
    {
        if (! $this->isOverdue($now) || $this->stageDueAt === null) {
            return 0;
        }

        $now ??= CarbonImmutable::now('UTC');

        return max(0, (int) $this->stageDueAt->diffInSeconds($now));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    public function with(array $overrides): self
    {
        return new self(
            id: array_key_exists('id', $overrides) ? $overrides['id'] : $this->id,
            chainKey: array_key_exists('chainKey', $overrides) ? $overrides['chainKey'] : $this->chainKey,
            subjectType: array_key_exists('subjectType', $overrides) ? $overrides['subjectType'] : $this->subjectType,
            subjectId: array_key_exists('subjectId', $overrides) ? $overrides['subjectId'] : $this->subjectId,
            tenantScope: array_key_exists('tenantScope', $overrides) ? $overrides['tenantScope'] : $this->tenantScope,
            status: array_key_exists('status', $overrides) ? $overrides['status'] : $this->status,
            submissionAttempt: array_key_exists('submissionAttempt', $overrides) ? $overrides['submissionAttempt'] : $this->submissionAttempt,
            currentStageKey: array_key_exists('currentStageKey', $overrides) ? $overrides['currentStageKey'] : $this->currentStageKey,
            stageAttempt: array_key_exists('stageAttempt', $overrides) ? $overrides['stageAttempt'] : $this->stageAttempt,
            quorumCurrent: array_key_exists('quorumCurrent', $overrides) ? $overrides['quorumCurrent'] : $this->quorumCurrent,
            quorumRequired: array_key_exists('quorumRequired', $overrides) ? $overrides['quorumRequired'] : $this->quorumRequired,
            makerType: array_key_exists('makerType', $overrides) ? $overrides['makerType'] : $this->makerType,
            makerId: array_key_exists('makerId', $overrides) ? $overrides['makerId'] : $this->makerId,
            submittedByType: array_key_exists('submittedByType', $overrides) ? $overrides['submittedByType'] : $this->submittedByType,
            submittedById: array_key_exists('submittedById', $overrides) ? $overrides['submittedById'] : $this->submittedById,
            submittedByLabel: array_key_exists('submittedByLabel', $overrides) ? $overrides['submittedByLabel'] : $this->submittedByLabel,
            submittedAt: array_key_exists('submittedAt', $overrides) ? $overrides['submittedAt'] : $this->submittedAt,
            submissionNote: array_key_exists('submissionNote', $overrides) ? $overrides['submissionNote'] : $this->submissionNote,
            externalDriver: array_key_exists('externalDriver', $overrides) ? $overrides['externalDriver'] : $this->externalDriver,
            externalReferenceId: array_key_exists('externalReferenceId', $overrides) ? $overrides['externalReferenceId'] : $this->externalReferenceId,
            externalReferenceUrl: array_key_exists('externalReferenceUrl', $overrides) ? $overrides['externalReferenceUrl'] : $this->externalReferenceUrl,
            stageStartedAt: array_key_exists('stageStartedAt', $overrides) ? $overrides['stageStartedAt'] : $this->stageStartedAt,
            stageDueAt: array_key_exists('stageDueAt', $overrides) ? $overrides['stageDueAt'] : $this->stageDueAt,
            overdueNotifiedAt: array_key_exists('overdueNotifiedAt', $overrides) ? $overrides['overdueNotifiedAt'] : $this->overdueNotifiedAt,
            completedAt: array_key_exists('completedAt', $overrides) ? $overrides['completedAt'] : $this->completedAt,
            version: array_key_exists('version', $overrides) ? $overrides['version'] : $this->version,
            meta: array_key_exists('meta', $overrides) ? $overrides['meta'] : $this->meta,
            steps: array_key_exists('steps', $overrides) ? $overrides['steps'] : $this->steps,
        );
    }
}
