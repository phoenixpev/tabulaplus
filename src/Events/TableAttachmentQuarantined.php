<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;
use Tabula\Attachments\AttachmentRecord;
use Tabula\Attachments\AttachmentScanResult;

/**
 * Dispatched when an uploaded attachment is flagged as quarantined by an AttachmentScanner.
 */
final class TableAttachmentQuarantined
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
        public readonly string $originalName,
        public readonly string $detectedMime,
        public readonly int $sizeBytes,
        public readonly AttachmentScanResult $scanResult,
        public readonly ?AttachmentRecord $attachment = null,
        public readonly mixed $user = null,
        public readonly ?string $ip = null,
    ) {}
}
