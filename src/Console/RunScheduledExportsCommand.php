<?php

declare(strict_types=1);

namespace Tabula\Console;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Container\Container;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tabula\AbstractTable;
use Tabula\Automations\OwnerAuthorizationGuard;
use Tabula\Columns\Column;
use Tabula\Contracts\ScheduledExportStore;
use Tabula\Exceptions\ExportGovernanceException;
use Tabula\Exceptions\ExportQuotaExceededException;
use Tabula\Exports\DatabaseScheduledExportStore;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\ExportStatusManager;
use Tabula\Exports\Governance\ExportQuotaManager;
use Tabula\Exports\Governance\ScheduledExportGovernance;
use Tabula\Exports\ScheduledExport;
use Tabula\Exports\ScheduledExportManager;
use Tabula\Exports\ScheduledExportRecord;
use Tabula\Filters\Filter;
use Tabula\Jobs\GenerateTableExportJob;
use Tabula\Query\TableExecutionContext;
use Tabula\Query\TableQueryState;
use Tabula\Query\TableRequestValidator;
use Tabula\Security\PolicyResolver;
use Tabula\TableBuilder;
use Tabula\TabulaManager;
use Tabula\Views\SavedViewData;
use Throwable;

/**
 * Artisan command evaluating recurring ScheduledExport cron schedules and dispatching GenerateTableExportJob.
 */
final class RunScheduledExportsCommand extends Command
{
    protected $signature = 'tabula:run-scheduled-exports
                            {--schedule= : Run only the specified schedule key or record ULID}
                            {--source=all : Schedule source to evaluate: all, code, or database}
                            {--table= : Limit database schedules to a specific table name}
                            {--tenant= : Limit database schedules to a specific tenant scope}
                            {--dry-run : List due schedules without dispatching jobs}
                            {--force : Run matching schedule(s) even when cron is not due}
                            {--sync : Execute export jobs synchronously via dispatchSync}
                            {--now= : Evaluate cron schedules against an explicit timestamp}';

    protected $description = 'Evaluate and dispatch due scheduled recurring Tabula table exports';

    public function __construct(
        private readonly TabulaManager $tabula,
        private readonly TableRequestValidator $validator,
        private readonly ExportStatusManager $statusManager,
        private readonly ?ScheduledExportManager $scheduledExportManager = null,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $nowOpt = $this->option('now');
        $now = is_string($nowOpt) && trim($nowOpt) !== ''
            ? CarbonImmutable::parse($nowOpt)
            : CarbonImmutable::now();

        $onlyKey = $this->option('schedule');
        $onlyKey = is_string($onlyKey) && trim($onlyKey) !== '' ? trim($onlyKey) : null;
        $sourceOpt = $this->option('source');
        $source = is_string($sourceOpt) && trim($sourceOpt) !== '' ? strtolower(trim($sourceOpt)) : 'all';
        $tableFilter = $this->option('table');
        $tableFilter = is_string($tableFilter) && trim($tableFilter) !== '' ? trim($tableFilter) : null;
        $tenantFilter = $this->option('tenant');
        $tenantFilter = is_string($tenantFilter) && trim($tenantFilter) !== '' ? trim($tenantFilter) : null;
        $dryRun = (bool) $this->option('dry-run');
        $force = (bool) $this->option('force');
        $sync = (bool) $this->option('sync');

        $dispatched = 0;

        if (in_array($source, ['all', 'code'], true)) {
            $schedules = $this->collectSchedules();

            foreach ($schedules as $schedule) {
                if ($onlyKey !== null && $schedule->getKey() !== $onlyKey) {
                    continue;
                }

                if (! $force && ! $schedule->isDue($now)) {
                    continue;
                }

                if ($force && ! $schedule->isEnabled($now)) {
                    continue;
                }

                if ($dryRun) {
                    $this->line("Dry run: would dispatch code schedule [{$schedule->getKey()}].");
                    $dispatched++;

                    continue;
                }

                if ($this->dispatchSchedule($schedule, $now, $sync)) {
                    $dispatched++;
                }
            }
        }

        if (in_array($source, ['all', 'database'], true)) {
            $store = $this->resolveScheduledExportManager()->driver();

            if ($store->isServerBacked()) {
                try {
                    $records = $this->resolveDueDatabaseSchedules($store, $now->utc(), $onlyKey, $tableFilter, $tenantFilter, $force);

                    foreach ($records as $record) {
                        if ($dryRun) {
                            $this->line("Dry run: would dispatch scheduled export [{$record->id}] ({$record->name}) for table [{$record->tableName}].");
                            $dispatched++;

                            continue;
                        }

                        $minuteBucket = $now->utc()->format('YmdHi');
                        $lockKey = "tabula:sched:dispatch:{$record->id}:{$minuteBucket}";

                        if (! Cache::lock($lockKey, 90)->get()) {
                            continue;
                        }

                        if ($this->dispatchDatabaseSchedule($record, $now->utc(), $sync)) {
                            $dispatched++;
                        }
                    }
                } catch (QueryException $e) {
                    if (! $this->isMissingTableException($e)) {
                        throw $e;
                    }
                }
            }
        }

        $this->info("Dispatched {$dispatched} scheduled export(s).");

        return self::SUCCESS;
    }

