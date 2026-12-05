<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;
use Tabula\Enums\PaginationMode;

/**
 * Dispatched after a table read executes when config('tabula.observability.events') is enabled.
 */
final class TableQueryExecuted
{
    use Dispatchable;

    /**
     * @param  class-string<AbstractTable>  $tableClass
     * @param  array<string, float>  $aggregateTimings
     */
    public function __construct(
        public readonly string $tableClass,
        public readonly string $tableName,
        public readonly string $endpoint,
        public readonly float $durationMs,
        public readonly int $queryCount,
        public readonly int $rowCount,
        public readonly array $aggregateTimings,
        public readonly PaginationMode $paginationMode,
        public readonly mixed $user = null,
    ) {}
}
