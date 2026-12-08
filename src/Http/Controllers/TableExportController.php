<?php

declare(strict_types=1);

namespace Tabula\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Enums\ExecutionMode;
use Tabula\Enums\PaginationMode;
use Tabula\Events\TableExportDownloaded;
use Tabula\Events\TableExportRequested;
use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\ExportManager;
use Tabula\Exports\ExportRunner;
use Tabula\Exports\ExportStatusManager;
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
use Tabula\TableConfig;

/**
 * Handles POST {uri}/export, GET {uri}/export/{exportId}, and signed GET {uri}/export/{exportId}/download.
 */
final class TableExportController
{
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

    public function store(Request $request): Response
    {
        $mismatch = $this->registry->contractMismatchResponse($request);

        if ($mismatch !== null) {
            return $mismatch;
        }

        [, $table] = $this->registry->resolveAuthorizedTable($request);

        return $this->handleStoreForTable($table, $request);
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

        foreach ($builder->columns() as $column) {
            $column->assertValidEditableConfiguration();
        }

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
                'query' => ['nullable', 'array'],
            ]);

            $format = strtolower((string) $validatedMeta['format']);
            $scope = (string) ($validatedMeta['scope'] ?? 'filtered');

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
                        return response()->json([
                            'message' => trans('tabula::tabula.errors.unauthorized'),
                        ], 403);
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
                        return response()->json([
                            'message' => trans('tabula::tabula.errors.unauthorized'),
                        ], 403);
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
                $query = ExportRunner::buildEloquentExportQuery(
                    $table,
                    $config,
                    $queryContext,
                    $this->engine,
                    $exportColumns,
                    $scope,
                    $rawIds,
                    $excludedIds,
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

            $driverOptions = ExportRunner::buildXlsxDriverOptions(
                table: $table,
                exportConfig: $exportConfig,
                exportColumns: $exportColumns,
                request: $request,
                metadataHeader: $metadataHeader,
                watermark: $watermark,
                password: $password,
                sanitizeFormulas: $sanitizeFormulas,
                includeXlsxLookups: ! $isQueued && $format === 'xlsx',
            );

            $driver = $this->exportManager->driver($format, $driverOptions);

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
                $headers = array_map(static fn (Column $col): string => $col->getLabel(), $exportColumns);
                $rowsGenerator = $customDataSource !== null
                    ? ExportRunner::streamDataSourceRows(
                        dataSource: $customDataSource,
                        table: $table,
                        config: $config,
                        queryContext: $queryContext,
                        scope: $scope,
                        rawIds: $rawIds,
                        excludedIds: $excludedIds,
                        exportColumns: $exportColumns,
                        request: $request,
                        chunkSize: $exportConfig->getChunkSize(),
                    )
                    : ExportRunner::streamEloquentRows(
                        query: $query,
                        columns: $exportColumns,
                        scope: $scope,
                        page: $state->page,
                        perPage: $state->perPage,
                        chunkSize: $exportConfig->getChunkSize(),
                        preloadedPageModels: $cachedPageModels,
                        table: $table,
                        config: $config,
                        queryContext: $queryContext,
                        request: $request,
                        paginationMode: $paginationMode,
                    );

                return $driver->stream($filename, $headers, $rowsGenerator);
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
            );

            if ($exportConfig->getQueueConnection() !== null) {
                $job->onConnection($exportConfig->getQueueConnection());
            }

            if ($exportConfig->getQueue() !== null) {
                $job->onQueue($exportConfig->getQueue());
            }

            dispatch($job);

            return response()->json([
                'mode' => 'queued',
                'export_id' => $exportId,
                'status' => 'pending',
                'status_url' => $this->registry->exportStatusUrl($table, $config, $exportId),
                'poll_interval_ms' => 2000,
            ], 202);
        });
    }

    public function status(Request $request): JsonResponse
    {
        $mismatch = $this->registry->contractMismatchResponse($request);

        if ($mismatch !== null) {
            return $mismatch;
        }

        [, $table] = $this->registry->resolveAuthorizedTable($request);

        return $this->handleStatusForTable($table, $request);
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
            return response()->json([
                'message' => trans('tabula::tabula.errors.not_found'),
            ], 404);
        }

        if (! PolicyResolver::authorizeExport($exportConfig, $table, $config, $request)) {
            return response()->json([
                'message' => trans('tabula::tabula.errors.unauthorized'),
            ], 403);
        }

        $record = $this->statusManager->get($exportId);

        if ($record === null || ($record['table_name'] ?? null) !== $table->name()) {
            return response()->json([
                'message' => trans('tabula::tabula.errors.not_found'),
            ], 404);
        }

        $actorId = $this->actorResolver->resolve($request);

        if (($record['owner_id'] ?? null) !== $actorId) {
            return response()->json([
                'message' => trans('tabula::tabula.errors.unauthorized'),
            ], 403);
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

    public function download(Request $request): Response
    {
        [, $table] = $this->registry->resolveAuthorizedTable($request);

        return $this->handleDownloadForTable($table, $request);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleDownloadForTable(AbstractTable $table, Request $request): Response
    {
        $exportId = (string) $request->route('exportId', '');
        $config = $table->resolveConfig();

        if (! URL::hasValidSignature($request, absolute: false) && ! URL::hasValidSignature($request, absolute: true)) {
            return response()->json([
                'message' => trans('tabula::tabula.errors.unauthorized'),
            ], 403);
        }

        $exportConfig = $table->export();

        if (! $exportConfig instanceof ExportConfig) {
            return response()->json([
                'message' => trans('tabula::tabula.errors.not_found'),
            ], 404);
        }

        if (! PolicyResolver::authorizeExport($exportConfig, $table, $config, $request)) {
            return response()->json([
                'message' => trans('tabula::tabula.errors.unauthorized'),
            ], 403);
        }

        $record = $this->statusManager->get($exportId);

        if ($record === null || ($record['table_name'] ?? null) !== $table->name()) {
            return response()->json([
                'message' => trans('tabula::tabula.errors.not_found'),
            ], 404);
        }

        $actorId = $this->actorResolver->resolve($request);

        if (($record['owner_id'] ?? null) !== $actorId) {
            return response()->json([
                'message' => trans('tabula::tabula.errors.unauthorized'),
            ], 403);
        }

        $disk = $record['disk'] ?? null;
        $path = $record['path'] ?? null;
        $filename = is_string($record['filename'] ?? null) ? $record['filename'] : "export-{$exportId}.csv";

        if (! is_string($disk) || $disk === '' || ! is_string($path) || $path === '' || ! Storage::disk($disk)->exists($path)) {
            return response()->json([
                'message' => trans('tabula::tabula.errors.not_found'),
            ], 404);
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

    private function decodeRowKey(AbstractTable $table, TableConfig $config, Request $request, string $rowKey): string|int
    {
        return $this->rowKeyEncoders
            ->encoder($config->getRowKeyEncoder())
            ->decode(
                $rowKey,
                $this->rowKeyEncoders->tableScope($table),
                $this->rowKeyEncoders->routeScope($table),
                $this->rowKeyEncoders->actorScope($request),
            );
    }

    private function dispatchEvent(object $event): void
    {
        $container = Container::getInstance();

        if ($container->bound('events')) {
            $container->make('events')->dispatch($event);
        }
    }
}
