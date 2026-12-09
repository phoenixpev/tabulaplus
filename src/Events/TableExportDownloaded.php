<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;
use Tabula\Exports\Governance\ExportAuditContext;

/**
 * Dispatched on every signed export download for compliance audit logging.
 */
final class TableExportDownloaded
{
    use Dispatchable;

    /**
     * @param  class-string<AbstractTable>  $tableClass
     */
    public function __construct(
        public readonly string $tableClass,
        public readonly string $exportId,
        public readonly mixed $user,
        public readonly ?string $ip,
        public readonly string $format,
        public readonly int $rowCount,
        public readonly ?ExportAuditContext $audit = null,
    ) {}
}
