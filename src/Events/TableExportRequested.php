<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;
use Tabula\Exports\Governance\ExportAuditContext;

/**
 * Dispatched when a synchronous or queued table export is initiated.
 */
final class TableExportRequested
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
        public readonly string $scope,
        public readonly string $mode,
        public readonly mixed $user = null,
        public readonly ?string $ip = null,
        public readonly ?ExportAuditContext $audit = null,
    ) {}
}
