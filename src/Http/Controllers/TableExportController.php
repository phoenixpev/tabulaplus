<?php

declare(strict_types=1);

namespace Tabula\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Enums\ExecutionMode;
use Tabula\Enums\PaginationMode;
use Tabula\Enums\XlsxMultiSelectMode;
use Tabula\Events\TableExportDownloaded;
use Tabula\Events\TableExportRequested;
use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\ExportManager;
use Tabula\Exports\ExportRunner;
use Tabula\Exports\ExportStatusManager;
use Tabula\Http\Concerns\InteractsWithTableRequests;
use Tabula\Jobs\GenerateTableExportJob;
use Tabula\Query\TableExecutionContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Query\TableRequestValidator;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\ActorResolver;
use Tabula\Security\IdempotencyStore;
use Tabula\Security\PolicyResolver;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\TableBuilder;

/**
 * Handles POST {uri}/export, GET {uri}/export/{exportId}, and signed GET {uri}/export/{exportId}/download.
 */
final class TableExportController
{
    use InteractsWithTableRequests;

    public function __construct(
        private readonly TableRouteRegistry $registry,
        private readonly IdempotencyStore $idempotency,
        private readonly TableRequestValidator $validator,
        private readonly TableQueryEngine $engine,
        private readonly RowKeyEncoderManager $rowKeyEncoders,
        private readonly ActorResolver $actorResolver,
        private readonly ExportManager $exportManager,
        private readonly ExportStatusManager $statusManager,
    ) {}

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
        $exportConfig = $table->export();

        if (! $exportConfig instanceof ExportConfig) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        if (! PolicyResolver::authorizeExport($exportConfig, $table, $config, $request)) {
            throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
        }

        $builder = TableBuilder::resolve($table, $config, $request);

