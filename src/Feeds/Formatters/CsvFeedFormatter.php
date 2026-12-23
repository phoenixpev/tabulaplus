<?php

declare(strict_types=1);

namespace Tabula\Feeds\Formatters;

use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tabula\Exports\Drivers\CsvExportDriver;
use Tabula\Exports\ExportRunner;

/**
 * Formula-neutralized streaming CSV formatter for live read-only data feeds.
 */
final class CsvFeedFormatter
{
    public const MIME_TYPE = 'text/csv; charset=UTF-8';

    /**
     * @param  list<string>  $headers
     * @param  iterable<list<scalar|null>>  $rows
     */
    public function format(
        array $headers,
        iterable $rows,
        int $maxRows = 1000,
        bool $includeBom = true,
        bool $sanitizeFormulas = true,
        string $delimiter = ',',
        string $enclosure = '"',
    ): string {
        $stream = fopen('php://temp', 'wb+');

        if ($stream === false) {
            throw new RuntimeException('Unable to open temporary stream for CSV feed.');
        }

        try {
            $this->writeToStream($stream, $headers, $rows, $maxRows, $includeBom, $sanitizeFormulas, $delimiter, $enclosure);
            rewind($stream);
            $content = stream_get_contents($stream);

            return is_string($content) ? $content : '';
        } finally {
            fclose($stream);
        }
    }

    /**
     * @param  list<string>  $headers
     * @param  iterable<list<scalar|null>>  $rows
     * @param  array<string, string>  $extraHeaders
     */
    public function stream(
        array $headers,
        iterable $rows,
        string $filename,
        int $maxRows = 1000,
        bool $includeBom = true,
        bool $sanitizeFormulas = true,
        string $delimiter = ',',
        string $enclosure = '"',
        array $extraHeaders = [],
    ): StreamedResponse {
        $safeFilename = ExportRunner::normalizeFilename($filename, 'csv');

        $responseHeaders = array_merge([
            'Content-Type' => self::MIME_TYPE,
            'Content-Disposition' => "inline; filename=\"{$safeFilename}\"",
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex, nofollow',
            'Referrer-Policy' => 'no-referrer',
        ], $extraHeaders);

        return new StreamedResponse(function () use (
            $headers,
            $rows,
            $maxRows,
            $includeBom,
            $sanitizeFormulas,
            $delimiter,
            $enclosure,
        ): void {
            $stream = fopen('php://output', 'wb');

            if ($stream === false) {
                throw new RuntimeException('Unable to open php://output stream for CSV feed.');
            }

            try {
                $this->writeToStream($stream, $headers, $rows, $maxRows, $includeBom, $sanitizeFormulas, $delimiter, $enclosure);
            } finally {
                fclose($stream);
            }
        }, 200, $responseHeaders);
    }

    /**
     * @param  resource  $stream
     * @param  list<string>  $headers
     * @param  iterable<list<scalar|null>>  $rows
     */
    public function writeToStream(
        $stream,
        array $headers,
        iterable $rows,
        int $maxRows = 1000,
        bool $includeBom = true,
        bool $sanitizeFormulas = true,
        string $delimiter = ',',
        string $enclosure = '"',
    ): int {
        if ($includeBom) {
            fwrite($stream, "\xEF\xBB\xBF");
        }

        $this->writeRow($stream, $headers, $sanitizeFormulas, $delimiter, $enclosure);

        $limit = max(0, $maxRows);
        $count = 0;

        foreach ($rows as $row) {
            if ($count >= $limit) {
                break;
            }

            $this->writeRow($stream, $row, $sanitizeFormulas, $delimiter, $enclosure);
            $count++;
        }

        return $count;
    }

    /**
     * @param  resource  $stream
     * @param  iterable<mixed>  $row
     */
    private function writeRow($stream, iterable $row, bool $sanitizeFormulas, string $delimiter, string $enclosure): void
    {
        $formatted = [];

        foreach ($row as $cell) {
            $formatted[] = $this->formatCell($cell, $sanitizeFormulas);
        }

        fputcsv($stream, $formatted, $delimiter, $enclosure, '');
    }

    private function formatCell(mixed $value, bool $sanitizeFormulas): string|int|float
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_int($value) || is_float($value)) {
            return $value;
        }

        $str = is_scalar($value) ? (string) $value : json_encode($value, JSON_THROW_ON_ERROR);

        return $sanitizeFormulas ? CsvExportDriver::sanitizeFormula($str) : $str;
    }
}
