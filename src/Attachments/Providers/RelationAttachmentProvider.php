<?php

declare(strict_types=1);

namespace Tabula\Attachments\Providers;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tabula\Attachments\AttachmentMimeSniffer;
use Tabula\Attachments\AttachmentRecord;
use Tabula\Columns\Column;
use Tabula\Components\Cells\AttachmentCell;
use Tabula\Contracts\AttachmentProvider;
use Tabula\Enums\AttachmentScanStatus;
use Tabula\Support\SchemaColumnCache;
use Throwable;
use Traversable;

/**
 * Eloquent HasMany/MorphMany/HasOne/MorphOne relation storage adapter with configurable column mapping and eager loading.
 */
final class RelationAttachmentProvider implements AttachmentProvider
{
    /** @var array<string, string> */
    private const array DEFAULT_COLUMN_MAP = [
        'id' => 'id',
        'name' => 'original_name',
        'extension' => 'extension',
        'mime_type' => 'mime_type',
        'size_bytes' => 'size_bytes',
        'disk' => 'disk',
        'path' => 'storage_path',
        'scan_status' => 'scan_status',
        'thumbnail_disk' => 'thumbnail_disk',
        'thumbnail_path' => 'thumbnail_path',
        'uploaded_by' => 'uploaded_by',
        'uploaded_at' => 'created_at',
        'meta' => 'meta',
    ];

    public function __construct(
        private readonly AttachmentMimeSniffer $sniffer = new AttachmentMimeSniffer,
    ) {}

    public function list(mixed $row, Column $column, AttachmentCell $cell, Request $request): array
    {
        if (! $row instanceof Model) {
            return [];
        }

        $relationName = $this->resolveRelationName($column, $cell);
        $models = $this->resolveRelatedModels($row, $relationName);
        $collectionFilter = $this->resolveCollectionFilter($cell);
        $map = $this->resolveColumnMap($cell);
        $fallbackDisk = $cell->resolveDisk($row, $request);

        $records = [];

        foreach ($models as $child) {
            if (! $child instanceof Model) {
                continue;
            }

            if ($collectionFilter !== null) {
                $actualCollection = data_get($child, $collectionFilter['column']);

                if ((string) $actualCollection !== (string) $collectionFilter['value']) {
                    continue;
                }
            }

            $record = $this->mapModelToRecord($child, $map, $fallbackDisk);

            if ($record !== null) {
                $records[] = $record;
            }
        }

        return $records;
    }

    public function find(mixed $row, string $attachmentId, Column $column, AttachmentCell $cell, Request $request): ?AttachmentRecord
    {
        if (! $row instanceof Model) {
            return null;
        }

        $found = $this->findRelatedModel($row, $attachmentId, $column, $cell);

        if ($found === null) {
            return null;
        }

        return $this->mapModelToRecord(
            $found,
            $this->resolveColumnMap($cell),
            $cell->resolveDisk($row, $request),
        );
    }

