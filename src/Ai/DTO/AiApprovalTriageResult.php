<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Validated, server-grounded approval triage response DTO serialized to the HTTP wire contract.
 */
final readonly class AiApprovalTriageResult
{
    /**
     * @param  list<string>  $bullets
     * @param  list<array{
     *     id: string,
     *     category: string,
     *     severity: 'critical'|'warning'|'info',
     *     title: string,
     *     detail: string,
     *     metric: string|null,
     *     filter_chip_id: string|null,
     * }>  $priorityCallouts
     * @param  list<array{
     *     id: string,
     *     label: string,
     *     description: string,
     *     tone: 'danger'|'warning'|'info'|'neutral',
     *     estimated_count: int|null,
     *     merge_mode: 'merge'|'replace',
     *     patch: array<string, mixed>,
     *     applied_chips: list<array{type: string, key: string, label: string, value_label: string}>,
     * }>  $filterChips
     * @param  array{
     *     mode: 'feat14_confirm_modal'|'feat03_filter_and_select',
     *     action_key: string,
     *     action_label: string,
     *     scope: 'bulk',
     *     cta_label: string,
     *     eligible_count_estimate: int,
     *     allows_partial_failures: bool,
     *     maker_checker_enforced: bool,
     *     target_query: array<string, mixed>,
     *     triage_handoff_token: string|null,
     * }|null  $handoff
     * @param  list<string>  $droppedFields
     */
    public function __construct(
        public string $chainKey,
        public string $headline,
        public array $bullets,
        public array $priorityCallouts,
        public array $filterChips,
        public ?array $handoff,
        public AiApprovalTriageSnapshot $metrics,
        public array $droppedFields,
        public bool $cached,
        public string $generatedAt,
        public ?AiTokenUsage $usage = null,
    ) {}

    /**
     * @param  array{
     *     mode: 'feat14_confirm_modal'|'feat03_filter_and_select',
     *     action_key: string,
     *     action_label: string,
     *     scope: 'bulk',
     *     cta_label: string,
     *     eligible_count_estimate: int,
     *     allows_partial_failures: bool,
     *     maker_checker_enforced: bool,
     *     target_query: array<string, mixed>,
     *     triage_handoff_token: string|null,
     * }|null  $handoff
     */
    public function withCachedAndHandoff(bool $cached, ?array $handoff): self
    {
        return new self(
            chainKey: $this->chainKey,
            headline: $this->headline,
            bullets: $this->bullets,
            priorityCallouts: $this->priorityCallouts,
            filterChips: $this->filterChips,
            handoff: $handoff,
            metrics: $this->metrics,
            droppedFields: $this->droppedFields,
            cached: $cached,
            generatedAt: $this->generatedAt,
            usage: null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'chain_key' => $this->chainKey,
            'headline' => $this->headline,
            'bullets' => $this->bullets,
            'priority_callouts' => $this->priorityCallouts,
            'filter_chips' => $this->filterChips,
            'handoff' => $this->handoff,
            'metrics' => $this->metrics->toArray(),
            'dropped_fields' => $this->droppedFields,
            'pii_free_aggregates_only' => true,
            'cached' => $this->cached,
            'generated_at' => $this->generatedAt,
        ];
    }
}
