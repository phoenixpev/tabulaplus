<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;

/**
 * Dispatched after a self-service scheduled export completes and is delivered via its channel.
 */
final class ScheduledExportDelivered
{
    use Dispatchable;

    /**
     * @param  class-string<AbstractTable>  $tableClass
     */
    public function __construct(
        public readonly string $tableClass,
        public readonly string $tableName,
        public readonly string $scheduleId,
        public readonly string $exportId,
        public readonly string $channel,
        public readonly int $recipientCount,
        public readonly int $rowCount,
        public readonly string $ownerId,
    ) {}
}
