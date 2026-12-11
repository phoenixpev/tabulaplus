<?php

declare(strict_types=1);

namespace Tabula\Imports;

use Carbon\CarbonImmutable;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tabula\AbstractTable;
use Tabula\Enums\ImportMatchMode;
use Tabula\Exceptions\InvalidImportTransformException;
use Tabula\Exports\Drivers\CsvExportDriver;
use Tabula\Imports\DryRun\ImportDryRunAnalyzer;
use Tabula\Imports\Profiles\ImportMappingProfileManager;
use Tabula\Imports\Profiles\ImportMappingProfileResolver;
use Tabula\Imports\Profiles\ImportProfileMatchResult;
use Tabula\Imports\Profiles\ImportProfileSanitizer;
use Tabula\Imports\Transforms\ImportTransformPipeline;
use Tabula\Imports\Transforms\ImportTransformValidator;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\ActorResolver;
use Tabula\Security\PolicyResolver;
use Tabula\Security\UnauthorizedMessageResolver;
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
        private readonly ?ImportMappingProfileResolver $profileResolver = null,
        private readonly ImportTransformPipeline $transformPipeline = new ImportTransformPipeline,
        private readonly ImportDryRunAnalyzer $dryRunAnalyzer = new ImportDryRunAnalyzer,
        private readonly ImportTransformValidator $transformValidator = new ImportTransformValidator,
        private readonly ?ImportMappingProfileManager $profileManager = null,
        private readonly ?ImportProfileSanitizer $profileSanitizer = null,
    ) {}

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, string>|null  $requestedMapping
     * @param  array<string, list<string>>|null  $requestedSlotMappings
     * @param  array<string, list<array<string, mixed>>>|null  $requestedTransforms
     * @param  array<string, string|int|float|bool|null>|null  $requestedColumnDefaults
     * @param  array<string, string>|null  $requestedSheetMappings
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
        ?string $requestedProfileId = null,
        ?array $requestedTransforms = null,
        ?array $requestedColumnDefaults = null,
        ?array $requestedSheetMappings = null,
        ?string $requestedMatchMode = null,
        bool $hasExplicitMapping = false,
        bool $hasExplicitTransforms = false,
        bool $hasExplicitColumnDefaults = false,
        bool $hasExplicitSheetMappings = false,
        bool $hasExplicitMatchMode = false,
        ?bool $canViewProfiles = null,
    ): array {
        [, $profilesAuthorized] = $this->authorizeProfilesOrFail(
            table: $table,
            importConfig: $importConfig,
            request: $request,
            config: $config,
            canViewProfiles: $canViewProfiles,
            requestedProfileId: $requestedProfileId,
            requestedTransforms: $requestedTransforms,
            requestedColumnDefaults: $requestedColumnDefaults,
            requestedSheetMappings: $requestedSheetMappings,
            requestedMatchMode: $requestedMatchMode,
        );

        $extension = $this->validateUploadedFile($file, $importConfig);
        $hasProfiles = $profilesAuthorized;
        $explicitSheetMappings = $hasExplicitSheetMappings || $requestedSheetMappings !== null;
        $safeSheetMappings = null;

        if (is_array($requestedSheetMappings)) {
            $safeSheetMappings = [];

            foreach ($requestedSheetMappings as $sheetName => $targetKey) {
                if (is_string($sheetName) && $sheetName !== '' && is_string($targetKey) && trim($targetKey) !== '') {
                    $safeSheetMappings[$sheetName] = trim($targetKey);
                }
            }
        }

        $parsed = $this->parseLocalFile(
            localPath: (string) $file->getRealPath(),
            originalFilename: $file->getClientOriginalName(),
            importConfig: $importConfig,
            request: $request,
            sheetMappings: $safeSheetMappings,
            captureUnmappedSheets: $hasProfiles,
            resolvedExtension: $extension,
        );
        $headers = $parsed['headers'];
        $rawRows = $parsed['rows'];
        $detectedEncoding = $parsed['detected_encoding'];
        $detectedDelimiter = $parsed['detected_delimiter'];
        $companionSheets = $parsed['companion_sheets'];
        $detectedSheets = $parsed['detected_sheets'];
        $primarySheetName = $parsed['primary_sheet_name'];
        $totalRows = count($rawRows);

        $hasCustomMapping = $hasExplicitMapping || $requestedMapping !== null;
        $hasCustomTransforms = $hasExplicitTransforms || $requestedTransforms !== null;
        $hasCustomDefaults = $hasExplicitColumnDefaults || $requestedColumnDefaults !== null;
        $hasCustomMatchMode = $hasExplicitMatchMode || ($requestedMatchMode !== null && $requestedMatchMode !== '');

        $resolvedPlan = $this->resolvePreviewPlan(
            table: $table,
            importConfig: $importConfig,
            request: $request,
            headers: $headers,
            companionSheets: $companionSheets,
            detectedSheets: $detectedSheets,
            requestedProfileId: $requestedProfileId,
            requestedMapping: $requestedMapping,
            requestedSlotMappings: $requestedSlotMappings,
            requestedSheetMappings: $requestedSheetMappings,
            requestedTransforms: $requestedTransforms,
            requestedColumnDefaults: $requestedColumnDefaults,
            requestedMatchMode: $requestedMatchMode,
            hasCustomMapping: $hasCustomMapping,
            hasCustomTransforms: $hasCustomTransforms,
            hasCustomDefaults: $hasCustomDefaults,
            hasCustomSheetMappings: $explicitSheetMappings,
            hasCustomMatchMode: $hasCustomMatchMode,
            config: $config,
            canViewProfiles: $profilesAuthorized,
        );

        $detectedSlotMappings = $this->slotCoalescer->detectSlotMappings($importConfig, $headers, $resolvedPlan['slot_mappings_input']);
        $detectedMapping = $this->resolveMapping($importConfig, $headers, $resolvedPlan['mapping_input'], $detectedSlotMappings);
        $effectiveCompanion = $resolvedPlan['sheet_mappings'] !== []
            ? $this->childSheetResolver->remapCompanionSheets($importConfig, $companionSheets, $resolvedPlan['sheet_mappings'], $request)
            : $companionSheets;
        $detectedLayout = XlsxWorkbookReader::resolveDetectedLayout($detectedSlotMappings, $effectiveCompanion);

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
            companionSheets: $effectiveCompanion,
            table: $table,
            transforms: $resolvedPlan['transforms'],
            columnDefaults: $resolvedPlan['column_defaults'],
            sheetMappings: $resolvedPlan['sheet_mappings'],
            matchMode: $resolvedPlan['match_mode'],
            timezone: $config->resolveTimezone($request),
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

        $this->persistProfileMetadata($metadataPayload, $resolvedPlan);
        $this->writeMetadata($disk, $importToken, $metadataPayload);

        return $this->buildPreviewResponse(
            table: $table,
            importConfig: $importConfig,
            request: $request,
            importToken: $importToken,
            headers: $headers,
            detectedMapping: $detectedMapping,
            detectedEncoding: $detectedEncoding,
            detectedDelimiter: $detectedDelimiter,
            totalRows: $totalRows,
            evaluation: $evaluation,
            errorReportUrl: $errorReportUrl,
            detectedSlotMappings: $detectedSlotMappings,
            detectedSheets: $detectedSheets,
            detectedLayout: $detectedLayout,
            resolvedPlan: $resolvedPlan,
        );
    }

    /**
     * Re-evaluate an existing unexpired preview session by import_token without re-uploading the file.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, string>|null  $requestedMapping
     * @param  array<string, list<string>>|null  $requestedSlotMappings
     * @param  array<string, string>|null  $requestedSheetMappings
     * @param  array<string, list<array<string, mixed>>>|null  $requestedTransforms
     * @param  array<string, string|int|float|bool|null>|null  $requestedColumnDefaults
     * @return array<string, mixed>
     */
    public function repreview(
        AbstractTable $table,
        TableConfig $config,
        ImportConfig $importConfig,
        string $importToken,
        Request $request,
        ?string $requestedProfileId = null,
        ?array $requestedMapping = null,
        ?array $requestedSlotMappings = null,
        ?array $requestedSheetMappings = null,
        ?array $requestedTransforms = null,
        ?array $requestedColumnDefaults = null,
        ?string $requestedMatchMode = null,
        bool $precognitionOnly = false,
        bool $hasExplicitProfileId = false,
        bool $hasExplicitMapping = false,
        bool $hasExplicitSlotMappings = false,
        bool $hasExplicitSheetMappings = false,
        bool $hasExplicitTransforms = false,
        bool $hasExplicitColumnDefaults = false,
        bool $hasExplicitMatchMode = false,
        ?bool $canViewProfiles = null,
    ): array {
        [, $profilesAuthorized] = $this->authorizeProfilesOrFail(
            table: $table,
            importConfig: $importConfig,
            request: $request,
            config: $config,
            canViewProfiles: $canViewProfiles,
            requestedProfileId: $requestedProfileId,
            requestedTransforms: $requestedTransforms,
            requestedColumnDefaults: $requestedColumnDefaults,
            requestedSheetMappings: $requestedSheetMappings,
            requestedMatchMode: $requestedMatchMode,
        );

        $metadata = $this->readMetadata($importToken);

        if ($metadata === null) {
            throw ValidationException::withMessages([
                'import_token' => ['The import token is invalid or has expired.'],
            ]);
        }

        if (($metadata['table_name'] ?? null) !== $table->name()) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        $actorId = $this->actorResolver->resolve($request);

        if (($metadata['owner_id'] ?? null) !== $actorId) {
            throw new AccessDeniedHttpException(UnauthorizedMessageResolver::resolve($request, 'import data'));
        }

        $currentStatus = $metadata['status'] ?? null;

        if ($currentStatus !== 'preview') {
            throw new HttpResponseException(response()->json([
                'message' => trans('tabula::tabula.errors.import_already_committed'),
                'code' => 'import_already_committed',
                'status' => $currentStatus,
            ], 409));
        }

        /** @var list<string> $headers */
        $headers = array_values(array_map('strval', (array) ($metadata['headers'] ?? [])));

        /** @var list<array<string, mixed>> $rawRows */
        $rawRows = array_values((array) ($metadata['raw_rows'] ?? []));
        $detectedEncoding = is_string($metadata['detected_encoding'] ?? null) ? $metadata['detected_encoding'] : 'UTF-8';
        $detectedDelimiter = is_string($metadata['detected_delimiter'] ?? null) ? $metadata['detected_delimiter'] : ',';
        $primarySheetName = isset($metadata['primary_sheet_name']) && is_string($metadata['primary_sheet_name'])
            ? $metadata['primary_sheet_name']
            : null;
        $companionSheets = ($metadata['sheets_payload_file'] ?? false) === true
            ? ($this->readSheetsPayload($importToken) ?? [])
            : [];
        $detectedSheets = is_array($companionSheets['detected_sheets'] ?? null) ? $companionSheets['detected_sheets'] : [];

        $effectiveProfileArg = $hasExplicitProfileId ? ($requestedProfileId ?? '') : $requestedProfileId;
        $hasCustomMapping = $hasExplicitMapping || $requestedMapping !== null;
        $hasCustomTransforms = $hasExplicitTransforms || $requestedTransforms !== null;
        $hasCustomDefaults = $hasExplicitColumnDefaults || $requestedColumnDefaults !== null;
        $hasCustomSheetMappings = $hasExplicitSheetMappings || $requestedSheetMappings !== null;
        $hasCustomMatchMode = $hasExplicitMatchMode || ($requestedMatchMode !== null && $requestedMatchMode !== '');

        // When re-previewing tweaks without supplying a new profile_id, preserve stored profile unless cleared via ''.
        if ($profilesAuthorized && ! $hasExplicitProfileId && $effectiveProfileArg === null) {
            $storedProfileId = is_string($metadata['profile_id'] ?? null) && $metadata['profile_id'] !== ''
                ? $metadata['profile_id']
                : '';
            $effectiveProfileArg = $storedProfileId;
        }

        $resolvedPlan = $this->resolvePreviewPlan(
            table: $table,
            importConfig: $importConfig,
            request: $request,
            headers: $headers,
            companionSheets: $companionSheets,
            detectedSheets: $detectedSheets,
            requestedProfileId: $effectiveProfileArg,
            requestedMapping: $requestedMapping,
            requestedSlotMappings: $requestedSlotMappings,
            requestedSheetMappings: $requestedSheetMappings,
            requestedTransforms: $requestedTransforms,
            requestedColumnDefaults: $requestedColumnDefaults,
            requestedMatchMode: $requestedMatchMode,
            hasCustomMapping: $hasCustomMapping,
            hasCustomTransforms: $hasCustomTransforms,
            hasCustomDefaults: $hasCustomDefaults,
            hasCustomSheetMappings: $hasCustomSheetMappings,
            hasCustomMatchMode: $hasCustomMatchMode,
            previousMetadata: $metadata,
            config: $config,
            canViewProfiles: $profilesAuthorized,
        );

        $slotInput = ($hasExplicitSlotMappings || $requestedSlotMappings !== null)
            ? $requestedSlotMappings
            : ($resolvedPlan['slot_mappings_input'] ?? (is_array($metadata['detected_slot_mappings'] ?? null) ? $metadata['detected_slot_mappings'] : null));
        $detectedSlotMappings = $this->slotCoalescer->detectSlotMappings($importConfig, $headers, $slotInput);
        $mappingFallback = $resolvedPlan['mapping_input'] ?? (is_array($metadata['detected_mapping'] ?? null) ? $metadata['detected_mapping'] : null);
        $detectedMapping = $this->resolveMapping($importConfig, $headers, $mappingFallback, $detectedSlotMappings);
        $effectiveCompanion = $resolvedPlan['sheet_mappings'] !== []
            ? $this->childSheetResolver->remapCompanionSheets($importConfig, $companionSheets, $resolvedPlan['sheet_mappings'], $request)
            : $companionSheets;
        $detectedLayout = XlsxWorkbookReader::resolveDetectedLayout($detectedSlotMappings, $effectiveCompanion);

        if ($precognitionOnly) {
            return [
                'import_token' => $importToken,
                'headers' => $headers,
                'detected_mapping' => $detectedMapping,
                'detected_encoding' => $detectedEncoding,
                'detected_delimiter' => $detectedDelimiter,
                'total_rows' => count($rawRows),
                'valid_rows' => count($rawRows),
                'invalid_rows' => 0,
                'sample_rows' => [],
                'errors' => [],
                'error_report_url' => null,
            ];
        }

        $evaluation = $this->evaluateRows(
            importConfig: $importConfig,
            headers: $headers,
            rawRows: $rawRows,
            mapping: $detectedMapping,
            request: $request,
            slotMappings: $detectedSlotMappings,
            companionSheets: $effectiveCompanion,
            table: $table,
            transforms: $resolvedPlan['transforms'],
            columnDefaults: $resolvedPlan['column_defaults'],
            sheetMappings: $resolvedPlan['sheet_mappings'],
            matchMode: $resolvedPlan['match_mode'],
            timezone: $config->resolveTimezone($request),
        );

        $disk = $this->disk();
        $ttlMinutes = $this->ttlMinutes();
        $expiresAt = CarbonImmutable::now()->addMinutes($ttlMinutes);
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
        } elseif (is_string($metadata['error_report_path'] ?? null) && $metadata['error_report_path'] !== '') {
            Storage::disk($disk)->delete($metadata['error_report_path']);
        }

        $metadata['detected_mapping'] = $detectedMapping;
        $metadata['detected_slot_mappings'] = $detectedSlotMappings;
        $metadata['valid_rows'] = $evaluation['valid_count'];
        $metadata['invalid_rows'] = $evaluation['invalid_count'];
        $metadata['error_report_path'] = $errorReportPath;
        $metadata['error_report_url'] = $errorReportUrl;
        $metadata['expires_at'] = $expiresAt->toIso8601String();
        $this->persistProfileMetadata($metadata, $resolvedPlan);
        $this->writeMetadata($disk, $importToken, $metadata);

        return $this->buildPreviewResponse(
            table: $table,
            importConfig: $importConfig,
            request: $request,
            importToken: $importToken,
            headers: $headers,
            detectedMapping: $detectedMapping,
            detectedEncoding: $detectedEncoding,
            detectedDelimiter: $detectedDelimiter,
            totalRows: count($rawRows),
            evaluation: $evaluation,
            errorReportUrl: $errorReportUrl,
            detectedSlotMappings: $detectedSlotMappings,
            detectedSheets: $detectedSheets,
            detectedLayout: $detectedLayout,
            resolvedPlan: $resolvedPlan,
        );
    }

    /**
     * Evaluate all raw rows against a column mapping, optional slot groupings, transforms, defaults, and companion sheets.
     *
     * @param  list<string>  $headers
     * @param  list<array<string, mixed>>  $rawRows
     * @param  array<string, string>  $mapping
     * @param  array<string, list<string>>|null  $slotMappings
     * @param  array<string, mixed>|null  $companionSheets
     * @param  AbstractTable<mixed>|null  $table
     * @param  array<string, list<array<string, mixed>>>  $transforms
     * @param  array<string, string|int|float|bool|null>  $columnDefaults
     * @param  array<string, string>  $sheetMappings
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
        array $transforms = [],
        array $columnDefaults = [],
        array $sheetMappings = [],
        ?ImportMatchMode $matchMode = null,
        ?string $timezone = null,
    ): array {
        $columns = $importConfig->getColumns();
        $columnsByKey = [];

        foreach ($columns as $column) {
            $columnsByKey[$column->getKey()] = $column;
        }

        $effectiveSlotMappings = $slotMappings ?? $this->slotCoalescer->detectSlotMappings($importConfig, $headers);
        $companion = $companionSheets ?? [];

        if ($sheetMappings !== [] && $companion !== []) {
            $companion = $this->childSheetResolver->remapCompanionSheets($importConfig, $companion, $sheetMappings, $request);
        }

        $hasCompanionChildOrMatrix = (isset($companion['child']) && is_array($companion['child']) && $companion['child'] !== [])
            || (isset($companion['matrix']) && is_array($companion['matrix']) && $companion['matrix'] !== []);
        $primarySheetName = isset($companion['primary_sheet_name']) && is_string($companion['primary_sheet_name'])
            ? $companion['primary_sheet_name']
            : 'Sheet1';

        $upsertBy = $importConfig->getUpsertBy();
        $upsertSet = array_flip($upsertBy);
        $skipUniqueOnUpsertKey = $matchMode !== ImportMatchMode::InsertOnly;
        $fillScopeKeys = array_flip(array_keys($importConfig->resolveFillScope($request)));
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

            $colRules = $column->buildRules([], $skipUniqueOnUpsertKey && isset($upsertSet[$colKey]));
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
        /** @var array<string, true> $disabledRegexPatterns */
        $disabledRegexPatterns = [];

        foreach ($rawRows as $idx => $rawRow) {
            $mappedInput = [];
            $prefetchInput = [];
            $rowTransformerErrors = [];

            foreach ($columns as $column) {
                $colKey = $column->getKey();
                $slotHeaders = $effectiveSlotMappings[$colKey] ?? [];
                $hadTransformError = false;
                $isMappedInFile = false;
                $hasSlotHeaders = $slotHeaders !== [];

                if ($hasSlotHeaders) {
                    $coalesced = $this->slotCoalescer->coalesceRow($column, $rawRow, $slotHeaders);
                    $rawValue = $coalesced !== [] ? $coalesced : null;
                } else {
                    $headerName = $mapping[$colKey] ?? null;
                    $isMappedInFile = $headerName !== null && $headerName !== '' && array_key_exists($headerName, $rawRow);
                    $rawValue = $isMappedInFile ? $rawRow[$headerName] : null;

                    if ($rawValue === '') {
                        $rawValue = null;
                    }
                }

                $colTransforms = $transforms[$colKey] ?? [];

                if ($colTransforms !== []) {
                    try {
                        $rawValue = $this->transformPipeline->apply($rawValue, $colTransforms, $colKey, $timezone, $disabledRegexPatterns);

                        if ($rawValue === '') {
                            $rawValue = null;
                        }
                    } catch (InvalidImportTransformException $e) {
                        $rowTransformerErrors[$colKey][] = $e->getMessage();
                        $hadTransformError = true;
                    }
                }

                if (! $hadTransformError && ($rawValue === null || $rawValue === [])) {
                    if (array_key_exists($colKey, $columnDefaults)
                        && $columnDefaults[$colKey] !== null
                        && $columnDefaults[$colKey] !== ''
                        && ! isset($fillScopeKeys[$colKey])) {
                        $rawValue = $columnDefaults[$colKey];
                    } elseif ($column->hasDefault()) {
                        $rawValue = $column->getDefault();
                    } elseif ($hasSlotHeaders && $column->shouldClearOnEmpty(true)) {
                        $rawValue = [];
                    } elseif ($isMappedInFile && $column->hasRelationSpec() && $column->shouldClearOnEmpty(false)) {
                        $rawValue = [];
                    } else {
                        $rawValue = null;
                    }
                }

                $transformer = $column->getTransformer();

                if ($transformer !== null && ! $hadTransformError && ($rawValue !== null || $column->isRequired())) {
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
                    $rules[$dynKey] = $dynamicColumn->buildRules($mappedInput, $skipUniqueOnUpsertKey && isset($upsertSet[$dynKey]));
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
     * Parse and validate a local CSV or XLSX file for both interactive preview uploads and automated ingestion pipelines.
     *
     * @param  array<string, string>|null  $sheetMappings
     * @return array{
     *     extension: string,
     *     headers: list<string>,
     *     rows: list<array<string, mixed>>,
     *     detected_encoding: string,
     *     detected_delimiter: string,
     *     companion_sheets: array<string, mixed>,
     *     detected_sheets: list<array<string, mixed>>,
     *     primary_sheet_name: ?string,
     * }
     */
    public function parseLocalFile(
        string $localPath,
        string $originalFilename,
        ImportConfig $importConfig,
        Request $request,
        ?array $sheetMappings = null,
        bool $captureUnmappedSheets = false,
        ?string $resolvedExtension = null,
    ): array {
        if ($localPath === '' || ! is_file($localPath)) {
            throw ValidationException::withMessages([
                'file' => ['Unable to read import file.'],
            ]);
        }

        $extension = $resolvedExtension;

        if ($extension === null) {
            $extension = strtolower(pathinfo($originalFilename, PATHINFO_EXTENSION));

            if ($extension === '') {
                $extension = strtolower(pathinfo($localPath, PATHINFO_EXTENSION));
            }

            if ($extension === 'txt' && in_array('csv', $importConfig->getFormats(), true)) {
                $extension = 'csv';
            }

            if (! in_array($extension, $importConfig->getFormats(), true)) {
                throw ValidationException::withMessages([
                    'file' => ['Unsupported import file format. Allowed formats: '.implode(', ', $importConfig->getFormats()).'.'],
                ]);
            }

            $maxBytes = $importConfig->getMaxFileSizeKb() * 1024;
            $size = @filesize($localPath);

            if ($size !== false && $size > $maxBytes) {
                throw ValidationException::withMessages([
                    'file' => ["File exceeds maximum allowed size of {$importConfig->getMaxFileSizeKb()} KB."],
                ]);
            }
        }

        $companionSheets = [];
        $detectedSheets = [];
        $primarySheetName = null;

        if ($extension === 'xlsx') {
            $parsed = $this->workbookReader->read(
                $localPath,
                $importConfig,
                $request,
                $sheetMappings,
                captureUnmappedSheets: $captureUnmappedSheets,
            );
            $headers = $parsed['headers'];
            $rawRows = $parsed['rows'];
            $detectedEncoding = $parsed['detected_encoding'];
            $detectedDelimiter = $parsed['detected_delimiter'];
            $companionSheets = $parsed['companion_sheets'];
            $detectedSheets = $parsed['detected_sheets'];
            $primarySheetName = $parsed['primary_sheet_name'];
        } else {
            [$headers, $rawRows, $detectedEncoding, $detectedDelimiter] = $this->parseCsvFromPath($localPath, $importConfig->shouldDetectEncodingAndDelimiter());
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

        return [
            'extension' => $extension,
            'headers' => $headers,
            'rows' => $rawRows,
            'detected_encoding' => $detectedEncoding,
            'detected_delimiter' => $detectedDelimiter,
            'companion_sheets' => $companionSheets,
            'detected_sheets' => $detectedSheets,
            'primary_sheet_name' => $primarySheetName,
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
        $temp = $this->writeErrorReportToLocalTemp($headers, $rejectedRows, $primarySheetName);

        try {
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
     * Render a formula-sanitized CSV error report to a local temporary file and return its path.
     *
     * @param  list<string>  $headers
     * @param  list<array<string, mixed>>  $rejectedRows
     */
    public function writeErrorReportToLocalTemp(
        array $headers,
        array $rejectedRows,
        ?string $primarySheetName = null,
    ): string {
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
        } catch (Throwable $e) {
            @unlink($temp);

            throw $e;
        }

        return $temp;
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
    private function parseCsvFromPath(string $path, bool $detect): array
    {
        $raw = file_get_contents($path);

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
     * @param  array<string, list<string>>|null  $requestedSlotMappings
     * @return array<string, list<string>>
     */
    public function detectSlotMappings(
        ImportConfig $importConfig,
        array $headers,
        ?array $requestedSlotMappings = null,
    ): array {
        return $this->slotCoalescer->detectSlotMappings($importConfig, $headers, $requestedSlotMappings);
    }

    /**
     * @param  list<string>  $headers
     * @param  array<string, string>|null  $requestedMapping
     * @param  array<string, list<string>>  $slotMappings
     * @return array<string, string>
     */
    public function resolveMapping(
        ImportConfig $importConfig,
        array $headers,
        ?array $requestedMapping = null,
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

    /**
     * Resolve active profile, transforms, column defaults, sheet mappings, match mode, and suggestions.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  list<string>  $headers
     * @param  array<string, mixed>  $companionSheets
     * @param  list<array<string, mixed>>  $detectedSheets
     * @param  array<string, string>|null  $requestedMapping
     * @param  array<string, list<string>>|null  $requestedSlotMappings
     * @param  array<string, string>|null  $requestedSheetMappings
     * @param  array<string, list<array<string, mixed>>>|null  $requestedTransforms
     * @param  array<string, string|int|float|bool|null>|null  $requestedColumnDefaults
     * @param  array<string, mixed>|null  $previousMetadata
     * @return array{
     *     enabled: bool,
     *     active_profile_id: ?string,
     *     profile_auto_matched: bool,
     *     profile_match_reason: 'explicit'|'header_fingerprint'|'default'|null,
     *     profile_match_score: ?float,
     *     mapping_input: ?array<string, string>,
     *     slot_mappings_input: ?array<string, list<string>>,
     *     transforms: array<string, list<array<string, mixed>>>,
     *     column_defaults: array<string, string|int|float|bool|null>,
     *     sheet_mappings: array<string, string>,
     *     match_mode: ImportMatchMode,
     *     suggestions: list<ImportProfileMatchResult>,
     *     warnings: list<string>,
     * }
     */
    private function resolvePreviewPlan(
        AbstractTable $table,
        ImportConfig $importConfig,
        Request $request,
        array $headers,
        array $companionSheets,
        array $detectedSheets,
        ?string $requestedProfileId,
        ?array $requestedMapping,
        ?array $requestedSlotMappings,
        ?array $requestedSheetMappings,
        ?array $requestedTransforms,
        ?array $requestedColumnDefaults,
        ?string $requestedMatchMode,
        bool $hasCustomMapping,
        bool $hasCustomTransforms,
        bool $hasCustomDefaults,
        bool $hasCustomSheetMappings,
        bool $hasCustomMatchMode,
        ?array $previousMetadata = null,
        ?TableConfig $config = null,
        ?bool $canViewProfiles = null,
    ): array {
        $upsertBy = $importConfig->getUpsertBy();
        [$hasConfiguredProfiles, $profilesAuthorized] = $this->authorizeProfilesOrFail(
            table: $table,
            importConfig: $importConfig,
            request: $request,
            config: $config,
            canViewProfiles: $canViewProfiles,
            requestedProfileId: $requestedProfileId,
            requestedTransforms: $requestedTransforms,
            requestedColumnDefaults: $requestedColumnDefaults,
            requestedSheetMappings: $requestedSheetMappings,
            requestedMatchMode: $requestedMatchMode,
        );
        $hasProfiles = $profilesAuthorized;
        $sanitizer = $this->profileSanitizer ?? new ImportProfileSanitizer($this->transformValidator);

        if (! $hasProfiles) {
            if (! $hasConfiguredProfiles) {
                $sanitizer->validateOverrides(
                    importConfig: $importConfig,
                    request: $request,
                    transforms: $hasCustomTransforms ? ($requestedTransforms ?? []) : null,
                    columnDefaults: $hasCustomDefaults ? ($requestedColumnDefaults ?? []) : null,
                    sheetMappings: $hasCustomSheetMappings ? ($requestedSheetMappings ?? []) : null,
                    matchMode: $hasCustomMatchMode ? (string) $requestedMatchMode : null,
                    activeProfile: null,
                    profileId: $requestedProfileId,
                );
            }

            return [
                'enabled' => false,
                'active_profile_id' => null,
                'profile_auto_matched' => false,
                'profile_match_reason' => null,
                'profile_match_score' => null,
                'mapping_input' => $requestedMapping,
                'slot_mappings_input' => $requestedSlotMappings,
                'transforms' => [],
                'column_defaults' => [],
                'sheet_mappings' => [],
                'match_mode' => ImportMatchMode::defaultForUpsertBy($upsertBy),
                'suggestions' => [],
                'warnings' => [],
            ];
        }

        $sheetNames = [];

        foreach ($detectedSheets as $meta) {
            if (is_array($meta) && is_string($meta['name'] ?? null) && $meta['name'] !== '') {
                $sheetNames[] = $meta['name'];
            }
        }

        foreach (array_keys((array) ($companionSheets['unmapped'] ?? [])) as $unmappedName) {
            if (! in_array($unmappedName, $sheetNames, true)) {
                $sheetNames[] = (string) $unmappedName;
            }
        }

        $resolver = $this->profileResolver ?? new ImportMappingProfileResolver($this->profileManager ?? new ImportMappingProfileManager);
        $resolution = $resolver->resolveForPreview(
            table: $table,
            importConfig: $importConfig,
            request: $request,
            headers: $headers,
            detectedSheetNames: $sheetNames,
            requestedProfileId: $requestedProfileId,
            hasExplicitCustomMapping: $hasCustomMapping,
        );

        $activeProfile = $resolution['active_profile'];
        $activeMatch = $resolution['active_match'];

        $validatedOverrides = $sanitizer->validateOverrides(
            importConfig: $importConfig,
            request: $request,
            transforms: $hasCustomTransforms ? ($requestedTransforms ?? []) : null,
            columnDefaults: $hasCustomDefaults ? ($requestedColumnDefaults ?? []) : null,
            sheetMappings: $hasCustomSheetMappings ? ($requestedSheetMappings ?? []) : null,
            matchMode: $hasCustomMatchMode ? (string) $requestedMatchMode : null,
            activeProfile: $activeProfile,
            profileId: $requestedProfileId,
        );

        $mappingInput = match (true) {
            $hasCustomMapping => $requestedMapping,
            $activeMatch !== null && $activeMatch->resolvedMapping !== [] => $activeMatch->resolvedMapping,
            $activeProfile !== null && $activeProfile->mapping !== [] => $activeProfile->mapping,
            default => null,
        };

        $slotInput = match (true) {
            $requestedSlotMappings !== null => $requestedSlotMappings,
            $activeMatch !== null && $activeMatch->resolvedSlotMappings !== [] => $activeMatch->resolvedSlotMappings,
            $activeProfile !== null && $activeProfile->slotMappings !== [] => $activeProfile->slotMappings,
            default => null,
        };

        $transforms = match (true) {
            $hasCustomTransforms => $validatedOverrides['transforms'] ?? [],
            $activeProfile !== null => $activeProfile->transforms,
            $previousMetadata !== null && $requestedProfileId === '' && is_array($previousMetadata['transforms'] ?? null) => $previousMetadata['transforms'],
            default => [],
        };

        $columnDefaults = match (true) {
            $hasCustomDefaults => $validatedOverrides['column_defaults'] ?? [],
            $activeProfile !== null => $activeProfile->columnDefaults,
            $previousMetadata !== null && $requestedProfileId === '' && is_array($previousMetadata['column_defaults'] ?? null) => $previousMetadata['column_defaults'],
            default => [],
        };

        $sheetMappings = match (true) {
            $hasCustomSheetMappings => $validatedOverrides['sheet_mappings'] ?? [],
            $activeMatch !== null && $activeMatch->resolvedSheetMappings !== [] => $activeMatch->resolvedSheetMappings,
            $activeProfile !== null => $activeProfile->sheetMappings,
            $previousMetadata !== null && $requestedProfileId === '' && is_array($previousMetadata['sheet_mappings'] ?? null) => $previousMetadata['sheet_mappings'],
            default => [],
        };

        $fallbackMatchMode = ImportMatchMode::defaultForUpsertBy($upsertBy);

        if ($validatedOverrides['match_mode'] !== null) {
            $matchMode = $validatedOverrides['match_mode'];
        } elseif ($activeProfile !== null) {
            $matchMode = $activeProfile->matchMode;
        } elseif ($previousMetadata !== null && $requestedProfileId === '' && is_string($previousMetadata['match_mode'] ?? null)) {
            $parsedPrev = ImportMatchMode::tryFrom($previousMetadata['match_mode']);
            $matchMode = ($parsedPrev !== null && ($upsertBy !== [] || ! $parsedPrev->requiresUpsertBy()))
                ? $parsedPrev
                : $fallbackMatchMode;
        } else {
            $matchMode = $fallbackMatchMode;
        }

        return [
            'enabled' => true,
            'active_profile_id' => $activeProfile?->id,
            'profile_auto_matched' => $resolution['auto_matched'],
            'profile_match_reason' => $resolution['reason'],
            'profile_match_score' => $resolution['score'],
            'mapping_input' => $mappingInput,
            'slot_mappings_input' => $slotInput,
            'transforms' => $transforms,
            'column_defaults' => $columnDefaults,
            'sheet_mappings' => $sheetMappings,
            'match_mode' => $matchMode,
            'suggestions' => $resolution['suggestions'],
            'warnings' => $resolution['warnings'],
        ];
    }

    /**
     * Persist compact non-empty profile/transform settings into staging metadata without bloating existing non-profile tables.
     *
     * @param  array<string, mixed>  $metadataPayload
     * @param  array<string, mixed>  $resolvedPlan
     */
    private function persistProfileMetadata(array &$metadataPayload, array $resolvedPlan): void
    {
        if ($resolvedPlan['active_profile_id'] !== null) {
            $metadataPayload['profile_id'] = $resolvedPlan['active_profile_id'];
        } else {
            unset($metadataPayload['profile_id']);
        }

        /** @var ImportMatchMode $matchMode */
        $matchMode = $resolvedPlan['match_mode'];

        if (($resolvedPlan['enabled'] ?? false) === true && $matchMode !== ImportMatchMode::Upsert) {
            $metadataPayload['match_mode'] = $matchMode->value;
        } else {
            unset($metadataPayload['match_mode']);
        }

        if ($resolvedPlan['transforms'] !== []) {
            $metadataPayload['transforms'] = $resolvedPlan['transforms'];
        } else {
            unset($metadataPayload['transforms']);
        }

        if ($resolvedPlan['column_defaults'] !== []) {
            $metadataPayload['column_defaults'] = $resolvedPlan['column_defaults'];
        } else {
            unset($metadataPayload['column_defaults']);
        }

        if ($resolvedPlan['sheet_mappings'] !== []) {
            $metadataPayload['sheet_mappings'] = $resolvedPlan['sheet_mappings'];
        } else {
            unset($metadataPayload['sheet_mappings']);
        }
    }

    /**
     * Build the preview wire payload while preserving 100% identical response keys when mapping profiles are not opted in.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  list<string>  $headers
     * @param  array<string, string>  $detectedMapping
     * @param  array<string, mixed>  $evaluation
     * @param  array<string, list<string>>  $detectedSlotMappings
     * @param  list<array<string, mixed>>  $detectedSheets
     * @param  array<string, mixed>  $resolvedPlan
     * @return array<string, mixed>
     */
    private function buildPreviewResponse(
        AbstractTable $table,
        ImportConfig $importConfig,
        Request $request,
        string $importToken,
        array $headers,
        array $detectedMapping,
        string $detectedEncoding,
        string $detectedDelimiter,
        int $totalRows,
        array $evaluation,
        ?string $errorReportUrl,
        array $detectedSlotMappings,
        array $detectedSheets,
        ?string $detectedLayout,
        array $resolvedPlan,
    ): array {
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

        if (($resolvedPlan['enabled'] ?? false) !== true) {
            return $response;
        }

        $profileConfig = $importConfig->getMappingProfileConfig();
        $manager = $this->profileManager ?? new ImportMappingProfileManager;
        $tenantScope = $manager->resolveTenantScope($request);

        $dryRun = null;

        if ($profileConfig === null || $profileConfig->allowsDryRunBreakdown()) {
            $dryRun = $this->dryRunAnalyzer->analyze(
                table: $table,
                importConfig: $importConfig,
                validRows: $evaluation['valid_rows'],
                invalidCount: (int) $evaluation['invalid_count'],
                matchMode: $resolvedPlan['match_mode'],
                request: $request,
                profileId: $resolvedPlan['active_profile_id'],
                tenantScope: $tenantScope,
            );
        }

        $suggestions = array_map(
            static fn (ImportProfileMatchResult $match): array => $match->toSuggestionWireArray(
                canEdit: false,
                canDelete: false,
                asJsonObjects: false,
            ),
            $resolvedPlan['suggestions'],
        );

        /** @var ImportMatchMode $activeMatchMode */
        $activeMatchMode = $resolvedPlan['match_mode'];

        $response['active_profile_id'] = $resolvedPlan['active_profile_id'];
        $response['profile_auto_matched'] = $resolvedPlan['profile_auto_matched'];
        $response['profile_match_reason'] = $resolvedPlan['profile_match_reason'];
        $response['profile_match_score'] = $resolvedPlan['profile_match_score'];
        $response['active_match_mode'] = $activeMatchMode->value;
        $response['active_transforms'] = $resolvedPlan['transforms'];
        $response['active_column_defaults'] = $resolvedPlan['column_defaults'];
        $response['active_sheet_mappings'] = $resolvedPlan['sheet_mappings'];
        $response['suggested_profiles'] = $suggestions;
        $response['dry_run'] = $dryRun;
        $response['profile_warnings'] = $resolvedPlan['warnings'];

        return $response;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<mixed>|null  $requestedTransforms
     * @param  array<mixed>|null  $requestedColumnDefaults
     * @param  array<mixed>|null  $requestedSheetMappings
     * @return array{0: bool, 1: bool}
     */
    private function authorizeProfilesOrFail(
        AbstractTable $table,
        ImportConfig $importConfig,
        Request $request,
        ?TableConfig $config,
        ?bool $canViewProfiles,
        ?string $requestedProfileId,
        ?array $requestedTransforms,
        ?array $requestedColumnDefaults,
        ?array $requestedSheetMappings,
        ?string $requestedMatchMode,
    ): array {
        $hasConfiguredProfiles = $importConfig->hasMappingProfiles();
        $profilesAuthorized = $hasConfiguredProfiles
            && ($canViewProfiles ?? PolicyResolver::authorizeViewImportProfiles(
                $importConfig,
                $table,
                $config ?? $table->resolveConfig(),
                $request,
            ));

        if ($hasConfiguredProfiles && ! $profilesAuthorized) {
            ImportProfileSanitizer::assertOverridesAuthorized(
                profileId: $requestedProfileId,
                transforms: $requestedTransforms,
                columnDefaults: $requestedColumnDefaults,
                sheetMappings: $requestedSheetMappings,
                matchMode: $requestedMatchMode,
                request: $request,
            );
        }

        return [$hasConfiguredProfiles, $profilesAuthorized];
    }
}
