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
use Tabula\Exports\XlsxDropdownInjector;
use Tabula\Exports\XlsxLookupSheet;

/**
 * Optional streaming OpenSpout XLSX export driver throwing MissingExportDependencyException when openspout/openspout is absent.
 */
final class OpenSpoutXlsxDriver implements ExportDriver
{
    /** @var list<list<scalar|null>> */
    private array $metadataHeader = [];

    private ?string $watermark = null;

    private ?string $password = null;

    /** @var list<XlsxLookupSheet> */
    private array $lookupSheets = [];

    /** @var list<string> */
    private array $columnKeys = [];

    private ?int $headerRowIndex = null;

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

        if (isset($options['lookup_sheets']) && is_array($options['lookup_sheets'])) {
            $sheets = [];

            foreach ($options['lookup_sheets'] as $sheet) {
                if ($sheet instanceof XlsxLookupSheet) {
                    $sheets[] = $sheet;
                }
            }

            $clone->lookupSheets = $sheets;
        }

        if (isset($options['column_keys']) && is_array($options['column_keys'])) {
            $clone->columnKeys = array_values(array_map('strval', $options['column_keys']));
        }

        if (array_key_exists('header_row_index', $options)) {
            $clone->headerRowIndex = $options['header_row_index'] !== null
                ? max(1, (int) $options['header_row_index'])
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

        $primarySheetName = $this->sanitizePrimarySheetName($this->sheetName);
        $computedHeaderRowIndex = 1;
        $dataRowCount = 0;
        $resolvedLookups = [];

        try {
            if (method_exists($writer, 'getCurrentSheet')) {
                $sheet = $writer->getCurrentSheet();

                if (method_exists($sheet, 'setName')) {
                    $sheet->setName($primarySheetName);
                }
            }

            $rowCursor = 0;

            if ($this->metadataHeader !== []) {
                foreach ($this->metadataHeader as $metaRow) {
                    $writer->addRow($rowClass::fromValues($this->formatRowValues($metaRow)));
                    $rowCursor++;
                }

                $writer->addRow($rowClass::fromValues([]));
                $rowCursor++;
            }

            $computedHeaderRowIndex = $rowCursor + 1;
            $writer->addRow($rowClass::fromValues($this->formatRowValues($headers)));

            foreach ($rows as $row) {
                $writer->addRow($rowClass::fromValues($this->formatRowValues($row)));
                $dataRowCount++;
            }

            if ($this->watermark !== null) {
                $writer->addRow($rowClass::fromValues([]));
                $writer->addRow($rowClass::fromValues($this->formatRowValues([$this->watermark])));
            }

            if ($this->lookupSheets !== []) {
                $usedSheetNames = [mb_strtolower($primarySheetName, 'UTF-8') => true];

                foreach ($this->lookupSheets as $lookup) {
                    $uniqueName = $this->deduplicateSheetName($lookup->sheetName, $usedSheetNames);
                    $usedSheetNames[mb_strtolower($uniqueName, 'UTF-8')] = true;
                    $resolvedLookup = $uniqueName !== $lookup->sheetName ? $lookup->withSheetName($uniqueName) : $lookup;
                    $resolvedLookups[] = $resolvedLookup;

                    $lookupSheet = $writer->addNewSheetAndMakeItCurrent();

                    if (method_exists($lookupSheet, 'setName')) {
                        $lookupSheet->setName($resolvedLookup->sheetName);
                    }

                    $writer->addRow($rowClass::fromValues($this->formatRowValues($resolvedLookup->headers)));

                    foreach ($resolvedLookup->rows as $lookupRow) {
                        $writer->addRow($rowClass::fromValues($this->formatRowValues($lookupRow)));
                    }
                }
            }
        } finally {
            $writer->close();
        }

        if ($resolvedLookups !== [] && $this->password === null) {
            $validations = $this->buildDropdownValidations(
                resolvedLookups: $resolvedLookups,
                headers: $headers,
                effectiveHeaderRowIndex: $this->headerRowIndex ?? $computedHeaderRowIndex,
                dataRowCount: $dataRowCount,
            );

            if ($validations !== []) {
                XlsxDropdownInjector::inject($localPath, $validations);
            }
        }
    }

    /**
     * @param  list<XlsxLookupSheet>  $resolvedLookups
     * @param  list<string>  $headers
     * @return list<array{
     *     column_index: int,
     *     first_data_row: int,
     *     last_data_row: int,
     *     lookup_sheet_name: string,
     *     lookup_last_row: int,
     *     allow_multiple: bool,
     * }>
     */
    private function buildDropdownValidations(
        array $resolvedLookups,
        array $headers,
        int $effectiveHeaderRowIndex,
        int $dataRowCount,
    ): array {
        $columnIndexMap = $this->columnKeys !== []
            ? array_flip($this->columnKeys)
            : array_flip(array_values($headers));

        $firstDataRow = $effectiveHeaderRowIndex + 1;
        $validations = [];

        foreach ($resolvedLookups as $lookup) {
            if (! isset($columnIndexMap[$lookup->columnKey])) {
                continue;
            }

            if ($lookup->rows === []) {
                continue;
            }

            $lookupLastRow = 1 + count($lookup->rows);
            $lastDataRow = max(
                $firstDataRow + $lookup->maxValidationRows - 1,
                $firstDataRow + max(0, $dataRowCount - 1),
            );

            $validations[] = [
                'column_index' => (int) $columnIndexMap[$lookup->columnKey],
                'first_data_row' => $firstDataRow,
                'last_data_row' => $lastDataRow,
                'lookup_sheet_name' => $lookup->sheetName,
                'lookup_last_row' => $lookupLastRow,
                'allow_multiple' => $lookup->allowMultiple,
            ];
        }

        return $validations;
    }

    private function sanitizePrimarySheetName(string $sheetName): string
    {
        $cleaned = str_replace(['[', ']', ':', '*', '?', '/', '\\'], '', $sheetName);
        $cleaned = trim($cleaned, " \t\n\r\0\x0B'");

        if ($cleaned === '' || strcasecmp($cleaned, 'History') === 0) {
            $cleaned = 'Data';
        }

        $truncated = mb_substr($cleaned, 0, 31, 'UTF-8');
        $truncated = rtrim($truncated, " \t\n\r\0\x0B'");

        return $truncated !== '' ? $truncated : 'Data';
    }

    /**
     * @param  array<string, true>  $usedNames
     */
    private function deduplicateSheetName(string $sheetName, array $usedNames): string
    {
        $candidate = $sheetName;

        if (! isset($usedNames[mb_strtolower($candidate, 'UTF-8')])) {
            return $candidate;
        }

        $counter = 2;

        do {
            $suffix = '_'.$counter;
            $base = mb_substr($sheetName, 0, max(1, 31 - strlen($suffix)), 'UTF-8');
            $candidate = XlsxLookupSheet::sanitizeSheetName($base.$suffix);
            $counter++;
        } while (isset($usedNames[mb_strtolower($candidate, 'UTF-8')]));

        return $candidate;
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
