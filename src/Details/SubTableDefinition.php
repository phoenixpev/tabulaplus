<?php

declare(strict_types=1);

namespace Tabula\Details;

use Closure;
use Illuminate\Http\Request;
use Tabula\AbstractTable;

/**
 * Declarative nested sub-table binding registered on a RowDetail panel.
 */
final readonly class SubTableDefinition
{
    /**
     * @param  class-string<AbstractTable>  $tableClass
     */
    public function __construct(
        public string $key,
        public string $tableClass,
        public ?Closure $configure = null,
        public ?string $heading = null,
    ) {}

    /**
     * Invoke the optional sub-table configure callback and return the configured AbstractTable instance.
     *
     * @param  AbstractTable<mixed>  $subTable
     * @return AbstractTable<mixed>
     */
    public function apply(AbstractTable $subTable, mixed $parentRow, Request $request): AbstractTable
    {
        if ($this->configure === null) {
            return $subTable;
        }

        $configured = ($this->configure)($subTable, $parentRow, $request);

        return $configured instanceof AbstractTable ? $configured : $subTable;
    }
}
