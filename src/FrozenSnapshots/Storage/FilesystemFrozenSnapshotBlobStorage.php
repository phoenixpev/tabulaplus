<?php

declare(strict_types=1);

namespace Tabula\FrozenSnapshots\Storage;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tabula\Contracts\FrozenSnapshotBlobStorage;

/**
 * Laravel Filesystem blob storage supporting local disks, S3, and optional S3 Object Lock / WORM retention headers.
 */
final class FilesystemFrozenSnapshotBlobStorage implements FrozenSnapshotBlobStorage
{
    public function __construct(
        private readonly string $disk = 'local',
        private readonly bool $wormObjectLock = false,
        private readonly string $wormLockMode = 'GOVERNANCE',
    ) {}

    public function writeStream(
        string $path,
        mixed $stream,
        ?CarbonImmutable $lockedUntil = null,
        array $options = [],
    ): void {
        if (! is_resource($stream)) {
            throw new RuntimeException('Frozen snapshot blob storage requires a valid stream resource.');
        }

        rewind($stream);

        $writeOptions = $options;

        if ($this->wormObjectLock && $lockedUntil !== null) {
            $writeOptions['ObjectLockMode'] = $writeOptions['ObjectLockMode'] ?? $this->wormLockMode;
            $writeOptions['ObjectLockRetainUntilDate'] = $writeOptions['ObjectLockRetainUntilDate']
                ?? $lockedUntil->utc()->toAtomString();
        }

        $ok = $this->filesystem()->put($path, $stream, $writeOptions);

        if ($ok === false) {
            throw new RuntimeException("Failed writing frozen snapshot blob to [{$this->disk}:{$path}].");
        }
    }

    public function readStream(string $path): mixed
    {
        $fs = $this->filesystem();

        if (! $fs->exists($path)) {
            return null;
        }

        $stream = $fs->readStream($path);

        return is_resource($stream) ? $stream : null;
    }

    public function exists(string $path): bool
    {
        return $this->filesystem()->exists($path);
    }

    public function size(string $path): ?int
    {
        $fs = $this->filesystem();

        if (! $fs->exists($path)) {
            return null;
        }

        return $fs->size($path);
    }

    public function delete(string $path): bool
    {
        $fs = $this->filesystem();

        if (! $fs->exists($path)) {
            return false;
        }

        return $fs->delete($path);
    }

    private function filesystem(): Filesystem
    {
        return Storage::disk($this->disk);
    }
}
