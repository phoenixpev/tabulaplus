<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;

/**
 * Dispatched when a table alert condition triggers and notifies recipients.
 */
final class TableAlertTriggered
{
    use Dispatchable;

    /**
     * @param  class-string<AbstractTable>  $tableClass
     */
    public function __construct(
        public readonly string $tableClass,
        public readonly string $tableName,
        public readonly string $alertId,
        public readonly string $metricKey,
        public readonly int|float|null $value,
        public readonly float $threshold,
        public readonly string $channel,
        public readonly int $recipientCount,
    ) {}
}
