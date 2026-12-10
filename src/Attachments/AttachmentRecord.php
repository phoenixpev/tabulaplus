<?php

declare(strict_types=1);

namespace Tabula\Attachments;

use Carbon\CarbonInterface;
use DateTimeInterface;
use Tabula\Enums\AttachmentPreviewKind;
use Tabula\Enums\AttachmentScanStatus;

/**
 * Immutable internal representation of a stored row attachment and its safe wire serializer.
 */
final readonly class AttachmentRecord
{
    /** @var list<string> */
    private const array RESERVED_INTERNAL_META_KEYS = [
        'disk',
        'path',
        'storage_path',
        'thumbnail_disk',
        'thumbnail_path',
        'real_path',
    ];

    /**
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public string $id,
        public string $name,
        public ?string $extension,
        public string $mimeType,
        public int $sizeBytes,
        public string $disk,
        public string $path,
        public AttachmentScanStatus $scanStatus = AttachmentScanStatus::Clean,
        public ?string $thumbnailDisk = null,
        public ?string $thumbnailPath = null,
        public ?string $uploadedBy = null,
        public ?string $uploadedAt = null,
        public array $meta = [],
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data, string $fallbackDisk = 'local'): ?self
    {
        $id = $data['id'] ?? null;
        $name = $data['name'] ?? $data['original_name'] ?? null;
        $mimeType = $data['mime_type'] ?? null;
        $path = $data['path'] ?? $data['storage_path'] ?? null;

        if (! is_scalar($id) || (string) $id === '' || ! is_string($name) || $name === '' || ! is_string($mimeType) || $mimeType === '' || ! is_string($path) || $path === '') {
            return null;
        }

        $rawScanStatus = $data['scan_status'] ?? AttachmentScanStatus::Clean->value;
        $scanStatus = $rawScanStatus instanceof AttachmentScanStatus
            ? $rawScanStatus
            : (AttachmentScanStatus::tryFrom((string) $rawScanStatus) ?? AttachmentScanStatus::Clean);

        $rawExtension = $data['extension'] ?? null;
        $extension = is_string($rawExtension) && trim($rawExtension) !== ''
            ? strtolower(trim($rawExtension, ". \t\n\r\0\x0B"))
            : self::extractExtensionFromName($name);

        $rawUploadedAt = $data['uploaded_at'] ?? $data['created_at'] ?? null;
        $uploadedAt = self::normalizeTimestamp($rawUploadedAt);

        $rawMeta = is_array($data['meta'] ?? null) ? $data['meta'] : [];

        return new self(
            id: (string) $id,
            name: $name,
            extension: $extension !== '' ? $extension : null,
            mimeType: strtolower(trim($mimeType)),
            sizeBytes: max(0, (int) ($data['size_bytes'] ?? $data['size'] ?? 0)),
            disk: is_string($data['disk'] ?? null) && $data['disk'] !== '' ? $data['disk'] : $fallbackDisk,
            path: $path,
            scanStatus: $scanStatus,
            thumbnailDisk: is_string($data['thumbnail_disk'] ?? null) && $data['thumbnail_disk'] !== '' ? $data['thumbnail_disk'] : null,
            thumbnailPath: is_string($data['thumbnail_path'] ?? null) && $data['thumbnail_path'] !== '' ? $data['thumbnail_path'] : null,
            uploadedBy: isset($data['uploaded_by']) && is_scalar($data['uploaded_by']) ? (string) $data['uploaded_by'] : null,
            uploadedAt: $uploadedAt,
            meta: $rawMeta,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toStorageArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'extension' => $this->extension,
            'mime_type' => $this->mimeType,
            'size_bytes' => $this->sizeBytes,
            'disk' => $this->disk,
            'path' => $this->path,
            'scan_status' => $this->scanStatus->value,
            'thumbnail_disk' => $this->thumbnailDisk,
            'thumbnail_path' => $this->thumbnailPath,
            'uploaded_by' => $this->uploadedBy,
            'uploaded_at' => $this->uploadedAt,
            'meta' => $this->meta,
        ];
    }

    /**
     * Serialize into the wire AttachmentItem shape, omitting all server disk/path secrets.
     *
     * @return array<string, mixed>
     */
    public function toClientArray(
        ?string $thumbnailUrl = null,
        bool $canPreview = true,
        bool $canDownload = true,
        bool $canDelete = false,
        bool $includeActionUrls = false,
        ?string $previewUrl = null,
        ?string $downloadUrl = null,
    ): array {
        $payload = [
            'id' => $this->id,
            'name' => $this->name,
            'extension' => $this->extension,
            'mime_type' => $this->mimeType,
            'size_bytes' => $this->sizeBytes,
            'preview_kind' => AttachmentPreviewKind::fromMime($this->mimeType)->value,
            'thumbnail_url' => $thumbnailUrl,
            'scan_status' => $this->scanStatus->value,
            'can_preview' => $canPreview,
            'can_download' => $canDownload,
            'can_delete' => $canDelete,
            'uploaded_at' => $this->uploadedAt,
        ];

        if ($includeActionUrls) {
            if ($previewUrl !== null) {
                $payload['preview_url'] = $previewUrl;
            }

            if ($downloadUrl !== null) {
                $payload['download_url'] = $downloadUrl;
            }
        }

        $safeMeta = $this->sanitizedClientMeta();

        if ($safeMeta !== []) {
            $payload['meta'] = $safeMeta;
        }

        return $payload;
    }

    public function withScanStatus(AttachmentScanStatus $status): self
    {
        return new self(
            id: $this->id,
            name: $this->name,
            extension: $this->extension,
            mimeType: $this->mimeType,
            sizeBytes: $this->sizeBytes,
            disk: $this->disk,
            path: $this->path,
            scanStatus: $status,
            thumbnailDisk: $this->thumbnailDisk,
            thumbnailPath: $this->thumbnailPath,
            uploadedBy: $this->uploadedBy,
            uploadedAt: $this->uploadedAt,
            meta: $this->meta,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function sanitizedClientMeta(): array
    {
        $clean = [];

        foreach ($this->meta as $key => $value) {
            $strKey = (string) $key;

            if (in_array(strtolower($strKey), self::RESERVED_INTERNAL_META_KEYS, true)) {
                continue;
            }

            $clean[$strKey] = $value;
        }

        return $clean;
    }

    private static function extractExtensionFromName(string $name): ?string
    {
        $ext = pathinfo($name, PATHINFO_EXTENSION);

        if (! is_string($ext) || trim($ext) === '') {
            return null;
        }

        return strtolower(trim($ext));
    }

    private static function normalizeTimestamp(mixed $value): ?string
    {
        if ($value instanceof CarbonInterface) {
            return $value->toIso8601ZuluString();
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format(DateTimeInterface::ATOM);
        }

        if (is_string($value) && trim($value) !== '') {
            return trim($value);
        }

        return null;
    }
}
