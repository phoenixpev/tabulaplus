<?php

declare(strict_types=1);

namespace Tabula\Attachments;

use InvalidArgumentException;
use Tabula\Attachments\Scanners\ArrayFakeAttachmentScanner;
use Tabula\Attachments\Scanners\ClamAvSocketAttachmentScanner;
use Tabula\Attachments\Scanners\NullAttachmentScanner;
use Tabula\Components\Cells\AttachmentCell;
use Tabula\Contracts\AttachmentScanner;
use Tabula\Support\AbstractDriverManager;

/**
 * Resolves built-in and Tabula::extendAttachmentScanner() malware scanners.
 */
final class AttachmentScannerManager extends AbstractDriverManager
{
    public function resolve(AttachmentCell $cell, ?AttachmentConfig $tableConfig = null): AttachmentScanner
    {
        $configured = $cell->resolveScanner($tableConfig);

        if ($configured instanceof AttachmentScanner) {
            return $configured;
        }

        return $this->driver($configured);
    }

    public function driver(?string $name = null): AttachmentScanner
    {
        $driverName = strtolower(trim($name ?? $this->configString('tabula.attachments.scan.driver', 'null')));

        if ($driverName === '') {
            $driverName = 'null';
        }

        $extensions = $this->resolveTabulaManager()->attachmentScannerExtensions();
        $custom = $this->resolveCustomExtension(
            $extensions,
            $driverName,
            AttachmentScanner::class,
            'attachment scanner',
        );

        if ($custom !== null) {
            return $custom;
        }

        return match ($driverName) {
            'null' => new NullAttachmentScanner,
            'clamav' => new ClamAvSocketAttachmentScanner,
            'fake' => new ArrayFakeAttachmentScanner,
            default => throw new InvalidArgumentException("Unsupported Tabula attachment scanner [{$driverName}]."),
        };
    }
}
