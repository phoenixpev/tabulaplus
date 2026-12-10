<?php

declare(strict_types=1);

namespace Tabula\Attachments;

use InvalidArgumentException;
use Tabula\Attachments\Providers\ArrayAttachmentProvider;
use Tabula\Attachments\Providers\JsonColumnAttachmentProvider;
use Tabula\Attachments\Providers\RelationAttachmentProvider;
use Tabula\Attachments\Providers\SpatieMediaLibraryAttachmentProvider;
use Tabula\Components\Cells\AttachmentCell;
use Tabula\Contracts\AttachmentProvider;
use Tabula\Support\AbstractDriverManager;

/**
 * Resolves built-in and Tabula::extendAttachmentProvider() storage adapters.
 */
final class AttachmentProviderManager extends AbstractDriverManager
{
    public function resolve(AttachmentCell $cell, ?AttachmentConfig $tableConfig = null): AttachmentProvider
    {
        $configured = $cell->resolveProviderName($tableConfig);

        if ($configured instanceof AttachmentProvider) {
            return $configured;
        }

        return $this->driver($configured);
    }

    public function driver(?string $name = null): AttachmentProvider
    {
        $driverName = strtolower(trim($name ?? $this->configString('tabula.attachments.default_provider', 'json_column')));

        if ($driverName === '') {
            $driverName = 'json_column';
        }

        $extensions = $this->resolveTabulaManager()->attachmentProviderExtensions();
        $custom = $this->resolveCustomExtension(
            $extensions,
            $driverName,
            AttachmentProvider::class,
            'attachment provider',
        );

        if ($custom !== null) {
            return $custom;
        }

        return match ($driverName) {
            'json_column' => new JsonColumnAttachmentProvider,
            'relation' => new RelationAttachmentProvider,
            'spatie', 'spatie_media' => new SpatieMediaLibraryAttachmentProvider,
            'array' => new ArrayAttachmentProvider,
            default => throw new InvalidArgumentException("Unsupported Tabula attachment provider [{$driverName}]."),
        };
    }
}
