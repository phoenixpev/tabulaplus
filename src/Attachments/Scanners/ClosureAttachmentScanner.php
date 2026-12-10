<?php

declare(strict_types=1);

namespace Tabula\Attachments\Scanners;

use Closure;
use Illuminate\Http\UploadedFile;
use Tabula\Attachments\AttachmentScanResult;
use Tabula\Contracts\AttachmentScanner;
use Tabula\Enums\AttachmentScanStatus;
use Throwable;

/**
 * Inline Closure adapter for custom malware scanning or asynchronous scan job dispatch.
 */
final class ClosureAttachmentScanner implements AttachmentScanner
{
    /**
     * @param  Closure(UploadedFile, array<string, mixed>): (AttachmentScanResult|AttachmentScanStatus|bool|string)  $callback
     */
    public function __construct(
        private readonly Closure $callback,
    ) {}

    public function scan(UploadedFile $file, array $context = []): AttachmentScanResult
    {
        try {
            $result = ($this->callback)($file, $context);
        } catch (Throwable $e) {
            return AttachmentScanResult::failed(
                reason: $e->getMessage() !== '' ? $e->getMessage() : 'Scanner callback threw an exception.',
                engine: 'closure',
            );
        }

        if ($result instanceof AttachmentScanResult) {
            return $result;
        }

        if ($result instanceof AttachmentScanStatus) {
            return new AttachmentScanResult($result, engine: 'closure');
        }

        if (is_bool($result)) {
            return $result
                ? AttachmentScanResult::clean(engine: 'closure')
                : AttachmentScanResult::quarantined('Rejected by scanner callback.', engine: 'closure');
        }

        if (is_string($result)) {
            $status = AttachmentScanStatus::tryFrom(strtolower(trim($result)));

            if ($status !== null) {
                return new AttachmentScanResult($status, engine: 'closure');
            }
        }

        return AttachmentScanResult::failed('Invalid return value from scanner callback.', engine: 'closure');
    }
}
