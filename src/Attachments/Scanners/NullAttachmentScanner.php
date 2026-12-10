<?php

declare(strict_types=1);

namespace Tabula\Attachments\Scanners;

use Illuminate\Http\UploadedFile;
use Tabula\Attachments\AttachmentScanResult;
use Tabula\Contracts\AttachmentScanner;

/**
 * Default zero-latency pass-through attachment scanner.
 */
final class NullAttachmentScanner implements AttachmentScanner
{
    public function scan(UploadedFile $file, array $context = []): AttachmentScanResult
    {
        return AttachmentScanResult::clean(engine: 'null');
    }
}
