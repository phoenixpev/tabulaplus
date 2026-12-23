<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;

/**
 * Dispatched when a row-trigger automation completes execution for a row.
 */
final class RowTriggerExecuted
{
    use Dispatchable;

    /**
     * @param  class-string<AbstractTable>  $tableClass
     */
    public function __construct(
        public readonly string $tableClass,
        public readonly string $tableName,
        public readonly string $triggerKey,
        public readonly string $event,
        public readonly string $rowId,
        public readonly ?string $tenantScope,
        public readonly int $actionsCount,
        public readonly int $depth,
    ) {}
}
