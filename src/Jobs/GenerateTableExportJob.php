<?php

declare(strict_types=1);

namespace Tabula\Jobs;

use Generator;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Bus\Queueable;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Mail\Mailable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Request;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Columns\CountColumn;
use Tabula\Columns\ExistsColumn;
use Tabula\Columns\SumColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Enums\PaginationMode;
use Tabula\Events\TableExportCompleted;
use Tabula\Events\TableExportFailed;
use Tabula\Exports\DataSourceExportHelper;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\ExportManager;
use Tabula\Exports\ExportStatusManager;
use Tabula\Exports\ExportValueExtractor;
use Tabula\Exports\ScheduledExport;
use Tabula\Exports\XlsxLookupSheet;
use Tabula\Filters\Filter;
use Tabula\Query\TableExecutionContext;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\PolicyResolver;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\TabulaManager;
use Throwable;

/**
 * Queued table export generator chunking rows via keyset pagination, running afterPaginate per chunk, and storing the resulting file on disk.
 */
final class GenerateTableExportJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /**
     * @param  list<string>  $columnKeys
     * @param  list<string|int>  $rawIds
     * @param  list<string|int>  $excludedIds
     * @param  list<list<scalar|null>>  $metadataHeader
     * @param  list<string>  $deliveryRecipients
     */
    public function __construct(
        public readonly string $exportId,
        public readonly TableExecutionContext $executionContext,
        public readonly string $format,
        public readonly string $scope,
        public readonly array $columnKeys,
        public readonly array $rawIds = [],
        public readonly array $excludedIds = [],
        public readonly string $filename = 'export',
        public readonly array $metadataHeader = [],
        public readonly ?string $watermark = null,
        public readonly ?string $password = null,
        public readonly bool $sanitizeFormulas = true,
        public readonly int $chunkSize = 1000,
        public readonly ?string $disk = null,
        public readonly ?string $path = null,
        public readonly bool $isScheduled = false,
        public readonly bool $enforceScheduleAuthorization = false,
        public readonly ?string $scheduleKey = null,
        public readonly string $deliveryTarget = 'storage',
        public readonly array $deliveryRecipients = [],
        public readonly ?string $mailableClass = null,
        public readonly ?string $notificationClass = null,
        public readonly ?ExportConfig $fallbackExportConfig = null,
    ) {}

    public function handle(
        ExportManager $exportManager,
        ExportStatusManager $statusManager,
        TableQueryEngine $engine,
        TableRouteRegistry $routeRegistry,
    ): void {
        $table = null;
        $request = null;

        try {
            ['table' => $table, 'request' => $request, 'state' => $state, 'config' => $config] = $this->executionContext->rehydrate();

            $shouldAuthorize = ! $this->isScheduled || $this->enforceScheduleAuthorization;

            if ($shouldAuthorize && ! PolicyResolver::authorizeTable($table, $config, $request)) {
                throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
            }

            $exportConfig = $table->export() ?? ($this->isScheduled ? ($this->fallbackExportConfig ?? ExportConfig::make()->formats([$this->format])) : null);

            if (! $exportConfig instanceof ExportConfig) {
                throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
            }

            if ($shouldAuthorize && ! PolicyResolver::authorizeExport($exportConfig, $table, $config, $request)) {
                throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
            }

            $statusManager->update($this->exportId, [
                'status' => 'processing',
            ]);

            $builder = TableBuilder::resolve($table, $config, $request);
            $exportColumns = $this->resolveExportColumns($builder, $request);

            $visibleColumns = array_values(array_filter(
                $builder->columns(),
                static fn (Column $c): bool => $c->isVisible($request),
            ));
            $visibleFilters = array_values(array_filter(
                $builder->filters(),
                static fn (Filter $f): bool => $f->isVisible($request),
            ));

            $queryContext = new TableQueryContext(
                table: $table,
                config: $config,
                state: $state,
                request: $request,
                visibleColumns: $visibleColumns,
                visibleFilters: $visibleFilters,
                endpoint: 'export',
            );

            $resolvedColumnKeys = array_map(static fn (Column $col): string => $col->getKey(), $exportColumns);
            $driverOptions = [
                'metadata_header' => $this->metadataHeader,
                'watermark' => $this->watermark,
                'password' => $this->password,
                'sanitize_formulas' => $this->sanitizeFormulas,
            ];

            if (strtolower($this->format) === 'xlsx') {
                $lookupSheets = XlsxLookupSheet::resolveForColumns(
                    columns: $exportColumns,
                    explicitSheets: $exportConfig->resolveLookupSheets($request),
                    request: $request,
                    includeAutoLookups: $exportConfig->shouldIncludeRelationLookups(),
                    allowedColumnKeys: $resolvedColumnKeys,
                );
                $headline = Str::headline($table->name());
                $driverOptions['sheet_name'] = $headline !== '' ? $headline : 'Data';
                $driverOptions['column_keys'] = $resolvedColumnKeys;
                $driverOptions['header_row_index'] = $this->metadataHeader !== [] ? count($this->metadataHeader) + 2 : 1;

                if ($lookupSheets !== []) {
                    $driverOptions['lookup_sheets'] = $lookupSheets;
                }
            }

            $driver = $exportManager->driver($this->format, $driverOptions);

            $headers = array_map(static fn (Column $col): string => $col->getLabel(), $exportColumns);
            $processed = 0;
            $onChunkProcessed = function (int $chunkCount) use ($statusManager, &$processed): void {
                $processed += $chunkCount;
                $statusManager->update($this->exportId, [
                    'status' => 'processing',
                    'processed_rows' => $processed,
                ]);
            };

            $customDataSource = $table->dataSource();

            if ($customDataSource !== null) {
                $rowsGenerator = DataSourceExportHelper::generateChunks(
                    dataSource: $customDataSource,
                    table: $table,
                    config: $config,
                    queryContext: $queryContext,
                    scope: $this->scope,
                    rawIds: $this->rawIds,
                    excludedIds: $this->excludedIds,
                    exportColumns: $exportColumns,
                    request: $request,
                    chunkSize: $this->chunkSize,
                    extractRow: $this->extractRow(...),
                    onChunkProcessed: $onChunkProcessed,
                );
            } else {
                $query = $this->buildExportQuery($table, $config, $state, $queryContext, $engine, $exportColumns);

                $rowsGenerator = $this->buildChunkedGenerator(
                    table: $table,
                    config: $config,
                    state: $state,
                    query: $query,
                    queryContext: $queryContext,
                    exportColumns: $exportColumns,
                    request: $request,
                    onChunkProcessed: $onChunkProcessed,
                );
            }

            $tempBase = tempnam(sys_get_temp_dir(), 'tabula_exp_');

            if ($tempBase === false) {
                throw new RuntimeException('Unable to allocate temporary file for export generation.');
            }

            $localTemp = $tempBase.'.'.$driver->extension();
            @unlink($tempBase);

            $disk = $this->resolveExportDisk();
            $storagePrefix = trim($this->resolveExportPath(), '/');
            $downloadFilename = $this->normalizeDownloadFilename($this->filename, $driver->extension());
            $storagePath = ($storagePrefix !== '' ? $storagePrefix.'/' : '').$this->exportId.'-'.$downloadFilename;

            try {
                $driver->writeToFile($localTemp, $headers, $rowsGenerator);

                $stream = fopen($localTemp, 'rb');

                if ($stream === false) {
                    throw new RuntimeException("Unable to open generated export temp file [{$localTemp}].");
                }

                try {
                    Storage::disk($disk)->put($storagePath, $stream);
                } finally {
                    fclose($stream);
                }
            } finally {
                @unlink($localTemp);
            }

            $ttlMinutes = $statusManager->ttlMinutes();
            $downloadUrl = $routeRegistry->exportDownloadSignedUrl($table, $config, $this->exportId, $ttlMinutes);

            $statusManager->update($this->exportId, [
                'status' => 'completed',
                'processed_rows' => $processed,
                'total_rows' => $processed,
                'disk' => $disk,
                'path' => $storagePath,
                'filename' => $downloadFilename,
                'download_url' => $downloadUrl,
                'expires_at' => now()->addMinutes($ttlMinutes)->toIso8601String(),
            ]);

            $container = Container::getInstance();

            if ($container->bound('events')) {
                $container->make('events')->dispatch(new TableExportCompleted(
                    tableClass: $table::class,
                    tableName: $table->name(),
                    exportId: $this->exportId,
                    format: $this->format,
                    disk: $disk,
                    path: $storagePath,
                    rowCount: $processed,
                    downloadUrl: $downloadUrl,
                    user: $request->user(),
                ));
            }

            if ($this->isScheduled) {
                $this->deliverScheduledResult($statusManager->get($this->exportId));
            }
        } catch (Throwable $e) {
            $statusManager->update($this->exportId, [
                'status' => 'failed',
                'error' => $e->getMessage(),
            ]);

            $container = Container::getInstance();

            if ($container->bound('events') && $table instanceof AbstractTable) {
                $container->make('events')->dispatch(new TableExportFailed(
                    tableClass: $table::class,
                    tableName: $table->name(),
                    exportId: $this->exportId,
                    format: $this->format,
                    error: $e->getMessage(),
                    user: $request?->user(),
                ));
            }

            throw $e;
        }
    }

    /**
     * @return list<Column<mixed>>
     */
    private function resolveExportColumns(TableBuilder $builder, Request $request): array
    {
        $byKey = [];

        foreach ($builder->columns() as $col) {
            if ($col->isVisible($request)) {
                $byKey[$col->getKey()] = $col;
            }
        }

        $selected = [];

        foreach ($this->columnKeys as $key) {
            if (! isset($byKey[$key])) {
                continue;
            }

            $col = $byKey[$key];

            if (! $col->isExportable()) {
                continue;
            }

            $component = $col->getComponent();

            if ($component instanceof MaskedTextCell && ! $component->allowsExportUnmasked($request)) {
                continue;
            }

            $selected[] = $col;
        }

        return $selected;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<Column<mixed>>  $exportColumns
     * @return Builder<Model>
     */
    private function buildExportQuery(
        AbstractTable $table,
        TableConfig $config,
        TableQueryState $state,
        TableQueryContext $queryContext,
        TableQueryEngine $engine,
        array $exportColumns,
    ): Builder {
        $rowKey = $config->getRowKey();

        if ($this->scope === 'selected') {
            $query = $table->query();
            TableQueryEngine::applyReadConnectionToBuilder($query, $config, $queryContext->request, $table);

            ExportValueExtractor::applyColumnEagerLoads($query, $exportColumns, autoLoadDotRelations: true);

            foreach ($exportColumns as $col) {
                if ($col instanceof CountColumn || $col instanceof SumColumn || $col instanceof ExistsColumn) {
                    $col->applyAggregate($query);
                }
            }

            $table->beforeQuery($query, $queryContext);
            $qualifiedKey = $query->getModel()->qualifyColumn($rowKey);

            return $this->rawIds === []
                ? $query->whereRaw('1 = 0')
                : $query->whereIn($qualifiedKey, $this->rawIds);
        }

        $query = $engine->buildScopedQuery($queryContext, forListing: true);
        ExportValueExtractor::applyColumnEagerLoads($query, $exportColumns, autoLoadDotRelations: true);
        $qualifiedKey = $query->getModel()->qualifyColumn($rowKey);

        if ($this->excludedIds !== []) {
            $query->whereNotIn($qualifiedKey, $this->excludedIds);
        }

        return $query;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  Builder<Model>  $query
     * @param  list<Column<mixed>>  $exportColumns
     * @param  callable(int): void  $onChunkProcessed
     * @return Generator<int, list<scalar|null>>
     */
    private function buildChunkedGenerator(
        AbstractTable $table,
        TableConfig $config,
        TableQueryState $state,
        Builder $query,
        TableQueryContext $queryContext,
        array $exportColumns,
        Request $request,
        callable $onChunkProcessed,
    ): Generator {
        if ($this->scope === 'page') {
            $pageQuery = clone $query;

            if ($config->getPaginationMode() !== PaginationMode::None) {
                $pageQuery->forPage(max(1, $state->page), max(1, $state->perPage));
            }

            $pageModels = $pageQuery->get();

            if ($pageModels->isEmpty()) {
                return;
            }

            $pageData = $table->afterPaginate($pageModels, $queryContext);
            $chunkContext = $queryContext->withPageData($pageData);
            $table->authorizeMany($pageModels, $request);

            foreach ($pageModels as $row) {
                yield $this->extractRow($row, $exportColumns, $request);
            }

            $onChunkProcessed($pageModels->count());

            return;
        }

        $rowKey = $config->getRowKey();
        $qualifiedKey = $query->getModel()->qualifyColumn($rowKey);
        $chunkSize = max(1, $this->chunkSize);
        $lastId = null;

        do {
            $chunkQuery = (clone $query)->reorder();
            $results = $chunkQuery->forPageAfterId($chunkSize, $lastId, $qualifiedKey)->get();
            $count = $results->count();

            if ($count === 0) {
                break;
            }

            $pageData = $table->afterPaginate($results, $queryContext);
            $chunkContext = $queryContext->withPageData($pageData);
            $table->authorizeMany($results, $request);

            foreach ($results as $row) {
                yield $this->extractRow($row, $exportColumns, $request);
                $lastId = $row->getAttribute($rowKey);
            }

            $onChunkProcessed($count);
            unset($results, $chunkContext);
        } while ($count === $chunkSize);
    }

    /**
     * @param  list<Column<mixed>>  $exportColumns
     * @return list<scalar|null>
     */
    private function extractRow(mixed $row, array $exportColumns, Request $request): array
    {
        $values = [];

        foreach ($exportColumns as $column) {
            $val = $column->formatForExport($row, $request);
            $values[] = is_scalar($val) || $val === null ? $val : json_encode($val, JSON_THROW_ON_ERROR);
        }

        return $values;
    }

    private function normalizeDownloadFilename(string $filename, string $extension): string
    {
        $clean = str_replace(['"', "\r", "\n", '/', '\\'], '-', trim($filename));

        if ($clean === '') {
            $clean = 'export';
        }

        $suffix = '.'.strtolower($extension);

        return str_ends_with(strtolower($clean), $suffix) ? $clean : "{$clean}{$suffix}";
    }

    private function resolveExportDisk(): string
    {
        if (is_string($this->disk) && $this->disk !== '') {
            return $this->disk;
        }

        $container = Container::getInstance();

        if (! $container->bound('config')) {
            return 'local';
        }

        /** @var ConfigRepository $repo */
        $repo = $container->make('config');
        $disk = $repo->get('tabula.exports.queue.disk', 'local');

        return is_string($disk) && $disk !== '' ? $disk : 'local';
    }

    private function resolveExportPath(): string
    {
        if ($this->path !== null) {
            return $this->path;
        }

        $container = Container::getInstance();

        if (! $container->bound('config')) {
            return 'tabula/exports';
        }

        /** @var ConfigRepository $repo */
        $repo = $container->make('config');
        $path = $repo->get('tabula.exports.queue.path', 'tabula/exports');

        return is_string($path) ? $path : 'tabula/exports';
    }

    /**
     * @param  array<string, mixed>|null  $record
     */
    private function deliverScheduledResult(?array $record): void
    {
        $schedule = $this->resolveScheduledExport();

        try {
            $container = Container::getInstance();

            if ($this->deliveryTarget === 'mail' && $this->mailableClass !== null && $this->deliveryRecipients !== []) {
                $mailable = $container->make($this->mailableClass, [
                    'record' => $record,
                    'schedule' => $schedule,
                ]);

                if ($mailable instanceof Mailable) {
                    Mail::to($this->deliveryRecipients)->send($mailable);
                }
            } elseif ($this->deliveryTarget === 'notification' && $this->notificationClass !== null && $this->deliveryRecipients !== []) {
                $notification = $container->make($this->notificationClass, [
                    'record' => $record,
                    'schedule' => $schedule,
                ]);

                foreach ($this->deliveryRecipients as $recipient) {
                    if (is_string($recipient) && $recipient !== '') {
                        Notification::route('mail', $recipient)->notify($notification);
                    }
                }
            }

            $callback = $schedule?->getDeliveryCallback();

            if ($callback !== null) {
                $callback($record, $schedule);
            }
        } catch (Throwable) {
            // Leave completed export record intact if post-delivery hook throws.
        }
    }

    private function resolveScheduledExport(): ?ScheduledExport
    {
        if ($this->scheduleKey === null || $this->scheduleKey === '') {
            return null;
        }

        $container = Container::getInstance();

        if ($container->bound(TabulaManager::class)) {
            /** @var TabulaManager $tabula */
            $tabula = $container->make(TabulaManager::class);
            $registered = $tabula->scheduledExports();

            if (isset($registered[$this->scheduleKey])) {
                return $registered[$this->scheduleKey];
            }
        }

        if ($container->bound('config')) {
            /** @var ConfigRepository $repo */
            $repo = $container->make('config');
            $configured = $repo->get('tabula.exports.schedules', []);

            if (is_array($configured)) {
                foreach ($configured as $entry) {
                    if (is_callable($entry)) {
                        $entry = $entry();
                    }

                    if ($entry instanceof ScheduledExport && $entry->getKey() === $this->scheduleKey) {
                        return $entry;
                    }

                    if (is_array($entry) && (string) ($entry['key'] ?? '') === $this->scheduleKey) {
                        return ScheduledExport::fromArray($entry);
                    }
                }
            }
        }

        return null;
    }
}
