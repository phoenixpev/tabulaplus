<?php

declare(strict_types=1);

namespace Tabula\Imports;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tabula\AbstractTable;
use Tabula\Exports\Drivers\CsvExportDriver;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\ActorResolver;
use Tabula\Support\ContainerConfig;
use Tabula\TableConfig;
use Throwable;

/**
 * Validates uploaded CSV/XLSX import files, detects encoding and delimiters, auto-maps headers, validates rows, and writes preview/error artifacts.
 */
final class ImportPreviewService
{
    private const array CSV_MIME_TYPES = [
        'text/csv',
        'text/plain',
        'application/csv',
        'application/x-csv',
        'text/comma-separated-values',
        'application/vnd.ms-excel',
        'application/octet-stream',
    ];

    private const array XLSX_MIME_TYPES = [
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/zip',
        'application/octet-stream',
    ];

    public function __construct(
        private readonly ActorResolver $actorResolver = new ActorResolver,
        private readonly ?TableRouteRegistry $routeRegistry = null,
        private readonly ImportRelationResolver $relationResolver = new ImportRelationResolver,
        private readonly XlsxWorkbookReader $workbookReader = new XlsxWorkbookReader,
        private readonly ImportSlotCoalescer $slotCoalescer = new ImportSlotCoalescer,
        private readonly ImportChildSheetResolver $childSheetResolver = new ImportChildSheetResolver,
    ) {}

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, string>|null  $requestedMapping
     * @param  array<string, list<string>>|null  $requestedSlotMappings
     * @return array<string, mixed>
     */
    public function preview(
        AbstractTable $table,
        TableConfig $config,
        ImportConfig $importConfig,
        UploadedFile $file,
        Request $request,
        ?array $requestedMapping = null,
        bool $precognitionOnly = false,
        ?array $requestedSlotMappings = null,
    ): array {
        $extension = $this->validateUploadedFile($file, $importConfig);
        $companionSheets = [];
        $detectedSheets = [];
        $primarySheetName = null;

        if ($extension === 'xlsx') {
            $parsed = $this->workbookReader->read($file, $importConfig, $request);
            $headers = $parsed['headers'];
            $rawRows = $parsed['rows'];
            $detectedEncoding = $parsed['detected_encoding'];
            $detectedDelimiter = $parsed['detected_delimiter'];
            $companionSheets = $parsed['companion_sheets'];
            $detectedSheets = $parsed['detected_sheets'];
            $primarySheetName = $parsed['primary_sheet_name'];
        } else {
            [$headers, $rawRows, $detectedEncoding, $detectedDelimiter] = $this->parseCsv($file, $importConfig->shouldDetectEncodingAndDelimiter());
        }

        if ($headers === []) {
            throw ValidationException::withMessages([
                'file' => ['The uploaded file does not contain a header row.'],
            ]);
        }

        $totalRows = count($rawRows);

        if ($totalRows > $importConfig->getMaxRows()) {
            throw ValidationException::withMessages([
                'file' => ["Import row count ({$totalRows}) exceeds maximum allowed ({$importConfig->getMaxRows()})."],
            ]);
        }

        $detectedSlotMappings = $this->slotCoalescer->detectSlotMappings($importConfig, $headers, $requestedSlotMappings);
        $detectedMapping = $this->resolveMapping($importConfig, $headers, $requestedMapping, $detectedSlotMappings);
        $detectedLayout = XlsxWorkbookReader::resolveDetectedLayout($detectedSlotMappings, $companionSheets);

        if ($precognitionOnly) {
            $precogResponse = [
                'import_token' => '',
                'headers' => $headers,
                'detected_mapping' => $detectedMapping,
                'detected_encoding' => $detectedEncoding,
                'detected_delimiter' => $detectedDelimiter,
                'total_rows' => $totalRows,
                'valid_rows' => $totalRows,
                'invalid_rows' => 0,
                'sample_rows' => [],
                'errors' => [],
                'error_report_url' => null,
            ];

            if ($detectedSlotMappings !== []) {
                $precogResponse['detected_slot_mappings'] = $detectedSlotMappings;
            }

            if (count($detectedSheets) > 1) {
                $precogResponse['detected_sheets'] = $detectedSheets;
            }

            if ($detectedLayout !== null) {
                $precogResponse['detected_layout'] = $detectedLayout;
            }

            return $precogResponse;
        }

        $evaluation = $this->evaluateRows(
            importConfig: $importConfig,
            headers: $headers,
            rawRows: $rawRows,
            mapping: $detectedMapping,
            request: $request,
            slotMappings: $detectedSlotMappings,
            companionSheets: $companionSheets,
            table: $table,
        );

        $importToken = (string) Str::ulid();
        $ttlMinutes = $this->ttlMinutes();
        $expiresAt = CarbonImmutable::now()->addMinutes($ttlMinutes);
        $disk = $this->disk();
        $errorReportPath = null;
        $errorReportUrl = null;

        if ($evaluation['rejected_rows'] !== []) {
            $errorReportPath = $this->writeErrorReport(
                $disk,
                $importToken,
                $headers,
                $evaluation['rejected_rows'],
                $primarySheetName,
            );
            $errorReportUrl = $this->routeRegistry?->importErrorsSignedUrl($table, $config, $importToken, $ttlMinutes);
        }

        $hasSheetsPayload = false;

        if ($companionSheets !== []) {
            $this->writeSheetsPayload($disk, $importToken, $companionSheets);
            $hasSheetsPayload = true;
        }

        $metadataPayload = [
            'import_id' => $importToken,
            'table_name' => $table->name(),
            'owner_id' => $this->actorResolver->resolve($request),
            'status' => 'preview',
            'headers' => $headers,
            'detected_mapping' => $detectedMapping,
            'detected_encoding' => $detectedEncoding,
            'detected_delimiter' => $detectedDelimiter,
            'raw_rows' => $rawRows,
            'total_rows' => $totalRows,
            'valid_rows' => $evaluation['valid_count'],
            'invalid_rows' => $evaluation['invalid_count'],
            'processed_rows' => 0,
            'imported' => 0,
            'updated' => 0,
            'skipped' => 0,
            'next_offset' => 0,
            'error_report_path' => $errorReportPath,
            'error_report_url' => $errorReportUrl,
            'error' => null,
            'expires_at' => $expiresAt->toIso8601String(),
        ];

        if ($hasSheetsPayload) {
            $metadataPayload['sheets_payload_file'] = true;
        }

        if ($detectedSlotMappings !== []) {
            $metadataPayload['detected_slot_mappings'] = $detectedSlotMappings;
        }

        if ($primarySheetName !== null) {
            $metadataPayload['primary_sheet_name'] = $primarySheetName;
        }

        $this->writeMetadata($disk, $importToken, $metadataPayload);

        $response = [
            'import_token' => $importToken,
            'headers' => $headers,
            'detected_mapping' => $detectedMapping,
            'detected_encoding' => $detectedEncoding,
            'detected_delimiter' => $detectedDelimiter,
            'total_rows' => $totalRows,
            'valid_rows' => $evaluation['valid_count'],
            'invalid_rows' => $evaluation['invalid_count'],
            'sample_rows' => array_slice($evaluation['sample_rows'], 0, 10),
            'errors' => $evaluation['errors'],
            'error_report_url' => $errorReportUrl,
        ];

        if ($detectedSlotMappings !== []) {
            $response['detected_slot_mappings'] = $detectedSlotMappings;
        }

        $finalDetectedSheets = $evaluation['detected_sheets'] ?? $detectedSheets;

        if (count($finalDetectedSheets) > 1) {
            $response['detected_sheets'] = $finalDetectedSheets;
        }

        if ($detectedLayout !== null) {
            $response['detected_layout'] = $detectedLayout;
        }

        return $response;
    }

