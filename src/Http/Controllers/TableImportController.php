<?php

declare(strict_types=1);

namespace Tabula\Http\Controllers;

use Illuminate\Container\Container;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Enums\XlsxMultiSelectMode;
use Tabula\Exports\ExportManager;
use Tabula\Exports\XlsxWorkbookPlanner;
use Tabula\Http\Concerns\InteractsWithTableRequests;
use Tabula\Imports\ImportColumn;
use Tabula\Imports\ImportConfig;
use Tabula\Imports\ImportExecutor;
use Tabula\Imports\ImportPreviewService;
use Tabula\Imports\Profiles\ImportMappingProfileData;
use Tabula\Imports\Profiles\ImportProfileSanitizer;
use Tabula\Query\TableQueryEngine;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\ActorResolver;
use Tabula\Security\IdempotencyStore;
use Tabula\Security\PolicyResolver;
use Tabula\Security\UnauthorizedMessageResolver;
use Tabula\TableBuilder;

/**
 * Handles import template download, Precognition-safe preview, signed error report CSV, commit, and status polling.
 */
final class TableImportController
{
    use InteractsWithTableRequests;

    public function __construct(
        private readonly TableRouteRegistry $registry,
        private readonly IdempotencyStore $idempotency,
        private readonly ImportPreviewService $previewService,
        private readonly ImportExecutor $executor,
        private readonly ActorResolver $actorResolver,
        private readonly ?ExportManager $exportManager = null,
    ) {}

