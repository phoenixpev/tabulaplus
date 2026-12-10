<?php

declare(strict_types=1);

namespace Tabula\Console;

use Illuminate\Console\Command;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Tabula\AbstractTable;
use Tabula\Events\ImportIngestionStarted;
use Tabula\Imports\Ingestion\ImportIngestionManager;
use Tabula\Jobs\IngestImportFileJob;

/**
 * Artisan command scanning drop-in import ingestion sources, optionally recovering stale claims, and dispatching IngestImportFileJob.
 */
final class RunImportIngestionCommand extends Command
{
    protected $signature = 'tabula:run-import-ingestion
                            {--table= : Limit ingestion to a specific table name or class}
                            {--pipeline= : Run only the specified ingestion pipeline key}
                            {--tenant= : Limit ingestion to a specific tenant scope}
                            {--max-files=50 : Maximum files to claim per pipeline per run}
                            {--dry-run : List eligible inbox files and matched profiles without claiming or writing}
                            {--sync : Execute IngestImportFileJob synchronously via dispatchSync}
                            {--recover-stale : Move stale processing/ files older than configured TTL back to inbox/}';

    protected $description = 'Scan configured automated import ingestion sources and dispatch drop-in file ingestion jobs';

    public function __construct(
        private readonly ImportIngestionManager $ingestionManager,
        private readonly TableDiscoverer $discoverer,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $tableOpt = $this->option('table');
        $tableFilter = is_string($tableOpt) && trim($tableOpt) !== '' ? trim($tableOpt) : null;
        $pipelineOpt = $this->option('pipeline');
        $pipelineFilter = is_string($pipelineOpt) && trim($pipelineOpt) !== '' ? trim($pipelineOpt) : null;
        $tenantOpt = $this->option('tenant');
        $tenantFilter = is_string($tenantOpt) && trim($tenantOpt) !== '' ? trim($tenantOpt) : null;
        $hasExplicitMaxFiles = $this->input->hasParameterOption('--max-files');
        $maxFilesOpt = max(1, (int) $this->option('max-files'));
        $dryRun = (bool) $this->option('dry-run');
        $sync = (bool) $this->option('sync');
        $recoverStale = (bool) $this->option('recover-stale');

        $container = $this->laravel ?? Container::getInstance();
        $pipelines = $this->ingestionManager->collectPipelines($this->discoverer);
        $dispatched = 0;
        $recoveredTotal = 0;

        foreach ($pipelines as $pipeline) {
            if ($pipelineFilter !== null && $pipeline->getKey() !== $pipelineFilter) {
                continue;
            }

            if (! $pipeline->isEnabled()) {
                continue;
            }

            $tableClass = $pipeline->getTableClass();
            /** @var AbstractTable<mixed> $table */
            $table = $container->make($tableClass);

            if ($tableFilter !== null && ! $this->matchesTableFilter($table, $tableClass, $tableFilter)) {
                continue;
            }

            $ingestionConfig = $pipeline->getConfig();
            $tenantScope = $ingestionConfig->resolveTenantScope($table);

            if ($tenantFilter !== null && $tenantScope !== $tenantFilter) {
                continue;
            }

            $source = $this->ingestionManager->resolveForConfig($ingestionConfig);

            if ($recoverStale) {
                $recovered = $source->recoverStaleProcessingFiles(
                    $ingestionConfig,
                    $ingestionConfig->getStaleProcessingMinutes(),
                );
                $recoveredTotal += $recovered;

                if ($recovered > 0) {
                    $this->line("Recovered {$recovered} stale processing file(s) for pipeline [{$pipeline->getKey()}].");
                }
            }

            $limit = $hasExplicitMaxFiles
                ? $maxFilesOpt
                : min($maxFilesOpt, $ingestionConfig->getMaxFilesPerRun());
            $pending = $source->listPendingFiles($ingestionConfig, $limit);
            $batchRunId = (string) Str::ulid();

            ImportIngestionStarted::dispatch(
                $pipeline->getKey(),
                $table->name(),
                $batchRunId,
                count($pending),
                $dryRun,
                $tenantScope,
            );

            if ($dryRun) {
                foreach ($pending as $descriptor) {
                    $this->line("Dry run: pipeline [{$pipeline->getKey()}] would ingest [{$descriptor->filename}] ({$descriptor->sizeBytes} bytes).");
                    $dispatched++;
                }

                continue;
            }

            foreach ($pending as $descriptor) {
                $runId = (string) Str::ulid();
                $claimed = $source->claimFile($ingestionConfig, $descriptor, $runId);

                if ($claimed === null) {
                    continue;
                }

                $claimed = $claimed->pipelineKey !== null
                    ? $claimed
                    : $claimed->withPipelineKey($pipeline->getKey());

                $job = new IngestImportFileJob(
                    pipelineKey: $pipeline->getKey(),
                    tableClass: $tableClass,
                    claimedFile: $claimed,
                    routeNamePrefix: $pipeline->getRouteNamePrefix(),
                    explicitTenantScope: $tenantScope,
                    serializableConfigPayload: $ingestionConfig->toSerializableArray(),
                );

                $connection = $ingestionConfig->getQueueConnection();
                $queue = $ingestionConfig->getQueue();

                if ($connection !== null) {
                    $job->onConnection($connection);
                }

                if ($queue !== null) {
                    $job->onQueue($queue);
                }

                if ($sync) {
                    Bus::dispatchSync($job);
                } else {
                    Bus::dispatch($job);
                }

                $dispatched++;
            }
        }

        $actionLabel = $dryRun ? 'Matched' : 'Dispatched';
        $message = "{$actionLabel} {$dispatched} import ingestion file(s).";

        if ($recoverStale) {
            $message .= " Recovered {$recoveredTotal} stale processing file(s).";
        }

        $this->info($message);

        return self::SUCCESS;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  class-string<AbstractTable>  $tableClass
     */
    private function matchesTableFilter(AbstractTable $table, string $tableClass, string $filter): bool
    {
        $normalized = ltrim($filter, '\\');

        return $tableClass === $normalized
            || strcasecmp(class_basename($tableClass), $normalized) === 0
            || $table->name() === $filter;
    }
}