    /**
     * Evaluate all raw rows against a column mapping, optional slot groupings, and companion sheets.
     *
     * @param  list<string>  $headers
     * @param  list<array<string, mixed>>  $rawRows
     * @param  array<string, string>  $mapping
     * @param  array<string, list<string>>|null  $slotMappings
     * @param  array<string, mixed>|null  $companionSheets
     * @param  AbstractTable<mixed>|null  $table
     * @return array<string, mixed>
     */
    public function evaluateRows(
        ImportConfig $importConfig,
        array $headers,
        array $rawRows,
        array $mapping,
        Request $request,
        ?array $slotMappings = null,
        ?array $companionSheets = null,
        ?AbstractTable $table = null,
    ): array {
        $columns = $importConfig->getColumns();
        $columnsByKey = [];

        foreach ($columns as $column) {
            $columnsByKey[$column->getKey()] = $column;
        }

        $effectiveSlotMappings = $slotMappings ?? $this->slotCoalescer->detectSlotMappings($importConfig, $headers);
        $companion = $companionSheets ?? [];
        $hasCompanionChildOrMatrix = (isset($companion['child']) && is_array($companion['child']) && $companion['child'] !== [])
            || (isset($companion['matrix']) && is_array($companion['matrix']) && $companion['matrix'] !== []);
        $primarySheetName = isset($companion['primary_sheet_name']) && is_string($companion['primary_sheet_name'])
            ? $companion['primary_sheet_name']
            : 'Sheet1';

        $upsertBy = $importConfig->getUpsertBy();
        $upsertSet = array_flip($upsertBy);
        $validRows = [];
        $sampleRows = [];
        $errors = [];
        $rejectedRows = [];

        /** @var array<string, list<mixed>> $staticRules */
        $staticRules = [];
        /** @var list<ImportColumn> $dynamicRuleColumns */
        $dynamicRuleColumns = [];
        $hasDotOrWildcardKeys = false;
        $allTrivialNullable = true;

        foreach ($columns as $column) {
            $colKey = $column->getKey();

            if (str_contains($colKey, '.') || str_contains($colKey, '*')) {
                $hasDotOrWildcardKeys = true;
            }

            if ($column->hasDynamicRules()) {
                $dynamicRuleColumns[] = $column;
                $allTrivialNullable = false;

                continue;
            }

            $colRules = $column->buildRules([], isset($upsertSet[$colKey]));
            $staticRules[$colKey] = $colRules;

            if ($colRules !== ['nullable']) {
                $allTrivialNullable = false;
            }
        }

        $skipValidator = $allTrivialNullable && ! $hasDotOrWildcardKeys;

        /** @var list<array<string, mixed>> $mappedRows */
        $mappedRows = [];
        /** @var list<array<string, mixed>> $prefetchRows */
        $prefetchRows = [];
        /** @var list<array<string, list<string>>> $transformerErrors */
        $transformerErrors = [];

        foreach ($rawRows as $idx => $rawRow) {
            $mappedInput = [];
            $prefetchInput = [];
            $rowTransformerErrors = [];

            foreach ($columns as $column) {
                $colKey = $column->getKey();
                $slotHeaders = $effectiveSlotMappings[$colKey] ?? [];
                $hadTransformError = false;

                if ($slotHeaders !== []) {
                    $coalesced = $this->slotCoalescer->coalesceRow($column, $rawRow, $slotHeaders);

                    if ($coalesced !== []) {
                        $rawValue = $coalesced;
                    } elseif ($column->hasDefault()) {
                        $rawValue = $column->getDefault();
                    } elseif ($column->shouldClearOnEmpty(true)) {
                        $rawValue = [];
                    } else {
                        $rawValue = null;
                    }
                } else {
                    $headerName = $mapping[$colKey] ?? null;
                    $isMappedInFile = $headerName !== null && $headerName !== '' && array_key_exists($headerName, $rawRow);
                    $rawValue = $isMappedInFile ? $rawRow[$headerName] : null;

                    if ($rawValue === '') {
                        $rawValue = null;
                    }

                    if ($rawValue === null) {
                        if ($column->hasDefault()) {
                            $rawValue = $column->getDefault();
                        } elseif ($isMappedInFile && $column->hasRelationSpec() && $column->shouldClearOnEmpty(false)) {
                            $rawValue = [];
                        }
                    }
                }

                $transformer = $column->getTransformer();

                if ($transformer !== null && ($rawValue !== null || $column->isRequired())) {
                    try {
                        $rawValue = $transformer($rawValue, $rawRow, $request);
                    } catch (Throwable $e) {
                        $rowTransformerErrors[$colKey][] = $e->getMessage();
                        $hadTransformError = true;
                    }
                }

                $mappedInput[$colKey] = $rawValue;
                $prefetchInput[$colKey] = $hadTransformError ? null : $rawValue;
            }

            $mappedRows[$idx] = $mappedInput;
            $prefetchRows[$idx] = $prefetchInput;
            $transformerErrors[$idx] = $rowTransformerErrors;
        }

        // Apply authoritative Matrix_* selections prior to relation prefetching and validation.
        $matrixOutcome = $this->childSheetResolver->resolveMatrixCompanions(
            importConfig: $importConfig,
            rawRows: $rawRows,
            mappedRows: $mappedRows,
            mapping: $mapping,
            companionSheets: $companion,
            request: $request,
            table: $table,
        );

        foreach ($matrixOutcome['matrix_overrides'] as $pIdx => $overrides) {
            foreach ($overrides as $colKey => $selectedList) {
                $col = $columnsByKey[$colKey] ?? null;
                $overrideVal = ($selectedList === [] && $col !== null && ! $col->shouldClearOnEmpty(true))
                    ? null
                    : $selectedList;
                $mappedRows[$pIdx][$colKey] = $overrideVal;
                $prefetchRows[$pIdx][$colKey] = $overrideVal;
                unset($transformerErrors[$pIdx][$colKey]);
            }
        }

        $prefetched = $this->relationResolver->prefetchLookups($importConfig, $prefetchRows, $request);

        $childOutcome = $this->childSheetResolver->resolveChildCompanions(
            importConfig: $importConfig,
            rawRows: $rawRows,
            mappedRows: $mappedRows,
            mapping: $mapping,
            companionSheets: $companion,
            request: $request,
            table: $table,
        );

        $primaryRejectedCount = 0;
        $primaryCompanionRolledBackCount = 0;

        foreach ($rawRows as $idx => $rawRow) {
            $rowNumber = $idx + 1;
            $mappedInput = $mappedRows[$idx];
            $rowErrors = $transformerErrors[$idx];
            $validator = null;

            if (! $skipValidator) {
                $rules = $staticRules;

                foreach ($dynamicRuleColumns as $dynamicColumn) {
                    $dynKey = $dynamicColumn->getKey();
                    $rules[$dynKey] = $dynamicColumn->buildRules($mappedInput, isset($upsertSet[$dynKey]));
                }

                $validator = Validator::make($mappedInput, $rules);

                if ($validator->fails()) {
                    foreach ($validator->errors()->messages() as $field => $messages) {
                        foreach ($messages as $msg) {
                            $rowErrors[$field][] = $msg;
                        }
                    }
                }
            }

            foreach ($columns as $column) {
                if (! $column->hasRelationSpec()) {
                    continue;
                }

                $colKey = $column->getKey();

                if (isset($rowErrors[$colKey])) {
                    continue;
                }

                foreach ($this->relationResolver->validateRowColumn($column, $mappedInput[$colKey] ?? null, $prefetched) as $msg) {
                    $rowErrors[$colKey][] = $msg;
                }
            }

            $failedByCompanion = isset($matrixOutcome['failed_primary_indices'][$idx])
                || isset($childOutcome['failed_primary_indices'][$idx]);

            if ($rowErrors !== []) {
                $flatMessages = [];

                foreach ($rowErrors as $field => $messages) {
                    foreach ($messages as $message) {
                        $errEntry = [
                            'row' => $rowNumber,
                            'field' => (string) $field,
                            'message' => (string) $message,
                        ];

                        if ($hasCompanionChildOrMatrix) {
                            $errEntry = ['sheet' => $primarySheetName] + $errEntry;
                        }

                        $errors[] = $errEntry;
                        $flatMessages[] = "{$field}: {$message}";
                    }
                }

                $rejectedEntry = [
                    'raw' => $rawRow,
                    'errors' => implode(' | ', $flatMessages),
                ];

                if ($hasCompanionChildOrMatrix) {
                    $rejectedEntry['sheet'] = $primarySheetName;
                    $rejectedEntry['row_number'] = $rowNumber;
                }

                $rejectedRows[] = $rejectedEntry;
                $primaryRejectedCount++;

                continue;
            }

            if ($failedByCompanion) {
                $primaryCompanionRolledBackCount++;

                continue;
            }

            /** @var array<string, mixed> $validated */
            $validated = $validator !== null ? $validator->validated() : $mappedInput;

            if (isset($matrixOutcome['matrix_overrides'][$idx])) {
                foreach ($matrixOutcome['matrix_overrides'][$idx] as $mKey => $mVal) {
                    if (! array_key_exists($mKey, $validated)) {
                        $col = $columnsByKey[$mKey] ?? null;
                        $validated[$mKey] = ($mVal === [] && $col !== null && ! $col->shouldClearOnEmpty(true))
                            ? null
                            : $mVal;
                    }
                }
            }

            $sampleEntry = $validated;

            if (isset($childOutcome['child_payloads'][$idx])) {
                $validated['_child_sheets'] = $childOutcome['child_payloads'][$idx];
            }

            $validRows[] = $validated;

            if (count($sampleRows) < 10) {
                $sampleRows[] = $sampleEntry;
            }
        }

        foreach ($matrixOutcome['errors'] as $mErr) {
            $errors[] = $mErr;
        }

        foreach ($childOutcome['errors'] as $cErr) {
            $errors[] = $cErr;
        }

        foreach ($matrixOutcome['rejected_rows'] as $mRej) {
            $rejectedRows[] = $mRej;
        }

        foreach ($childOutcome['rejected_rows'] as $cRej) {
            $rejectedRows[] = $cRej;
        }

        $detectedSheets = is_array($companion['detected_sheets'] ?? null) ? $companion['detected_sheets'] : [];

        if ($detectedSheets !== []) {
            $sheetStats = array_merge($matrixOutcome['sheet_stats'], $childOutcome['sheet_stats']);
            $primaryValid = count($validRows);
            $primaryInvalid = max(0, count($rawRows) - $primaryValid);

            foreach ($detectedSheets as $sIdx => $sheetMeta) {
                if (! is_array($sheetMeta)) {
                    continue;
                }

                $role = (string) ($sheetMeta['role'] ?? '');
                $name = (string) ($sheetMeta['name'] ?? '');

                if ($role === 'primary') {
                    $detectedSheets[$sIdx]['valid_rows'] = $primaryValid;
                    $detectedSheets[$sIdx]['invalid_rows'] = $primaryInvalid;
                } elseif (isset($sheetStats[$name])) {
                    $detectedSheets[$sIdx]['valid_rows'] = $sheetStats[$name]['valid_rows'];
                    $detectedSheets[$sIdx]['invalid_rows'] = $sheetStats[$name]['invalid_rows'];
                }
            }
        }

        $invalidCount = $primaryRejectedCount
            + $primaryCompanionRolledBackCount
            + $matrixOutcome['unlinked_invalid_count']
            + $childOutcome['unlinked_invalid_count'];

        return [
            'valid_count' => count($validRows),
            'invalid_count' => $invalidCount,
            'valid_rows' => $validRows,
            'sample_rows' => $sampleRows,
            'errors' => $errors,
            'rejected_rows' => $rejectedRows,
            'detected_sheets' => $detectedSheets,
            'external_parents' => $childOutcome['external_parents'],
        ];
    }