    public function template(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): StreamedResponse => $this->handleTemplateForTable($table, $request),
            checkContract: false,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleTemplateForTable(AbstractTable $table, Request $request): StreamedResponse
    {
        $config = $table->resolveConfig();
        $builder = TableBuilder::resolve($table, $config, $request);
        $importConfig = $builder->resolveImportConfig();

        if (! $importConfig instanceof ImportConfig) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        if (! PolicyResolver::authorizeImport($importConfig, $table, $config, $request)) {
            throw UnauthorizedMessageResolver::exception($request, 'download import templates');
        }

        $rawFormat = $request->query('format', 'csv');
        $format = strtolower(trim(is_scalar($rawFormat) ? (string) $rawFormat : 'csv'));

        if ($format === '') {
            $format = 'csv';
        }

        if ($format !== 'csv' && (! in_array($format, $importConfig->getFormats(), true) || $format !== 'xlsx')) {
            throw ValidationException::withMessages([
                'format' => ["Unsupported import template format [{$format}]."],
            ]);
        }

        $rawLayout = $request->query('layout');
        $requestedLayout = null;

        if ($rawLayout !== null && $rawLayout !== '') {
            $layoutStr = strtolower(trim(is_scalar($rawLayout) ? (string) $rawLayout : ''));

            if ($layoutStr !== '') {
                $requestedLayout = XlsxMultiSelectMode::tryFrom($layoutStr);

                if ($requestedLayout === null) {
                    throw ValidationException::withMessages([
                        'layout' => ["Unsupported import template layout [{$layoutStr}]."],
                    ]);
                }
            }
        }

        $visibleColumns = array_values(array_filter(
            $builder->columns(),
            static fn (Column $col): bool => $col->isVisible($request),
        ));

        $planner = XlsxWorkbookPlanner::planImportTemplate(
            table: $table,
            tableConfig: $config,
            importConfig: $importConfig,
            displayColumns: $visibleColumns,
            request: $request,
            requestedLayout: $requestedLayout,
            format: $format,
        );

        $includeExample = $importConfig->shouldIncludeExampleRow();
        $extractedExampleValues = [];
        $observedSlots = [];
        $exampleByColKey = [];
        $exampleMatrixSelections = [];

        foreach ($planner->getPrimaryEntries() as $entry) {
            /** @var ImportColumn $impCol */
            $impCol = $entry['column'];
            $colKey = $entry['key'];
            $rawExample = $impCol->getExample();
            $sep = $entry['separator'] !== '' ? $entry['separator'] : ',';

            if ($entry['mode'] === XlsxMultiSelectMode::Slots) {
                $tokens = [];

                if (is_array($rawExample)) {
                    foreach ($rawExample as $item) {
                        $str = is_scalar($item) ? trim((string) $item) : '';

                        if ($str !== '') {
                            $tokens[] = $str;
                        }
                    }
                } elseif (is_scalar($rawExample) && trim((string) $rawExample) !== '') {
                    foreach (explode($sep, (string) $rawExample) as $part) {
                        $trimmed = trim($part);

                        if ($trimmed !== '') {
                            $tokens[] = $trimmed;
                        }
                    }
                }

                $observedSlots[$colKey] = count($tokens);
                $extractedExampleValues[] = $tokens;
                $exampleByColKey[$colKey] = implode(', ', $tokens);

                continue;
            }

            if ($entry['mode'] === XlsxMultiSelectMode::Matrix) {
                $tokens = [];

                if (is_array($rawExample)) {
                    foreach ($rawExample as $item) {
                        $str = is_scalar($item) ? trim((string) $item) : '';

                        if ($str !== '') {
                            $tokens[] = $str;
                        }
                    }

                    $scalarExample = implode($sep, $tokens);
                } else {
                    $scalarExample = is_scalar($rawExample) ? (string) $rawExample : '';

                    if (trim($scalarExample) !== '') {
                        foreach (explode($sep, $scalarExample) as $part) {
                            $trimmed = trim($part);

                            if ($trimmed !== '') {
                                $tokens[] = $trimmed;
                            }
                        }
                    }
                }

                $exampleMatrixSelections[$colKey] = $tokens;
                $extractedExampleValues[] = $scalarExample;
                $exampleByColKey[$colKey] = $scalarExample;

                continue;
            }

            $scalarExample = is_scalar($rawExample) ? (string) $rawExample : '';
            $extractedExampleValues[] = $scalarExample;
            $exampleByColKey[$colKey] = $scalarExample;
        }

        $slotCounts = $planner->resolveFinalSlotCounts($observedSlots);
        $headers = $planner->buildPrimaryHeaders($slotCounts, useKeysForPlainColumns: true);
        $rows = [];

        if ($includeExample) {
            $expandedExample = $planner->expandPrimaryRow($extractedExampleValues, $slotCounts);

            foreach ($expandedExample as $cell) {
                if ($cell !== null && $cell !== '') {
                    $rows[] = $expandedExample;

                    break;
                }
            }
        }

        if ($format === 'xlsx') {
            $companionSheetsPayload = [];

            foreach ($planner->getChildSheetPlans() as $plan) {
                $childSheet = $plan['child_sheet'];
                $compRows = [];

                if ($includeExample && $childSheet->shouldIncludeExampleRow()) {
                    $pKeyVal = $exampleByColKey[$plan['parent_key_column']] ?? '';
                    $pKeyStr = is_scalar($pKeyVal) ? trim((string) $pKeyVal) : '';
                    $childCells = [$pKeyStr];
                    $hasChildCell = false;

                    foreach ($childSheet->getColumns() as $cCol) {
                        $cEx = $cCol->getExample();
                        $cStr = is_scalar($cEx) ? (string) $cEx : '';

                        if (trim($cStr) !== '') {
                            $hasChildCell = true;
                        }

                        $childCells[] = $cStr;
                    }

                    if ($hasChildCell) {
                        $compRows[] = $childCells;
                    }
                }

                $companionSheetsPayload[] = [
                    'sheet_name' => $childSheet->getSheetName(),
                    'sheet_index' => $plan['sheet_index'],
                    'headers' => $plan['headers'],
                    'rows' => $compRows,
                ];
            }

            foreach ($planner->getMatrixSheetPlans() as $mPlan) {
                $matrixCfg = $mPlan['matrix_config'];
                $mRows = [];

                if ($includeExample) {
                    $pKeyVal = $exampleByColKey[$mPlan['parent_key_column']] ?? '';
                    $pKeyStr = is_scalar($pKeyVal) ? trim((string) $pKeyVal) : '';
                    $selectedSet = array_flip($exampleMatrixSelections[$matrixCfg->columnKey] ?? []);

                    if ($pKeyStr !== '') {
                        $mRow = [$pKeyStr];

                        foreach ($mPlan['options'] as $opt) {
                            $mRow[] = isset($selectedSet[$opt]) ? $matrixCfg->checkedValue : null;
                        }

                        $mRows[] = $mRow;
                    }
                }

                $companionSheetsPayload[] = [
                    'sheet_name' => $matrixCfg->sheetName,
                    'sheet_index' => $mPlan['sheet_index'],
                    'headers' => $mPlan['headers'],
                    'rows' => $mRows,
                ];
            }

            $driverOptions = [
                'sheet_name' => $planner->getPrimarySheetName(),
                'workbook_planner' => $planner,
                'slot_counts' => $slotCounts,
                'freeze_header_row' => true,
                'header_row_index' => 1,
            ];

            if ($companionSheetsPayload !== []) {
                $driverOptions['companion_sheets'] = $companionSheetsPayload;
            }

            return $this->resolveExportManager()
                ->driver('xlsx', $driverOptions)
                ->stream($table->name().'-import-template', $headers, $rows);
        }

        $filename = $table->name().'-import-template.csv';

        return new StreamedResponse(static function () use ($headers, $rows): void {
            $stream = fopen('php://output', 'wb');

            if ($stream === false) {
                return;
            }

            try {
                fwrite($stream, "\xEF\xBB\xBF");
                fputcsv($stream, $headers, ',', '"', '');

                if (isset($rows[0])) {
                    $csvRow = array_map(
                        static fn (mixed $v): string => is_scalar($v) ? (string) $v : '',
                        $rows[0],
                    );
                    fputcsv($stream, $csvRow, ',', '"', '');
                }
            } finally {
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ]);
    }

    private function resolveExportManager(): ExportManager
    {
        return $this->exportManager ?? Container::getInstance()->make(ExportManager::class);
    }

    public function preview(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): Response => $this->handlePreviewForTable($table, $request),
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handlePreviewForTable(AbstractTable $table, Request $request): Response
    {
        $config = $table->resolveConfig();
        $importConfig = TableBuilder::resolve($table, $config, $request)->resolveImportConfig();

        if (! $importConfig instanceof ImportConfig) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        if (! PolicyResolver::authorizeImport($importConfig, $table, $config, $request)) {
            throw UnauthorizedMessageResolver::exception($request, 'import data');
        }

        $hasMappingProfiles = $importConfig->hasMappingProfiles();
        $canViewProfiles = $hasMappingProfiles
            && PolicyResolver::authorizeViewImportProfiles($importConfig, $table, $config, $request);

        if ($hasMappingProfiles && ! $canViewProfiles) {
            ImportProfileSanitizer::assertRequestOverridesAuthorized($request);
        }

        [$rawInput, $explicitKeys] = $this->normalizePreviewOrCommitInput($request);
        [$hasExplicitProfileId, $requestedProfileId] = $this->extractProfileIdParam($request);

        $validated = validator($rawInput, [
            'file' => ['required_without:import_token', 'nullable', 'file'],
            'import_token' => ['required_without:file', 'nullable', 'string', 'regex:/^[A-Za-z0-9_-]{1,64}$/'],
            'profile_id' => ['nullable', 'string', 'max:128'],
            'match_mode' => ['nullable', 'string', 'in:insert_only,upsert,update_only,skip_duplicates'],
            'mapping' => ['nullable', 'array'],
            'mapping.*' => ['nullable', 'string', 'max:128'],
            'slot_mappings' => ['nullable', 'array'],
            'slot_mappings.*' => ['nullable', 'array'],
            'slot_mappings.*.*' => ['nullable', 'string', 'max:128'],
            'sheet_mappings' => ['nullable', 'array'],
            'sheet_mappings.*' => ['nullable', 'string', 'max:128'],
            'transforms' => ['nullable', 'array'],
            'column_defaults' => ['nullable', 'array'],
        ])->validate();

        $mapping = null;

        if (isset($explicitKeys['mapping']) && is_array($validated['mapping'] ?? null)) {
            $mapping = [];

            foreach ($validated['mapping'] as $key => $header) {
                $mapping[(string) $key] = is_string($header) ? $header : '';
            }
        }

        $slotMappings = $this->parseSlotMappingsInput($validated['slot_mappings'] ?? null);
        $sheetMappings = is_array($validated['sheet_mappings'] ?? null) ? $validated['sheet_mappings'] : null;
        $transforms = is_array($validated['transforms'] ?? null) ? $validated['transforms'] : null;
        $columnDefaults = is_array($validated['column_defaults'] ?? null) ? $validated['column_defaults'] : null;
        $matchMode = is_string($validated['match_mode'] ?? null) && $validated['match_mode'] !== ''
            ? $validated['match_mode']
            : null;
        $isPrecognition = $this->isPrecognition($request);

        $file = $request->file('file');

        if ($file instanceof UploadedFile) {
            $result = $this->previewService->preview(
                table: $table,
                config: $config,
                importConfig: $importConfig,
                file: $file,
                request: $request,
                requestedMapping: $mapping,
                precognitionOnly: $isPrecognition,
                requestedSlotMappings: $slotMappings,
                requestedProfileId: $requestedProfileId,
                requestedTransforms: $transforms,
                requestedColumnDefaults: $columnDefaults,
                requestedSheetMappings: $sheetMappings,
                requestedMatchMode: $matchMode,
                hasExplicitMapping: isset($explicitKeys['mapping']),
                hasExplicitTransforms: isset($explicitKeys['transforms']),
                hasExplicitColumnDefaults: isset($explicitKeys['column_defaults']),
                hasExplicitSheetMappings: isset($explicitKeys['sheet_mappings']),
                hasExplicitMatchMode: isset($explicitKeys['match_mode']),
                canViewProfiles: $canViewProfiles,
            );
        } else {
            $importToken = is_string($validated['import_token'] ?? null) ? $validated['import_token'] : '';

            if ($importToken === '') {
                throw ValidationException::withMessages([
                    'file' => ['A valid import file or import_token is required.'],
                ]);
            }

            $result = $this->previewService->repreview(
                table: $table,
                config: $config,
                importConfig: $importConfig,
                importToken: $importToken,
                request: $request,
                requestedProfileId: $requestedProfileId,
                requestedMapping: $mapping,
                requestedSlotMappings: $slotMappings,
                requestedSheetMappings: $sheetMappings,
                requestedTransforms: $transforms,
                requestedColumnDefaults: $columnDefaults,
                requestedMatchMode: $matchMode,
                precognitionOnly: $isPrecognition,
                hasExplicitProfileId: $hasExplicitProfileId,
                hasExplicitMapping: isset($explicitKeys['mapping']),
                hasExplicitSlotMappings: isset($explicitKeys['slot_mappings']),
                hasExplicitSheetMappings: isset($explicitKeys['sheet_mappings']),
                hasExplicitTransforms: isset($explicitKeys['transforms']),
                hasExplicitColumnDefaults: isset($explicitKeys['column_defaults']),
                hasExplicitMatchMode: isset($explicitKeys['match_mode']),
                canViewProfiles: $canViewProfiles,
            );
        }

        if ($isPrecognition) {
            return $this->precognitionSuccessResponse();
        }

        return response()->json($this->serializePreviewEmptyMapsAsObjects($result));
    }

    public function store(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): Response => $this->handleStoreForTable($table, $request),
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleStoreForTable(AbstractTable $table, Request $request): Response
    {
        $config = $table->resolveConfig();
        $importConfig = TableBuilder::resolve($table, $config, $request)->resolveImportConfig();

        if (! $importConfig instanceof ImportConfig) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        if (! PolicyResolver::authorizeImport($importConfig, $table, $config, $request)) {
            throw UnauthorizedMessageResolver::exception($request, 'import data');
        }

        $hasMappingProfiles = $importConfig->hasMappingProfiles();
        $canViewProfiles = $hasMappingProfiles
            && PolicyResolver::authorizeViewImportProfiles($importConfig, $table, $config, $request);

        if ($hasMappingProfiles && ! $canViewProfiles) {
            ImportProfileSanitizer::assertRequestOverridesAuthorized($request);
        }

        return $this->idempotency->execute($request, $table->name(), 'import', function () use ($table, $config, $importConfig, $request, $canViewProfiles): Response {
            [$rawInput] = $this->normalizePreviewOrCommitInput($request);
            [, $requestedProfileId] = $this->extractProfileIdParam($request);

            $validated = validator($rawInput, [
                'import_token' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{1,64}$/'],
                'mapping' => ['present', 'array'],
                'mapping.*' => ['nullable', 'string', 'max:128'],
                'slot_mappings' => ['nullable', 'array'],
                'slot_mappings.*' => ['nullable', 'array'],
                'slot_mappings.*.*' => ['nullable', 'string', 'max:128'],
                'sheet_mappings' => ['nullable', 'array'],
                'sheet_mappings.*' => ['nullable', 'string', 'max:128'],
                'profile_id' => ['nullable', 'string', 'max:128'],
                'match_mode' => ['nullable', 'string', 'in:insert_only,upsert,update_only,skip_duplicates'],
                'transforms' => ['nullable', 'array'],
                'column_defaults' => ['nullable', 'array'],
                'skip_invalid_rows' => ['required', 'boolean'],
            ])->validate();

            $mapping = [];

            foreach ($validated['mapping'] as $key => $header) {
                $mapping[(string) $key] = is_string($header) ? $header : '';
            }

            $slotMappings = $this->parseSlotMappingsInput($validated['slot_mappings'] ?? null);
            $sheetMappings = is_array($validated['sheet_mappings'] ?? null) ? $validated['sheet_mappings'] : null;
            $transforms = is_array($validated['transforms'] ?? null) ? $validated['transforms'] : null;
            $columnDefaults = is_array($validated['column_defaults'] ?? null) ? $validated['column_defaults'] : null;
            $matchMode = is_string($validated['match_mode'] ?? null) && $validated['match_mode'] !== ''
                ? $validated['match_mode']
                : null;

            $outcome = $this->executor->commit(
                table: $table,
                config: $config,
                importConfig: $importConfig,
                importToken: (string) $validated['import_token'],
                mapping: $mapping,
                skipInvalidRows: (bool) $validated['skip_invalid_rows'],
                request: $request,
                slotMappings: $slotMappings,
                profileId: $requestedProfileId,
                transforms: $transforms,
                columnDefaults: $columnDefaults,
                sheetMappings: $sheetMappings,
                matchMode: $matchMode,
                canViewProfiles: $canViewProfiles,
            );

            TableQueryEngine::markFreshWriteSession($request, $table, $config);

            return response()->json($outcome['body'], $outcome['http_status']);
        });
    }

    public function status(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleStatusForTable($table, $request),
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleStatusForTable(AbstractTable $table, Request $request): JsonResponse
    {
        $importId = (string) $request->route('importId', '');
        $config = $table->resolveConfig();
        $importConfig = TableBuilder::resolve($table, $config, $request)->resolveImportConfig();

        if (! $importConfig instanceof ImportConfig) {
            return $this->notFoundResponse();
        }

        if (! PolicyResolver::authorizeImport($importConfig, $table, $config, $request)) {
            return $this->unauthorizedResponse($request, 'import data');
        }

        $record = $this->previewService->readMetadata($importId);

        if ($record === null || ($record['table_name'] ?? null) !== $table->name()) {
            return $this->notFoundResponse();
        }

        $actorId = $this->actorResolver->resolve($request);

        if (($record['owner_id'] ?? null) !== $actorId) {
            return $this->unauthorizedResponse($request, 'import data');
        }

        return response()->json([
            'import_id' => $record['import_id'],
            'status' => $record['status'],
            'processed_rows' => (int) ($record['processed_rows'] ?? 0),
            'total_rows' => $record['total_rows'] ?? null,
            'imported' => (int) ($record['imported'] ?? 0),
            'updated' => (int) ($record['updated'] ?? 0),
            'skipped' => (int) ($record['skipped'] ?? 0),
            'error_report_url' => $record['error_report_url'] ?? null,
            'error' => $record['error'] ?? null,
        ]);
    }

    public function errors(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): Response => $this->handleErrorsForTable($table, $request),
            checkContract: false,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleErrorsForTable(AbstractTable $table, Request $request): Response
    {
        $importId = (string) $request->route('importId', '');
        $config = $table->resolveConfig();

        if (! URL::hasValidSignature($request, absolute: false) && ! URL::hasValidSignature($request, absolute: true)) {
            return $this->unauthorizedResponse($request, 'import data');
        }

        $importConfig = TableBuilder::resolve($table, $config, $request)->resolveImportConfig();

        if (! $importConfig instanceof ImportConfig) {
            return $this->notFoundResponse();
        }

        if (! PolicyResolver::authorizeImport($importConfig, $table, $config, $request)) {
            return $this->unauthorizedResponse($request, 'import data');
        }

        $record = $this->previewService->readMetadata($importId);

        if ($record === null || ($record['table_name'] ?? null) !== $table->name()) {
            return $this->notFoundResponse();
        }

        $actorId = $this->actorResolver->resolve($request);

        if (($record['owner_id'] ?? null) !== $actorId) {
            return $this->unauthorizedResponse($request, 'import data');
        }

        $disk = $this->previewService->disk();
        $path = $record['error_report_path'] ?? null;

        if (! is_string($path) || $path === '' || ! Storage::disk($disk)->exists($path)) {
            return $this->notFoundResponse();
        }

        return Storage::disk($disk)->download($path, $table->name()."-import-errors-{$importId}.csv", [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * @return array<string, list<string>>|null
     */
    private function parseSlotMappingsInput(mixed $raw): ?array
    {
        if (! is_array($raw)) {
            return null;
        }

        $parsed = [];

        foreach ($raw as $key => $headersList) {
            if (! is_array($headersList)) {
                continue;
            }

            $parsed[(string) $key] = array_values(array_map(
                static fn (mixed $h): string => is_string($h) ? $h : '',
                $headersList,
            ));
        }

        return $parsed;
    }

    /**
     * Decode optional FormData JSON strings on preview/commit map parameters while tracking explicitly supplied keys.
     *
     * @return array{0: array<string, mixed>, 1: array<string, true>}
     */
    private function normalizePreviewOrCommitInput(Request $request): array
    {
        $input = $request->all();
        $explicit = [];

        foreach (['mapping', 'slot_mappings', 'sheet_mappings', 'transforms', 'column_defaults', 'match_mode', 'profile_id'] as $key) {
            if (array_key_exists($key, $input)) {
                $explicit[$key] = true;
            }
        }

        foreach (['mapping', 'slot_mappings', 'sheet_mappings', 'transforms', 'column_defaults'] as $jsonKey) {
            if (array_key_exists($jsonKey, $input) && is_string($input[$jsonKey])) {
                $trimmed = trim($input[$jsonKey]);

                if ($trimmed === '') {
                    $input[$jsonKey] = null;

                    continue;
                }

                $decoded = json_decode($trimmed, true);

                if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded)) {
                    throw ValidationException::withMessages([
                        $jsonKey => ["The {$jsonKey} field must be valid JSON object or array."],
                    ]);
                }

                $input[$jsonKey] = $decoded;
            }
        }

        return [$input, $explicit];
    }

    /**
     * Preserve distinction between omitted profile_id (null -> auto-match) and explicit empty string '' (disable auto-match).
     *
     * @return array{0: bool, 1: ?string}
     */
    private function extractProfileIdParam(Request $request): array
    {
        if ($request->isJson()) {
            $rawBody = json_decode((string) $request->getContent(), true);

            if (is_array($rawBody) && array_key_exists('profile_id', $rawBody)) {
                $raw = $rawBody['profile_id'];

                if ($raw === '') {
                    return [true, ''];
                }

                return [true, is_string($raw) && trim($raw) !== '' ? trim($raw) : null];
            }

            return [false, null];
        }

        if (! $request->exists('profile_id')) {
            return [false, null];
        }

        $val = $request->input('profile_id');

        if (is_string($val) && trim($val) !== '') {
            return [true, trim($val)];
        }

        return [true, ''];
    }

    /**
     * @param  array<string, mixed>  $response
     * @return array<string, mixed>
     */
    private function serializePreviewEmptyMapsAsObjects(array $response): array
    {
        foreach (['detected_mapping', 'active_transforms', 'active_column_defaults', 'active_sheet_mappings'] as $mapKey) {
            if (array_key_exists($mapKey, $response) && is_array($response[$mapKey])) {
                $response[$mapKey] = ImportMappingProfileData::mapOrObject($response[$mapKey]);
            }
        }

        if (isset($response['suggested_profiles']) && is_array($response['suggested_profiles'])) {
            foreach ($response['suggested_profiles'] as $idx => $suggestion) {
                if (! is_array($suggestion) || ! is_array($suggestion['profile'] ?? null)) {
                    continue;
                }

                $profileArr = $suggestion['profile'];

                foreach (['mapping', 'header_aliases', 'slot_mappings', 'sheet_mappings', 'transforms', 'column_defaults'] as $pKey) {
                    if (array_key_exists($pKey, $profileArr) && is_array($profileArr[$pKey])) {
                        $profileArr[$pKey] = ImportMappingProfileData::mapOrObject($profileArr[$pKey]);
                    }
                }

                $response['suggested_profiles'][$idx]['profile'] = $profileArr;
            }
        }

        return $response;
    }
}
