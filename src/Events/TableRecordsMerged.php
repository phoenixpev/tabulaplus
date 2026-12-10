<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;

/**
 * Audit event dispatched when participating duplicate records are atomically merged into a master record.
 */
final class TableRecordsMerged
{
    use Dispatchable;

    /**
     * @param  class-string<AbstractTable>  $tableClass
     * @param  list<string>  $absorbedRowKeys
     * @param  list<string|int>  $absorbedRecordIds
     * @param  array<string, mixed>  $winningFields
     * @param  array<string, array{source: string, row_key?: string|null}>  $fieldProvenance
     * @param  array<string, int>  $reparentedCounts
     */
    public function __construct(
        public readonly string $tableClass,
        public readonly string $tableName,
        public readonly string $actionKey,
        public readonly string $masterRowKey,
        public readonly string|int $masterRecordId,
        public readonly array $absorbedRowKeys,
        public readonly array $absorbedRecordIds,
        public readonly array $winningFields,
        public readonly array $fieldProvenance,
        public readonly array $reparentedCounts,
        public readonly string $disposition,
        public readonly mixed $user = null,
        public readonly ?string $ip = null,
        public readonly ?string $approvalRequestId = null,
    ) {}
}
