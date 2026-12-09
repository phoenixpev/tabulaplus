<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;
use Tabula\Exports\Governance\ExportAuditContext;

/**
 * Dispatched when an authorized approver rejects a pending export request.
 */
final class TableExportRejected
{
    use Dispatchable;

    /**
     * @param  class-string<AbstractTable>  $tableClass
     */
    public function __construct(
        public readonly string $tableClass,
        public readonly string $tableName,
        public readonly string $exportId,
        public readonly ExportAuditContext $audit,
        public readonly mixed $approver = null,
        public readonly ?string $reason = null,
    ) {}
}
