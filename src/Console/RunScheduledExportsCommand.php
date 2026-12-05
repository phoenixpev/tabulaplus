<?php

declare(strict_types=1);

namespace Tabula\Console;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\ExportStatusManager;
use Tabula\Exports\ScheduledExport;
use Tabula\Jobs\GenerateTableExportJob;
use Tabula\Query\TableExecutionContext;
use Tabula\Query\TableQueryState;
use Tabula\Query\TableRequestValidator;
use Tabula\Security\PolicyResolver;
use Tabula\TableBuilder;
use Tabula\TabulaManager;

/**
 * Artisan command evaluating recurring ScheduledExport cron schedules and dispatching GenerateTableExportJob.
 */
final class RunScheduledExportsCommand extends Command
{
    protected $signature = 'tabula:run-scheduled-exports
                            {--schedule= : Run only the specified schedule key}
                            {--force : Run matching schedule(s) even when cron is not due}
                            {--sync : Execute export jobs synchronously via dispatchSync}
                            {--now= : Evaluate cron schedules against an explicit timestamp}';

    protected $description = 'Evaluate and dispatch due scheduled recurring Tabula table exports';

    public function __construct(
        private readonly TabulaManager $tabula,
        private readonly TableRequestValidator $validator,
        private readonly ExportStatusManager $statusManager,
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
        $force = (bool) $this->option('force');
        $sync = (bool) $this->option('sync');

        $schedules = $this->collectSchedules();
        $dispatched = 0;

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

            $this->dispatchSchedule($schedule, $now, $sync);
            $dispatched++;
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

    private function dispatchSchedule(ScheduledExport $schedule, CarbonImmutable $now, bool $sync): void
    {
        $executionContext = $schedule->getExecutionContext();
        $hasExplicitExecutionContext = $executionContext !== null;

        if ($hasExplicitExecutionContext) {
            ['table' => $table, 'request' => $request, 'state' => $state, 'config' => $config] = $executionContext->rehydrate();

            if (! PolicyResolver::authorizeTable($table, $config, $request)) {
                return;
            }

            $explicitExportConfig = $table->export();

            if ($explicitExportConfig instanceof ExportConfig && ! PolicyResolver::authorizeExport($explicitExportConfig, $table, $config, $request)) {
                return;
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
        $columnKeys = $this->resolveScheduleColumns($builder, $schedule->getColumns(), $request);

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

        if ($sync) {
            Bus::dispatchSync($job);

            return;
        }

        Bus::dispatch($job);
    }

    /**
     * @param  list<string>  $requestedKeys
     * @return list<string>
     */
    private function resolveScheduleColumns(TableBuilder $builder, array $requestedKeys, Request $request): array
    {
        $exportable = [];

        foreach ($builder->columns() as $col) {
            if (! $col instanceof Column || ! $col->isVisible($request) || ! $col->isExportable()) {
                continue;
            }

            $comp = $col->getComponent();

            if ($comp instanceof MaskedTextCell && ! $comp->allowsExportUnmasked($request)) {
                continue;
            }

            $exportable[$col->getKey()] = true;
        }

        if ($requestedKeys === []) {
            return array_keys($exportable);
        }

        return array_values(array_filter(
            $requestedKeys,
            static fn (string $k): bool => isset($exportable[$k]),
        ));
    }
}
