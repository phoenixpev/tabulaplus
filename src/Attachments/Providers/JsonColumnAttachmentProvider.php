<?php

declare(strict_types=1);

namespace Tabula\Attachments\Providers;

use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Casts\AsArrayObject;
use Illuminate\Database\Eloquent\Casts\AsCollection;
use Illuminate\Database\Eloquent\Casts\AsEncryptedArrayObject;
use Illuminate\Database\Eloquent\Casts\AsEncryptedCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use stdClass;
use Tabula\Attachments\AttachmentMimeSniffer;
use Tabula\Attachments\AttachmentRecord;
use Tabula\Columns\Column;
use Tabula\Components\Cells\AttachmentCell;
use Tabula\Contracts\AttachmentProvider;
use Tabula\Enums\AttachmentScanStatus;
use Throwable;
use Traversable;

/**
 * Zero-migration JSON column storage adapter pairing a model JSON/array attribute with a Laravel Filesystem disk.
 */
final class JsonColumnAttachmentProvider implements AttachmentProvider
{
    /** @var list<string> */
    private const array ARRAY_CAST_TYPES = [
        'array',
        'json',
        'json:unicode',
        'collection',
        'object',
        'encrypted:array',
        'encrypted:json',
        'encrypted:collection',
        'encrypted:object',
        AsArrayObject::class,
        AsCollection::class,
        AsEncryptedArrayObject::class,
        AsEncryptedCollection::class,
    ];

    public function __construct(
        private readonly AttachmentMimeSniffer $sniffer = new AttachmentMimeSniffer,
    ) {}

    public function list(mixed $row, Column $column, AttachmentCell $cell, Request $request): array
    {
        $attribute = $this->resolveAttribute($column, $cell);
        $raw = $this->readRawAttribute($row, $attribute);
        $fallbackDisk = $cell->resolveDisk($row, $request);

        return $this->hydrateItems($raw, $fallbackDisk);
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
        if (! $row instanceof Model || ! $row->exists || $row->getKey() === null) {
            throw new RuntimeException('JsonColumnAttachmentProvider requires an existing Eloquent Model row with a primary key.');
        }

        $disk = $metadata['disk'];
        $directory = $this->sniffer->assertSafeRelativePath(trim($metadata['directory'], '/'));
        $filename = $this->sniffer->assertSafeRelativePath($metadata['storage_filename']);

        $storedPath = Storage::disk($disk)->putFileAs(
            $directory,
            $file,
            $filename,
            ['visibility' => $metadata['visibility']],
        );

        if (! is_string($storedPath) || $storedPath === '') {
            throw new RuntimeException('Failed to store attachment file on configured disk.');
        }

        $record = new AttachmentRecord(
            id: $metadata['id'],
            name: $metadata['name'],
            extension: $metadata['extension'],
            mimeType: $metadata['mime_type'],
            sizeBytes: $metadata['size_bytes'],
            disk: $disk,
            path: ltrim($storedPath, '/'),
            scanStatus: $metadata['scan_status'],
            thumbnailDisk: $metadata['thumbnail_disk'],
            thumbnailPath: $metadata['thumbnail_path'],
            uploadedBy: $metadata['uploaded_by'],
            uploadedAt: $metadata['uploaded_at'],
            meta: $metadata['meta'],
        );

        $attribute = $this->resolveAttribute($column, $cell);

        try {
            $this->mutateRowAttribute($row, $attribute, static function (array $existing) use ($record): array {
                $existing[] = $record->toStorageArray();

                return $existing;
            });
        } catch (Throwable $e) {
            $this->safeDeleteFromDisk($disk, $record->path);

            if ($record->thumbnailDisk !== null && $record->thumbnailPath !== null) {
                $this->safeDeleteFromDisk($record->thumbnailDisk, $record->thumbnailPath);
            }

            throw $e;
        }

        return $record;
    }

    public function delete(
        mixed $row,
        AttachmentRecord $record,
        Column $column,
        AttachmentCell $cell,
        Request $request,
    ): bool {
        $this->sniffer->assertSafeRelativePath($record->path);

        if ($record->thumbnailPath !== null && $record->thumbnailPath !== '') {
            $this->sniffer->assertSafeRelativePath($record->thumbnailPath);
        }

        $attribute = $this->resolveAttribute($column, $cell);
        $removed = false;

        $this->mutateRowAttribute($row, $attribute, static function (array $existing) use ($record, &$removed): array {
            $next = [];

            foreach ($existing as $entry) {
                $normalized = self::normalizeArrayRecursive($entry);

                if (is_array($normalized) && (string) ($normalized['id'] ?? '') === $record->id) {
                    $removed = true;

                    continue;
                }

                $next[] = is_array($normalized) ? $normalized : $entry;
            }

            return $next;
        });

        if (! $removed) {
            return false;
        }

        $this->safeDeleteFromDisk($record->disk, $record->path);

        if ($record->thumbnailDisk !== null && $record->thumbnailPath !== null) {
            $this->safeDeleteFromDisk($record->thumbnailDisk, $record->thumbnailPath);
        }

        return true;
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
        return [];
    }

