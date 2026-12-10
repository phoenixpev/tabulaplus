<?php

declare(strict_types=1);

namespace Tabula\Attachments\Providers;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tabula\Attachments\AttachmentMimeSniffer;
use Tabula\Attachments\AttachmentRecord;
use Tabula\Columns\Column;
use Tabula\Components\Cells\AttachmentCell;
use Tabula\Contracts\AttachmentProvider;
use Tabula\Enums\AttachmentScanStatus;
use Traversable;

/**
 * Zero-hard-dependency spatie/laravel-medialibrary adapter discovered via runtime method/class checks.
 */
final class SpatieMediaLibraryAttachmentProvider implements AttachmentProvider
{
    public function __construct(
        private readonly AttachmentMimeSniffer $sniffer = new AttachmentMimeSniffer,
    ) {}

    public function list(mixed $row, Column $column, AttachmentCell $cell, Request $request): array
    {
        $this->assertSupportedRow($row);

        $collection = $this->resolveCollection($cell);
        $thumbConversion = $this->resolveThumbnailConversion($cell);
        $fallbackDisk = $cell->resolveDisk($row, $request);
        $mediaItems = $row->getMedia($collection);

        if ($mediaItems instanceof Traversable) {
            $mediaItems = iterator_to_array($mediaItems, false);
        }

        if (! is_array($mediaItems)) {
            return [];
        }

        $records = [];

        foreach ($mediaItems as $media) {
            if (! is_object($media)) {
                continue;
            }

            $record = $this->mapMediaToRecord($media, $thumbConversion, $fallbackDisk);

            if ($record !== null) {
                $records[] = $record;
            }
        }

        return $records;
    }

    public function find(mixed $row, string $attachmentId, Column $column, AttachmentCell $cell, Request $request): ?AttachmentRecord
    {
        foreach ($this->list($row, $column, $cell, $request) as $record) {
            if ($record->id === $attachmentId) {
                return $record;
            }
        }

        return null;
    }

    public function store(
        mixed $row,
        UploadedFile $file,
        array $metadata,
        Column $column,
        AttachmentCell $cell,
        Request $request,
    ): AttachmentRecord {
        $this->assertSupportedRow($row);

        $collection = $this->resolveCollection($cell);
        $thumbConversion = $this->resolveThumbnailConversion($cell);
        $disk = $metadata['disk'];

        $adder = $row->addMedia($file);

        if (is_object($adder)) {
            if (method_exists($adder, 'usingFileName')) {
                $adder = $adder->usingFileName($metadata['storage_filename']);
            }

            if (method_exists($adder, 'usingName')) {
                $adder = $adder->usingName($metadata['name']);
            }

            if (method_exists($adder, 'withCustomProperties')) {
                $adder = $adder->withCustomProperties([
                    'tabula_attachment_id' => $metadata['id'],
                    'tabula_scan_status' => $metadata['scan_status']->value,
                    'tabula_uploaded_by' => $metadata['uploaded_by'],
                    'tabula_original_name' => $metadata['name'],
                ]);
            }

            if (method_exists($adder, 'toMediaCollection')) {
                $media = $adder->toMediaCollection($collection, $disk);
            } else {
                $media = $adder;
            }
        } else {
            $media = $adder;
        }

        if ($row instanceof Model && $row->relationLoaded('media')) {
            $row->unsetRelation('media');
        }

        if (is_object($media)) {
            $mapped = $this->mapMediaToRecord($media, $thumbConversion, $disk);

            if ($mapped !== null) {
                return $mapped;
            }
        }

        throw new RuntimeException('Spatie Media Library addMedia() did not return a valid Media model.');
    }

    public function delete(
        mixed $row,
        AttachmentRecord $record,
        Column $column,
        AttachmentCell $cell,
        Request $request,
    ): bool {
        $this->assertSupportedRow($row);

        $collection = $this->resolveCollection($cell);
        $mediaItems = $row->getMedia($collection);

        if ($mediaItems instanceof Traversable) {
            $mediaItems = iterator_to_array($mediaItems, false);
        }

        if (! is_array($mediaItems)) {
            return false;
        }

        foreach ($mediaItems as $media) {
            if (! is_object($media)) {
                continue;
            }

            $mediaId = $this->resolveMediaId($media);

            if ($mediaId === $record->id && method_exists($media, 'delete')) {
                $media->delete();

                if ($row instanceof Model && $row->relationLoaded('media')) {
                    $row->unsetRelation('media');
                }

                return true;
            }
        }

        return false;
    }

    public function readStream(AttachmentRecord $record, Column $column, AttachmentCell $cell, bool $thumbnail = false): mixed
    {
        $diskName = $thumbnail && $record->thumbnailDisk !== null ? $record->thumbnailDisk : $record->disk;
        $path = $thumbnail && $record->thumbnailPath !== null ? $record->thumbnailPath : $record->path;

        $this->sniffer->assertSafeRelativePath($path);

        $disk = Storage::disk($diskName);

        if (! $disk->exists($path)) {
            return null;
        }

        $stream = $disk->readStream($path);

        return is_resource($stream) ? $stream : null;
    }

