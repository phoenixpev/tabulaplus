<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;
use Tabula\Exports\Governance\QuotaDecision;

/**
 * Dispatched when an export request is rejected because actor or tenant volume quota was exceeded.
 */
final class TableExportQuotaExceeded
{
    use Dispatchable;

    /**
     * @param  class-string<AbstractTable>  $tableClass
     */
    public function __construct(
        public readonly string $tableClass,
        public readonly string $tableName,
        public readonly string $actorId,
        public readonly ?string $tenantScope,
        public readonly QuotaDecision $decision,
        public readonly mixed $user = null,
        public readonly ?string $ip = null,
    ) {}
}
