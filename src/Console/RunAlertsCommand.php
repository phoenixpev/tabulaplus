<?php

declare(strict_types=1);

namespace Tabula\Console;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Tabula\Alerts\AlertConfig;
use Tabula\Alerts\AlertManager;
use Tabula\Alerts\DatabaseAlertStore;
use Tabula\Alerts\TableAlert;
use Tabula\Alerts\TableAlertRecord;
use Tabula\Contracts\AlertStore;
use Tabula\Jobs\EvaluateTableAlertJob;
use Tabula\TabulaManager;

/**
 * Artisan command evaluating due database-backed and code-defined table alerts with overlap locking.
 */
final class RunAlertsCommand extends Command
{
    protected $signature = 'tabula:run-alerts
                            {--alert= : Evaluate only the specified alert ULID or key}
                            {--table= : Limit evaluation to a specific table name}
                            {--tenant= : Limit evaluation to a specific tenant scope}
                            {--dry-run : Evaluate without persisting runs or delivering notifications}
                            {--force : Evaluate matching alert(s) even when not due}
                            {--sync : Execute alert evaluations synchronously via dispatchSync}
                            {--now= : Evaluate schedules against an explicit timestamp}';

    protected $description = 'Evaluate and dispatch due Tabula threshold and delta table alerts';

    public function __construct(
        private readonly TabulaManager $tabula,
        private readonly AlertManager $alertManager,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $nowOpt = $this->option('now');
        $now = is_string($nowOpt) && trim($nowOpt) !== ''
            ? CarbonImmutable::parse($nowOpt)->utc()
            : CarbonImmutable::now('UTC');

        $onlyKey = $this->option('alert');
        $onlyKey = is_string($onlyKey) && trim($onlyKey) !== '' ? trim($onlyKey) : null;
        $tableFilter = $this->option('table');
        $tableFilter = is_string($tableFilter) && trim($tableFilter) !== '' ? trim($tableFilter) : null;
        $tenantFilter = $this->option('tenant');
        $tenantFilter = is_string($tenantFilter) && trim($tenantFilter) !== '' ? trim($tenantFilter) : null;
        $dryRun = (bool) $this->option('dry-run');
        $force = (bool) $this->option('force');
        $sync = (bool) $this->option('sync');

        $dispatched = 0;

        foreach ($this->collectCodeAlerts() as $codeAlert) {
            if ($onlyKey !== null && $codeAlert->getKey() !== $onlyKey) {
                continue;
            }

            if (! $force && ! $codeAlert->isDue($now)) {
                continue;
            }

            if ($force && ! $codeAlert->isEnabled($now)) {
                continue;
            }

            if ($dryRun) {
                $this->line("Dry run: would evaluate code alert [{$codeAlert->getKey()}].");
                $dispatched++;

                continue;
            }

            $job = new EvaluateTableAlertJob(
                alertRecordId: null,
                executionContext: $codeAlert->getExecutionContext(),
                evaluatedAtIso: $now->toIso8601ZuluString(),
                alertKey: $codeAlert->getKey(),
            );

            $this->dispatchJob($job, null, $sync);
            $dispatched++;
        }

        $store = $this->alertManager->driver();

        if ($store->isServerBacked()) {
            try {
                $records = $this->resolveDueDatabaseAlerts($store, $now, $onlyKey, $tableFilter, $tenantFilter, $force);

                foreach ($records as $record) {
                    if ($dryRun) {
                        $this->line("Dry run: would evaluate alert [{$record->id}] ({$record->name}) for table [{$record->tableName}].");
                        $dispatched++;

                        continue;
                    }

                    $minuteBucket = $now->format('YmdHi');
                    $lockKey = "tabula:alert:eval:{$record->id}:{$minuteBucket}";

                    if (! Cache::lock($lockKey, 90)->get()) {
                        continue;
                    }

                    $alertConfig = $this->resolveTableAlertConfig($record, $now);

                    $job = new EvaluateTableAlertJob(
                        alertRecordId: $record->id,
                        executionContext: $record->toExecutionContext($now),
                        evaluatedAtIso: $now->toIso8601ZuluString(),
                    );

                    $this->dispatchJob($job, $alertConfig, $sync);
                    $dispatched++;
                }
            } catch (QueryException $e) {
                if (! $this->isMissingTableException($e)) {
                    throw $e;
                }
            }
        }

        $this->info("Dispatched {$dispatched} table alert evaluation(s).");

        return self::SUCCESS;
    }

    /**
     * @return list<TableAlert>
     */
    private function collectCodeAlerts(): array
    {
        $collected = [];

        foreach ($this->tabula->registeredAlerts() as $alert) {
            $collected[$alert->getKey()] = $alert;
        }

        $configured = config('tabula.alerts.definitions', []);

        if (is_array($configured)) {
            foreach ($configured as $entry) {
                if (is_callable($entry)) {
                    $entry = $entry();
                }

                if ($entry instanceof TableAlert) {
                    $collected[$entry->getKey()] = $entry;
                } elseif (is_array($entry)) {
                    $resolved = TableAlert::fromArray($entry);
                    $collected[$resolved->getKey()] = $resolved;
                }
            }
        }

        return array_values($collected);
    }

    /**
     * @return iterable<TableAlertRecord>
     */
    private function resolveDueDatabaseAlerts(
        AlertStore $store,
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

        if ($force && $store instanceof DatabaseAlertStore) {
            return $store->cursorEnabled($tableFilter, $tenantFilter);
        }

        return $store->cursorDue($force ? $now->addYears(100) : $now, $tableFilter, $tenantFilter);
    }

    private function resolveTableAlertConfig(TableAlertRecord $record, CarbonImmutable $now): ?AlertConfig
    {
        $ctx = $record->toExecutionContext($now);

        try {
            ['table' => $table] = $ctx->rehydrate();

            return $table->alerts();
        } catch (\Throwable) {
            return null;
        } finally {
            $ctx->finalizeTenancy();
        }
    }

    private function dispatchJob(EvaluateTableAlertJob $job, ?AlertConfig $alertConfig, bool $sync): void
    {
        $connection = $alertConfig?->getQueueConnection() ?? config('tabula.alerts.queue.connection');
        $queue = $alertConfig?->getQueue() ?? config('tabula.alerts.queue.queue');

        if (is_string($connection) && $connection !== '') {
            $job->onConnection($connection);
        }

        if (is_string($queue) && $queue !== '') {
            $job->onQueue($queue);
        }

        if ($sync) {
            Bus::dispatchSync($job);

            return;
        }

        Bus::dispatch($job);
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