    /**
     * @param  list<string>  $headers
     * @param  list<array<string, mixed>>  $rejectedRows
     */
    public function writeErrorReport(
        string $disk,
        string $importId,
        array $headers,
        array $rejectedRows,
        ?string $primarySheetName = null,
    ): string {
        $path = $this->errorReportPath($importId);
        $temp = tempnam(sys_get_temp_dir(), 'tabula_imp_err_');

        if ($temp === false) {
            throw new RuntimeException('Unable to allocate temp file for import error report.');
        }

        $hasSheetErrors = false;

        foreach ($rejectedRows as $entry) {
            if (isset($entry['sheet']) && is_string($entry['sheet']) && $entry['sheet'] !== '') {
                $hasSheetErrors = true;

                break;
            }
        }

        try {
            $stream = fopen($temp, 'wb');

            if ($stream === false) {
                throw new RuntimeException('Unable to open temp file for import error report.');
            }

            try {
                fwrite($stream, "\xEF\xBB\xBF");

                if (! $hasSheetErrors) {
                    $sanitizedHeaders = array_map(
                        static fn (string $header): string => CsvExportDriver::sanitizeFormula($header),
                        [...$headers, '_import_errors'],
                    );
                    fputcsv($stream, $sanitizedHeaders, ',', '"', '');

                    foreach ($rejectedRows as $entry) {
                        $rowValues = [];

                        foreach ($headers as $header) {
                            $val = $entry['raw'][$header] ?? '';
                            $strVal = is_scalar($val) ? (string) $val : '';
                            $rowValues[] = CsvExportDriver::sanitizeFormula($strVal);
                        }

                        $rowValues[] = CsvExportDriver::sanitizeFormula($entry['errors']);
                        fputcsv($stream, $rowValues, ',', '"', '');
                    }
                } else {
                    $allHeaders = $headers;
                    $seenHeaders = array_flip($allHeaders);

                    foreach ($rejectedRows as $entry) {
                        foreach (array_keys((array) ($entry['raw'] ?? [])) as $rawHeader) {
                            $rawHeaderStr = (string) $rawHeader;

                            if ($rawHeaderStr !== '' && ! isset($seenHeaders[$rawHeaderStr])) {
                                $seenHeaders[$rawHeaderStr] = true;
                                $allHeaders[] = $rawHeaderStr;
                            }
                        }
                    }

                    $sanitizedHeaders = array_map(
                        static fn (string $header): string => CsvExportDriver::sanitizeFormula($header),
                        ['_sheet', '_row_number', ...$allHeaders, '_import_errors'],
                    );
                    fputcsv($stream, $sanitizedHeaders, ',', '"', '');

                    $defaultSheet = $primarySheetName !== null && $primarySheetName !== '' ? $primarySheetName : 'Sheet1';

                    foreach ($rejectedRows as $entry) {
                        $sheetLabel = (string) ($entry['sheet'] ?? $defaultSheet);
                        $rowNumLabel = isset($entry['row_number']) ? (string) $entry['row_number'] : '';
                        $rowValues = [
                            CsvExportDriver::sanitizeFormula($sheetLabel),
                            CsvExportDriver::sanitizeFormula($rowNumLabel),
                        ];

                        foreach ($allHeaders as $header) {
                            $val = $entry['raw'][$header] ?? '';
                            $strVal = is_scalar($val) ? (string) $val : '';
                            $rowValues[] = CsvExportDriver::sanitizeFormula($strVal);
                        }

                        $rowValues[] = CsvExportDriver::sanitizeFormula($entry['errors']);
                        fputcsv($stream, $rowValues, ',', '"', '');
                    }
                }
            } finally {
                fclose($stream);
            }

            $readStream = fopen($temp, 'rb');

            if ($readStream !== false) {
                try {
                    Storage::disk($disk)->put($path, $readStream);
                } finally {
                    fclose($readStream);
                }
            }
        } finally {
            @unlink($temp);
        }

        return $path;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function readMetadata(string $importId): ?array
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $importId) !== 1) {
            return null;
        }

        $disk = $this->disk();
        $path = $this->metadataPath($importId);

        if (! Storage::disk($disk)->exists($path)) {
            return null;
        }

        $raw = Storage::disk($disk)->get($path);

        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);

        if (! is_array($decoded)) {
            return null;
        }

        if (isset($decoded['expires_at']) && is_string($decoded['expires_at'])) {
            if (CarbonImmutable::parse($decoded['expires_at'])->isPast()) {
                return null;
            }
        }

        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function writeMetadata(string $disk, string $importId, array $data): void
    {
        Storage::disk($disk)->put(
            $this->metadataPath($importId),
            json_encode($data, JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    public function writeRowsPayload(string $disk, string $importId, array $rows): string
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $importId) !== 1) {
            throw new RuntimeException("Invalid import session id [{$importId}].");
        }

        $path = $this->rowsPayloadPath($importId);
        Storage::disk($disk)->put(
            $path,
            json_encode(array_values($rows), JSON_THROW_ON_ERROR),
        );

        return $path;
    }

    /**
     * @return list<array<string, mixed>>|null
     */
    public function readRowsPayload(string $importId): ?array
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $importId) !== 1) {
            return null;
        }

        $disk = $this->disk();
        $path = $this->rowsPayloadPath($importId);

        if (! Storage::disk($disk)->exists($path)) {
            return null;
        }

        $raw = Storage::disk($disk)->get($path);

        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? array_values($decoded) : null;
    }

    public function deleteRowsPayload(string $disk, string $importId): void
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $importId) !== 1) {
            return;
        }

        $path = $this->rowsPayloadPath($importId);

        if (Storage::disk($disk)->exists($path)) {
            Storage::disk($disk)->delete($path);
        }
    }

    /**
     * @param  array<string, mixed>  $sheetsPayload
     */
    public function writeSheetsPayload(string $disk, string $importId, array $sheetsPayload): string
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $importId) !== 1) {
            throw new RuntimeException("Invalid import session id [{$importId}].");
        }

        $path = $this->sheetsPayloadPath($importId);
        Storage::disk($disk)->put(
            $path,
            json_encode($sheetsPayload, JSON_THROW_ON_ERROR),
        );

        return $path;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function readSheetsPayload(string $importId): ?array
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $importId) !== 1) {
            return null;
        }

        $disk = $this->disk();
        $path = $this->sheetsPayloadPath($importId);

        if (! Storage::disk($disk)->exists($path)) {
            return null;
        }

        $raw = Storage::disk($disk)->get($path);

        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    public function deleteSheetsPayload(string $disk, string $importId): void
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $importId) !== 1) {
            return;
        }

        $path = $this->sheetsPayloadPath($importId);

        if (Storage::disk($disk)->exists($path)) {
            Storage::disk($disk)->delete($path);
        }
    }

    public function disk(): string
    {
        return ContainerConfig::string('tabula.imports.disk', 'local');
    }

    public function basePath(): string
    {
        $val = ContainerConfig::get('tabula.imports.path', 'tabula/imports');

        return is_string($val) ? trim($val, '/') : 'tabula/imports';
    }

    public function ttlMinutes(): int
    {
        return ContainerConfig::int('tabula.imports.ttl_minutes', 60, 1);
    }

    public function pruneExpired(): int
    {
        $disk = $this->disk();
        $basePath = $this->basePath();

        if ($basePath === '') {
            return 0;
        }

        try {
            $files = Storage::disk($disk)->files($basePath);
        } catch (Throwable) {
            return 0;
        }

        $now = CarbonImmutable::now();
        $cutoffTimestamp = $now->subMinutes($this->ttlMinutes())->getTimestamp();
        $pruned = 0;
        $activeErrorPaths = [];
        $activeRowsPaths = [];
        $activeSheetsPaths = [];
        $deletedPaths = [];
        $fileSet = array_flip($files);

        foreach ($files as $file) {
            if (
                ! str_ends_with($file, '.json')
                || str_ends_with($file, '-rows.json')
                || str_ends_with($file, '-sheets.json')
            ) {
                continue;
            }

            $raw = Storage::disk($disk)->get($file);
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            $expiresAt = is_array($decoded) && is_string($decoded['expires_at'] ?? null)
                ? CarbonImmutable::parse($decoded['expires_at'])
                : null;
            $companionRowsPath = substr($file, 0, -5).'-rows.json';
            $companionSheetsPath = substr($file, 0, -5).'-sheets.json';

            if ($expiresAt === null || $expiresAt->lte($now)) {
                Storage::disk($disk)->delete($file);
                $deletedPaths[$file] = true;
                $pruned++;

                if (is_array($decoded) && is_string($decoded['error_report_path'] ?? null) && $decoded['error_report_path'] !== '') {
                    Storage::disk($disk)->delete($decoded['error_report_path']);
                    $deletedPaths[$decoded['error_report_path']] = true;
                    $pruned++;
                }

                if (isset($fileSet[$companionRowsPath])) {
                    Storage::disk($disk)->delete($companionRowsPath);
                    $deletedPaths[$companionRowsPath] = true;
                    $pruned++;
                }

                if (isset($fileSet[$companionSheetsPath])) {
                    Storage::disk($disk)->delete($companionSheetsPath);
                    $deletedPaths[$companionSheetsPath] = true;
                    $pruned++;
                }

                continue;
            }

            if (is_array($decoded) && is_string($decoded['error_report_path'] ?? null) && $decoded['error_report_path'] !== '') {
                $activeErrorPaths[$decoded['error_report_path']] = true;
            }

            $activeRowsPaths[$companionRowsPath] = true;
            $activeSheetsPaths[$companionSheetsPath] = true;
        }

        foreach ($files as $file) {
            if (isset($deletedPaths[$file])) {
                continue;
            }

            $isCompanionPayload = str_ends_with($file, '-rows.json') || str_ends_with($file, '-sheets.json');

            if (
                (str_ends_with($file, '.json') && ! $isCompanionPayload)
                || isset($activeErrorPaths[$file])
                || isset($activeRowsPaths[$file])
                || isset($activeSheetsPaths[$file])
            ) {
                continue;
            }

            try {
                if (Storage::disk($disk)->lastModified($file) <= $cutoffTimestamp) {
                    Storage::disk($disk)->delete($file);
                    $pruned++;
                }
            } catch (Throwable) {
                // Ignore transient file race during cleanup.
            }
        }

        return $pruned;
    }

    public function metadataPath(string $importId): string
    {
        $prefix = $this->basePath();

        return ($prefix !== '' ? $prefix.'/' : '')."{$importId}.json";
    }

    public function rowsPayloadPath(string $importId): string
    {
        $prefix = $this->basePath();

        return ($prefix !== '' ? $prefix.'/' : '')."{$importId}-rows.json";
    }

    public function sheetsPayloadPath(string $importId): string
    {
        $prefix = $this->basePath();

        return ($prefix !== '' ? $prefix.'/' : '')."{$importId}-sheets.json";
    }

    private function errorReportPath(string $importId): string
    {
        $prefix = $this->basePath();

        return ($prefix !== '' ? $prefix.'/' : '')."{$importId}-errors.csv";
    }

    private function validateUploadedFile(UploadedFile $file, ImportConfig $importConfig): string
    {
        if (! $file->isValid()) {
            throw ValidationException::withMessages([
                'file' => ['The uploaded file is invalid.'],
            ]);
        }

        $maxBytes = $importConfig->getMaxFileSizeKb() * 1024;
        $size = $file->getSize();

        if ($size !== false && $size > $maxBytes) {
            throw ValidationException::withMessages([
                'file' => ["File exceeds maximum allowed size of {$importConfig->getMaxFileSizeKb()} KB."],
            ]);
        }

        $extension = strtolower($file->getClientOriginalExtension());

        if ($extension === 'txt' && in_array('csv', $importConfig->getFormats(), true)) {
            $extension = 'csv';
        }

        if (! in_array($extension, $importConfig->getFormats(), true)) {
            throw ValidationException::withMessages([
                'file' => ['Unsupported import file format. Allowed formats: '.implode(', ', $importConfig->getFormats()).'.'],
            ]);
        }

        $mime = strtolower((string) ($file->getMimeType() ?? $file->getClientMimeType()));
        $allowedMimes = $extension === 'xlsx' ? self::XLSX_MIME_TYPES : self::CSV_MIME_TYPES;

        if ($mime !== '' && ! in_array($mime, $allowedMimes, true)) {
            throw ValidationException::withMessages([
                'file' => ["Invalid file MIME type [{$mime}] for {$extension} import."],
            ]);
        }

        return $extension;
    }

    /**
     * @return array{0: list<string>, 1: list<array<string, mixed>>, 2: string, 3: string}
     */
    private function parseCsv(UploadedFile $file, bool $detect): array
    {
        $raw = file_get_contents($file->getRealPath());

        if ($raw === false) {
            throw ValidationException::withMessages([
                'file' => ['Unable to read uploaded CSV file.'],
            ]);
        }

        $detectedEncoding = 'UTF-8';

        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
            $detectedEncoding = 'UTF-8';
        } elseif ($detect && ! mb_check_encoding($raw, 'UTF-8')) {
            $hasWin1252Range = preg_match('/[\x80-\x9F]/', $raw) === 1;
            $detectedEncoding = $hasWin1252Range ? 'Windows-1252' : 'ISO-8859-1';
            $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
        }

        $raw = str_replace(["\r\n", "\r"], "\n", $raw);
        $delimiter = $detect ? $this->detectDelimiter($raw) : ',';

        $stream = fopen('php://memory', 'r+b');

        if ($stream === false) {
            throw new RuntimeException('Unable to open memory stream for CSV parsing.');
        }

        try {
            fwrite($stream, $raw);
            rewind($stream);

            $headerRow = fgetcsv($stream, 0, $delimiter, '"', '');

            if (! is_array($headerRow) || $headerRow === [null]) {
                return [[], [], $detectedEncoding, $delimiter];
            }

            $headers = array_values(array_map(static fn (mixed $h): string => trim((string) $h), $headerRow));
            $rows = [];

            while (($line = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
                if ($line === [null]) {
                    continue;
                }

                $hasValue = false;

                foreach ($line as $cell) {
                    if (trim((string) $cell) !== '') {
                        $hasValue = true;

                        break;
                    }
                }

                if (! $hasValue) {
                    continue;
                }

                $assoc = [];

                foreach ($headers as $index => $header) {
                    if ($header === '') {
                        continue;
                    }

                    $assoc[$header] = array_key_exists($index, $line) ? trim((string) $line[$index]) : '';
                }

                $rows[] = $assoc;
            }

            return [$headers, $rows, $detectedEncoding, $delimiter];
        } finally {
            fclose($stream);
        }
    }

    private function detectDelimiter(string $content): string
    {
        $lines = array_values(array_filter(
            array_slice(explode("\n", $content, 11), 0, 10),
            static fn (string $line): bool => trim($line) !== '',
        ));

        if ($lines === []) {
            return ',';
        }

        $candidates = [',', ';', "\t"];
        $bestDelimiter = ',';
        $bestScore = -1;

        foreach ($candidates as $candidate) {
            $counts = [];

            foreach ($lines as $line) {
                $parsed = str_getcsv($line, $candidate, '"', '');
                $counts[] = count($parsed);
            }

            $first = $counts[0];

            if ($first <= 1) {
                continue;
            }

            $consistent = count(array_unique($counts)) === 1 ? 100 : 0;
            $score = $consistent + $first;

            if ($score > $bestScore) {
                $bestScore = $score;
                $bestDelimiter = $candidate;
            }
        }

        return $bestDelimiter;
    }

    /**
     * @param  list<string>  $headers
     * @param  array<string, string>|null  $requestedMapping
     * @param  array<string, list<string>>  $slotMappings
     * @return array<string, string>
     */
    private function resolveMapping(
        ImportConfig $importConfig,
        array $headers,
        ?array $requestedMapping,
        array $slotMappings = [],
    ): array {
        $normalizedHeaders = [];

        foreach ($headers as $header) {
            $normalizedHeaders[$this->normalizeHeaderName($header)] = $header;
        }

        $mapping = [];

        foreach ($importConfig->getColumns() as $column) {
            $colKey = $column->getKey();

            if ($requestedMapping !== null && array_key_exists($colKey, $requestedMapping)) {
                $requested = trim((string) $requestedMapping[$colKey]);

                if ($requested !== '' && in_array($requested, $headers, true)) {
                    $mapping[$colKey] = $requested;

                    continue;
                }
            }

            if (isset($slotMappings[$colKey]) && $slotMappings[$colKey] !== []) {
                continue;
            }

            $candidates = array_merge(
                [$colKey, $column->getLabel()],
                $column->getAliases(),
            );

            foreach ($candidates as $candidate) {
                $norm = $this->normalizeHeaderName($candidate);

                if (isset($normalizedHeaders[$norm])) {
                    $mapping[$colKey] = $normalizedHeaders[$norm];

                    break;
                }
            }
        }

        return $mapping;
    }

    private function normalizeHeaderName(string $name): string
    {
        return strtolower((string) preg_replace('/[\s_-]+/', '', trim($name)));
    }
}
