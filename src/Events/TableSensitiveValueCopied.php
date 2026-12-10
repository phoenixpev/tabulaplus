<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;

/**
 * Dispatched when an audited clipboard copy occurs for a break-glass revealed MaskedTextCell value.
 */
final readonly class TableSensitiveValueCopied
{
    use Dispatchable;

    /**
     * @param  class-string<AbstractTable>  $tableClass
     */
    public function __construct(
        public string $tableClass,
        public string $tableName,
        public string $auditId,
        public string $columnKey,
        public string $rowKeyHash,
        public mixed $user = null,
        public ?string $ip = null,
        public ?string $tenantId = null,
    ) {}
}
