<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;
use Tabula\Exports\Governance\ExportAuditContext;

/**
 * Dispatched when a governance-gated export enters pending_approval status.
 */
final class TableExportApprovalRequested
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
        public readonly string $expiresAt,
        public readonly ?string $approveUrl = null,
        public readonly ?string $rejectUrl = null,
        public readonly mixed $requester = null,
    ) {}
}
