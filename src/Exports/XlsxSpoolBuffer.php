<?php

declare(strict_types=1);

namespace Tabula\Exports;

use Generator;
use RuntimeException;

/**
 * O(1)-memory NDJSON disk spooler for streaming primary slot expansion and companion Rel_ / Matrix_ rows.
 *
 * @internal
 */
final class XlsxSpoolBuffer
{
    private string $path;

    /** @var resource|null */
    private $writeHandle = null;

    private int $rowCount = 0;

    private bool $closed = false;

    public function __construct(?string $directory = null)
    {
        $dir = $directory ?? sys_get_temp_dir();
        $tmp = @tempnam($dir, 'tabula_spool_');

        if ($tmp === false && $directory !== null) {
            $tmp = @tempnam(sys_get_temp_dir(), 'tabula_spool_');
        }

        if ($tmp === false) {
            throw new RuntimeException('Unable to allocate temporary disk spool file for XLSX streaming.');
        }

        $this->path = $tmp;
        $handle = fopen($this->path, 'wb');

        if ($handle === false) {
            @unlink($this->path);

            throw new RuntimeException("Unable to open temporary disk spool file [{$this->path}].");
        }

        $this->writeHandle = $handle;
    }

    public function __destruct()
    {
        $this->cleanup();
    }

    /**
     * @param  list<mixed>  $row
     */
    public function append(array $row): void
    {
        if ($this->closed || ! is_resource($this->writeHandle)) {
            throw new RuntimeException('Cannot append to a closed XlsxSpoolBuffer.');
        }

        $line = json_encode($row, JSON_THROW_ON_ERROR)."\n";
        $total = strlen($line);
        $offset = 0;

        while ($offset < $total) {
            $written = fwrite($this->writeHandle, substr($line, $offset));

            if ($written === false || $written === 0) {
                throw new RuntimeException("Failed writing row to spool buffer [{$this->path}].");
            }

            $offset += $written;
        }

        $this->rowCount++;
    }

    public function count(): int
    {
        return $this->rowCount;
    }

    /**
     * @return Generator<int, list<mixed>>
     */
    public function iterate(): Generator
    {
        if ($this->closed) {
            return;
        }

        if (is_resource($this->writeHandle)) {
            fflush($this->writeHandle);
            fclose($this->writeHandle);
            $this->writeHandle = null;
        }

        if ($this->rowCount === 0 || ! is_file($this->path)) {
            return;
        }

        $readHandle = fopen($this->path, 'rb');

        if ($readHandle === false) {
            throw new RuntimeException("Unable to read temporary disk spool file [{$this->path}].");
        }

        try {
            while (($line = fgets($readHandle)) !== false) {
                $trimmed = rtrim($line, "\r\n");

                if ($trimmed === '') {
                    continue;
                }

                $decoded = json_decode($trimmed, true, 512, JSON_THROW_ON_ERROR);

                if (is_array($decoded)) {
                    yield array_values($decoded);
                }
            }
        } finally {
            fclose($readHandle);
        }
    }

    public function close(): void
    {
        $this->cleanup();
    }

    public function cleanup(): void
    {
        if (is_resource($this->writeHandle)) {
            fclose($this->writeHandle);
            $this->writeHandle = null;
        }

        if ($this->path !== '' && is_file($this->path)) {
            @unlink($this->path);
        }

        $this->closed = true;
    }
}
