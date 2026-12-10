<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;
use Tabula\Attachments\AttachmentRecord;

/**
 * Dispatched when an authorized signed attachment preview, thumbnail, or download is served.
 */
final class TableAttachmentDownloaded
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
        public readonly string $mode,
        public readonly string $disposition,
        public readonly mixed $user = null,
        public readonly ?string $ip = null,
    ) {}
}
