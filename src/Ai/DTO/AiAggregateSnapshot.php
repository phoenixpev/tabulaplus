<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable aggregate-only snapshot (counts, summaries, grouped subtotals, charts, tab counts) for AI summarization.
 */
final readonly class AiAggregateSnapshot
{
    /**
     * @param  array<string, mixed>  $summaries
     * @param  list<array<string, mixed>>  $groups
     * @param  array<string, mixed>  $charts
     * @param  array<string, int>  $tabCounts
     */
    public function __construct(
        public ?int $totalRows,
        public bool $totalIsEstimate,
        public bool $totalCapped,
        public array $summaries,
        public array $groups,
        public array $charts,
        public array $tabCounts,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'total_rows' => $this->totalRows,
            'total_is_estimate' => $this->totalIsEstimate,
            'total_capped' => $this->totalCapped,
            'summaries' => $this->summaries,
            'groups' => $this->groups,
            'charts' => $this->charts,
            'tab_counts' => $this->tabCounts,
        ];
    }
}
