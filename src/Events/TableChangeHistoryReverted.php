<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;

/**
 * Dispatched after a change history field revert or snapshot restore is applied to a row.
 */
final readonly class TableChangeHistoryReverted
{
    use Dispatchable;

    /**
     * @param  class-string<AbstractTable>  $tableClass
     * @param  list<string>  $revertedFields
     */
    public function __construct(
        public string $tableClass,
        public string $tableName,
        public string $rowKey,
        public string $mode,
        public string $sourceEntryId,
        public string $newEntryId,
        public array $revertedFields,
        public mixed $user = null,
        public ?string $ip = null,
    ) {}
}
