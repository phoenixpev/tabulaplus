<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;
use Tabula\Exports\Governance\ExportAuditContext;

/**
 * Dispatched when a queued table export job fails.
 */
final class TableExportFailed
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
        public readonly string $error,
        public readonly mixed $user = null,
        public readonly ?ExportAuditContext $audit = null,
    ) {}
}
