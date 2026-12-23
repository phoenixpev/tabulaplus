<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;

/**
 * Dispatched after a table data-hygiene and/or duplicate-detection scan completes.
 */
final class TableHygieneScanned
{
    use Dispatchable;

    /**
     * @param  class-string<AbstractTable>  $tableClass
     */
    public function __construct(
        public readonly string $tableClass,
        public readonly string $tableName,
        public readonly ?string $tenantScope,
        public readonly int $issuesCount,
        public readonly int $clustersCount,
        public readonly int $scannedRows,
        public readonly bool $truncated,
    ) {}
}
