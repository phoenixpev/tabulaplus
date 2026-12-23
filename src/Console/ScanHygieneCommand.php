<?php

declare(strict_types=1);

namespace Tabula\Console;

use Closure;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Tabula\AbstractTable;
use Tabula\Hygiene\HygieneManager;
use Tabula\Jobs\ScanTableHygieneJob;
use Tabula\Query\TableExecutionContext;
use Tabula\Support\ContainerConfig;
use Tabula\Support\ScalarNormalizer;
use Throwable;

/**
 * Artisan command scanning discovered tables for data-hygiene issues and duplicate candidate clusters.
 */
final class ScanHygieneCommand extends Command
{
    protected $signature = 'tabula:scan-hygiene
                            {--table= : Limit scan to a specific table name or class}
                            {--tenant= : Limit scan to a specific tenant scope}
                            {--scope=all : Scan scope: all, issues, or duplicates}
                            {--sync : Execute hygiene scans synchronously via dispatchSync}';

    protected $description = 'Scan discovered Tabula tables for data-hygiene issues and duplicate candidates';

    public function handle(TableDiscoverer $discoverer, HygieneManager $manager): int
    {
        $scope = strtolower($this->normalizeOption('scope') ?? 'all');

        if (! in_array($scope, ['all', 'issues', 'duplicates'], true)) {
            $this->error("Invalid --scope [{$scope}]. Allowed values: all, issues, duplicates.");

            return self::FAILURE;
        }

        $store = $manager->store();

        if (! $store->isServerBacked()) {
            $this->error('Data hygiene store is disabled (not server-backed).');

            return self::FAILURE;
        }

        $tableFilter = $this->normalizeOption('table');
        $tenantFilter = $this->normalizeOption('tenant');
        $sync = (bool) $this->option('sync');

        $tableClasses = $this->resolveTableClasses($discoverer, $tableFilter);

        if ($tableClasses === []) {
            $this->info('No matching tables discovered for hygiene scanning.');

            return self::SUCCESS;
        }

        $tenants = $this->resolveTenants($tenantFilter);
        $statusTtl = max(5, ContainerConfig::int('tabula.hygiene.scan_status_ttl_minutes', 60, 5));
        $queueConn = ContainerConfig::nullableString('tabula.hygiene.queue.connection');
        $queueName = ContainerConfig::nullableString('tabula.hygiene.queue.queue');
        $dispatched = 0;
        $failed = 0;

        foreach ($tenants as $tenantScope) {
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

                $hasIssues = $table->dataHygiene() !== null;
                $hasDuplicates = $table->duplicateDetection() !== null;

                if ($scope === 'issues' && ! $hasIssues) {
                    continue;
                }

                if ($scope === 'duplicates' && ! $hasDuplicates) {
                    continue;
                }

                if (! $hasIssues && ! $hasDuplicates) {
                    continue;
                }

                $scanId = (string) Str::ulid();
                $context = $this->makeTenancyContext($tableClass, $tenantScope);

                $store->putScanStatus($scanId, [
                    'scan_id' => $scanId,
                    'table_name' => $tableName,
                    'tenant_scope' => $tenantScope,
                    'owner_id' => 'console:tabula:scan-hygiene',
                    'status' => 'queued',
                    'processed_rows' => 0,
                    'total_rows' => 0,
                    'summary' => null,
                    'error' => null,
                ], $statusTtl);

                $job = new ScanTableHygieneJob(
                    scanId: $scanId,
                    tableName: $tableName,
                    tenantScope: $tenantScope,
                    scope: $scope,
                    executionContext: $context,
                    ownerId: 'console:tabula:scan-hygiene',
                    tableClass: $tableClass,
                );

                if ($queueConn !== null) {
                    $job->onConnection($queueConn);
                }

                if ($queueName !== null) {
                    $job->onQueue($queueName);
                }

                $tenantSuffix = $tenantScope !== null ? " / tenant {$tenantScope}" : '';

                if ($sync) {
                    Bus::dispatchSync($job);
                    $status = $store->getScanStatus($scanId);

                    if (is_array($status) && ($status['status'] ?? null) === 'failed') {
                        $failed++;
                        $error = is_string($status['error'] ?? null) && $status['error'] !== ''
                            ? $status['error']
                            : 'Unknown error.';
                        $this->error("Scan [{$scanId}] failed for [{$tableName}{$tenantSuffix}]: {$error}");
                    } else {
                        $this->line("Scan [{$scanId}] completed for [{$tableName}{$tenantSuffix}].");
                    }
                } else {
                    Bus::dispatch($job);
                    $this->line("Scan [{$scanId}] queued for [{$tableName}{$tenantSuffix}].");
                }

                $dispatched++;
            }
        }

        $this->info("Dispatched {$dispatched} table hygiene scan(s).");

        return ($sync && $failed > 0) ? self::FAILURE : self::SUCCESS;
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
    private function makeTenancyContext(string $tableClass, ?string $tenantScope): TableExecutionContext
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
            actorId: 'console:tabula:scan-hygiene',
            tenantScope: $tenantScope,
        );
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
