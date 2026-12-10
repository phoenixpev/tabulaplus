<?php

declare(strict_types=1);

namespace Tabula\Imports\Ingestion;

use Carbon\CarbonImmutable;

/**
 * Immutable metadata descriptor for a pending drop-in ingestion file inside an inbox prefix.
 */
final readonly class IngestionFileDescriptor
{
    public function __construct(
        public string $path,
        public string $filename,
        public int $sizeBytes,
        public CarbonImmutable $lastModifiedAt,
        public string $disk,
    ) {}

    /**
     * @return array{path: string, filename: string, size_bytes: int, last_modified_at: string, disk: string}
     */
    public function toArray(): array
    {
        return [
            'path' => $this->path,
            'filename' => $this->filename,
            'size_bytes' => $this->sizeBytes,
            'last_modified_at' => $this->lastModifiedAt->toIso8601ZuluString(),
            'disk' => $this->disk,
        ];
    }
}
