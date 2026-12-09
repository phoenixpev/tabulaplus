<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;

/**
 * Dispatched when a user deletes a threshold or delta alert rule.
 */
final class TableAlertDeleted
{
    use Dispatchable;

    /**
     * @param  class-string<AbstractTable>  $tableClass
     */
    public function __construct(
        public readonly string $tableClass,
        public readonly string $tableName,
        public readonly string $alertId,
        public readonly string $ownerId,
        public readonly ?string $tenantScope = null,
    ) {}
}
