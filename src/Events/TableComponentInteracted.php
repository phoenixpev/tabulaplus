<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;

/**
 * Dispatched after a ComponentInteraction executes on a row or cell.
 */
final class TableComponentInteracted
{
    use Dispatchable;

    /**
     * @param  class-string<AbstractTable>  $tableClass
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public readonly string $tableClass,
        public readonly string $tableName,
        public readonly string $rowKey,
        public readonly ?string $columnKey,
        public readonly string $interaction,
        public readonly mixed $user = null,
        public readonly ?string $ip = null,
        public readonly array $meta = [],
    ) {}
}
