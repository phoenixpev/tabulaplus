<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Strictly PII-free server-computed approval queue aggregate snapshot.
 */
final readonly class AiApprovalTriageSnapshot
{
    /**
     * @param  list<array{
     *     currency: string,
     *     count: int,
     *     sum: float,
     *     overdue_count: int,
     *     overdue_sum: float,
     *     max?: float,
     *     avg?: float,
     *     high_value_count: int,
     *     high_value_threshold: float|null,
     * }>  $amountTotalsByCurrency
     * @param  list<array{
     *     stage_key: string,
     *     stage_label: string,
     *     actionable_count: int,
     *     overdue_count: int,
     *     due_soon_count: int,
     *     quorum_in_progress_count: int,
     *     maker_blocked_count: int,
     *     already_voted_count: int,
     *     amount_by_currency: list<array{
     *         currency: string,
     *         count: int,
     *         sum: float,
     *         overdue_count: int,
     *         overdue_sum: float,
     *         max?: float,
     *         avg?: float,
     *         high_value_count: int,
     *         high_value_threshold: float|null,
     *     }>,
     * }>  $stageBreakdown
     * @param  array{
     *     operator: 'gte'|'gt'|'lte'|'lt',
     *     min_or_max_amount: float,
     *     currency: string|null,
     *     actionable_count: int,
     *     overdue_count: int,
     *     sum: float,
     * }|null  $promptThresholdBucket
     */
    public function __construct(
        public int $pendingMyApproval,
        public int $overdueSlaCount,
        public int $dueSoonSlaCount,
        public int $dueSoonWindowHours,
        public ?float $maxOverdueHours,
        public ?float $oldestPendingHours,
        public int $blockedByMakerCheckerCount,
        public int $breakGlassEligibleCount,
        public int $alreadyVotedByActorCount,
        public int $delegatedActionableCount,
        public int $quorumInProgressCount,
        public int $otherStagePendingCount,
        public int $totalPendingVisible,
        public int $evaluatedPendingRows,
        public bool $isTruncated,
        public array $amountTotalsByCurrency = [],
        public array $stageBreakdown = [],
        public ?array $promptThresholdBucket = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'pending_my_approval' => $this->pendingMyApproval,
            'overdue_sla_count' => $this->overdueSlaCount,
            'due_soon_sla_count' => $this->dueSoonSlaCount,
            'due_soon_window_hours' => $this->dueSoonWindowHours,
            'max_overdue_hours' => $this->maxOverdueHours,
            'oldest_pending_hours' => $this->oldestPendingHours,
            'blocked_by_maker_checker_count' => $this->blockedByMakerCheckerCount,
            'break_glass_eligible_count' => $this->breakGlassEligibleCount,
            'already_voted_by_actor_count' => $this->alreadyVotedByActorCount,
            'delegated_actionable_count' => $this->delegatedActionableCount,
            'quorum_in_progress_count' => $this->quorumInProgressCount,
            'other_stage_pending_count' => $this->otherStagePendingCount,
            'total_pending_visible' => $this->totalPendingVisible,
            'evaluated_pending_rows' => $this->evaluatedPendingRows,
            'is_truncated' => $this->isTruncated,
            'amount_totals_by_currency' => $this->amountTotalsByCurrency,
            'stage_breakdown' => $this->stageBreakdown,
            'prompt_threshold_bucket' => $this->promptThresholdBucket,
        ];
    }

    public function snapshotHash(): string
    {
        return hash('sha256', json_encode($this->toArray(), JSON_THROW_ON_ERROR));
    }
}