    public function eagerLoadRelations(Column $column, AttachmentCell $cell): array
    {
        return ['media'];
    }

    private function assertSupportedRow(mixed $row): void
    {
        if (is_object($row) && method_exists($row, 'getMedia') && method_exists($row, 'addMedia')) {
            return;
        }

        $spatieInstalled = class_exists('Spatie\\MediaLibrary\\MediaCollections\\Models\\Media')
            || interface_exists('Spatie\\MediaLibrary\\HasMedia');

        if (! $spatieInstalled) {
            throw new RuntimeException(
                'SpatieMediaLibraryAttachmentProvider requires spatie/laravel-medialibrary. Install it via `composer require spatie/laravel-medialibrary` and implement HasMedia on your row model.',
            );
        }

        throw new RuntimeException(
            'Row model does not implement Spatie HasMedia (`getMedia` / `addMedia` methods are missing).',
        );
    }

    private function resolveCollection(AttachmentCell $cell): string
    {
        $collection = $cell->getProviderOptions()['collection'] ?? 'default';

        return is_string($collection) && trim($collection) !== '' ? trim($collection) : 'default';
    }

    private function resolveThumbnailConversion(AttachmentCell $cell): ?string
    {
        $conv = $cell->getProviderOptions()['thumbnail_conversion'] ?? null;

        return is_string($conv) && trim($conv) !== '' ? trim($conv) : null;
    }

    private function resolveMediaId(object $media): string
    {
        $customId = method_exists($media, 'getCustomProperty')
            ? $media->getCustomProperty('tabula_attachment_id')
            : null;

        if (is_string($customId) && $customId !== '') {
            return $customId;
        }

        $uuid = data_get($media, 'uuid');

        if (is_string($uuid) && $uuid !== '') {
            return $uuid;
        }

        $id = data_get($media, 'id');

        return is_scalar($id) ? (string) $id : '';
    }

    private function mapMediaToRecord(object $media, ?string $thumbConversion, string $fallbackDisk): ?AttachmentRecord
    {
        $id = $this->resolveMediaId($media);

        if ($id === '') {
            return null;
        }

        $customName = method_exists($media, 'getCustomProperty')
            ? $media->getCustomProperty('tabula_original_name')
            : null;

        $name = (is_string($customName) && $customName !== '' ? $customName : null)
            ?? data_get($media, 'name')
            ?? data_get($media, 'file_name');

        if (! is_string($name) || $name === '') {
            $name = 'attachment';
        }

        $disk = (string) (data_get($media, 'disk') ?: $fallbackDisk);
        $path = method_exists($media, 'getPathRelativeToRoot')
            ? (string) $media->getPathRelativeToRoot()
            : (string) (data_get($media, 'path') ?? data_get($media, 'file_name') ?? '');

        if ($path === '') {
            return null;
        }

        $scanStatus = method_exists($media, 'getCustomProperty')
            ? (string) $media->getCustomProperty('tabula_scan_status', AttachmentScanStatus::Clean->value)
            : (string) (data_get($media, 'scan_status') ?? AttachmentScanStatus::Clean->value);

        $uploadedBy = method_exists($media, 'getCustomProperty')
            ? $media->getCustomProperty('tabula_uploaded_by')
            : data_get($media, 'uploaded_by');

        $thumbDisk = null;
        $thumbPath = null;

        if ($thumbConversion !== null
            && method_exists($media, 'hasGeneratedConversion')
            && $media->hasGeneratedConversion($thumbConversion)
            && method_exists($media, 'getPathRelativeToRoot')) {
            $candidate = (string) $media->getPathRelativeToRoot($thumbConversion);

            if ($candidate !== '') {
                $thumbDisk = (string) (data_get($media, 'conversions_disk') ?: $disk);
                $thumbPath = $candidate;
            }
        }

        return AttachmentRecord::fromArray([
            'id' => $id,
            'name' => $name,
            'mime_type' => (string) (data_get($media, 'mime_type') ?? 'application/octet-stream'),
            'size_bytes' => (int) (data_get($media, 'size') ?? 0),
            'disk' => $disk,
            'path' => ltrim($path, '/'),
            'scan_status' => $scanStatus,
            'thumbnail_disk' => $thumbDisk,
            'thumbnail_path' => $thumbPath !== null ? ltrim($thumbPath, '/') : null,
            'uploaded_by' => is_scalar($uploadedBy) ? (string) $uploadedBy : null,
            'uploaded_at' => data_get($media, 'created_at'),
        ], $fallbackDisk);
    }
}