    public function store(
        mixed $row,
        UploadedFile $file,
        array $metadata,
        Column $column,
        AttachmentCell $cell,
        Request $request,
    ): AttachmentRecord {
        if (! $row instanceof Model) {
            throw new RuntimeException('RelationAttachmentProvider requires an Eloquent Model row.');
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

        $relativePath = ltrim($storedPath, '/');
        $options = $cell->getProviderOptions();
        $storeUsing = $options['store_using'] ?? null;
        $relationName = $this->resolveRelationName($column, $cell);

        try {
            if ($storeUsing instanceof Closure) {
                $enrichedMeta = array_merge($metadata, ['path' => $relativePath]);
                $customResult = $storeUsing($row, $file, $enrichedMeta, $column, $cell, $request);
                $row->unsetRelation($relationName);

                if ($customResult instanceof AttachmentRecord) {
                    return $customResult;
                }

                if ($customResult instanceof Model) {
                    $mapped = $this->mapModelToRecord($customResult, $this->resolveColumnMap($cell), $disk);

                    if ($mapped !== null) {
                        return $mapped;
                    }
                }

                return new AttachmentRecord(
                    id: $metadata['id'],
                    name: $metadata['name'],
                    extension: $metadata['extension'],
                    mimeType: $metadata['mime_type'],
                    sizeBytes: $metadata['size_bytes'],
                    disk: $disk,
                    path: $relativePath,
                    scanStatus: $metadata['scan_status'],
                    thumbnailDisk: $metadata['thumbnail_disk'],
                    thumbnailPath: $metadata['thumbnail_path'],
                    uploadedBy: $metadata['uploaded_by'],
                    uploadedAt: $metadata['uploaded_at'],
                    meta: $metadata['meta'],
                );
            }

            /** @var Relation<Model, Model, mixed> $relation */
            $relation = $row->{$relationName}();
            $relatedModel = $relation->getRelated();
            $schemaCols = SchemaColumnCache::getNullableColumns(
                $relatedModel->getConnection(),
                $relatedModel->getTable(),
            );

            $explicitMap = is_array($options['column_map'] ?? null) ? $options['column_map'] : [];
            $map = $this->resolveColumnMap($cell);
            $attributes = [];

            $idCol = $map['id'];
            $usesUniqueIdCol = method_exists($relatedModel, 'uniqueIds')
                && in_array($idCol, $relatedModel->uniqueIds(), true);

            if ($this->shouldWriteColumn($idCol, $explicitMap, $schemaCols, true)) {
                if ($usesUniqueIdCol) {
                    if ($this->matchesModelUniqueIdFormat($relatedModel, $metadata['id'])) {
                        $attributes[$idCol] = $metadata['id'];
                    }
                } elseif (
                    $idCol !== $relatedModel->getKeyName()
                    || ! $relatedModel->getIncrementing()
                    || $relatedModel->getKeyType() === 'string'
                ) {
                    $attributes[$idCol] = $metadata['id'];
                }
            }

            $candidates = [
                'name' => [$map['name'], $metadata['name'], true],
                'extension' => [$map['extension'], $metadata['extension'], false],
                'mime_type' => [$map['mime_type'], $metadata['mime_type'], true],
                'size_bytes' => [$map['size_bytes'], $metadata['size_bytes'], true],
                'disk' => [$map['disk'], $disk, false],
                'path' => [$map['path'], $relativePath, true],
                'scan_status' => [$map['scan_status'], $metadata['scan_status']->value, false],
                'thumbnail_disk' => [$map['thumbnail_disk'], $metadata['thumbnail_disk'], false],
                'thumbnail_path' => [$map['thumbnail_path'], $metadata['thumbnail_path'], false],
                'uploaded_by' => [$map['uploaded_by'], $metadata['uploaded_by'], false],
                'meta' => [$map['meta'], $this->encodeMetaForModel($relatedModel, $map['meta'], $metadata['meta']), false],
            ];

            foreach ($candidates as $logicalKey => [$dbCol, $val, $required]) {
                $explicitlyMapped = array_key_exists($logicalKey, $explicitMap)
                    || ($logicalKey === 'size_bytes' && array_key_exists('size', $explicitMap));

                if ($this->shouldWriteColumn($dbCol, $explicitMap, $schemaCols, $required || $explicitlyMapped)) {
                    $attributes[$dbCol] = $val;
                }
            }

            $collectionFilter = $this->resolveCollectionFilter($cell);

            if ($collectionFilter !== null) {
                $attributes[$collectionFilter['column']] = $collectionFilter['value'];
            }

            if ($relation instanceof HasOne || $relation instanceof MorphOne) {
                $existingSingle = $relation->first();

                if ($existingSingle instanceof Model) {
                    $existingSingle->forceFill($attributes);
                    $existingSingle->save();
                    $created = $existingSingle;
                } else {
                    $created = $relatedModel->newInstance();
                    $created->forceFill($attributes);
                    $relation->save($created);
                }
            } else {
                $created = $relatedModel->newInstance();
                $created->forceFill($attributes);
                $relation->save($created);
            }

            $row->unsetRelation($relationName);

            $mapped = $this->mapModelToRecord($created, $map, $disk);

            if ($mapped !== null) {
                return $mapped;
            }

            return new AttachmentRecord(
                id: (string) ($created->getAttribute($map['id']) ?? $created->getKey() ?? $metadata['id']),
                name: $metadata['name'],
                extension: $metadata['extension'],
                mimeType: $metadata['mime_type'],
                sizeBytes: $metadata['size_bytes'],
                disk: $disk,
                path: $relativePath,
                scanStatus: $metadata['scan_status'],
                thumbnailDisk: $metadata['thumbnail_disk'],
                thumbnailPath: $metadata['thumbnail_path'],
                uploadedBy: $metadata['uploaded_by'],
                uploadedAt: $metadata['uploaded_at'],
                meta: $metadata['meta'],
            );
        } catch (Throwable $e) {
            $this->safeDeleteFromDisk($disk, $relativePath);

            if ($metadata['thumbnail_disk'] !== null && $metadata['thumbnail_path'] !== null) {
                $this->safeDeleteFromDisk($metadata['thumbnail_disk'], $metadata['thumbnail_path']);
            }

            throw $e;
        }
    }

    public function delete(
        mixed $row,
        AttachmentRecord $record,
        Column $column,
        AttachmentCell $cell,
        Request $request,
    ): bool {
        if (! $row instanceof Model) {
            return false;
        }

        $this->sniffer->assertSafeRelativePath($record->path);

        if ($record->thumbnailPath !== null && $record->thumbnailPath !== '') {
            $this->sniffer->assertSafeRelativePath($record->thumbnailPath);
        }

        $child = $this->findRelatedModel($row, $record->id, $column, $cell);

        if ($child === null) {
            return false;
        }

        $options = $cell->getProviderOptions();
        $deleteUsing = $options['delete_using'] ?? null;

        if ($deleteUsing instanceof Closure) {
            $deleteUsing($row, $child, $record, $column, $cell, $request);
        } else {
            $child->delete();
        }

        $row->unsetRelation($this->resolveRelationName($column, $cell));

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
        return [$this->resolveRelationName($column, $cell)];
    }

    private function resolveRelationName(Column $column, AttachmentCell $cell): string
    {
        $rel = $cell->getProviderOptions()['relation'] ?? null;

        return is_string($rel) && trim($rel) !== '' ? trim($rel) : $column->getAttribute();
    }

    /**
     * @return array<string, string>
     */
    private function resolveColumnMap(AttachmentCell $cell): array
    {
        $rawMap = $cell->getProviderOptions()['column_map'] ?? [];
        $map = self::DEFAULT_COLUMN_MAP;

        if (! is_array($rawMap)) {
            return $map;
        }

        foreach ($rawMap as $key => $col) {
            if (! is_string($col) || trim($col) === '') {
                continue;
            }

            $normalizedKey = match ($key) {
                'size' => 'size_bytes',
                'created_at' => 'uploaded_at',
                default => (string) $key,
            };

            $map[$normalizedKey] = trim($col);
        }

        return $map;
    }

    /**
     * @return array{column: string, value: mixed}|null
     */
    private function resolveCollectionFilter(AttachmentCell $cell): ?array
    {
        $options = $cell->getProviderOptions();
        $col = $options['collection_column'] ?? null;

        if (! is_string($col) || trim($col) === '' || ! array_key_exists('collection_value', $options)) {
            return null;
        }

        return [
            'column' => trim($col),
            'value' => $options['collection_value'],
        ];
    }

    /**
     * @return list<Model>
     */
    private function resolveRelatedModels(Model $row, string $relationName): array
    {
        if (! Column::isSafeRelationMethod($row, $relationName)) {
            return [];
        }

        $loaded = $row->relationLoaded($relationName)
            ? $row->getRelation($relationName)
            : $row->{$relationName}()->get();

        if ($loaded instanceof Model) {
            return [$loaded];
        }

        if ($loaded instanceof Traversable) {
            return array_values(array_filter(
                iterator_to_array($loaded, false),
                static fn (mixed $item): bool => $item instanceof Model,
            ));
        }

        return [];
    }

    private function findRelatedModel(Model $row, string $attachmentId, Column $column, AttachmentCell $cell): ?Model
    {
        if ($attachmentId === '') {
            return null;
        }

        $relationName = $this->resolveRelationName($column, $cell);

        if (! Column::isSafeRelationMethod($row, $relationName)) {
            return null;
        }

        $map = $this->resolveColumnMap($cell);
        $idCol = $map['id'];
        $collectionFilter = $this->resolveCollectionFilter($cell);

        if ($row->relationLoaded($relationName)) {
            foreach ($this->resolveRelatedModels($row, $relationName) as $child) {
                if ($collectionFilter !== null && (string) data_get($child, $collectionFilter['column']) !== (string) $collectionFilter['value']) {
                    continue;
                }

                $childId = $child->getAttribute($idCol) ?? $child->getKey();

                if ($childId !== null && (string) $childId === $attachmentId) {
                    return $child;
                }
            }

            return null;
        }

        /** @var Relation<Model, Model, mixed> $query */
        $query = $row->{$relationName}();
        $relatedModel = $query->getRelated();

        if (! $this->isValidLookupId($relatedModel, $idCol, $attachmentId)) {
            return null;
        }

        $qualifiedId = $relatedModel->qualifyColumn($idCol);
        $query->where($qualifiedId, $attachmentId);

        if ($collectionFilter !== null) {
            $query->where(
                $relatedModel->qualifyColumn($collectionFilter['column']),
                $collectionFilter['value'],
            );
        }

        $found = $query->first();

        return $found instanceof Model ? $found : null;
    }

    private function matchesModelUniqueIdFormat(Model $model, string $candidate): bool
    {
        return match ($this->resolveUniqueIdFormat($model)) {
            'uuid' => Str::isUuid($candidate),
            'ulid' => Str::isUlid($candidate),
            default => false,
        };
    }

    private function isValidLookupId(Model $relatedModel, string $idCol, string $attachmentId): bool
    {
        if ($attachmentId === '') {
            return false;
        }

        $usesUniqueIdCol = method_exists($relatedModel, 'uniqueIds')
            && in_array($idCol, $relatedModel->uniqueIds(), true);

        if ($usesUniqueIdCol) {
            return match ($this->resolveUniqueIdFormat($relatedModel)) {
                'uuid' => Str::isUuid($attachmentId),
                'ulid' => Str::isUlid($attachmentId),
                default => true,
            };
        }

        if (
            $idCol === $relatedModel->getKeyName()
            && $relatedModel->getIncrementing()
            && in_array(strtolower($relatedModel->getKeyType()), ['int', 'integer'], true)
        ) {
            return preg_match('/^[1-9]\d{0,18}$/', $attachmentId) === 1
                && (strlen($attachmentId) < 19 || strcmp($attachmentId, '9223372036854775807') <= 0);
        }

        return true;
    }

    /**
     * @return 'uuid'|'ulid'|null
     */
    private function resolveUniqueIdFormat(Model $model): ?string
    {
        if (! method_exists($model, 'newUniqueId')) {
            return null;
        }

        $sample = $model->newUniqueId();

        if (! is_string($sample) || $sample === '') {
            return null;
        }

        if (Str::isUuid($sample)) {
            return 'uuid';
        }

        if (Str::isUlid($sample)) {
            return 'ulid';
        }

        return null;
    }

    /**
     * @param  array<string, string>  $map
     */
    private function mapModelToRecord(Model $child, array $map, string $fallbackDisk): ?AttachmentRecord
    {
        $rawId = $child->getAttribute($map['id']) ?? $child->getKey();
        $rawName = $child->getAttribute($map['name'])
            ?? $child->getAttribute('name')
            ?? $child->getAttribute('original_name')
            ?? $child->getAttribute('file_name');
        $rawPath = $child->getAttribute($map['path'])
            ?? $child->getAttribute('storage_path')
            ?? $child->getAttribute('path');
        $rawMime = $child->getAttribute($map['mime_type']) ?? 'application/octet-stream';
        $rawSize = $child->getAttribute($map['size_bytes']) ?? $child->getAttribute('size') ?? 0;
        $rawDisk = $child->getAttribute($map['disk']) ?? $fallbackDisk;
        $rawScanStatus = $child->getAttribute($map['scan_status']) ?? AttachmentScanStatus::Clean->value;
        $rawThumbDisk = $child->getAttribute($map['thumbnail_disk']);
        $rawThumbPath = $child->getAttribute($map['thumbnail_path']);
        $rawUploadedBy = $child->getAttribute($map['uploaded_by']);
        $rawUploadedAt = $child->getAttribute($map['uploaded_at']) ?? $child->getAttribute('created_at');
        $rawMeta = $child->getAttribute($map['meta']);

        if (is_string($rawMeta) && $rawMeta !== '') {
            $decoded = json_decode($rawMeta, true);
            $rawMeta = is_array($decoded) ? $decoded : [];
        }

        return AttachmentRecord::fromArray([
            'id' => $rawId,
            'name' => $rawName,
            'extension' => $child->getAttribute($map['extension']),
            'mime_type' => $rawMime,
            'size_bytes' => $rawSize,
            'disk' => $rawDisk,
            'path' => $rawPath,
            'scan_status' => $rawScanStatus,
            'thumbnail_disk' => $rawThumbDisk,
            'thumbnail_path' => $rawThumbPath,
            'uploaded_by' => $rawUploadedBy,
            'uploaded_at' => $rawUploadedAt,
            'meta' => is_array($rawMeta) ? $rawMeta : [],
        ], $fallbackDisk);
    }

    /**
     * @param  array<string, string>  $explicitMap
     * @param  array<string, bool>  $schemaCols
     */
    private function shouldWriteColumn(string $column, array $explicitMap, array $schemaCols, bool $requiredOrExplicit): bool
    {
        if ($schemaCols === []) {
            return $requiredOrExplicit;
        }

        return array_key_exists(strtolower($column), $schemaCols);
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function encodeMetaForModel(Model $model, string $column, array $meta): mixed
    {
        if ($model->hasCast($column, ['array', 'json', 'collection', 'object', 'encrypted:array', 'encrypted:json'])) {
            return $meta;
        }

        return $meta === [] ? null : json_encode($meta, JSON_THROW_ON_ERROR);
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
            // Best-effort cleanup on failure.
        }
    }
}
