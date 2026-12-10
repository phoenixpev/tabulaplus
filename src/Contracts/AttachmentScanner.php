<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Illuminate\Http\UploadedFile;
use Tabula\Attachments\AttachmentScanResult;

/**
 * Pluggable malware / security scanner contract evaluated before persisting uploaded attachments.
 */
interface AttachmentScanner
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function scan(UploadedFile $file, array $context = []): AttachmentScanResult;
}
