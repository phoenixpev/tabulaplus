<?php

declare(strict_types=1);

namespace Tabula\FrozenSnapshots\Storage;

use Carbon\CarbonImmutable;
use RuntimeException;
use Tabula\Contracts\FrozenSnapshotBlobStorage;

/**
 * In-memory stream blob storage for zero-IO offline tests with tamper simulation helpers.
 */
final class ArrayFrozenSnapshotBlobStorage implements FrozenSnapshotBlobStorage
{
    /** @var array<string, string> */
    private array $blobs = [];

    /** @var array<string, array<string, mixed>> */
    private array $lastOptions = [];

    public function reset(): void
    {
        $this->blobs = [];
        $this->lastOptions = [];
    }

    public function writeStream(
        string $path,
        mixed $stream,
        ?CarbonImmutable $lockedUntil = null,
        array $options = [],
    ): void {
        if (! is_resource($stream)) {
            throw new RuntimeException('Array blob storage requires a valid stream resource.');
        }

        rewind($stream);
        $contents = stream_get_contents($stream);
        $this->blobs[$path] = $contents !== false ? $contents : '';
        $this->lastOptions[$path] = [
            'locked_until' => $lockedUntil,
            'options' => $options,
        ];
    }

    public function readStream(string $path): mixed
    {
        if (! array_key_exists($path, $this->blobs)) {
            return null;
        }

        $stream = fopen('php://temp', 'w+b');

        if ($stream === false) {
            throw new RuntimeException('Unable to open temporary memory stream.');
        }

        fwrite($stream, $this->blobs[$path]);
        rewind($stream);

        return $stream;
    }

    public function exists(string $path): bool
    {
        return array_key_exists($path, $this->blobs);
    }

    public function size(string $path): ?int
    {
        return array_key_exists($path, $this->blobs) ? strlen($this->blobs[$path]) : null;
    }

    public function delete(string $path): bool
    {
        if (! array_key_exists($path, $this->blobs)) {
            return false;
        }

        unset($this->blobs[$path], $this->lastOptions[$path]);

        return true;
    }

    /**
     * Overwrite stored bytes (or flip one byte when $bytes is null) to simulate storage tampering in tests.
     */
    public function corruptBlob(string $path, ?string $bytes = null): void
    {
        if ($bytes !== null) {
            $this->blobs[$path] = $bytes;

            return;
        }

        $existing = $this->blobs[$path] ?? '';

        if ($existing === '') {
            $this->blobs[$path] = "\x00";

            return;
        }

        $pos = intdiv(strlen($existing), 2);
        $flipped = chr(ord($existing[$pos]) ^ 0xFF);
        $this->blobs[$path] = substr_replace($existing, $flipped, $pos, 1);
    }

    public function getRawBytes(string $path): ?string
    {
        return $this->blobs[$path] ?? null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getLastWriteOptions(string $path): ?array
    {
        return $this->lastOptions[$path] ?? null;
    }
}
