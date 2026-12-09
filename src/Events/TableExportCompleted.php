<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;
use Tabula\Exports\Governance\ExportAuditContext;

/**
 * Dispatched when a queued table export finishes writing and storing the artifact.
 */
final class TableExportCompleted
{
    use Dispatchable;

    /**
     * @param  class-string<AbstractTable>  $tableClass
     */
    public function __construct(
        public readonly string $tableClass,
        public readonly string $tableName,
        public readonly string $exportId,
        public readonly string $format,
        public readonly string $disk,
        public readonly string $path,
        public readonly int $rowCount,
        public readonly ?string $downloadUrl = null,
        public readonly mixed $user = null,
        public readonly ?ExportAuditContext $audit = null,
    ) {}
}
