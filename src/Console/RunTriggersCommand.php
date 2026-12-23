<?php

declare(strict_types=1);

namespace Tabula\Console;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Automations\RowTriggers\RowTriggerEngine;
use Tabula\DataSources\EloquentDataSource;
use Tabula\Query\TableExecutionContext;
use Tabula\Support\ContainerConfig;
use Tabula\Support\ScalarNormalizer;
use Throwable;

/**
 * Artisan command evaluating opt-in SlaElapsed row triggers across discovered tables and tenants.
 */
final class RunTriggersCommand extends Command
{
    protected $signature = 'tabula:run-triggers
                            {--table= : Limit evaluation to a specific table name or class}
                            {--trigger= : Limit evaluation to a specific trigger key}
                            {--tenant= : Limit evaluation to a specific tenant scope}
                            {--dry-run : Evaluate without executing trigger actions}
                            {--force : Bypass the minute-bucket overlap lock}
                            {--sync : Execute matching triggers synchronously}
                            {--now= : Evaluate triggers against an explicit ISO-8601 timestamp}';

    protected $description = 'Evaluate and dispatch due SLA-elapsed Tabula row-trigger automations';

    public function handle(TableDiscoverer $discoverer, ?RowTriggerEngine $engine = null): int
    {
        $nowOpt = $this->option('now');
        $now = is_string($nowOpt) && trim($nowOpt) !== ''
            ? CarbonImmutable::parse($nowOpt)->utc()
            : CarbonImmutable::now('UTC');

        $tableFilter = $this->normalizeOption('table');
        $triggerFilter = $this->normalizeOption('trigger');
        $tenantFilter = $this->normalizeOption('tenant');
        $dryRun = (bool) $this->option('dry-run');
        $force = (bool) $this->option('force');
        $sync = (bool) $this->option('sync');

        $tableClasses = $this->resolveTableClasses($discoverer, $tableFilter);

        if ($tableClasses === []) {
            $this->info('No matching tables discovered for row-trigger SLA evaluation.');

            return self::SUCCESS;
        }

        $tenants = $this->resolveTenants($tenantFilter);
        $triggerEngine = $engine ?? RowTriggerEngine::resolveInstance();
        $minuteBucket = $now->format('YmdHi');

        $totalEvaluated = 0;
        $totalMatched = 0;
        $totalExecuted = 0;
        $totalSkipped = 0;
        $totalFailed = 0;

        foreach ($tenants as $tenantScope) {
            $tenancyContext = $tenantScope !== null
                ? $this->makeTenancyContext($tableClasses[0], $tenantScope)
                : null;

            if ($tenancyContext !== null) {
                $this->invokeTenancyHook('tabula.queue.tenancy_initializer', $tenancyContext);
            }

            try {
                foreach ($tableClasses as $tableClass) {
                    try {
                        /** @var AbstractTable<mixed> $table */
                        $table = $this->laravel->make($tableClass);
                    } catch (Throwable $e) {
                        $this->warn("Unable to resolve table [{$tableClass}]: {$e->getMessage()}");

                        continue;
                    }

                    $tableName = $table->name();

                    if ($tableFilter !== null && ! $this->matchesTableFilter($tableClass, $tableName, $tableFilter)) {
                        continue;
                    }

                    if ($table->rowTriggers() === null) {
                        continue;
                    }

                    $dataSource = $table->dataSource();

                    if ($dataSource !== null && ! $dataSource instanceof EloquentDataSource) {
                        continue;
                    }

                    $activeMutex = null;

                    if (! $dryRun && ! $force) {
                        $tenantKey = $tenantScope ?? 'default';
                        $triggerKey = $triggerFilter ?? '*';
                        $baseKey = "tabula:triggers:sla:{$tenantKey}:{$tableName}:{$triggerKey}";
                        $lockKey = "{$baseKey}:{$minuteBucket}";
                        $cache = ContainerConfig::cacheStore(null, 'tabula.row_triggers.cache_store');
                        $cacheStoreImpl = $cache->getStore();

                        if ($cacheStoreImpl instanceof LockProvider) {
                            $activeMutex = $cacheStoreImpl->lock("{$baseKey}:active", 300);

                            if (! $activeMutex->get()) {
                                $activeMutex = null;
                                $this->warn(sprintf(
                                    'Skipping [%s%s]: another SLA run is currently active.',
                                    $tableName,
                                    $tenantScope !== null ? " / tenant {$tenantScope}" : '',
                                ));

                                continue;
                            }

                            if (! $cacheStoreImpl->lock($lockKey, 90)->get()) {
                                $activeMutex->release();
                                $activeMutex = null;
                                $this->warn(sprintf(
                                    'Skipping [%s%s]: overlap lock already held for minute bucket %s.',
                                    $tableName,
                                    $tenantScope !== null ? " / tenant {$tenantScope}" : '',
                                    $minuteBucket,
                                ));

                                continue;
                            }
                        } elseif (! $cache->add($lockKey, true, 90)) {
                            $this->warn(sprintf(
                                'Skipping [%s%s]: overlap lock already held for minute bucket %s.',
                                $tableName,
                                $tenantScope !== null ? " / tenant {$tenantScope}" : '',
                                $minuteBucket,
                            ));

                            continue;
                        }
                    }

                    try {
                        $config = $table->resolveConfig();
                        $request = Request::create('/', 'POST');
                        $request->attributes->set('tabula.table', $table);
                        $request->attributes->set('tabula.config', $config);

                        if ($tenantScope !== null) {
                            $request->attributes->set('tabula.tenant_scope', $tenantScope);
                        }

                        $stats = $triggerEngine->evaluateSlaTriggers(
                            table: $table,
                            config: $config,
                            request: $request,
                            onlyTriggerKey: $triggerFilter,
                            tenantScope: $tenantScope,
                            dryRun: $dryRun,
                            sync: $sync,
                            now: $now,
                        );
                    } finally {
                        $activeMutex?->release();
                    }

                    $totalEvaluated += $stats['evaluated'];
                    $totalMatched += $stats['matched'];
                    $totalExecuted += $stats['executed'];
                    $totalSkipped += $stats['skipped'];
                    $totalFailed += $stats['failed'];

                    $warnedPaused = [];

                    foreach ($stats['records'] as $record) {
                        if ($record->outcome === 'skipped_paused' && ! isset($warnedPaused[$record->triggerKey])) {
                            $warnedPaused[$record->triggerKey] = true;
                            $this->warn(sprintf(
                                'Skipped paused trigger [%s] on [%s%s]%s',
                                $record->triggerKey,
                                $tableName,
                                $tenantScope !== null ? " / tenant {$tenantScope}" : '',
                                $record->error !== null ? ": {$record->error}" : '.',
                            ));
                        }
                    }

                    if ($dryRun && $stats['matched'] > 0) {
                        $this->line(sprintf(
                            'Dry run [%s%s]: matched %d of %d evaluated row(s).',
                            $tableName,
                            $tenantScope !== null ? " / tenant {$tenantScope}" : '',
                            $stats['matched'],
                            $stats['evaluated'],
                        ));
                    }
                }
            } finally {
                if ($tenancyContext !== null) {
                    $this->invokeTenancyHook('tabula.queue.tenancy_finalizer', $tenancyContext);
                }
            }
        }

        $this->info(sprintf(
            'Row triggers evaluated: %d evaluated, %d matched, %d executed, %d skipped, %d failed.',
            $totalEvaluated,
            $totalMatched,
            $totalExecuted,
            $totalSkipped,
            $totalFailed,
        ));

        return $totalFailed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return list<class-string<AbstractTable>>
     */
    private function resolveTableClasses(TableDiscoverer $discoverer, ?string $tableFilter): array
    {
        $classes = $discoverer->discover();

        if ($tableFilter !== null) {
            $resolved = $discoverer->resolveClass($tableFilter);

            if ($resolved !== null && ! in_array($resolved, $classes, true)) {
                $classes[] = $resolved;
                sort($classes);
            }
        }

        return $classes;
    }

    /**
     * @param  class-string<AbstractTable>  $tableClass
     */
    private function matchesTableFilter(string $tableClass, string $tableName, string $tableFilter): bool
    {
        $normalized = ltrim(str_replace('/', '\\', $tableFilter), '\\');

        return $tableName === $tableFilter
            || $tableClass === $normalized
            || strcasecmp(class_basename($tableClass), $normalized) === 0;
    }

    /**
     * @return list<string|null>
     */
    private function resolveTenants(?string $tenantFilter): array
    {
        if ($tenantFilter !== null) {
            return [$tenantFilter];
        }

        $resolver = ContainerConfig::get('tabula.queue.tenant_list_resolver');

        if ($resolver === null) {
            return [null];
        }

        $raw = null;

        if ($resolver instanceof Closure) {
            $raw = $resolver();
        } elseif (is_string($resolver) && trim($resolver) !== '') {
            $instance = $this->laravel->make(trim($resolver));

            if (is_callable($instance)) {
                $raw = $instance();
            }
        } elseif (is_callable($resolver)) {
            $raw = $resolver();
        }

        if (! is_iterable($raw)) {
            return [null];
        }

        $tenants = [];

        foreach ($raw as $entry) {
            $normalized = ScalarNormalizer::toNullableString($entry, allowBool: false);

            if ($normalized !== null && trim($normalized) !== '' && ! in_array(trim($normalized), $tenants, true)) {
                $tenants[] = trim($normalized);
            }
        }

        return $tenants !== [] ? $tenants : [null];
    }

    /**
     * @param  class-string<AbstractTable>  $tableClass
     */
    private function makeTenancyContext(string $tableClass, string $tenantScope): TableExecutionContext
    {
        return new TableExecutionContext(
            tableClass: $tableClass,
            userId: null,
            userClass: null,
            guard: null,
            routeParams: [],
            parents: [],
            locale: app()->getLocale(),
            timezone: 'UTC',
            queryState: [],
            urlParamPrefix: null,
            routeNamePrefix: null,
            scopeChain: [],
            actorId: 'console:tabula:run-triggers',
            tenantScope: $tenantScope,
        );
    }

    private function invokeTenancyHook(string $configKey, TableExecutionContext $context): void
    {
        $hook = ContainerConfig::get($configKey);

        if ($hook instanceof Closure) {
            $hook($context);
        } elseif (is_string($hook) && trim($hook) !== '') {
            $instance = $this->laravel->make(trim($hook));

            if (is_callable($instance)) {
                $instance($context);
            }
        } elseif (is_callable($hook)) {
            $hook($context);
        }
    }

    private function normalizeOption(string $name): ?string
    {
        $value = $this->option($name);

        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }
}
