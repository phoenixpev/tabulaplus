<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

use Carbon\CarbonImmutable;
use Tabula\Ai\Enums\AiImpactPreviewStatus;

/**
 * Read-only, count-only preview of what an AI proposal will match or change before Apply.
 * Never carries row values, masked text, or per-row data.
 */
final readonly class AiProposalImpactPreview
{
    /**
     * @param  'query'|'conditional_formatting'|'batch_edits'|'action'  $kind
     * @param  list<array{key: string, label: string, matched: int, total: int}>  $perRuleCounts
     * @param  list<array{key: string, label: string, kind: 'filter'|'group'|'column'|'field', changed: bool}>  $affectedColumnSummary
     */
    public function __construct(
        public string $kind,
        public AiImpactPreviewStatus $status,
        public ?int $matchedCount,
        public ?int $totalCount,
        public ?int $deltaVsCurrent,
        public array $perRuleCounts = [],
        public array $affectedColumnSummary = [],
        public bool $truncated = false,
        public ?string $unavailableReason = null,
        public ?string $computedAt = null,
        public bool $cached = false,
    ) {}

    /**
     * @param  'query'|'conditional_formatting'|'batch_edits'|'action'  $kind
     */
    public static function unavailable(string $kind, string $reason): self
    {
        return new self($kind, AiImpactPreviewStatus::Unavailable, null, null, null, unavailableReason: $reason);
    }

    /**
     * @param  'query'|'conditional_formatting'|'batch_edits'|'action'  $kind
     */
    public static function redacted(string $kind): self
    {
        return new self($kind, AiImpactPreviewStatus::Redacted, null, null, null, unavailableReason: 'sensitive_predicate');
    }

    /**
     * @param  'query'|'conditional_formatting'|'batch_edits'|'action'  $kind
     */
    public static function timeout(string $kind): self
    {
        return new self($kind, AiImpactPreviewStatus::Timeout, null, null, null, unavailableReason: 'timeout');
    }

    public function withCached(bool $cached): self
    {
        return new self(
            kind: $this->kind,
            status: $this->status,
            matchedCount: $this->matchedCount,
            totalCount: $this->totalCount,
            deltaVsCurrent: $this->deltaVsCurrent,
            perRuleCounts: $this->perRuleCounts,
            affectedColumnSummary: $this->affectedColumnSummary,
            truncated: $this->truncated,
            unavailableReason: $this->unavailableReason,
            computedAt: $this->computedAt,
            cached: $cached,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind,
            'status' => $this->status->value,
            'matched_count' => $this->matchedCount,
            'total_count' => $this->totalCount,
            'delta_vs_current' => $this->deltaVsCurrent,
            'per_rule_counts' => $this->perRuleCounts,
            'affected_column_summary' => $this->affectedColumnSummary,
            'truncated' => $this->truncated,
            'unavailable_reason' => $this->unavailableReason,
            // Always present on the wire, even for redacted/timeout/unavailable previews.
            'computed_at' => $this->computedAt ?? CarbonImmutable::now('UTC')->toIso8601ZuluString(),
            'cached' => $this->cached,
        ];
    }
}
