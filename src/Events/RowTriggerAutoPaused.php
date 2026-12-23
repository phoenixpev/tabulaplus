<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;

/**
 * Dispatched when a row trigger reaches its consecutive failure threshold and is auto-paused.
 */
final class RowTriggerAutoPaused
{
    use Dispatchable;

    /**
     * @param  class-string<AbstractTable>  $tableClass
     */
    public function __construct(
        public readonly string $tableClass,
        public readonly string $tableName,
        public readonly string $triggerKey,
        public readonly ?string $tenantScope,
        public readonly string $reason,
        public readonly int $consecutiveFailures,
    ) {}
}
