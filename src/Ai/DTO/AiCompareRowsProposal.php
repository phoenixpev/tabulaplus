<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable live-resolved comparison payload attached to AiQueryProposal (never cached across requests).
 */
final readonly class AiCompareRowsProposal
{
    /**
     * @param  'ready'|'insufficient_rows'  $status
     * @param  list<AiCompareRowsPreviewItem>  $rows
     * @param  list<string>|null  $compareColumns
     * @param  list<string>  $resolutionNotes
     */
    public function __construct(
        public string $status,
        public AiCompareRowsRule $rule,
        public array $rows,
        public int $matchedCount,
        public bool $hasMoreMatches,
        public ?array $compareColumns = null,
        public array $resolutionNotes = [],
        public ?string $error = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'status' => $this->status,
            'rule' => $this->rule->toArray(),
            'rows' => array_map(
                static fn (AiCompareRowsPreviewItem $item): array => $item->toArray(),
                $this->rows,
            ),
            'matched_count' => $this->matchedCount,
            'has_more_matches' => $this->hasMoreMatches,
            'compare_columns' => $this->compareColumns,
            'resolution_notes' => $this->resolutionNotes,
            'error' => $this->error,
        ];
    }
}
