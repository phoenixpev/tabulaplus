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
use Tabula\Columns\Column;
use Tabula\Contracts\ScheduledExportStore;
use Tabula\Exports\DatabaseScheduledExportStore;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\ExportRunner;
use Tabula\Exports\ExportStatusManager;
use Tabula\Exports\ScheduledExport;
use Tabula\Exports\ScheduledExportManager;
use Tabula\Exports\ScheduledExportRecord;
use Tabula\Jobs\GenerateTableExportJob;
use Tabula\Query\TableExecutionContext;
use Tabula\Query\TableQueryState;
use Tabula\Query\TableRequestValidator;
use Tabula\Security\PolicyResolver;
use Tabula\TableBuilder;
use Tabula\TabulaManager;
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

                        $this->dispatchDatabaseSchedule($record, $now->utc(), $sync);
                        $dispatched++;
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
            $scheduleColumns = $schedule->getColumns();
            $resolvedColumns = ExportRunner::resolveColumns(
                $builder,
                $config,
                $request,
                $scheduleColumns !== [] ? $scheduleColumns : null,
                $exportConfig,
                strict: false,
            );
            $columnKeys = array_map(static fn (Column $col): string => $col->getKey(), $resolvedColumns);

            $exportId = (string) Str::ulid();
            $ttlMinutes = $this->statusManager->ttlMinutes();

            $this->statusManager->put($exportId, [
                'export_id' => $exportId,
                'table_name' => $table->name(),
                'owner_id' => (string) ($executionContext->userId ?? $executionContext->actorId),
                'status' => 'pending',
                'format' => $schedule->getFormat(),
                'processed_rows' => 0,
                'total_rows' => null,
                'download_url' => null,
                'error' => null,
                'expires_at' => CarbonImmutable::now()->addMinutes($ttlMinutes)->toIso8601String(),
            ], $ttlMinutes);

            $filename = $schedule->getFilename()
                ?? $exportConfig->resolveFilename($request, $table->name().'-'.$schedule->getKey());

            $job = new GenerateTableExportJob(
                exportId: $exportId,
                executionContext: $executionContext,
                format: $schedule->getFormat(),
                scope: $schedule->getScope(),
                columnKeys: $columnKeys,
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
            );

            if ($exportConfig->getQueueConnection() !== null) {
                $job->onConnection($exportConfig->getQueueConnection());
            }

            if ($exportConfig->getQueue() !== null) {
                $job->onQueue($exportConfig->getQueue());
            }
        } finally {
            if ($hasExplicitExecutionContext) {
                $executionContext->finalizeTenancy();
            }
        }

        if ($sync) {
            Bus::dispatchSync($job);

            return true;
        }

        Bus::dispatch($job);

        return true;
    }

    private function dispatchDatabaseSchedule(ScheduledExportRecord $record, CarbonImmutable $now, bool $sync): void
    {
        $executionContext = $record->toExecutionContext($now);
        $tableExport = null;
        $fallbackExportConfig = ExportConfig::make()->formats([$record->format]);
        $filename = $record->tableName.'-'.Str::slug($record->name);
        $watermark = null;
        $password = null;

        try {
            ['table' => $table, 'request' => $request] = $executionContext->rehydrate();
            $tableExport = $table->export();

            if ($tableExport instanceof ExportConfig) {
                $filename = $tableExport->resolveFilename($request, $filename);
                $watermark = $tableExport->resolveWatermark($request);
                $password = $tableExport->resolvePassword($request);
            }
        } catch (Throwable) {
            // Defer owner/auth/table failures to GenerateTableExportJob so OwnerAuthorizationGuard auto-pauses cleanly.
        } finally {
            $executionContext->finalizeTenancy();
        }

        $exportConfig = $tableExport ?? $fallbackExportConfig;
        $scheduleConfig = $tableExport?->getScheduledReportConfig();
        $exportId = (string) Str::ulid();
        $ttlMinutes = $this->statusManager->ttlMinutes();

        $this->statusManager->put($exportId, [
            'export_id' => $exportId,
            'table_name' => $record->tableName,
            'owner_id' => $record->ownerId,
            'status' => 'pending',
            'format' => $record->format,
            'processed_rows' => 0,
            'total_rows' => null,
            'download_url' => null,
            'error' => null,
            'expires_at' => CarbonImmutable::now()->addMinutes($ttlMinutes)->toIso8601String(),
        ], $ttlMinutes);

        $job = new GenerateTableExportJob(
            exportId: $exportId,
            executionContext: $executionContext,
            format: $record->format,
            scope: 'filtered',
            columnKeys: $record->columns,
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

            return;
        }

        Bus::dispatch($job);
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
