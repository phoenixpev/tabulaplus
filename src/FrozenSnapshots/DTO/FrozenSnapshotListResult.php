<?php

declare(strict_types=1);

namespace Tabula\FrozenSnapshots\DTO;

/**
 * Paginated list result returned by FrozenSnapshotStore::list().
 */
final readonly class FrozenSnapshotListResult
{
    /**
     * @param  list<FrozenSnapshotRecord>  $items
     */
    public function __construct(
        public array $items,
        public int $total,
        public int $currentPage,
        public int $perPage,
        public int $lastPage,
    ) {}

    /**
     * @return array{current_page: int, per_page: int, total: int, last_page: int}
     */
    public function toMetaArray(): array
    {
        return [
            'current_page' => $this->currentPage,
            'per_page' => $this->perPage,
            'total' => $this->total,
            'last_page' => $this->lastPage,
        ];
    }
}
