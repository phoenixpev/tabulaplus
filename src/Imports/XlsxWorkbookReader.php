<?php

declare(strict_types=1);

namespace Tabula\Imports;

use DateTimeInterface;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use OpenSpout\Reader\XLSX\Reader;
use Tabula\Enums\XlsxMultiSelectMode;
use Tabula\Exceptions\MissingExportDependencyException;
use Tabula\Exports\XlsxChildSheet;
use Tabula\Exports\XlsxMatrixConfig;
use Tabula\Support\ContainerConfig;
use ZipArchive;

/**
 * Zip-bomb-guarded multi-sheet XLSX reader extracting Sheet 1 plus Rel_* and Matrix_* companion sheets while skipping Ref_* lookups.
 *
 * @internal
 */
final class XlsxWorkbookReader
{
    private const int HARD_MAX_SHEETS = 50;

    private const int HARD_MAX_CHILD_ROWS = 500000;

    private const int HARD_MAX_MATRIX_CELLS = 2000000;

    private const int RATIO_CHECK_MIN_UNCOMPRESSED_BYTES = 1048576;

    private const float MAX_COMPRESSION_RATIO = 100.0;

    /**
     * Validate zip archive structural limits before invoking OpenSpout XML streaming.
     */
    public function validateArchiveIntegrity(string $filePath): void
    {
        if (! class_exists(ZipArchive::class)) {
            throw MissingExportDependencyException::forXlsx();
        }

        $zip = new ZipArchive;

        if ($zip->open($filePath) !== true) {
            throw ValidationException::withMessages([
                'file' => ['The uploaded XLSX file is not a valid archive.'],
            ]);
        }

        $maxSheets = min(self::HARD_MAX_SHEETS, ContainerConfig::int('tabula.imports.xlsx.max_sheets', 20, 1));
        $maxUncompressedBytes = ContainerConfig::int('tabula.imports.xlsx.max_uncompressed_xml_bytes', 52428800, 1024);
        $worksheetCount = 0;
        $totalXmlBytes = 0;

        try {
            $numFiles = $zip->numFiles;

            for ($i = 0; $i < $numFiles; $i++) {
                $stat = $zip->statIndex($i);

                if (! is_array($stat)) {
                    continue;
                }

                $name = (string) ($stat['name'] ?? '');
                $size = max(0, (int) ($stat['size'] ?? 0));
                $compSize = max(0, (int) ($stat['comp_size'] ?? 0));

                if (
                    $size > self::RATIO_CHECK_MIN_UNCOMPRESSED_BYTES
                    && ($compSize === 0 || ($size / $compSize) > self::MAX_COMPRESSION_RATIO)
                ) {
                    throw ValidationException::withMessages([
                        'file' => ['The uploaded XLSX file failed compression ratio security verification.'],
                    ]);
                }

                if (preg_match('/\.(xml|rels)$/i', $name) === 1) {
                    $totalXmlBytes += $size;

                    if ($size > $maxUncompressedBytes || $totalXmlBytes > $maxUncompressedBytes) {
                        throw ValidationException::withMessages([
                            'file' => ['The uploaded XLSX workbook exceeds the maximum uncompressed XML limit.'],
                        ]);
                    }
                }

                if (preg_match('#^xl/worksheets/[^/]+\.xml$#i', $name) === 1) {
                    $worksheetCount++;

                    if ($worksheetCount > $maxSheets) {
                        throw ValidationException::withMessages([
                            'file' => ["XLSX worksheet count ({$worksheetCount}) exceeds maximum allowed ({$maxSheets})."],
                        ]);
                    }
                }
            }
        } finally {
            $zip->close();
        }
    }