    /**
     * @return list<ScheduledExport>
     */
    private function collectSchedules(): array
    {
        $collected = [];

        foreach ($this->tabula->scheduledExports() as $schedule) {
            $collected[$schedule->getKey()] = $schedule;
        }

        $configured = config('tabula.exports.schedules', []);

        if (is_array($configured)) {
            foreach ($configured as $entry) {
                if (is_callable($entry)) {
                    $entry = $entry();
                }

                if ($entry instanceof ScheduledExport) {
                    $collected[$entry->getKey()] = $entry;
                } elseif (is_array($entry)) {
                    $resolved = ScheduledExport::fromArray($entry);
                    $collected[$resolved->getKey()] = $resolved;
                }
            }
        }

        return array_values($collected);
    }

    private function dispatchSchedule(ScheduledExport $schedule, CarbonImmutable $now, bool $sync): bool
    {
        $executionContext = $schedule->getExecutionContext();
        $hasExplicitExecutionContext = $executionContext !== null;
        $exportId = (string) Str::ulid();
        $quotaReserved = false;
        $container = $this->laravel ?? Container::getInstance();

        try {
            if ($hasExplicitExecutionContext) {
                ['table' => $table, 'request' => $request, 'state' => $state, 'config' => $config] = $executionContext->rehydrate();

                if (! PolicyResolver::authorizeTable($table, $config, $request)) {
                    return false;
                }

                $explicitExportConfig = $table->export();

                if ($explicitExportConfig instanceof ExportConfig && ! PolicyResolver::authorizeExport($explicitExportConfig, $table, $config, $request)) {
                    return false;
                }
            } else {
                $tableClass = $schedule->getTableClass();
                /** @var AbstractTable<mixed> $table */
                $table = $this->laravel->make($tableClass);
                $config = $table->resolveConfig();
                $rawState = $schedule->getState();

                if ($rawState instanceof TableQueryState) {
                    $state = $rawState;
                    $request = Request::create('/');
                } else {
                    $request = Request::create('/', 'GET', $rawState);
                    $state = $this->validator->validateQueryStateArray($table, $config, $rawState, $request);
                }

                $executionContext = TableExecutionContext::capture(
                    table: $table,
                    config: $config,
                    state: $state,
                    request: $request,
                    actorId: 'scheduler:'.$schedule->getKey(),
                );
            }

            $tableExport = $table->export();
            $fallbackExportConfig = ExportConfig::make()->formats([$schedule->getFormat()]);
            $exportConfig = $tableExport ?? $fallbackExportConfig;
            $builder = TableBuilder::resolve($table, $config, $request);

            $gov = ScheduledExportGovernance::evaluateAndReserve(
                table: $table,
                config: $config,
                exportConfig: $exportConfig,
                builder: $builder,
                state: $state,
                request: $request,
                exportId: $exportId,
                format: $schedule->getFormat(),
                scope: $schedule->getScope(),
                requestedColumns: $schedule->getColumns(),
                reasonNote: "Scheduled export [{$schedule->getKey()}]",
                emptyColumnsMode: ScheduledExportGovernance::EMPTY_COLUMNS_GOVERNANCE,
                executionContext: $executionContext,
                container: $container,
            );
            $quotaReserved = $gov->quotaReserved;

            ScheduledExportGovernance::writePendingStatus(
                $this->statusManager,
                $exportId,
                $table->name(),
                (string) ($executionContext->userId ?? $executionContext->actorId),
                $schedule->getFormat(),
                $gov,
            );
            ScheduledExportGovernance::recordAuditAndRequestedEvent(
                table: $table,
                exportId: $exportId,
                format: $schedule->getFormat(),
                scope: $schedule->getScope(),
                request: $request,
                auditContext: $gov->auditContext,
                governance: $gov->governance,
                container: $container,
            );

            $filename = $schedule->getFilename()
                ?? $exportConfig->resolveFilename($request, $table->name().'-'.$schedule->getKey());

            $job = new GenerateTableExportJob(
                exportId: $exportId,
                executionContext: $executionContext,
                format: $schedule->getFormat(),
                scope: $schedule->getScope(),
                columnKeys: $gov->columnKeys,
                rawIds: [],
                excludedIds: [],
                filename: $filename,
                metadataHeader: [],
                watermark: $exportConfig->resolveWatermark($request),
                password: $exportConfig->resolvePassword($request),
                sanitizeFormulas: $exportConfig->shouldSanitizeFormulas(),
                chunkSize: $exportConfig->getChunkSize(),
                disk: $schedule->getDisk(),
                path: $schedule->getPath(),
                isScheduled: true,
                enforceScheduleAuthorization: $hasExplicitExecutionContext,
                scheduleKey: $schedule->getKey(),
                deliveryTarget: $schedule->getDeliveryTarget(),
                deliveryRecipients: $schedule->getRecipients(),
                mailableClass: $schedule->getMailableClass(),
                notificationClass: $schedule->getNotificationClass(),
                fallbackExportConfig: $tableExport === null ? $fallbackExportConfig : null,
                redactionPlan: $gov->redactionPlan,
                auditContext: $gov->auditContext,
            );

            if ($exportConfig->getQueueConnection() !== null) {
                $job->onConnection($exportConfig->getQueueConnection());
            }

            if ($exportConfig->getQueue() !== null) {
                $job->onQueue($exportConfig->getQueue());
            }
        } catch (ExportGovernanceException|ExportQuotaExceededException $e) {
            if ($quotaReserved) {
                $this->resolveQuotaManager()->release($exportId);
            }

            $this->error("Scheduled export [{$schedule->getKey()}] skipped: {$e->getMessage()}");

            return false;
        } catch (Throwable $e) {
            if ($quotaReserved) {
                $this->resolveQuotaManager()->release($exportId);
            }

            throw $e;
        } finally {
            if ($hasExplicitExecutionContext) {
                $executionContext->finalizeTenancy();
            }
        }

        try {
            if ($sync) {
                Bus::dispatchSync($job);
            } else {
                Bus::dispatch($job);
            }
        } catch (Throwable $e) {
            if ($quotaReserved) {
                $this->resolveQuotaManager()->release($exportId);
            }

            throw $e;
        }

        return true;
    }

