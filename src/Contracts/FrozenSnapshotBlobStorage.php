<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Carbon\CarbonImmutable;

/**
 * Pluggable streamed binary blob storage contract for frozen NDJSON snapshot archives.
 */
interface FrozenSnapshotBlobStorage
{
    /**
     * Persist a frozen NDJSON (raw or gzipped) stream to storage.
     *
     * @param  resource  $stream
     * @param  array<string, mixed>  $options
     */
    public function writeStream(
        string $path,
        mixed $stream,
        ?CarbonImmutable $lockedUntil = null,
        array $options = [],
    ): void;

    /**
     * Open a readable PHP stream resource for the stored blob.
     *
     * @return resource|null
     */
    public function readStream(string $path): mixed;

    public function exists(string $path): bool;

    public function size(string $path): ?int;

    public function delete(string $path): bool;
}
