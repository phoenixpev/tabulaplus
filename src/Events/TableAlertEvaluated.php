<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;

/**
 * Dispatched after every scheduled table alert evaluation run.
 */
final class TableAlertEvaluated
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
        public readonly int|float|null $previousValue,
        public readonly string $outcome,
    ) {}
}