    private function dispatchDatabaseSchedule(ScheduledExportRecord $record, CarbonImmutable $now, bool $sync): bool
    {
        $executionContext = $record->toExecutionContext($now);
        $tableExport = null;
        $fallbackExportConfig = ExportConfig::make()->formats([$record->format]);
        $filename = $record->tableName.'-'.Str::slug($record->name);
        $watermark = null;
        $password = null;
        $exportId = (string) Str::ulid();
        $quotaReserved = false;
        $gov = null;
        $columnKeys = $record->columns;
        $resolvedTable = null;
        $resolvedRequest = null;
        $resolvedConfig = null;
        $resolvedBuilder = null;
        $rehydratedState = null;
        $authAuthorized = false;
        $container = $this->laravel ?? Container::getInstance();

        try {
            try {
                ['table' => $table, 'request' => $request, 'config' => $config] = $executionContext->rehydrate();
                $resolvedTable = $table;
                $resolvedRequest = $request;
                $resolvedConfig = $config;
                $tableExport = $table->export();
                $auth = OwnerAuthorizationGuard::authorizeScheduledExport($record, $table, $config, $request, $executionContext);

                if ($auth['authorized'] && $auth['export_config'] !== null) {
                    $tableExport = $auth['export_config'];
                    $filename = $tableExport->resolveFilename($request, $filename);
                    $watermark = $tableExport->resolveWatermark($request);
                    $password = $tableExport->resolvePassword($request);

                    $resolvedBuilder = TableBuilder::resolve($table, $config, $request);
                    $visibleColumns = array_values(array_filter(
                        $resolvedBuilder->columns(),
                        static fn (Column $c): bool => $c->isVisible($request),
                    ));
                    $visibleFilters = array_values(array_filter(
                        $resolvedBuilder->filters(),
                        static fn (Filter $f): bool => $f->isVisible($request),
                    ));
                    $sanitizedState = SavedViewData::sanitizeState(
                        $record->state,
                        $config,
                        $visibleColumns,
                        $visibleFilters,
                        $table,
                        $request,
                        $resolvedBuilder,
                    );
                    $sanitizedState['timezone'] = $record->timezone;
                    $rehydratedState = $this->validator->validateQueryStateArray($table, $config, $sanitizedState, $request);
                    $authAuthorized = true;
                } elseif ($tableExport instanceof ExportConfig) {
                    $filename = $tableExport->resolveFilename($request, $filename);
                    $watermark = $tableExport->resolveWatermark($request);
                    $password = $tableExport->resolvePassword($request);
                }
            } catch (Throwable) {
                // Defer owner/auth/table failures to GenerateTableExportJob so OwnerAuthorizationGuard auto-pauses cleanly.
            }

            if (
                $authAuthorized
                && $resolvedTable !== null
                && $resolvedRequest !== null
                && $resolvedConfig !== null
                && $tableExport !== null
                && $resolvedBuilder !== null
                && $rehydratedState !== null
            ) {
                try {
                    $gov = ScheduledExportGovernance::evaluateAndReserve(
                        table: $resolvedTable,
                        config: $resolvedConfig,
                        exportConfig: $tableExport,
                        builder: $resolvedBuilder,
                        state: $rehydratedState,
                        request: $resolvedRequest,
                        exportId: $exportId,
                        format: $record->format,
                        scope: 'filtered',
                        requestedColumns: $record->columns,
                        reasonNote: "Scheduled export [{$record->name}] ({$record->id})",
                        emptyColumnsMode: ScheduledExportGovernance::EMPTY_COLUMNS_GOVERNANCE,
                        executionContext: $executionContext,
                        fallbackTenantScope: $record->tenantScope,
                        container: $container,
                    );
                    $quotaReserved = $gov->quotaReserved;
                    $columnKeys = $gov->columnKeys;
                } catch (ExportGovernanceException|ExportQuotaExceededException $e) {
                    if ($quotaReserved) {
                        $this->resolveQuotaManager()->release($exportId);
                    }

                    $this->error("Scheduled export [{$record->id}] ({$record->name}) skipped: {$e->getMessage()}");
                    $ranAt = $now->utc();
                    $nextRunAt = $record->cadence->computeNextRunAt($ranAt, $record->timezone);
                    $this->resolveScheduledExportManager()->driver()->recordRunResult(
                        $record->id,
                        'failed',
                        $e->getMessage(),
                        $ranAt,
                        $nextRunAt,
                        $record->consecutiveFailures + 1,
                    );

                    return false;
                }
            }
        } finally {
            $executionContext->finalizeTenancy();
        }

        $exportConfig = $tableExport ?? $fallbackExportConfig;
        $scheduleConfig = $tableExport?->getScheduledReportConfig();

        try {
            ScheduledExportGovernance::writePendingStatus(
                $this->statusManager,
                $exportId,
                $record->tableName,
                $record->ownerId,
                $record->format,
                $gov,
            );

            if ($resolvedTable !== null && $resolvedRequest !== null) {
                ScheduledExportGovernance::recordAuditAndRequestedEvent(
                    table: $resolvedTable,
                    exportId: $exportId,
                    format: $record->format,
                    scope: 'filtered',
                    request: $resolvedRequest,
                    auditContext: $gov?->auditContext,
                    governance: $gov?->governance,
                    container: $container,
                );
            }

            $job = new GenerateTableExportJob(
                exportId: $exportId,
                executionContext: $executionContext,
                format: $record->format,
                scope: 'filtered',
                columnKeys: $columnKeys,
                rawIds: [],
                excludedIds: [],
                filename: $filename,
                metadataHeader: [],
                watermark: $watermark,
                password: $password,
                sanitizeFormulas: $exportConfig->shouldSanitizeFormulas(),
                chunkSize: $exportConfig->getChunkSize(),
                disk: $scheduleConfig?->getDisk(),
                path: $scheduleConfig?->getPath(),
                isScheduled: true,
                enforceScheduleAuthorization: true,
                scheduleKey: $record->id,
                deliveryTarget: $record->channel,
                deliveryRecipients: $record->recipients,
                mailableClass: null,
                notificationClass: null,
                fallbackExportConfig: $tableExport === null ? $fallbackExportConfig : null,
                redactionPlan: $gov?->redactionPlan,
                auditContext: $gov?->auditContext,
                scheduleRecordId: $record->id,
                deliveryChannel: $record->channel,
            );

            if ($exportConfig->getQueueConnection() !== null) {
                $job->onConnection($exportConfig->getQueueConnection());
            }

            if ($exportConfig->getQueue() !== null) {
                $job->onQueue($exportConfig->getQueue());
            }

            if ($sync) {
                Bus::dispatchSync($job);
            } else {
                Bus::dispatch($job);
            }
        } catch (Throwable $e) {
            if ($quotaReserved) {
                $this->resolveQuotaManager()->release($exportId);
            }

            throw $e;
        }

        return true;
    }

