<?php

declare(strict_types=1);

namespace Tabula\Testing;

use Tabula\AbstractTable;

/**
 * Mixin trait giving Laravel Feature tests fluent $this->table(OrdersTable::class) helpers.
 */
trait InteractsWithTables
{
    /**
     * Begin fluent testing of the given AbstractTable subclass.
     *
     * @param  class-string<AbstractTable>  $tableClass
     */
    protected function table(string $tableClass): PendingTableTest
    {
        return new PendingTableTest($this, $this->app, $tableClass);
    }
}