    public function updateScanStatus(
        mixed $row,
        string $attachmentId,
        AttachmentScanStatus $status,
        Column $column,
        AttachmentCell $cell,
    ): bool {
        $attribute = $this->resolveAttribute($column, $cell);
        $updated = false;

        $this->mutateRowAttribute($row, $attribute, static function (array $existing) use ($attachmentId, $status, &$updated): array {
            foreach ($existing as $index => $entry) {
                $normalized = self::normalizeArrayRecursive($entry);

                if (is_array($normalized) && (string) ($normalized['id'] ?? '') === $attachmentId) {
                    $normalized['scan_status'] = $status->value;
                    $existing[$index] = $normalized;
                    $updated = true;
                }
            }

            return $existing;
        });

        return $updated;
    }

    private function resolveAttribute(Column $column, AttachmentCell $cell): string
    {
        $options = $cell->getProviderOptions();
        $attr = $options['attribute'] ?? null;

        return is_string($attr) && trim($attr) !== '' ? trim($attr) : $column->getAttribute();
    }

    private function readRawAttribute(mixed $row, string $attribute): mixed
    {
        if ($row instanceof Model) {
            return $row->getAttribute($attribute);
        }

        return data_get($row, $attribute);
    }

    /**
     * @return list<AttachmentRecord>
     */
    private function hydrateItems(mixed $raw, string $fallbackDisk): array
    {
        $records = [];

        foreach (self::normalizeItems($raw) as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $record = AttachmentRecord::fromArray($entry, $fallbackDisk);

            if ($record !== null) {
                $records[] = $record;
            }
        }

        return $records;
    }

    /**
     * @param  callable(list<mixed>): list<mixed>  $mutator
     */
    private function mutateRowAttribute(mixed $row, string $attribute, callable $mutator): void
    {
        if (! $row instanceof Model || ! $row->exists || $row->getKey() === null) {
            throw new RuntimeException('JsonColumnAttachmentProvider requires an existing Eloquent Model row with a primary key.');
        }

        $connection = $row->getConnectionName();

        DB::connection($connection)->transaction(function () use ($row, $attribute, $mutator): void {
            $fresh = $row->newQuery()
                ->whereKey($row->getKey())
                ->lockForUpdate()
                ->first();

            if (! $fresh instanceof Model) {
                throw (new ModelNotFoundException)->setModel($row::class, [$row->getKey()]);
            }

            $items = self::normalizeItems($fresh->getAttribute($attribute));
            $nextItems = array_values($mutator($items));
            $valueToWrite = $this->usesStructuredCast($fresh, $attribute)
                ? $nextItems
                : json_encode($nextItems, JSON_THROW_ON_ERROR);

            $fresh->forceFill([$attribute => $valueToWrite]);
            $fresh->save();

            $row->setAttribute($attribute, $fresh->getAttribute($attribute));

            if (method_exists($row, 'syncOriginalAttribute')) {
                $row->syncOriginalAttribute($attribute);
            }
        });
    }

    private function usesStructuredCast(Model $model, string $attribute): bool
    {
        if ($model->hasCast($attribute, self::ARRAY_CAST_TYPES)) {
            return true;
        }

        $casts = $model->getCasts();
        $cast = $casts[$attribute] ?? null;

        if (! is_string($cast) || $cast === '') {
            return false;
        }

        $normalized = strtolower(trim($cast));
        $baseCast = explode(':', $normalized, 2)[0];

        if (
            in_array($baseCast, array_map('strtolower', self::ARRAY_CAST_TYPES), true)
            || str_starts_with($normalized, 'json:')
            || str_starts_with($normalized, 'encrypted:json:')
        ) {
            return true;
        }

        return str_contains($normalized, 'array') || str_contains($normalized, 'collection');
    }

    /**
     * Normalize JSON strings, Arrayable, Traversable, and stdClass values/entries to associative arrays.
     *
     * @return list<array<mixed>>
     */
    private static function normalizeItems(mixed $raw): array
    {
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        } elseif ($raw instanceof Arrayable) {
            $raw = $raw->toArray();
        } elseif ($raw instanceof Traversable) {
            $raw = iterator_to_array($raw);
        } elseif ($raw instanceof stdClass) {
            $raw = (array) $raw;
        }

        if (! is_array($raw)) {
            return [];
        }

        $items = [];

        foreach ($raw as $entry) {
            $normalized = self::normalizeArrayRecursive($entry);

            if (is_array($normalized)) {
                $items[] = $normalized;
            }
        }

        return $items;
    }

    private static function normalizeArrayRecursive(mixed $value): mixed
    {
        if ($value instanceof Arrayable) {
            $value = $value->toArray();
        } elseif ($value instanceof Traversable) {
            $value = iterator_to_array($value);
        } elseif ($value instanceof stdClass) {
            $value = (array) $value;
        }

        if (! is_array($value)) {
            return $value;
        }

        foreach ($value as $key => $child) {
            $value[$key] = self::normalizeArrayRecursive($child);
        }

        return $value;
    }

    private function safeDeleteFromDisk(string $disk, string $path): void
    {
        try {
            $this->sniffer->assertSafeRelativePath($path);
            $storage = Storage::disk($disk);

            if ($storage->exists($path)) {
                $storage->delete($path);
            }
        } catch (Throwable) {
            // Cleanup should not mask primary error.
        }
    }
}