        return $this->idempotency->execute($request, $table->name(), 'export', function () use ($table, $config, $exportConfig, $builder, $request): Response {
            $allowedFormats = $exportConfig->getFormatKeys();

            $validatedMeta = $request->validate([
                'format' => ['required', 'string', Rule::in($allowedFormats)],
                'scope' => ['nullable', 'string', Rule::in(['filtered', 'selected', 'page'])],
                'columns' => ['nullable', 'array'],
                'columns.*' => ['string', 'max:128'],
                'keys' => ['nullable', 'array'],
                'keys.*' => ['string'],
                'excluded_keys' => ['nullable', 'array'],
                'excluded_keys.*' => ['string'],
                'expected_count' => ['nullable', 'integer', 'min:0'],
                'xlsx_layout' => ['nullable', 'string', Rule::in($exportConfig->getAllowedMultiSelectModeValues())],
                'query' => ['nullable', 'array'],
            ]);

            $format = strtolower((string) $validatedMeta['format']);
            $scope = (string) ($validatedMeta['scope'] ?? 'filtered');
            $requestedLayout = isset($validatedMeta['xlsx_layout']) && is_string($validatedMeta['xlsx_layout']) && $validatedMeta['xlsx_layout'] !== ''
                ? XlsxMultiSelectMode::from($validatedMeta['xlsx_layout'])
                : null;

            if (! $exportConfig->allowsScopeSelection() && $scope !== 'filtered') {
                throw ValidationException::withMessages([
                    'scope' => ['Scope selection is disabled for this export.'],
                ]);
            }

            $requestedColumns = isset($validatedMeta['columns']) && is_array($validatedMeta['columns'])
                ? array_values($validatedMeta['columns'])
                : [];
            $exportColumns = ExportRunner::resolveColumns(
                $builder,
                $config,
                $request,
                $requestedColumns,
                $exportConfig,
                strict: true,
            );

            $csvFallbackHeader = $format === 'csv'
                ? ExportRunner::resolveCsvFallbackHeader($exportConfig, $exportColumns, $request, $requestedLayout)
                : null;

            $rawIds = [];

            if ($scope === 'selected') {
                $tokens = isset($validatedMeta['keys']) && is_array($validatedMeta['keys']) ? $validatedMeta['keys'] : [];

                if ($tokens === []) {
                    throw ValidationException::withMessages([
                        'keys' => ['At least one row must be selected for selected export.'],
                    ]);
                }

                foreach ($tokens as $token) {
                    try {
                        $rawIds[] = $this->decodeRowKey($table, $config, $request, (string) $token);
                    } catch (InvalidRowKeyException) {
                        return $this->unauthorizedResponse();
                    }
                }

                $rawIds = array_values(array_unique($rawIds));
            }

            $excludedIds = [];

            if ($scope === 'filtered' && isset($validatedMeta['excluded_keys']) && is_array($validatedMeta['excluded_keys'])) {
                foreach ($validatedMeta['excluded_keys'] as $token) {
                    try {
                        $excludedIds[] = $this->decodeRowKey($table, $config, $request, (string) $token);
                    } catch (InvalidRowKeyException) {
                        return $this->unauthorizedResponse();
                    }
                }

                $excludedIds = array_values(array_unique($excludedIds));
            }

            $queryInput = isset($validatedMeta['query']) && is_array($validatedMeta['query'])
                ? $validatedMeta['query']
                : [];
            $state = $this->validator->validateQueryStateArray($table, $config, $queryInput, $request);
            $queryContext = ExportRunner::buildQueryContext($table, $config, $state, $request, $builder);

            $mode = $exportConfig->getMode();
            $paginationMode = $config->getPaginationMode();
            $preloadPage = $scope === 'page'
                && $paginationMode !== PaginationMode::None
                && (
                    $mode === ExecutionMode::Sync
                    || ($mode === ExecutionMode::Auto && max(1, $state->perPage) <= $exportConfig->getQueueThreshold())
                );

            $customDataSource = $table->dataSource();
            $query = null;
            $cachedPageModels = null;

            if ($customDataSource !== null) {
                $actualCount = ExportRunner::countDataSourceRows(
                    $customDataSource,
                    $config,
                    $queryContext,
                    $scope,
                    $rawIds,
                    $excludedIds,
                );
            } else {
                $activeChildSheets = $format === 'xlsx'
                    ? ExportRunner::collectActiveChildSheets($exportConfig, $exportColumns, $request, $requestedLayout)
                    : [];

                $query = ExportRunner::buildEloquentExportQuery(
                    $table,
                    $config,
                    $queryContext,
                    $this->engine,
                    $exportColumns,
                    $scope,
                    $rawIds,
                    $excludedIds,
                    $activeChildSheets,
                    $request,
                );
                $actualCount = ExportRunner::countRows(
                    $query,
                    $scope,
                    $state->page,
                    $state->perPage,
                    $cachedPageModels,
                    $paginationMode,
                    preloadPage: $preloadPage,
                );
            }

            if ($request->has('expected_count') && $request->input('expected_count') !== null) {
                $expectedCount = (int) $request->input('expected_count');

                if ($expectedCount !== $actualCount) {
                    return response()->json([
                        'message' => trans('tabula::tabula.errors.selection_drift'),
                        'code' => 'selection_drift',
                        'expected_count' => $expectedCount,
                        'actual_count' => $actualCount,
                    ], 409);
                }
            }

            if ($actualCount > $exportConfig->getMaxRows()) {
                throw ValidationException::withMessages([
                    'scope' => ["Export rows ({$actualCount}) exceed maximum allowed ({$exportConfig->getMaxRows()})."],
                ]);
            }

            $isQueued = $mode === ExecutionMode::Queued
                || ($mode === ExecutionMode::Auto && $actualCount > $exportConfig->getQueueThreshold());

            $exportId = (string) Str::ulid();
            $actorId = $this->actorResolver->resolve($request);
            $filename = $exportConfig->resolveFilename($request, $table->name());
            $metadataHeader = $exportConfig->hasMetadataHeader()
                ? $this->buildMetadataHeader($table, $state, $request, $actorId)
                : [];
            $watermark = $exportConfig->resolveWatermark($request);
            $password = $exportConfig->resolvePassword($request);
            $sanitizeFormulas = $exportConfig->shouldSanitizeFormulas();
            $columnKeys = array_map(static fn (Column $c): string => $c->getKey(), $exportColumns);

            $this->dispatchEvent(new TableExportRequested(
                tableClass: $table::class,
                tableName: $table->name(),
                exportId: $exportId,
                format: $format,
                scope: $scope,
                mode: $isQueued ? 'queued' : 'sync',
                user: $request->user(),
                ip: $request->ip(),
            ));

            if (! $isQueued) {
                $prepared = ExportRunner::prepareWorkbookExport(
                    table: $table,
                    config: $config,
                    exportConfig: $exportConfig,
                    queryContext: $queryContext,
                    exportColumns: $exportColumns,
                    request: $request,
                    format: $format,
                    scope: $scope,
                    rawIds: $rawIds,
                    excludedIds: $excludedIds,
                    query: $query,
                    preloadedPageModels: $cachedPageModels,
                    chunkSize: $exportConfig->getChunkSize(),
                    requestedLayout: $requestedLayout,
                    metadataHeader: $metadataHeader,
                    watermark: $watermark,
                    password: $password,
                    sanitizeFormulas: $sanitizeFormulas,
                );

                $driver = $this->exportManager->driver($format, $prepared['driver_options']);
                $spools = $prepared['spools'];
                $innerResponse = $driver->stream($filename, $prepared['headers'], $prepared['rows']);

                if ($spools === []) {
                    if ($prepared['csv_fallback'] !== null) {
                        $innerResponse->headers->set('X-Tabula-Export-Fallback', $prepared['csv_fallback']);
                    }

                    return $innerResponse;
                }

                $wrappedHeaders = $innerResponse->headers->all();

                if ($prepared['csv_fallback'] !== null) {
                    $wrappedHeaders['X-Tabula-Export-Fallback'] = $prepared['csv_fallback'];
                }

                return new StreamedResponse(static function () use ($innerResponse, $spools): void {
                    try {
                        $innerResponse->sendContent();
                    } finally {
                        foreach ($spools as $spool) {
                            $spool->cleanup();
                        }
                    }
                }, $innerResponse->getStatusCode(), $wrappedHeaders);
            }

            $ttlMinutes = $this->statusManager->ttlMinutes();

            $this->statusManager->put($exportId, [
                'export_id' => $exportId,
                'table_name' => $table->name(),
                'owner_id' => $actorId,
                'status' => 'pending',
                'format' => $format,
                'processed_rows' => 0,
                'total_rows' => $actualCount,
                'download_url' => null,
                'error' => null,
                'expires_at' => CarbonImmutable::now()->addMinutes($ttlMinutes)->toIso8601String(),
            ], $ttlMinutes);

            $executionContext = TableExecutionContext::capture(
                table: $table,
                config: $config,
                state: $state,
                request: $request,
                actorId: $actorId,
            );

            $job = new GenerateTableExportJob(
                exportId: $exportId,
                executionContext: $executionContext,
                format: $format,
                scope: $scope,
                columnKeys: $columnKeys,
                rawIds: $rawIds,
                excludedIds: $excludedIds,
                filename: $filename,
                metadataHeader: $metadataHeader,
                watermark: $watermark,
                password: $password,
                sanitizeFormulas: $sanitizeFormulas,
                chunkSize: $exportConfig->getChunkSize(),
                xlsxLayout: $requestedLayout?->value,
            );

            if ($exportConfig->getQueueConnection() !== null) {
                $job->onConnection($exportConfig->getQueueConnection());
            }

            if ($exportConfig->getQueue() !== null) {
                $job->onQueue($exportConfig->getQueue());
            }

            dispatch($job);

            $queuedResponse = response()->json([
                'mode' => 'queued',
                'export_id' => $exportId,
                'status' => 'pending',
                'status_url' => $this->registry->exportStatusUrl($table, $config, $exportId),
                'poll_interval_ms' => 2000,
            ], 202);

            if ($csvFallbackHeader !== null) {
                $queuedResponse->header('X-Tabula-Export-Fallback', $csvFallbackHeader);
            }

            return $queuedResponse;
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
        $exportId = (string) $request->route('exportId', '');
        $config = $table->resolveConfig();
        $exportConfig = $table->export();

        if (! $exportConfig instanceof ExportConfig) {
            return $this->notFoundResponse();
        }

        if (! PolicyResolver::authorizeExport($exportConfig, $table, $config, $request)) {
            return $this->unauthorizedResponse();
        }

        $record = $this->statusManager->get($exportId);

        if ($record === null || ($record['table_name'] ?? null) !== $table->name()) {
            return $this->notFoundResponse();
        }

        $actorId = $this->actorResolver->resolve($request);

        if (($record['owner_id'] ?? null) !== $actorId) {
            return $this->unauthorizedResponse();
        }

        return response()->json([
            'export_id' => $record['export_id'],
            'status' => $record['status'],
            'processed_rows' => (int) ($record['processed_rows'] ?? 0),
            'total_rows' => $record['total_rows'] ?? null,
            'download_url' => $record['download_url'] ?? null,
            'error' => $record['error'] ?? null,
        ]);
    }

    public function download(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): Response => $this->handleDownloadForTable($table, $request),
            checkContract: false,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleDownloadForTable(AbstractTable $table, Request $request): Response
    {
        $exportId = (string) $request->route('exportId', '');
        $config = $table->resolveConfig();

        if (! URL::hasValidSignature($request, absolute: false) && ! URL::hasValidSignature($request, absolute: true)) {
            return $this->unauthorizedResponse();
        }

        $exportConfig = $table->export();

        if (! $exportConfig instanceof ExportConfig) {
            return $this->notFoundResponse();
        }

        if (! PolicyResolver::authorizeExport($exportConfig, $table, $config, $request)) {
            return $this->unauthorizedResponse();
        }

        $record = $this->statusManager->get($exportId);

        if ($record === null || ($record['table_name'] ?? null) !== $table->name()) {
            return $this->notFoundResponse();
        }

        $actorId = $this->actorResolver->resolve($request);

        if (($record['owner_id'] ?? null) !== $actorId) {
            return $this->unauthorizedResponse();
        }

        $disk = $record['disk'] ?? null;
        $path = $record['path'] ?? null;
        $filename = is_string($record['filename'] ?? null) ? $record['filename'] : "export-{$exportId}.csv";

        if (! is_string($disk) || $disk === '' || ! is_string($path) || $path === '' || ! Storage::disk($disk)->exists($path)) {
            return $this->notFoundResponse();
        }

        $this->dispatchEvent(new TableExportDownloaded(
            tableClass: $table::class,
            exportId: $exportId,
            user: $request->user(),
            ip: $request->ip(),
            format: (string) ($record['format'] ?? 'csv'),
            rowCount: (int) ($record['total_rows'] ?? $record['processed_rows'] ?? 0),
        ));

        return Storage::disk($disk)->download($path, $filename);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return list<list<scalar|null>>
     */
    private function buildMetadataHeader(AbstractTable $table, TableQueryState $state, Request $request, string $actorId): array
    {
        $user = $request->user();
        $exportedBy = $user !== null
            ? (string) ($user->email ?? $user->name ?? $actorId)
            : $actorId;

        $activeFilters = [];

        foreach ($state->filters as $key => $value) {
            if ($value !== null && $value !== '' && $value !== []) {
                $activeFilters[$key] = $value;
            }
        }

        if ($state->search !== '') {
            $activeFilters['search'] = $state->search;
        }

        if ($state->tab !== null) {
            $activeFilters['tab'] = $state->tab;
        }

        $filterSummary = $activeFilters === []
            ? 'None'
            : json_encode($activeFilters, JSON_THROW_ON_ERROR);

        return [
            ['Report', Str::headline($table->name())],
            ['Exported By', $exportedBy],
            ['Exported At (UTC)', CarbonImmutable::now('UTC')->toIso8601ZuluString()],
            ['Filters', $filterSummary],
        ];
    }
}
