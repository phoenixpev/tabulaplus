<?php

declare(strict_types=1);

namespace Tabula\Attachments\Providers;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Tabula\Attachments\AttachmentRecord;
use Tabula\Columns\Column;
use Tabula\Components\Cells\AttachmentCell;
use Tabula\Contracts\AttachmentProvider;
use Tabula\Enums\AttachmentScanStatus;

/**
 * In-memory attachment provider for offline unit tests and ArrayDataSource tables.
 */
final class ArrayAttachmentProvider implements AttachmentProvider
{
    /** @var array<string, list<AttachmentRecord>> */
    private array $buckets = [];

    /** @var array<string, string> */
    private array $contents = [];

    /** @var array<string, string> */
    private array $thumbnailContents = [];

    /** @var list<AttachmentRecord> */
    private array $storedRecords = [];

    /** @var list<string> */
    private array $deletedIds = [];

    public function seed(
        string|int $rowId,
        string $columnKey,
        AttachmentRecord $record,
        string $contents = '',
        ?string $thumbnailContents = null,
    ): self {
        $bucketKey = $this->bucketKey($rowId, $columnKey);
        $this->buckets[$bucketKey] ??= [];
        $this->buckets[$bucketKey][] = $record;
        $this->contents[$record->id] = $contents;

        if ($thumbnailContents !== null) {
            $this->thumbnailContents[$record->id] = $thumbnailContents;
        }

        return $this;
    }

    public function list(mixed $row, Column $column, AttachmentCell $cell, Request $request): array
    {
        $rowId = $this->extractRowId($row);
        $bucketKey = $this->bucketKey($rowId, $column->getKey());

        if (array_key_exists($bucketKey, $this->buckets)) {
            return $this->buckets[$bucketKey];
        }

        $raw = $column->extractValue($row);

        if (! is_array($raw)) {
            return [];
        }

        $fallbackDisk = $cell->resolveDisk($row, $request);
        $records = [];

        foreach ($raw as $entry) {
            if ($entry instanceof AttachmentRecord) {
                $records[] = $entry;
            } elseif (is_array($entry)) {
                $hydrated = AttachmentRecord::fromArray($entry, $fallbackDisk);

                if ($hydrated !== null) {
                    $records[] = $hydrated;
                }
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
        $rowId = $this->extractRowId($row);
        $bucketKey = $this->bucketKey($rowId, $column->getKey());

        if (! array_key_exists($bucketKey, $this->buckets)) {
            $this->buckets[$bucketKey] = $this->list($row, $column, $cell, $request);
        }

        $realPath = $file->getRealPath() ?: $file->getPathname();
        $bytes = is_string($realPath) && is_file($realPath) ? (file_get_contents($realPath) ?: '') : '';

        $path = trim($metadata['directory'], '/').'/'.$metadata['storage_filename'];

        $record = new AttachmentRecord(
            id: $metadata['id'],
            name: $metadata['name'],
            extension: $metadata['extension'],
            mimeType: $metadata['mime_type'],
            sizeBytes: $metadata['size_bytes'],
            disk: $metadata['disk'],
            path: ltrim($path, '/'),
            scanStatus: $metadata['scan_status'],
            thumbnailDisk: $metadata['thumbnail_disk'],
            thumbnailPath: $metadata['thumbnail_path'],
            uploadedBy: $metadata['uploaded_by'],
            uploadedAt: $metadata['uploaded_at'],
            meta: $metadata['meta'],
        );

        $this->buckets[$bucketKey][] = $record;
        $this->contents[$record->id] = $bytes;
        $this->storedRecords[] = $record;

        return $record;
    }

    public function delete(
        mixed $row,
        AttachmentRecord $record,
        Column $column,
        AttachmentCell $cell,
        Request $request,
    ): bool {
        $rowId = $this->extractRowId($row);
        $bucketKey = $this->bucketKey($rowId, $column->getKey());
        $existing = $this->buckets[$bucketKey] ?? $this->list($row, $column, $cell, $request);

        $next = [];
        $deleted = false;

        foreach ($existing as $item) {
            if ($item->id === $record->id) {
                $deleted = true;

                continue;
            }

            $next[] = $item;
        }

        if (! $deleted) {
            return false;
        }

        $this->buckets[$bucketKey] = $next;
        unset($this->contents[$record->id], $this->thumbnailContents[$record->id]);
        $this->deletedIds[] = $record->id;

        return true;
    }

    public function readStream(AttachmentRecord $record, Column $column, AttachmentCell $cell, bool $thumbnail = false): mixed
    {
        $bytes = $thumbnail && array_key_exists($record->id, $this->thumbnailContents)
            ? $this->thumbnailContents[$record->id]
            : ($this->contents[$record->id] ?? null);

        if ($bytes === null) {
            return null;
        }

        $stream = fopen('php://temp', 'w+b');

        if ($stream === false) {
            return null;
        }

        fwrite($stream, $bytes);
        rewind($stream);

        return $stream;
    }

    public function eagerLoadRelations(Column $column, AttachmentCell $cell): array
    {
        return [];
    }

    public function updateScanStatus(string|int $rowId, string $columnKey, string $attachmentId, AttachmentScanStatus $status): bool
    {
        $bucketKey = $this->bucketKey($rowId, $columnKey);

        if (! isset($this->buckets[$bucketKey])) {
            return false;
        }

        foreach ($this->buckets[$bucketKey] as $idx => $record) {
            if ($record->id === $attachmentId) {
                $this->buckets[$bucketKey][$idx] = $record->withScanStatus($status);

                return true;
            }
        }

        return false;
    }

    public function getContents(string $attachmentId): ?string
    {
        return $this->contents[$attachmentId] ?? null;
    }

    /**
     * @return list<AttachmentRecord>
     */
    public function storedRecords(): array
    {
        return $this->storedRecords;
    }

    /**
     * @return list<string>
     */
    public function deletedIds(): array
    {
        return $this->deletedIds;
    }

    public function reset(): self
    {
        $this->buckets = [];
        $this->contents = [];
        $this->thumbnailContents = [];
        $this->storedRecords = [];
        $this->deletedIds = [];

        return $this;
    }

    private function bucketKey(string|int $rowId, string $columnKey): string
    {
        return "{$columnKey}::{$rowId}";
    }

    private function extractRowId(mixed $row): string
    {
        $id = data_get($row, 'id');

        if (is_scalar($id) && (string) $id !== '') {
            return (string) $id;
        }

        if (is_object($row)) {
            return (string) spl_object_id($row);
        }

        return '0';
    }
}
