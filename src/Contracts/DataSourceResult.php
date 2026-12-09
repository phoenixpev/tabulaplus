<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Illuminate\Support\Collection;
use Tabula\Enums\PaginationMode;
use Tabula\Tree\TreeExecutionState;

/**
 * Typed pagination result returned by DataSource::execute().
 *
 * @template TRow of mixed
 */
final readonly class DataSourceResult
{
    /**
     * @param  Collection<int, TRow>  $rows
     * @param  array<string, mixed>|null  $dateWindow
     * @param  array{items_per_row: int, rows_per_page: int, rows_per_page_options: list<int>, items_per_page: int}|null  $gridPagination
     * @param  array{offset: int, limit: int, total: int}|null  $virtual
     */
    public function __construct(
        public Collection $rows,
        public PaginationMode $mode,
        public ?int $currentPage = null,
        public int $perPage = 10,
        public ?int $total = null,
        public bool $totalIsEstimate = false,
        public bool $totalCapped = false,
        public ?int $lastPage = null,
        public ?int $from = null,
        public ?int $to = null,
        public ?string $nextCursor = null,
        public ?string $prevCursor = null,
        public bool $hasMore = false,
        public bool $hasPrevious = false,
        public ?array $dateWindow = null,
        public ?array $gridPagination = null,
        public ?array $virtual = null,
        public ?TreeExecutionState $treeState = null,
    ) {}

    /**
     * Build the result for a virtualized (range-loaded) unpaginated table window.
     *
     * @template TWindowRow of mixed
     *
     * @param  Collection<int, TWindowRow>  $rows
     * @return DataSourceResult<TWindowRow>
     */
    public static function virtualRange(Collection $rows, int $offset, int $limit, int $total): self
    {
        $count = $rows->count();

        return new self(
            rows: $rows,
            mode: PaginationMode::None,
            currentPage: 1,
            perPage: $limit,
            total: $total,
            totalIsEstimate: false,
            totalCapped: false,
            lastPage: 1,
            from: $count > 0 ? $offset + 1 : null,
            to: $count > 0 ? $offset + $count : null,
            nextCursor: null,
            prevCursor: null,
            hasMore: ($offset + $count) < $total,
            hasPrevious: $offset > 0 && $total > 0,
            virtual: [
                'offset' => $offset,
                'limit' => $limit,
                'total' => $total,
            ],
        );
    }

    /**
     * Serialize pagination metadata into the canonical wire `meta` payload.
     *
     * @return array<string, mixed>
     */
    public function toMetaArray(): array
    {
        $meta = [
            'mode' => $this->mode->value,
            'current_page' => $this->currentPage,
            'per_page' => $this->perPage,
            'total' => $this->total,
            'total_is_estimate' => $this->totalIsEstimate,
            'total_capped' => $this->totalCapped,
            'last_page' => $this->lastPage,
            'from' => $this->from,
            'to' => $this->to,
            'next_cursor' => $this->nextCursor,
            'prev_cursor' => $this->prevCursor,
            'has_more' => $this->hasMore,
            'has_previous' => $this->hasPrevious,
        ];

        if ($this->dateWindow !== null) {
            $meta['date_window'] = $this->dateWindow;
        }

        if ($this->gridPagination !== null) {
            $meta['grid_pagination'] = $this->gridPagination;
        }

        if ($this->virtual !== null) {
            $meta['virtual'] = $this->virtual;
        }

        if ($this->treeState !== null) {
            $meta['tree'] = $this->treeState->toPaginationMeta();
        }

        return $meta;
    }
}
