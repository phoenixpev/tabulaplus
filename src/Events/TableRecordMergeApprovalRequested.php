<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;

/**
 * Audit event dispatched when a record merge is deferred to an FEAT-03 ApprovalChain.
 */
final class TableRecordMergeApprovalRequested
{
    use Dispatchable;

    /**
     * @param  class-string<AbstractTable>  $tableClass
     * @param  list<string>  $absorbedRowKeys
     * @param  array<string, array<string, mixed>>  $plannedImpacts
     */
    public function __construct(
        public readonly string $tableClass,
        public readonly string $tableName,
        public readonly string $actionKey,
        public readonly string $approvalRequestId,
        public readonly string $chainKey,
        public readonly string $masterRowKey,
        public readonly array $absorbedRowKeys,
        public readonly array $plannedImpacts,
        public readonly mixed $user = null,
        public readonly ?string $ip = null,
    ) {}
}
