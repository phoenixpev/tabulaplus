<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Pluggable export format driver streaming to HTTP or writing to a local temp path.
 */
interface ExportDriver
{
    public function format(): string;

    public function extension(): string;

    public function mimeType(): string;

    /**
     * Stream directly to an HTTP response (sync mode).
     *
     * @param  list<string>  $headers
     * @param  iterable<list<scalar|null>>  $rows
     */
    public function stream(string $filename, array $headers, iterable $rows): StreamedResponse;

    /**
     * Write export output to a local temp file path (queued mode).
     *
     * @param  list<string>  $headers
     * @param  iterable<list<scalar|null>>  $rows
     */
    public function writeToFile(string $localPath, array $headers, iterable $rows): void;
}