    private function resolveQuotaManager(): ExportQuotaManager
    {
        $container = $this->laravel ?? Container::getInstance();

        return $container->bound(ExportQuotaManager::class)
            ? $container->make(ExportQuotaManager::class)
            : new ExportQuotaManager;
    }

    /**
     * @return iterable<ScheduledExportRecord>
     */
    private function resolveDueDatabaseSchedules(
        ScheduledExportStore $store,
        CarbonImmutable $now,
        ?string $onlyKey,
        ?string $tableFilter,
        ?string $tenantFilter,
        bool $force,
    ): iterable {
        if ($onlyKey !== null) {
            $record = $store->findById($onlyKey);

            if ($record === null || ! $record->isEnabled) {
                return [];
            }

            if ($tableFilter !== null && $record->tableName !== $tableFilter) {
                return [];
            }

            if ($tenantFilter !== null && $record->tenantScope !== $tenantFilter) {
                return [];
            }

            if (! $force && ($record->nextRunAt === null || $record->nextRunAt->gt($now))) {
                return [];
            }

            return [$record];
        }

        if ($force && $store instanceof DatabaseScheduledExportStore) {
            return $store->cursorEnabled($tableFilter, $tenantFilter);
        }

        return $store->cursorDue($force ? $now->addYears(100) : $now, $tableFilter, $tenantFilter);
    }

    private function resolveScheduledExportManager(): ScheduledExportManager
    {
        if ($this->scheduledExportManager !== null) {
            return $this->scheduledExportManager;
        }

        $container = Container::getInstance();

        return $container->bound(ScheduledExportManager::class)
            ? $container->make(ScheduledExportManager::class)
            : new ScheduledExportManager;
    }

    private function isMissingTableException(QueryException $e): bool
    {
        $message = strtolower($e->getMessage());
        $code = (string) $e->getCode();

        return in_array($code, ['42S02', '42P01'], true)
            || str_contains($message, 'no such table')
            || str_contains($message, "doesn't exist")
            || str_contains($message, 'does not exist');
    }
}
