<?php

declare(strict_types=1);

namespace Tabula\Jobs;

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Bus\Queueable;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Mail\Mailable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Request;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Routing\Exceptions\UrlGenerationException;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tabula\AbstractTable;
use Tabula\Automations\Channels\MailDeliveryChannel;
use Tabula\Automations\Channels\NotificationDeliveryChannel;
use Tabula\Automations\DeliveryChannelManager;
use Tabula\Automations\OwnerAuthorizationGuard;
use Tabula\Automations\ScheduledExportDeliveryPayload;
use Tabula\Columns\Column;
use Tabula\Enums\AutomationStatus;
use Tabula\Enums\XlsxMultiSelectMode;
use Tabula\Events\ScheduledExportAutoPaused;
use Tabula\Events\ScheduledExportDelivered;
use Tabula\Events\TableExportCompleted;
use Tabula\Events\TableExportFailed;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\ExportManager;
use Tabula\Exports\ExportRunner;
use Tabula\Exports\ExportStatusManager;
use Tabula\Exports\Governance\ExportAuditContext;
use Tabula\Exports\Governance\ExportAuditLogger;
use Tabula\Exports\Governance\ExportGovernanceEvaluator;
use Tabula\Exports\Governance\ExportQuotaManager;
use Tabula\Exports\Governance\ExportRedactionPlan;
use Tabula\Exports\ScheduledExport;
use Tabula\Exports\ScheduledExportManager;
use Tabula\Exports\ScheduledExportRecord;
use Tabula\Exports\ScheduledReportConfig;
use Tabula\Filters\Filter;
use Tabula\Query\TableExecutionContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableRequestValidator;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\PolicyResolver;
use Tabula\Support\ContainerConfig;
use Tabula\TableBuilder;
use Tabula\TabulaManager;
use Tabula\Views\SavedViewData;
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
        public readonly ?ExportRedactionPlan $redactionPlan = null,
        public readonly ?ExportAuditContext $auditContext = null,
        public readonly ?string $scheduleRecordId = null,
        public readonly ?string $deliveryChannel = null,
        public readonly ?string $xlsxLayout = null,
    ) {}

    public function handle(
        ExportManager $exportManager,
        ExportStatusManager $statusManager,
        TableQueryEngine $engine,
        TableRouteRegistry $routeRegistry,
    ): void {
        $table = null;
        $request = null;
        $exportConfig = null;
        $processed = 0;
        $quotaCommitted = false;
        $scheduleRecord = null;
        $scheduleConfig = null;
        $scheduleOwner = null;
        $container = Container::getInstance();

        try {
            ['table' => $table, 'request' => $request, 'state' => $state, 'config' => $config] = $this->executionContext->rehydrate();

            if ($this->scheduleRecordId !== null) {
                $scheduleManager = $container->bound(ScheduledExportManager::class)
                    ? $container->make(ScheduledExportManager::class)
                    : new ScheduledExportManager;
                $scheduleStore = $scheduleManager->driver();
                $scheduleRecord = $scheduleStore->findById($this->scheduleRecordId);

                if (! $scheduleRecord instanceof ScheduledExportRecord) {
                    $statusManager->update($this->exportId, [
                        'status' => 'failed',
                        'error' => 'schedule_missing',
                    ]);

                    return;
                }

                $auth = OwnerAuthorizationGuard::authorizeScheduledExport(
                    $scheduleRecord,
                    $table,
                    $config,
                    $request,
                    $this->executionContext,
                );

                if (! $auth['authorized'] || $auth['owner'] === null || $auth['export_config'] === null || $auth['schedule_config'] === null) {
                    $reason = $auth['reason'] ?? 'export_unauthorized';
                    $scheduleStore->markPaused(
                        $scheduleRecord->id,
                        AutomationStatus::PausedUnauthorized->value,
                        $reason,
                        CarbonImmutable::now('UTC'),
                    );
                    $statusManager->update($this->exportId, [
                        'status' => 'failed',
                        'error' => $reason,
                    ]);

                    if ($container->bound('events')) {
                        $container->make('events')->dispatch(new ScheduledExportAutoPaused(
                            tableClass: $table::class,
                            tableName: $table->name(),
                            scheduleId: $scheduleRecord->id,
                            reason: $reason,
                            ownerId: $scheduleRecord->ownerId,
                            tenantScope: $scheduleRecord->tenantScope,
                        ));
                    }

                    return;
                }

                $scheduleOwner = $auth['owner'];
                $exportConfig = $auth['export_config'];
                $scheduleConfig = $auth['schedule_config'];

                if (! in_array(strtolower($this->format), $exportConfig->getFormatKeys(), true)) {
                    throw new RuntimeException("Export format [{$this->format}] is no longer allowed on table [{$table->name()}].");
                }
            } else {
                $shouldAuthorize = ! $this->isScheduled || $this->enforceScheduleAuthorization;

                if ($shouldAuthorize && $request->attributes->get('tabula.missing_serialized_models') === true) {
                    throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
                }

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
            }

            $statusManager->update($this->exportId, [
                'status' => 'processing',
            ]);

            $builder = TableBuilder::resolve($table, $config, $request);

            if ($scheduleRecord !== null) {
                $visibleColumns = array_values(array_filter(
                    $builder->columns(),
                    static fn (Column $c): bool => $c->isVisible($request),
                ));
                $visibleFilters = array_values(array_filter(
                    $builder->filters(),
                    static fn (Filter $f): bool => $f->isVisible($request),
                ));
                $sanitizedState = SavedViewData::sanitizeState(
                    $scheduleRecord->state,
                    $config,
                    $visibleColumns,
                    $visibleFilters,
                    $table,
                    $request,
                    $builder,
                );
                $sanitizedState['timezone'] = $scheduleRecord->timezone;
                $validator = $container->bound(TableRequestValidator::class)
                    ? $container->make(TableRequestValidator::class)
                    : new TableRequestValidator;
                $state = $validator->validateQueryStateArray($table, $config, $sanitizedState, $request);
            }

            $exportColumns = ExportRunner::resolveColumns(
                $builder,
                $config,
                $request,
                $this->columnKeys !== [] ? $this->columnKeys : null,
                $exportConfig,
                strict: false,
                redactionPlan: $this->redactionPlan,
            );

            if ($this->scheduleRecordId !== null && $exportColumns === []) {
                throw new RuntimeException('No exportable columns remain for scheduled export.');
            }

            $queryContext = ExportRunner::buildQueryContext($table, $config, $state, $request, $builder);
            $requestedLayout = $this->xlsxLayout !== null && $this->xlsxLayout !== ''
                ? XlsxMultiSelectMode::tryFrom($this->xlsxLayout)
                : null;

            $redactionProfile = null;

            if ($this->redactionPlan !== null && $this->redactionPlan->profileName !== null) {
                $evaluator = $container->bound(ExportGovernanceEvaluator::class)
                    ? $container->make(ExportGovernanceEvaluator::class)
                    : new ExportGovernanceEvaluator;
                $governance = $evaluator->resolveConfig($exportConfig, $table);
                $redactionProfile = $governance?->getRedactionProfile($this->redactionPlan->profileName);
            }

            $processed = 0;
            $onChunkProcessed = function (int $chunkCount) use ($statusManager, &$processed): void {
                $processed += $chunkCount;
                $statusManager->update($this->exportId, [
                    'status' => 'processing',
                    'processed_rows' => $processed,
                ]);
            };

            $customDataSource = $table->dataSource();
            $activeChildSheets = strtolower($this->format) === 'xlsx'
                ? ExportRunner::collectActiveChildSheets(
                    $exportConfig,
                    $exportColumns,
                    $request,
                    $requestedLayout,
                    $this->redactionPlan,
                    $table,
                    $config,
                    $builder->columns(),
                )
                : [];

            $query = $customDataSource === null
                ? ExportRunner::buildEloquentExportQuery(
                    $table,
                    $config,
                    $queryContext,
                    $engine,
                    $exportColumns,
                    $this->scope,
                    $this->rawIds,
                    $this->excludedIds,
                    $activeChildSheets,
                    $request,
                )
                : null;

            $prepared = ExportRunner::prepareWorkbookExport(
                table: $table,
                config: $config,
                exportConfig: $exportConfig,
                queryContext: $queryContext,
                exportColumns: $exportColumns,
                request: $request,
                format: $this->format,
                scope: $this->scope,
                rawIds: $this->rawIds,
                excludedIds: $this->excludedIds,
                query: $query,
                preloadedPageModels: null,
                chunkSize: $this->chunkSize,
                requestedLayout: $requestedLayout,
                metadataHeader: $this->metadataHeader,
                watermark: $this->watermark,
                password: $this->password,
                sanitizeFormulas: $this->sanitizeFormulas,
                onChunkProcessed: $onChunkProcessed,
                redactionPlan: $this->redactionPlan,
                redactionProfile: $redactionProfile,
            );

            $headers = $prepared['headers'];
            $rowsGenerator = $prepared['rows'];
            $spools = $prepared['spools'];
            $localTemp = null;

            try {
                $driver = $exportManager->driver($this->format, $prepared['driver_options']);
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
                foreach ($spools as $spool) {
                    $spool->cleanup();
                }

                if ($localTemp !== null) {
                    @unlink($localTemp);
                }
            }

            $ttlMinutes = $statusManager->ttlMinutes();

            try {
                $downloadUrl = $routeRegistry->exportDownloadSignedUrl($table, $config, $this->exportId, $ttlMinutes);
            } catch (UrlGenerationException $e) {
                if (! $this->isScheduled) {
                    throw $e;
                }

                $downloadUrl = null;
            }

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

            $this->commitQuota($processed);
            $quotaCommitted = true;
            $this->updateAuditStatus([
                'status' => 'completed',
                'row_count' => $processed,
                'completed_at' => now()->utc()->toIso8601ZuluString(),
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
                    audit: $this->auditContext,
                ));
            }

            if ($this->isScheduled) {
                if ($scheduleRecord !== null && $scheduleOwner !== null && $scheduleConfig !== null) {
                    $this->deliverSelfServiceSchedule(
                        $scheduleRecord,
                        $scheduleConfig,
                        $table,
                        $scheduleOwner,
                        $request,
                        $statusManager->get($this->exportId) ?? [],
                        $processed,
                    );
                } else {
                    $this->deliverScheduledResult($statusManager->get($this->exportId));
                }
            }
        } catch (Throwable $e) {
            if (! $quotaCommitted && $processed === 0) {
                $this->releaseQuota();
            }

            $statusManager->update($this->exportId, [
                'status' => 'failed',
                'error' => $e->getMessage(),
            ]);

            $this->updateAuditStatus([
                'status' => 'failed',
            ]);

            if ($container->bound('events') && $table instanceof AbstractTable) {
                $container->make('events')->dispatch(new TableExportFailed(
                    tableClass: $table::class,
                    tableName: $table->name(),
                    exportId: $this->exportId,
                    format: $this->format,
                    error: $e->getMessage(),
                    user: $request?->user(),
                    audit: $this->auditContext,
                ));
            }

            if (! ($scheduleRecord instanceof ScheduledExportRecord) && $this->scheduleRecordId !== null) {
                try {
                    $fallbackManager = $container->bound(ScheduledExportManager::class)
                        ? $container->make(ScheduledExportManager::class)
                        : new ScheduledExportManager;
                    $scheduleRecord = $fallbackManager->driver()->findById($this->scheduleRecordId);
                } catch (Throwable) {
                    $scheduleRecord = null;
                }
            }

            if ($scheduleRecord instanceof ScheduledExportRecord) {
                $ranAt = CarbonImmutable::now('UTC');
                $nextRunAt = $scheduleRecord->cadence->computeNextRunAt($ranAt, $scheduleRecord->timezone);
                $failures = $scheduleRecord->consecutiveFailures + 1;
                $scheduleManager = $container->bound(ScheduledExportManager::class)
                    ? $container->make(ScheduledExportManager::class)
                    : new ScheduledExportManager;
                $scheduleStore = $scheduleManager->driver();
                $scheduleStore->recordRunResult($scheduleRecord->id, 'failed', $e->getMessage(), $ranAt, $nextRunAt, $failures);

                $maxFailures = ContainerConfig::int('tabula.automations.max_consecutive_failures', 5, 1);

                if ($failures >= $maxFailures) {
                    $scheduleStore->markPaused($scheduleRecord->id, AutomationStatus::PausedFailed->value, 'max_consecutive_failures', $ranAt);

                    if ($container->bound('events')) {
                        $container->make('events')->dispatch(new ScheduledExportAutoPaused(
                            tableClass: $table instanceof AbstractTable ? $table::class : $scheduleRecord->tableClass,
                            tableName: $table instanceof AbstractTable ? $table->name() : $scheduleRecord->tableName,
                            scheduleId: $scheduleRecord->id,
                            reason: 'max_consecutive_failures',
                            ownerId: $scheduleRecord->ownerId,
                            tenantScope: $scheduleRecord->tenantScope,
                        ));
                    }
                }
            }

            throw $e;
        } finally {
            $this->executionContext->finalizeTenancy();
        }
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $exportRecord
     */
    private function deliverSelfServiceSchedule(
        ScheduledExportRecord $scheduleRecord,
        ScheduledReportConfig $scheduleConfig,
        AbstractTable $table,
        Authenticatable $owner,
        Request $request,
        array $exportRecord,
        int $rowCount,
    ): void {
        $container = Container::getInstance();
        $channelManager = $container->bound(DeliveryChannelManager::class)
            ? $container->make(DeliveryChannelManager::class)
            : new DeliveryChannelManager;
        $channelKey = $this->deliveryChannel ?? $scheduleRecord->channel;

        if (! in_array($channelKey, $scheduleConfig->getChannels(), true)) {
            throw new RuntimeException("Delivery channel [{$channelKey}] is no longer enabled for scheduled exports on this table.");
        }

        $driver = $channelManager->driver($channelKey);

        if (! $driver->supportsSchedules()) {
            throw new RuntimeException("Delivery channel [{$channelKey}] does not support scheduled exports.");
        }

        $policy = $scheduleConfig->toRecipientPolicy($scheduleRecord->tenantScope);
        $payload = new ScheduledExportDeliveryPayload(
            schedule: $scheduleRecord,
            table: $table,
            owner: $owner,
            request: $request,
            policy: $policy,
            tenantScope: $scheduleRecord->tenantScope,
            exportRecord: $exportRecord,
            format: $this->format,
            rowCount: $rowCount,
        );

        $driver->deliverScheduledExport($payload);

        $recipientCount = ($driver instanceof MailDeliveryChannel || $driver instanceof NotificationDeliveryChannel)
            ? count($policy->resolveDeliveryTargets($scheduleRecord->recipients, $owner, $request))
            : max(1, count($scheduleRecord->recipients));

        $ranAt = CarbonImmutable::now('UTC');
        $nextRunAt = $scheduleRecord->cadence->computeNextRunAt($ranAt, $scheduleRecord->timezone);

        $scheduleManager = $container->bound(ScheduledExportManager::class)
            ? $container->make(ScheduledExportManager::class)
            : new ScheduledExportManager;
        $scheduleManager->driver()->recordRunResult(
            $scheduleRecord->id,
            'completed',
            null,
            $ranAt,
            $nextRunAt,
            0,
        );

        if ($container->bound('events')) {
            $container->make('events')->dispatch(new ScheduledExportDelivered(
                tableClass: $table::class,
                tableName: $table->name(),
                scheduleId: $scheduleRecord->id,
                exportId: $this->exportId,
                channel: $channelKey,
                recipientCount: $recipientCount,
                rowCount: $rowCount,
                ownerId: $scheduleRecord->ownerId,
            ));
        }
    }

    private function commitQuota(int $processed): void
    {
        if ($this->auditContext === null) {
            return;
        }

        $container = Container::getInstance();

        if ($container->bound(ExportQuotaManager::class)) {
            $container->make(ExportQuotaManager::class)->commit($this->exportId, $processed);
        }
    }

    private function releaseQuota(): void
    {
        if ($this->auditContext === null) {
            return;
        }

        $container = Container::getInstance();

        if ($container->bound(ExportQuotaManager::class)) {
            $container->make(ExportQuotaManager::class)->release($this->exportId);
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function updateAuditStatus(array $attributes): void
    {
        if ($this->auditContext === null) {
            return;
        }

        $container = Container::getInstance();

        if ($container->bound(ExportAuditLogger::class)) {
            $container->make(ExportAuditLogger::class)->updateStatus($this->exportId, $attributes, $this->auditContext->auditStore);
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
