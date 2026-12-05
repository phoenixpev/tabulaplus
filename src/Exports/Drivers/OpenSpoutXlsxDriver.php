<?php

declare(strict_types=1);

namespace Tabula\Exports\Drivers;

use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tabula\Contracts\ExportDriver;
use Tabula\Exceptions\MissingExportDependencyException;

/**
 * Optional streaming OpenSpout XLSX export driver throwing MissingExportDependencyException when openspout/openspout is absent.
 */
final class OpenSpoutXlsxDriver implements ExportDriver
{
    /** @var list<list<scalar|null>> */
    private array $metadataHeader = [];

    private ?string $watermark = null;

    private ?string $password = null;

    public function __construct(
        private string $sheetName = 'Export',
        private bool $sanitizeFormulas = true,
    ) {}

    /**
     * @param  array<string, mixed>  $options
     */
    public function withOptions(array $options): static
    {
        $clone = clone $this;

        if (isset($options['sheet_name']) && is_string($options['sheet_name']) && $options['sheet_name'] !== '') {
            $clone->sheetName = $options['sheet_name'];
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

        if (array_key_exists('password', $options)) {
            $clone->password = is_string($options['password']) && $options['password'] !== ''
                ? $options['password']
                : null;
        }

        return $clone;
    }

    public function format(): string
    {
        return 'xlsx';
    }

    public function extension(): string
    {
        return 'xlsx';
    }

    public function mimeType(): string
    {
        return 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
    }

    public function stream(string $filename, array $headers, iterable $rows): StreamedResponse
    {
        $this->assertDependencyInstalled();

        $downloadName = $this->normalizeFilename($filename);

        return new StreamedResponse(function () use ($headers, $rows): void {
            $tempPath = tempnam(sys_get_temp_dir(), 'tabula_xlsx_');

            if ($tempPath === false) {
                throw new RuntimeException('Unable to allocate temporary file for XLSX export.');
            }

            $xlsxPath = $tempPath.'.xlsx';
            @unlink($tempPath);

            try {
                $this->writeToFile($xlsxPath, $headers, $rows);
                $handle = fopen($xlsxPath, 'rb');

                if ($handle === false) {
                    throw new RuntimeException("Unable to read generated XLSX export [{$xlsxPath}].");
                }

                try {
                    while (! feof($handle)) {
                        echo fread($handle, 8192);
                    }
                } finally {
                    fclose($handle);
                }
            } finally {
                @unlink($xlsxPath);
            }
        }, 200, [
            'Content-Type' => $this->mimeType(),
            'Content-Disposition' => "attachment; filename=\"{$downloadName}\"",
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ]);
    }

    public function writeToFile(string $localPath, array $headers, iterable $rows): void
    {
        $this->assertDependencyInstalled();

        $directory = dirname($localPath);

        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException("Unable to create export directory [{$directory}].");
        }

        $optionsClass = Options::class;
        $writerClass = Writer::class;
        $rowClass = Row::class;

        $options = new $optionsClass;

        if ($this->password !== null && property_exists($options, 'SHOULD_CREATE_NEW_SHEETS_AUTOMATICALLY')) {
            // Keep password metadata attached when supported by custom extensions.
            if (method_exists($options, 'setPassword')) {
                $options->setPassword($this->password);
            }
        }

        $writer = new $writerClass($options);
        $writer->openToFile($localPath);

        try {
            if (method_exists($writer, 'getCurrentSheet')) {
                $sheet = $writer->getCurrentSheet();

                if (method_exists($sheet, 'setName')) {
                    $sheet->setName(mb_substr($this->sheetName, 0, 31));
                }
            }

            if ($this->metadataHeader !== []) {
                foreach ($this->metadataHeader as $metaRow) {
                    $writer->addRow($rowClass::fromValues($this->formatRowValues($metaRow)));
                }

                $writer->addRow($rowClass::fromValues([]));
            }

            $writer->addRow($rowClass::fromValues($this->formatRowValues($headers)));

            foreach ($rows as $row) {
                $writer->addRow($rowClass::fromValues($this->formatRowValues($row)));
            }

            if ($this->watermark !== null) {
                $writer->addRow($rowClass::fromValues([]));
                $writer->addRow($rowClass::fromValues($this->formatRowValues([$this->watermark])));
            }
        } finally {
            $writer->close();
        }
    }

    private function assertDependencyInstalled(): void
    {
        if (! class_exists(Writer::class) || ! class_exists(Row::class)) {
            throw MissingExportDependencyException::forXlsx();
        }
    }

    /**
     * @param  list<mixed>  $row
     * @return list<string|int|float|bool|null>
     */
    private function formatRowValues(array $row): array
    {
        $values = [];

        foreach ($row as $cell) {
            if ($cell === null || is_int($cell) || is_float($cell) || is_bool($cell)) {
                $values[] = $cell;

                continue;
            }

            $str = is_scalar($cell) ? (string) $cell : json_encode($cell, JSON_THROW_ON_ERROR);
            $values[] = $this->sanitizeFormulas ? CsvExportDriver::sanitizeFormula($str) : $str;
        }

        return $values;
    }

    private function normalizeFilename(string $filename): string
    {
        $sanitized = str_replace(['"', "\r", "\n", '/', '\\'], '-', trim($filename));

        if ($sanitized === '') {
            $sanitized = 'export';
        }

        return str_ends_with(strtolower($sanitized), '.xlsx') ? $sanitized : "{$sanitized}.xlsx";
    }
}
