<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Paginated, searchable affected-items slice serialized strictly with visible non-masked columns and tb1_ keys.
 */
final readonly class AiActionAffectedItemsPage
{
    /**
     * @param  list<array{key: string, label: string}>  $columns
     * @param  list<array{_key: string, cells: array<string, mixed>}>  $rows
     */
    public function __construct(
        public array $columns,
        public array $rows,
        public int $page,
        public int $perPage,
        public int $total,
        public int $lastPage,
        public string $search = '',
        public bool $hasMore = false,
    ) {}

    /**
     * @return array{
     *     columns: list<array{key: string, label: string}>,
     *     rows: list<array{_key: string, cells: array<string, mixed>}>,
     *     meta: array{
     *         page: int,
     *         per_page: int,
     *         total: int,
     *         last_page: int,
     *         search: string,
     *         has_more: bool,
     *     },
     * }
     */
    public function toArray(): array
    {
        return [
            'columns' => $this->columns,
            'rows' => $this->rows,
            'meta' => [
                'page' => $this->page,
                'per_page' => $this->perPage,
                'total' => $this->total,
                'last_page' => $this->lastPage,
                'search' => $this->search,
                'has_more' => $this->hasMore,
            ],
        ];
    }
}
