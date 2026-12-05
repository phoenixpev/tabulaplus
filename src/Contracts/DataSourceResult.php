<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Illuminate\Support\Collection;
use Tabula\Enums\PaginationMode;

/**
 * Typed pagination result returned by DataSource::execute().
 *
 * @template TRow of mixed
 */
final readonly class DataSourceResult
{
    /**
     * @param  Collection<int, TRow>  $rows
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
    ) {}

    /**
     * Serialize pagination metadata into the canonical wire `meta` payload.
     *
     * @return array{
     *     mode: string,
     *     current_page: int|null,
     *     per_page: int,
     *     total: int|null,
     *     total_is_estimate: bool,
     *     total_capped: bool,
     *     last_page: int|null,
     *     from: int|null,
     *     to: int|null,
     *     next_cursor: string|null,
     *     prev_cursor: string|null,
     *     has_more: bool,
     *     has_previous: bool,
     * }
     */
    public function toMetaArray(): array
    {
        return [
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
    }
}
