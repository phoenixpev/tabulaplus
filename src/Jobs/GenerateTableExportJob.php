<?php

declare(strict_types=1);

namespace Tabula\Jobs;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Bus\Queueable;
use Illuminate\Container\Container;
use Illuminate\Contracts\Mail\Mailable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use SplQueue;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Events\TableExportCompleted;
use Tabula\Events\TableExportFailed;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\ExportManager;
use Tabula\Exports\ExportRunner;
use Tabula\Exports\ExportStatusManager;
use Tabula\Exports\ScheduledExport;
use Tabula\Query\TableExecutionContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\PolicyResolver;
use Tabula\Support\ContainerConfig;
use Tabula\TableBuilder;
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
     * @param  list<array<string, mixed>>  $formattingRules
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
        public readonly array $formattingRules = [],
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
            $exportColumns = ExportRunner::resolveColumns(
                $builder,
                $config,
                $request,
                $this->columnKeys,
                $exportConfig,
                strict: false,
            );
            $queryContext = ExportRunner::buildQueryContext($table, $config, $state, $request, $builder);
            $isXlsx = strtolower($this->format) === 'xlsx';
            $formattingContext = ($isXlsx && $this->formattingRules !== [])
                ? ExportRunner::buildFormattingContext($table, $config, $builder, $state, $request, $this->formattingRules)
                : null;
            $formattingRowBuffer = $formattingContext !== null ? new SplQueue : null;

            $driverOptions = ExportRunner::buildXlsxDriverOptions(
                table: $table,
                exportConfig: $exportConfig,
                exportColumns: $exportColumns,
                request: $request,
                metadataHeader: $this->metadataHeader,
                watermark: $this->watermark,
                password: $this->password,
                sanitizeFormulas: $this->sanitizeFormulas,
                includeXlsxLookups: $isXlsx,
                formattingContext: $formattingContext,
                formattingRowBuffer: $formattingRowBuffer,
            );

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
                $rowsGenerator = ExportRunner::streamDataSourceRows(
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
                    onChunkProcessed: $onChunkProcessed,
                    formattingContext: $formattingContext,
                    formattingRowBuffer: $formattingRowBuffer,
                    builder: $builder,
                );
            } else {
                $query = ExportRunner::buildEloquentExportQuery(
                    $table,
                    $config,
                    $queryContext,
                    $engine,
                    $exportColumns,
                    $this->scope,
                    $this->rawIds,
                    $this->excludedIds,
                );

                $rowsGenerator = ExportRunner::streamEloquentRows(
                    query: $query,
                    columns: $exportColumns,
                    scope: $this->scope,
                    page: $state->page,
                    perPage: $state->perPage,
                    chunkSize: $this->chunkSize,
                    onChunk: $onChunkProcessed,
                    table: $table,
                    config: $config,
                    queryContext: $queryContext,
                    request: $request,
                    paginationMode: $config->getPaginationMode(),
                    formattingContext: $formattingContext,
                    formattingRowBuffer: $formattingRowBuffer,
                    builder: $builder,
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
            $downloadFilename = ExportRunner::normalizeFilename($this->filename, $driver->extension());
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

    private function resolveExportDisk(): string
    {
        if (is_string($this->disk) && $this->disk !== '') {
            return $this->disk;
        }

        return ContainerConfig::string('tabula.exports.queue.disk', 'local');
    }

    private function resolveExportPath(): string
    {
        if ($this->path !== null) {
            return $this->path;
        }

        $path = ContainerConfig::get('tabula.exports.queue.path', 'tabula/exports');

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

        $configured = ContainerConfig::array('tabula.exports.schedules');

        if ($configured !== []) {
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

        return null;
    }
}
