<?php

declare(strict_types=1);

namespace Tabula\Jobs;

use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Request;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Tabula\AbstractTable;
use Tabula\Contracts\HygieneStore;
use Tabula\Events\TableHygieneScanned;
use Tabula\Hygiene\DuplicateDetector;
use Tabula\Hygiene\HygieneIssueData;
use Tabula\Hygiene\HygieneManager;
use Tabula\Hygiene\HygieneScanner;
use Tabula\Hygiene\HygieneSummaryData;
use Tabula\Query\TableExecutionContext;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Security\PolicyResolver;
use Tabula\Security\TableGuardrails;
use Tabula\Security\UnauthorizedMessageResolver;
use Tabula\Support\ContainerConfig;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Throwable;

/**
 * Queued data-hygiene and duplicate-detection scan job with tenancy rehydration and progress tracking.
 */
final class ScanTableHygieneJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    /**
     * @param  class-string<AbstractTable>|null  $tableClass
     */
    public function __construct(
        public readonly string $scanId,
        public readonly string $tableName,
        public readonly ?string $tenantScope,
        public readonly string $scope = 'all',
        public readonly ?TableExecutionContext $executionContext = null,
        public readonly ?string $ownerId = null,
        public readonly ?string $tableClass = null,
    ) {}

    public function handle(
        HygieneManager $manager,
        DuplicateDetector $duplicateDetector,
        HygieneScanner $hygieneScanner,
    ): void {
        $store = $manager->store();
        $ttlMinutes = max(5, ContainerConfig::int('tabula.hygiene.scan_status_ttl_minutes', 60, 5));
        $effectiveOwnerId = $this->ownerId ?? $this->executionContext?->actorId ?? 'system';
        $ctx = $this->resolveExecutionContext();

        if ($ctx === null) {
            $store->putScanStatus($this->scanId, [
                'scan_id' => $this->scanId,
                'table_name' => $this->tableName,
                'tenant_scope' => $this->tenantScope,
                'owner_id' => $effectiveOwnerId,
                'status' => 'failed',
                'processed_rows' => 0,
                'total_rows' => 0,
                'summary' => null,
                'error' => 'Unable to resolve table execution context for hygiene scan.',
            ], $ttlMinutes);

            return;
        }

        $existing = $store->getScanStatus($this->scanId);
        $initialTotalRows = is_array($existing) ? max(0, (int) ($existing['total_rows'] ?? 0)) : 0;

        $store->putScanStatus($this->scanId, [
            'scan_id' => $this->scanId,
            'table_name' => $this->tableName,
            'tenant_scope' => $this->tenantScope,
            'owner_id' => $effectiveOwnerId,
            'status' => 'running',
            'processed_rows' => 0,
            'total_rows' => $initialTotalRows,
            'summary' => null,
            'error' => null,
        ], $ttlMinutes);

        try {
            ['table' => $table, 'request' => $request, 'config' => $config] = $ctx->rehydrate();

            if ($this->executionContext !== null) {
                if ($request->attributes->get('tabula.missing_serialized_models') === true) {
                    throw UnauthorizedMessageResolver::exception($request, 'run a data hygiene scan');
                }

                if ($this->executionContext->userId !== null && $request->user() === null) {
                    throw UnauthorizedMessageResolver::exception($request, 'run a data hygiene scan');
                }

                if ($this->executionContext->userId !== null
                    && (! PolicyResolver::authorizeTable($table, $config, $request)
                        || ! PolicyResolver::authorizeHygieneScan($table, $config, $request, $this->scope))
                ) {
                    throw UnauthorizedMessageResolver::exception($request, 'run a data hygiene scan');
                }
            }

            $result = self::executeScan(
                table: $table,
                config: $config,
                request: $request,
                store: $store,
                duplicateDetector: $duplicateDetector,
                hygieneScanner: $hygieneScanner,
                scope: $this->scope,
                tenantScope: $this->tenantScope,
            );

            $store->putScanStatus($this->scanId, [
                'scan_id' => $this->scanId,
                'table_name' => $this->tableName,
                'tenant_scope' => $this->tenantScope,
                'owner_id' => $effectiveOwnerId,
                'status' => 'completed',
                'processed_rows' => $result['scanned_rows'],
                'total_rows' => max($initialTotalRows, $result['scanned_rows']),
                'truncated' => $result['truncated'],
                'summary' => $result['summary']->toPayload(),
                'error' => null,
            ], $ttlMinutes);
        } catch (Throwable $e) {
            $container = Container::getInstance();

            if ($container->bound('log')) {
                $logger = $container->make('log');

                if (is_object($logger) && method_exists($logger, 'error')) {
                    $logger->error('Tabula table hygiene scan failed.', [
                        'scan_id' => $this->scanId,
                        'table_name' => $this->tableName,
                        'tenant_scope' => $this->tenantScope,
                        'scope' => $this->scope,
                        'exception_class' => $e::class,
                        'error' => mb_substr($e->getMessage(), 0, 500),
                    ]);
                }
            }

            if (! $e instanceof InvalidArgumentException
                && function_exists('report')
                && $container->bound(ExceptionHandler::class)
            ) {
                report($e);
            }

            $safeMessage = $e instanceof InvalidArgumentException
                ? $e->getMessage()
                : 'Hygiene scan failed.';

            $store->putScanStatus($this->scanId, [
                'scan_id' => $this->scanId,
                'table_name' => $this->tableName,
                'tenant_scope' => $this->tenantScope,
                'owner_id' => $effectiveOwnerId,
                'status' => 'failed',
                'processed_rows' => 0,
                'total_rows' => $initialTotalRows,
                'summary' => null,
                'error' => $safeMessage,
            ], $ttlMinutes);
        } finally {
            $ctx->finalizeTenancy();
        }
    }

    /**
     * Execute a bounded hygiene and/or duplicate scan and persist results into the HygieneStore.
     *
     * @param  AbstractTable<mixed>  $table
     * @return array{summary: HygieneSummaryData, scanned_rows: int, truncated: bool}
     */
    public static function executeScan(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        HygieneStore $store,
        DuplicateDetector $duplicateDetector,
        HygieneScanner $hygieneScanner,
        string $scope = 'all',
        ?string $tenantScope = null,
    ): array {
        $now = CarbonImmutable::now('UTC');
        $builder = TableBuilder::resolve($table, $config, $request);
        $columns = $builder->columns();
        $rowKeyName = $config->getRowKey();
        $hygieneConfig = $table->dataHygiene();
        $dupConfig = $table->duplicateDetection();
        $customDataSource = $table->dataSource();

        $runIssues = $hygieneConfig !== null && in_array($scope, ['all', 'issues'], true);
        $runDuplicates = $dupConfig !== null && in_array($scope, ['all', 'duplicates'], true);

        $issuesScanned = 0;
        $issuesTruncated = false;
        $duplicatesScanned = 0;
        $duplicatesTruncated = false;
        $summary = null;

        if ($customDataSource !== null) {
            $maxRows = max(
                $runIssues ? $hygieneConfig->getMaxScanRows() : 0,
                $runDuplicates ? $dupConfig->getMaxScanRows() : 0,
            );
            $queryContext = new TableQueryContext(
                table: $table,
                config: $config,
                state: new TableQueryState(
                    now: $now->toIso8601ZuluString(),
                    timezone: $config->resolveTimezone($request),
                ),
                request: $request,
                visibleColumns: $columns,
                visibleFilters: [],
                endpoint: 'hygiene',
            );

            $rows = [];
            $hitCap = false;

            foreach ($customDataSource->cursor($queryContext) as $row) {
                if (count($rows) >= $maxRows) {
                    $hitCap = true;

                    break;
                }

                $rows[] = $row;
            }

            if ($runIssues) {
                $issueResult = $hygieneScanner->scan(
                    config: $hygieneConfig,
                    rows: $rows,
                    tableName: $table->name(),
                    tenantScope: $tenantScope,
                    columns: $columns,
                    rowKeyColumn: $rowKeyName,
                    now: $now,
                );
                $issuesScanned = $issueResult['scanned_rows'];
                $issuesTruncated = $issueResult['truncated'] || ($hitCap && count($rows) >= $hygieneConfig->getMaxScanRows());
                $summary = $store->replaceIssues(
                    $table->name(),
                    $tenantScope,
                    $issueResult['issues'],
                    $issuesScanned,
                    $issuesTruncated,
                    $now,
                );
            }

            if ($runDuplicates) {
                $dupResult = $duplicateDetector->detect(
                    config: $dupConfig,
                    rows: $rows,
                    tableName: $table->name(),
                    tenantScope: $tenantScope,
                    columns: $columns,
                    rowKeyColumn: $rowKeyName,
                );
                $duplicatesScanned = $dupResult['scanned_rows'];
                $duplicatesTruncated = $dupResult['truncated'] || ($hitCap && count($rows) >= $dupConfig->getMaxScanRows());
                $summary = $store->replaceClusters(
                    $table->name(),
                    $tenantScope,
                    $dupResult['clusters'],
                    $duplicatesScanned,
                    $duplicatesTruncated,
                    $now,
                );
            }
        } else {
            $baseQuery = $table->query();
            TableQueryEngine::applyReadConnectionToBuilder($baseQuery, $config, $request, $table);
            $context = new TableQueryContext(
                table: $table,
                config: $config,
                state: new TableQueryState(
                    now: $now->toIso8601ZuluString(),
                    timezone: $config->resolveTimezone($request),
                ),
                request: $request,
                visibleColumns: $columns,
                visibleFilters: [],
                endpoint: 'hygiene',
            );
            $table->beforeQuery($baseQuery, $context);

            if ($runIssues && $runDuplicates) {
                $connection = $baseQuery->getConnection();
                $guardrails = TableGuardrails::make()->maxExecutionMs(
                    ContainerConfig::int('tabula.hygiene.max_execution_ms', 3000, 1),
                );
                $issuesMax = $hygieneConfig->getMaxScanRows();
                $dupsMax = $dupConfig->getMaxScanRows();
                $combinedMax = max($issuesMax, $dupsMax);

                /** @var array{rows: Collection<int, mixed>, hit_cap: bool} $fetchedBatch */
                $fetchedBatch = $guardrails->runWithTimeout(
                    $connection,
                    static function () use ($baseQuery, $combinedMax): array {
                        $fetched = (clone $baseQuery)->limit($combinedMax + 1)->get();
                        $hitCap = $fetched->count() > $combinedMax;

                        if ($hitCap) {
                            $fetched = $fetched->take($combinedMax);
                        }

                        return ['rows' => $fetched, 'hit_cap' => $hitCap];
                    },
                    $table->name(),
                );

                $sharedRows = $fetchedBatch['rows'];
                $hitCap = $fetchedBatch['hit_cap'];
                $fetchedCount = $sharedRows->count();
                $issueRows = $fetchedCount > $issuesMax ? $sharedRows->take($issuesMax) : $sharedRows;

                /** @var array{issues: list<HygieneIssueData>, summary: HygieneSummaryData, scanned_rows: int, truncated: bool} $issueResult */
                $issueResult = $guardrails->runWithTimeout(
                    $connection,
                    static fn (): array => $hygieneScanner->scan(
                        config: $hygieneConfig,
                        rows: $issueRows,
                        tableName: $table->name(),
                        tenantScope: $tenantScope,
                        columns: $columns,
                        rowKeyColumn: $rowKeyName,
                        now: $now,
                    ),
                    $table->name(),
                );
                $issuesScanned = $issueResult['scanned_rows'];
                $issuesTruncated = $issueResult['truncated']
                    || ($hitCap && $fetchedCount >= $issuesMax)
                    || ($fetchedCount > $issuesMax);
                $summary = $store->replaceIssues(
                    $table->name(),
                    $tenantScope,
                    $issueResult['issues'],
                    $issuesScanned,
                    $issuesTruncated,
                    $now,
                );

                $dupRows = $fetchedCount > $dupsMax ? $sharedRows->take($dupsMax) : $sharedRows;
                $dupResult = $duplicateDetector->detect(
                    config: $dupConfig,
                    rows: $dupRows,
                    tableName: $table->name(),
                    tenantScope: $tenantScope,
                    columns: $columns,
                    rowKeyColumn: $rowKeyName,
                    guardrails: $guardrails,
                    connection: $connection,
                );
                $duplicatesScanned = $dupResult['scanned_rows'];
                $duplicatesTruncated = $dupResult['truncated']
                    || ($hitCap && $fetchedCount >= $dupsMax)
                    || ($fetchedCount > $dupsMax);
                $summary = $store->replaceClusters(
                    $table->name(),
                    $tenantScope,
                    $dupResult['clusters'],
                    $duplicatesScanned,
                    $duplicatesTruncated,
                    $now,
                );
            } else {
                if ($runIssues) {
                    $issueResult = $hygieneScanner->scanFromQuery(
                        config: $hygieneConfig,
                        query: clone $baseQuery,
                        tableName: $table->name(),
                        tenantScope: $tenantScope,
                        columns: $columns,
                        rowKeyColumn: $rowKeyName,
                        now: $now,
                    );
                    $issuesScanned = $issueResult['scanned_rows'];
                    $issuesTruncated = $issueResult['truncated'];
                    $summary = $store->replaceIssues(
                        $table->name(),
                        $tenantScope,
                        $issueResult['issues'],
                        $issuesScanned,
                        $issuesTruncated,
                        $now,
                    );
                }

                if ($runDuplicates) {
                    $dupResult = $duplicateDetector->detectFromQuery(
                        config: $dupConfig,
                        query: clone $baseQuery,
                        tableName: $table->name(),
                        tenantScope: $tenantScope,
                        columns: $columns,
                        rowKeyColumn: $rowKeyName,
                    );
                    $duplicatesScanned = $dupResult['scanned_rows'];
                    $duplicatesTruncated = $dupResult['truncated'];
                    $summary = $store->replaceClusters(
                        $table->name(),
                        $tenantScope,
                        $dupResult['clusters'],
                        $duplicatesScanned,
                        $duplicatesTruncated,
                        $now,
                    );
                }
            }
        }

        $finalSummary = $summary ?? $store->getSummary($table->name(), $tenantScope) ?? HygieneSummaryData::empty();
        $scannedRows = max($issuesScanned, $duplicatesScanned);
        $truncated = $issuesTruncated || $duplicatesTruncated;

        if (ContainerConfig::bool('tabula.observability.events', true)) {
            $container = Container::getInstance();

            if ($container->bound('events')) {
                $container->make('events')->dispatch(new TableHygieneScanned(
                    tableClass: $table::class,
                    tableName: $table->name(),
                    tenantScope: $tenantScope,
                    issuesCount: $finalSummary->issuesCount,
                    clustersCount: $finalSummary->duplicateClustersCount,
                    scannedRows: $scannedRows,
                    truncated: $truncated,
                ));
            }
        }

        return [
            'summary' => $finalSummary,
            'scanned_rows' => $scannedRows,
            'truncated' => $truncated,
        ];
    }

    private function resolveExecutionContext(): ?TableExecutionContext
    {
        if ($this->executionContext !== null) {
            return $this->executionContext;
        }

        if ($this->tableClass === null || $this->tableClass === '') {
            return null;
        }

        return new TableExecutionContext(
            tableClass: $this->tableClass,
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
            actorId: $this->ownerId ?? 'system',
            tenantScope: $this->tenantScope,
        );
    }
}
