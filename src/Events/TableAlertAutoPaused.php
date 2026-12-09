<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;

/**
 * Dispatched when a table alert is auto-paused due to revoked permissions or consecutive failures.
 */
final class TableAlertAutoPaused
{
    use Dispatchable;

    /**
     * @param  class-string<AbstractTable>  $tableClass
     */
    public function __construct(
        public readonly string $tableClass,
        public readonly string $tableName,
        public readonly string $alertId,
        public readonly string $reason,
        public readonly string $ownerId,
        public readonly ?string $tenantScope = null,
    ) {}
}
