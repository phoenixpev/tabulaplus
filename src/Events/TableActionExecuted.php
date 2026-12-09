<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;

/**
 * Dispatched after a table, row, detail, bulk, or undo action completes execution.
 */
final class TableActionExecuted
{
    use Dispatchable;

    /**
     * @param  class-string<AbstractTable>  $tableClass
     * @param  list<string>  $affectedKeys
     * @param  list<string>  $changedFields
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public readonly string $tableClass,
        public readonly string $tableName,
        public readonly string $actionKey,
        public readonly string $scope,
        public readonly int $affectedCount,
        public readonly array $affectedKeys = [],
        public readonly array $changedFields = [],
        public readonly mixed $user = null,
        public readonly ?string $ip = null,
        public readonly array $meta = [],
    ) {}
}