    /**
     * Parse Sheet 1 plus configured Rel_* and Matrix_* companion worksheets from an uploaded XLSX file.
     *
     * @param  array<string, string>|null  $sheetMappings  sheet_name => child/matrix key
     * @return array{
     *     headers: list<string>,
     *     rows: list<array<string, mixed>>,
     *     primary_sheet_name: string,
     *     companion_sheets: array<string, mixed>,
     *     detected_sheets: list<array{
     *         name: string,
     *         role: string,
     *         target_key: string|null,
     *         total_rows: int,
     *         valid_rows: int,
     *         invalid_rows: int,
     *     }>,
     *     detected_encoding: string,
     *     detected_delimiter: string,
     * }
     */
    public function read(
        UploadedFile|string $file,
        ImportConfig $importConfig,
        Request $request,
        ?array $sheetMappings = null,
        bool $captureUnmappedSheets = false,
    ): array {
        if (! class_exists(Reader::class)) {
            throw MissingExportDependencyException::forXlsx();
        }

        $path = $file instanceof UploadedFile ? $file->getRealPath() : $file;

        if (! is_string($path) || $path === '' || ! is_file($path)) {
            throw ValidationException::withMessages([
                'file' => ['Unable to read uploaded XLSX file.'],
            ]);
        }

        $this->validateArchiveIntegrity($path);

        $maxSheets = min(self::HARD_MAX_SHEETS, ContainerConfig::int('tabula.imports.xlsx.max_sheets', 20, 1));
        $maxChildRows = min(self::HARD_MAX_CHILD_ROWS, ContainerConfig::int('tabula.imports.xlsx.max_child_rows', 100000, 1));
        $maxMatrixCells = min(self::HARD_MAX_MATRIX_CELLS, ContainerConfig::int('tabula.imports.xlsx.max_matrix_cells', 500000, 1));

        $childSheetsByKey = [];
        $childSheetsByName = [];

        foreach ($importConfig->resolveChildSheets($request) as $childSheet) {
            $childSheetsByKey[$childSheet->getKey()] = $childSheet;
            $childSheetsByName[mb_strtolower($childSheet->getSheetName(), 'UTF-8')] = $childSheet;
            $fallbackRelName = mb_strtolower(XlsxChildSheet::sanitizeSheetName('Rel_'.Str::studly($childSheet->getKey())), 'UTF-8');
            $childSheetsByName[$fallbackRelName] ??= $childSheet;
        }

        $matrixByKey = [];
        $matrixByName = [];

        foreach ($importConfig->getMatrixConfigs() as $matrixConfig) {
            $matrixByKey[$matrixConfig->columnKey] = $matrixConfig;
            $matrixByName[mb_strtolower($matrixConfig->sheetName, 'UTF-8')] = $matrixConfig;
            $fallbackMatrixName = mb_strtolower(XlsxMatrixConfig::sanitizeSheetName('Matrix_'.Str::studly($matrixConfig->columnKey)), 'UTF-8');
            $matrixByName[$fallbackMatrixName] ??= $matrixConfig;
        }

        if ($sheetMappings !== null) {
            foreach ($sheetMappings as $mappedSheetName => $targetKey) {
                $normSheet = mb_strtolower(trim((string) $mappedSheetName), 'UTF-8');

                if ($normSheet === '') {
                    continue;
                }

                if (isset($childSheetsByKey[$targetKey])) {
                    $childSheetsByName[$normSheet] = $childSheetsByKey[$targetKey];
                } elseif (isset($matrixByKey[$targetKey])) {
                    $matrixByName[$normSheet] = $matrixByKey[$targetKey];
                }
            }
        }

        $readerClass = Reader::class;
        $reader = new $readerClass;
        $reader->open($path);

        $primaryHeaders = [];
        $primaryRows = [];
        $primarySheetName = 'Sheet1';
        /** @var array<string, array{sheet_name: string, key: string, headers: list<string>, rows: list<array{row_number: int, raw: array<string, mixed>}>}> $childData */
        $childData = [];
        /** @var array<string, array{sheet_name: string, column_key: string, headers: list<string>, rows: list<array{row_number: int, raw: array<string, mixed>}>}> $matrixData */
        $matrixData = [];
        /** @var array<string, array{sheet_name: string, headers: list<string>, rows: list<array{row_number: int, raw: array<string, mixed>}>}> $unmappedData */
        $unmappedData = [];
        $detectedSheets = [];
        $totalChildRows = 0;
        $totalMatrixCells = 0;
        $sheetNumber = 0;

        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                $sheetNumber++;

                if ($sheetNumber > $maxSheets) {
                    throw ValidationException::withMessages([
                        'file' => ["XLSX worksheet count ({$sheetNumber}) exceeds maximum allowed ({$maxSheets})."],
                    ]);
                }

                $sheetName = trim((string) $sheet->getName());

                if ($sheetName === '') {
                    $sheetName = "Sheet{$sheetNumber}";
                }

                $normalizedName = mb_strtolower($sheetName, 'UTF-8');

                if ($sheetNumber === 1) {
                    $primarySheetName = $sheetName;

                    foreach ($sheet->getRowIterator() as $rowIndex => $row) {
                        $cells = $row->toArray();

                        if ($rowIndex === 1) {
                            $primaryHeaders = array_values(array_map(
                                static fn (mixed $h): string => trim(self::stringifyCell($h)),
                                $cells,
                            ));

                            continue;
                        }

                        [$assoc, $hasValue] = $this->extractRowAssoc($primaryHeaders, $cells);

                        if ($hasValue) {
                            $primaryRows[] = $assoc;
                        }
                    }

                    $detectedSheets[] = [
                        'name' => $sheetName,
                        'role' => 'primary',
                        'target_key' => null,
                        'total_rows' => count($primaryRows),
                        'valid_rows' => count($primaryRows),
                        'invalid_rows' => 0,
                    ];

                    continue;
                }

                if (str_starts_with($normalizedName, 'ref_')) {
                    $detectedSheets[] = [
                        'name' => $sheetName,
                        'role' => 'lookup',
                        'target_key' => null,
                        'total_rows' => 0,
                        'valid_rows' => 0,
                        'invalid_rows' => 0,
                    ];

                    continue;
                }

                if (isset($childSheetsByName[$normalizedName])) {
                    $childSheet = $childSheetsByName[$normalizedName];
                    $sheetKey = $childSheet->getKey();
                    $sheetHeaders = [];
                    $sheetRows = [];

                    foreach ($sheet->getRowIterator() as $rowIndex => $row) {
                        $cells = $row->toArray();

                        if ($rowIndex === 1) {
                            $sheetHeaders = array_values(array_map(
                                static fn (mixed $h): string => trim(self::stringifyCell($h)),
                                $cells,
                            ));

                            continue;
                        }

                        [$assoc, $hasValue] = $this->extractRowAssoc($sheetHeaders, $cells);

                        if (! $hasValue) {
                            continue;
                        }

                        $totalChildRows++;

                        if ($totalChildRows > $maxChildRows) {
                            throw ValidationException::withMessages([
                                'file' => ["Companion child sheet row count exceeds maximum allowed ({$maxChildRows})."],
                            ]);
                        }

                        $sheetRows[] = [
                            'row_number' => (int) $rowIndex,
                            'raw' => $assoc,
                        ];
                    }

                    $childData[$sheetKey] = [
                        'sheet_name' => $sheetName,
                        'key' => $sheetKey,
                        'headers' => $sheetHeaders,
                        'rows' => $sheetRows,
                    ];

                    $detectedSheets[] = [
                        'name' => $sheetName,
                        'role' => 'child',
                        'target_key' => $sheetKey,
                        'total_rows' => count($sheetRows),
                        'valid_rows' => count($sheetRows),
                        'invalid_rows' => 0,
                    ];

                    continue;
                }

                if (isset($matrixByName[$normalizedName])) {
                    $matrixConfig = $matrixByName[$normalizedName];
                    $colKey = $matrixConfig->columnKey;
                    $sheetHeaders = [];
                    $sheetRows = [];
                    $optionColCount = 0;

                    foreach ($sheet->getRowIterator() as $rowIndex => $row) {
                        $cells = $row->toArray();

                        if ($rowIndex === 1) {
                            $sheetHeaders = array_values(array_map(
                                static fn (mixed $h): string => trim(self::stringifyCell($h)),
                                $cells,
                            ));
                            $nonEmptyCount = count(array_filter($sheetHeaders, static fn (string $h): bool => $h !== ''));
                            $optionColCount = ($sheetHeaders[0] ?? '') !== ''
                                ? max(0, $nonEmptyCount - 1)
                                : $nonEmptyCount;
                            $effectiveMaxOptions = $matrixConfig->resolveEffectiveMaxOptions();

                            if ($optionColCount > $effectiveMaxOptions) {
                                throw ValidationException::withMessages([
                                    'file' => ["Matrix worksheet '{$sheetName}' option count ({$optionColCount}) exceeds maximum allowed ({$effectiveMaxOptions})."],
                                ]);
                            }

                            if ($optionColCount > $maxMatrixCells || ($totalMatrixCells + $optionColCount) > $maxMatrixCells) {
                                throw ValidationException::withMessages([
                                    'file' => ["Matrix cell count exceeds maximum allowed ({$maxMatrixCells})."],
                                ]);
                            }

                            continue;
                        }

                        [$assoc, $hasValue] = $this->extractRowAssoc($sheetHeaders, $cells);

                        if (! $hasValue) {
                            continue;
                        }

                        $totalMatrixCells += max(1, $optionColCount);

                        if ($totalMatrixCells > $maxMatrixCells) {
                            throw ValidationException::withMessages([
                                'file' => ["Matrix cell count exceeds maximum allowed ({$maxMatrixCells})."],
                            ]);
                        }

                        $sheetRows[] = [
                            'row_number' => (int) $rowIndex,
                            'raw' => $assoc,
                        ];
                    }

                    $matrixData[$colKey] = [
                        'sheet_name' => $sheetName,
                        'column_key' => $colKey,
                        'headers' => $sheetHeaders,
                        'rows' => $sheetRows,
                    ];

                    $detectedSheets[] = [
                        'name' => $sheetName,
                        'role' => 'matrix',
                        'target_key' => $colKey,
                        'total_rows' => count($sheetRows),
                        'valid_rows' => count($sheetRows),
                        'invalid_rows' => 0,
                    ];

                    continue;
                }

                if ($captureUnmappedSheets && ($childSheetsByKey !== [] || $matrixByKey !== [])) {
                    $sheetHeaders = [];
                    $sheetRows = [];

                    foreach ($sheet->getRowIterator() as $rowIndex => $row) {
                        $cells = $row->toArray();

                        if ($rowIndex === 1) {
                            $sheetHeaders = array_values(array_map(
                                static fn (mixed $h): string => trim(self::stringifyCell($h)),
                                $cells,
                            ));

                            continue;
                        }

                        [$assoc, $hasValue] = $this->extractRowAssoc($sheetHeaders, $cells);

                        if (! $hasValue) {
                            continue;
                        }

                        $totalChildRows++;

                        if ($totalChildRows > $maxChildRows) {
                            throw ValidationException::withMessages([
                                'file' => ["Companion child sheet row count exceeds maximum allowed ({$maxChildRows})."],
                            ]);
                        }

                        $sheetRows[] = [
                            'row_number' => (int) $rowIndex,
                            'raw' => $assoc,
                        ];
                    }

                    $unmappedData[$sheetName] = [
                        'sheet_name' => $sheetName,
                        'headers' => $sheetHeaders,
                        'rows' => $sheetRows,
                    ];

                    $detectedSheets[] = [
                        'name' => $sheetName,
                        'role' => 'ignored',
                        'target_key' => null,
                        'total_rows' => count($sheetRows),
                        'valid_rows' => 0,
                        'invalid_rows' => 0,
                    ];

                    continue;
                }

                $detectedSheets[] = [
                    'name' => $sheetName,
                    'role' => 'ignored',
                    'target_key' => null,
                    'total_rows' => 0,
                    'valid_rows' => 0,
                    'invalid_rows' => 0,
                ];
            }
        } finally {
            $reader->close();
        }

        $companionSheets = [];

        if ($childData !== [] || $matrixData !== [] || $unmappedData !== [] || count($detectedSheets) > 1) {
            $companionSheets = [
                'primary_sheet_name' => $primarySheetName,
                'child' => $childData,
                'matrix' => $matrixData,
                'detected_sheets' => $detectedSheets,
            ];

            if ($unmappedData !== []) {
                $companionSheets['unmapped'] = $unmappedData;
            }
        }

        return [
            'headers' => $primaryHeaders,
            'rows' => $primaryRows,
            'primary_sheet_name' => $primarySheetName,
            'companion_sheets' => $companionSheets,
            'detected_sheets' => $detectedSheets,
            'detected_encoding' => 'UTF-8',
            'detected_delimiter' => 'xlsx',
        ];
    }

    /**
     * Resolve overall layout badge for preview responses, returning null for plain delimited single-sheet imports.
     *
     * @param  array<string, list<string>>  $slotMappings
     * @param  array<string, mixed>  $companionSheets
     */
    public static function resolveDetectedLayout(array $slotMappings, array $companionSheets): ?string
    {
        $hasSlots = $slotMappings !== [];
        $hasChild = isset($companionSheets['child']) && is_array($companionSheets['child']) && $companionSheets['child'] !== [];
        $hasMatrix = isset($companionSheets['matrix']) && is_array($companionSheets['matrix']) && $companionSheets['matrix'] !== [];

        $modes = [];

        if ($hasSlots) {
            $modes[] = XlsxMultiSelectMode::Slots->value;
        }

        if ($hasChild) {
            $modes[] = XlsxMultiSelectMode::ChildSheet->value;
        }

        if ($hasMatrix) {
            $modes[] = XlsxMultiSelectMode::Matrix->value;
        }

        if ($modes === []) {
            return null;
        }

        return count($modes) === 1 ? $modes[0] : 'mixed';
    }

    /**
     * @param  list<string>  $headers
     * @param  array<int, mixed>  $cells
     * @return array{0: array<string, mixed>, 1: bool}
     */
    private function extractRowAssoc(array $headers, array $cells): array
    {
        $assoc = [];
        $hasValue = false;

        foreach ($headers as $index => $header) {
            if ($header === '') {
                continue;
            }

            $val = $cells[$index] ?? '';
            $strVal = trim(self::stringifyCell($val));

            if ($strVal !== '') {
                $hasValue = true;
            }

            $assoc[$header] = $strVal;
        }

        return [$assoc, $hasValue];
    }

    private static function stringifyCell(mixed $val): string
    {
        if ($val instanceof DateTimeInterface) {
            return $val->format('Y-m-d H:i:s');
        }

        if (is_bool($val)) {
            return $val ? 'true' : 'false';
        }

        return is_scalar($val) ? (string) $val : '';
    }
}
