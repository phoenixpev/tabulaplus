<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;

/**
 * Dispatched after a TreeGridView reparent_row operation succeeds.
 */
final class TableRowReparented
{
    use Dispatchable;

    /**
     * @param  class-string<AbstractTable>  $tableClass
     */
    public function __construct(
        public readonly string $tableClass,
        public readonly string $tableName,
        public readonly string $rowKey,
        public readonly ?string $oldParentKey,
        public readonly ?string $targetParentKey,
        public readonly string $position = 'inside',
        public readonly mixed $user = null,
        public readonly ?string $ip = null,
    ) {}
}
