<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable live-resolved AI row-pinning proposal attached to AiQueryProposal.
 */
final readonly class AiRowPinProposal
{
    /**
     * @param  list<AiRowPinPreviewItem>  $rows
     */
    public function __construct(
        public AiRowPinRule $rule,
        public array $rows,
        public int $matchedCount,
        public bool $hasMoreMatches,
        public int $maxRows,
    ) {}

    /**
     * @return array{
     *     action: 'pin'|'unpin',
     *     position: 'top'|'bottom'|null,
     *     rule: array<string, mixed>,
     *     rows: list<array<string, mixed>>,
     *     matched_count: int,
     *     has_more_matches: bool,
     *     max_rows: int,
     * }
     */
    public function toArray(): array
    {
        return [
            'action' => $this->rule->unpin ? 'unpin' : 'pin',
            'position' => $this->rule->position,
            'rule' => $this->rule->toSummaryArray(),
            'rows' => array_map(
                static fn (AiRowPinPreviewItem $item): array => $item->toArray(),
                $this->rows,
            ),
            'matched_count' => $this->matchedCount,
            'has_more_matches' => $this->hasMoreMatches,
            'max_rows' => $this->maxRows,
        ];
    }
}
