<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;
use Tabula\Attachments\AttachmentRecord;

/**
 * Dispatched after a validated attachment is uploaded and persisted for a table row.
 */
final class TableAttachmentUploaded
{
    use Dispatchable;

    /**
     * @param  class-string<AbstractTable>  $tableClass
     */
    public function __construct(
        public readonly string $tableClass,
        public readonly string $tableName,
        public readonly string $columnKey,
        public readonly string|int $rowId,
        public readonly AttachmentRecord $attachment,
        public readonly mixed $user = null,
        public readonly ?string $ip = null,
    ) {}
}
