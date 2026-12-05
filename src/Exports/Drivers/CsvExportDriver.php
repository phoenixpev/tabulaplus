<?php

declare(strict_types=1);

namespace Tabula\Exports\Drivers;

use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tabula\Contracts\ExportDriver;

/**
 * Zero-dependency streaming CSV export driver with UTF-8 BOM, PHP 8.4-safe fputcsv(), formula neutralization, metadata headers, and watermark support.
 */
final class CsvExportDriver implements ExportDriver
{
    /** @var list<list<scalar|null>> */
    private array $metadataHeader = [];

    private ?string $watermark = null;

    public function __construct(
        private string $delimiter = ',',
        private string $enclosure = '"',
        private bool $includeBom = true,
        private bool $sanitizeFormulas = true,
    ) {}

    /**
     * @param  array<string, mixed>  $options
     */
    public function withOptions(array $options): static
    {
        $clone = clone $this;

        if (isset($options['delimiter']) && is_string($options['delimiter']) && $options['delimiter'] !== '') {
            $clone->delimiter = $options['delimiter'];
        }

        if (isset($options['enclosure']) && is_string($options['enclosure']) && $options['enclosure'] !== '') {
            $clone->enclosure = $options['enclosure'];
        }

        if (array_key_exists('include_bom', $options)) {
            $clone->includeBom = (bool) $options['include_bom'];
        }

        if (array_key_exists('sanitize_formulas', $options)) {
            $clone->sanitizeFormulas = (bool) $options['sanitize_formulas'];
        }

        if (isset($options['metadata_header']) && is_array($options['metadata_header'])) {
            $rows = [];

            foreach ($options['metadata_header'] as $row) {
                if (is_array($row)) {
                    $rows[] = array_values($row);
                }
            }

            $clone->metadataHeader = $rows;
        }

        if (array_key_exists('watermark', $options)) {
            $clone->watermark = is_string($options['watermark']) && $options['watermark'] !== ''
                ? $options['watermark']
                : null;
        }

        return $clone;
    }

    public function format(): string
    {
        return 'csv';
    }

    public function extension(): string
    {
        return 'csv';
    }

    public function mimeType(): string
    {
        return 'text/csv; charset=UTF-8';
    }

    public function stream(string $filename, array $headers, iterable $rows): StreamedResponse
    {
        $downloadName = $this->normalizeFilename($filename);

        return new StreamedResponse(function () use ($headers, $rows): void {
            $stream = fopen('php://output', 'wb');

            if ($stream === false) {
                throw new RuntimeException('Unable to open php://output stream for CSV export.');
            }

            try {
                $this->writeToStream($stream, $headers, $rows);
            } finally {
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => $this->mimeType(),
            'Content-Disposition' => "attachment; filename=\"{$downloadName}\"",
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ]);
    }

    public function writeToFile(string $localPath, array $headers, iterable $rows): void
    {
        $directory = dirname($localPath);

        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException("Unable to create export directory [{$directory}].");
        }

        $stream = fopen($localPath, 'wb');

        if ($stream === false) {
            throw new RuntimeException("Unable to open [{$localPath}] for CSV export.");
        }

        try {
            $this->writeToStream($stream, $headers, $rows);
        } finally {
            fclose($stream);
        }
    }

    /**
     * @param  resource  $stream
     * @param  list<string>  $headers
     * @param  iterable<list<scalar|null>>  $rows
     */
    private function writeToStream($stream, array $headers, iterable $rows): void
    {
        if ($this->includeBom) {
            fwrite($stream, "\xEF\xBB\xBF");
        }

        if ($this->metadataHeader !== []) {
            foreach ($this->metadataHeader as $metaRow) {
                $this->writeCsvRow($stream, $metaRow);
            }

            $this->writeCsvRow($stream, []);
        }

        $this->writeCsvRow($stream, $headers);

        foreach ($rows as $row) {
            $this->writeCsvRow($stream, $row);
        }

        if ($this->watermark !== null) {
            $this->writeCsvRow($stream, []);
            $this->writeCsvRow($stream, [$this->watermark]);
        }
    }

    /**
     * @param  resource  $stream
     * @param  list<mixed>  $row
     */
    private function writeCsvRow($stream, array $row): void
    {
        $formatted = [];

        foreach ($row as $cell) {
            $formatted[] = $this->formatCell($cell);
        }

        fputcsv($stream, $formatted, $this->delimiter, $this->enclosure, '');
    }

    public static function sanitizeFormula(string $value): string
    {
        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$value;
        }

        return $value;
    }

    private function formatCell(mixed $value): string|int|float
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

        return $this->sanitizeFormulas ? self::sanitizeFormula($str) : $str;
    }

    private function normalizeFilename(string $filename): string
    {
        $sanitized = str_replace(['"', "\r", "\n", '/', '\\'], '-', trim($filename));

        if ($sanitized === '') {
            $sanitized = 'export';
        }

        return str_ends_with(strtolower($sanitized), '.csv') ? $sanitized : "{$sanitized}.csv";
    }
}
