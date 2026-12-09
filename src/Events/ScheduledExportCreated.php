<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;

/**
 * Dispatched when a user creates a self-service scheduled export rule.
 */
final class ScheduledExportCreated
{
    use Dispatchable;

    /**
     * @param  class-string<AbstractTable>  $tableClass
     */
    public function __construct(
        public readonly string $tableClass,
        public readonly string $tableName,
        public readonly string $scheduleId,
        public readonly string $ownerId,
        public readonly ?string $tenantScope = null,
    ) {}
}
