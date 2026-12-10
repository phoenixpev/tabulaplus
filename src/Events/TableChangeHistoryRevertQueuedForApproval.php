<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;

/**
 * Dispatched when a revert request routes through a FEAT-03 multi-stage approval chain.
 */
final readonly class TableChangeHistoryRevertQueuedForApproval
{
    use Dispatchable;

    /**
     * @param  class-string<AbstractTable>  $tableClass
     * @param  list<string>  $fields
     */
    public function __construct(
        public string $tableClass,
        public string $tableName,
        public string $rowKey,
        public string $approvalRequestId,
        public string $chainKey,
        public string $sourceEntryId,
        public array $fields,
        public mixed $user = null,
    ) {}
}
