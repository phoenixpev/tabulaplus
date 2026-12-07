<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Stress\StressCarrier;
use App\Models\Stress\StressOrganization;
use App\Models\Stress\StressShipment;
use App\Models\Stress\StressWarehouse;
use App\Services\StressTelemetryService;
use App\Tables\StressShipmentsTable;
use App\Tables\StressWideMatrixTable;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tabula\Enums\CountStrategy;
use Tabula\Enums\PaginationMode;
use Tabula\Query\TableQueryState;
use Tabula\Sorting\SortClause;
use Tabula\TableConfig;

/**
 * Runs the reproducible 9-scenario stress benchmark suite with p50/p95/p99 latency, EXPLAIN plans, and memory telemetry.
 */
final class RunStressBenchmarkCommand extends Command
{
    protected $signature = 'demo:stress-benchmark
                            {--iterations=3 : Runs per scenario}
                            {--format=table : Output format: table|json|markdown}
                            {--fail-on-sla : Exit non-zero if any SLA budget fails}
                            {--export-rows=2000 : Rows to stream in CSV export memory test}';

    protected $description = 'Run the 9-scenario Tabula stress benchmark suite with EXPLAIN plan and RAM verification';

    public function handle(
        StressTelemetryService $telemetry,
        StressShipmentsTable $shipmentsTable,
        StressWideMatrixTable $wideMatrixTable,
    ): int {
        $format = strtolower((string) $this->option('format'));

        if (! in_array($format, ['table', 'json', 'markdown'], true)) {
            $this->error("Invalid --format [{$format}]. Expected table, json, or markdown.");

            return self::FAILURE;
        }

        $iterations = max(1, (int) $this->option('iterations'));
        $exportRows = max(1, (int) $this->option('export-rows'));
        $failOnSla = (bool) $this->option('fail-on-sla');

        if (! Schema::connection('stress')->hasTable('stress_shipments')) {
            return $this->emitUnseededFailure($format, 'Stress tables are not migrated yet.');
        }

        $shipmentsCount = StressShipment::withTrashed()->count();

        if ($shipmentsCount === 0) {
            return $this->emitUnseededFailure($format, 'Stress database has 0 shipment rows.');
        }

        $conn = DB::connection('stress');
        $driver = $conn instanceof Connection ? $conn->getDriverName() : 'sqlite';
        $nowIso = CarbonImmutable::now('UTC')->toIso8601ZuluString();

        $benchRequest = Request::create('/demo/stress-test/shipments', 'GET');
        $wideRequest = Request::create('/demo/stress-test/wide-matrix', 'GET');

        $cursorConfig = $shipmentsTable->resolveConfig()
            ->paginationMode(PaginationMode::Cursor)
            ->countStrategy(CountStrategy::Capped, cap: 50000, cacheTtl: 60);

        $offsetCappedConfig = $shipmentsTable->resolveConfig()
            ->paginationMode(PaginationMode::Offset)
            ->countStrategy(CountStrategy::Capped, cap: 50000, cacheTtl: 60);

        $offsetExactConfig = $shipmentsTable->resolveConfig()
            ->paginationMode(PaginationMode::Offset)
            ->countStrategy(CountStrategy::Exact);

        $wideConfig = $wideMatrixTable->resolveConfig()
            ->paginationMode(PaginationMode::Cursor)
            ->countStrategy(CountStrategy::Capped, cap: 50000, cacheTtl: 60);

        $page1Probe = $telemetry->profileTable(
            table: $shipmentsTable,
            state: new TableQueryState(
                perPage: 25,
                sort: [new SortClause('id', 'desc')],
                now: $nowIso,
                timezone: 'UTC',
            ),
            request: $benchRequest,
            config: $cursorConfig,
        );
        $deepSeekCursor = is_string($page1Probe['payload']['meta']['next_cursor'] ?? null)
            ? $page1Probe['payload']['meta']['next_cursor']
            : null;

        $scenarios = [
            $this->runTableScenario(
                key: 'cursor_page_1',
                label: 'Cursor Page 1 (25 rows + 7 rels)',
                iterations: $iterations,
                slaBudgetMs: 120.0,
                telemetry: $telemetry,
                runner: static fn (): array => $telemetry->profileTable(
                    table: $shipmentsTable,
                    state: new TableQueryState(
                        perPage: 25,
                        sort: [new SortClause('id', 'desc')],
                        now: $nowIso,
                        timezone: 'UTC',
                    ),
                    request: $benchRequest,
                    config: $cursorConfig,
                ),
                slaEvaluator: static fn (array $stats, array $lastTelemetry): bool => $stats['p95'] <= 120.0
                    && in_array($lastTelemetry['worst_plan'], [StressTelemetryService::PLAN_INDEX_SEEK, StressTelemetryService::PLAN_COVERING_INDEX], true),
            ),
            $this->runTableScenario(
                key: 'cursor_deep_seek',
                label: 'Cursor Page 2 Keyset Seek',
                iterations: $iterations,
                slaBudgetMs: 120.0,
                telemetry: $telemetry,
                runner: static fn (): array => $telemetry->profileTable(
                    table: $shipmentsTable,
                    state: new TableQueryState(
                        cursor: $deepSeekCursor,
                        perPage: 25,
                        sort: [new SortClause('id', 'desc')],
                        now: $nowIso,
                        timezone: 'UTC',
                    ),
                    request: $benchRequest,
                    config: $cursorConfig,
                ),
                slaEvaluator: static fn (array $stats, array $lastTelemetry): bool => $stats['p95'] <= 120.0
                    && in_array($lastTelemetry['worst_plan'], [StressTelemetryService::PLAN_INDEX_SEEK, StressTelemetryService::PLAN_COVERING_INDEX], true),
            ),
            $this->runTableScenario(
                key: 'prefix_search',
                label: 'Prefix Search (SHP-0999)',
                iterations: $iterations,
                slaBudgetMs: 100.0,
                telemetry: $telemetry,
                runner: static fn (): array => $telemetry->profileTable(
                    table: $shipmentsTable,
                    state: new TableQueryState(
                        perPage: 25,
                        sort: [new SortClause('id', 'desc')],
                        search: 'SHP-0999',
                        now: $nowIso,
                        timezone: 'UTC',
                    ),
                    request: $benchRequest,
                    config: $cursorConfig,
                ),
                slaEvaluator: static function (array $stats, array $lastTelemetry): bool {
                    $primaryUsesIndex = false;

                    foreach ($lastTelemetry['queries'] as $query) {
                        if ($query['plan_scope'] === 'primary' && $query['uses_index']) {
                            $primaryUsesIndex = true;

                            break;
                        }
                    }

                    return $stats['p95'] <= 100.0
                        && $primaryUsesIndex
                        && $lastTelemetry['worst_plan'] !== StressTelemetryService::PLAN_FULL_SCAN;
                },
            ),
            $this->runTableScenario(
                key: 'multi_relation_fanout',
                label: 'Multi-Relation Fanout Filter',
                iterations: $iterations,
                slaBudgetMs: 150.0,
                telemetry: $telemetry,
                runner: static fn (): array => $telemetry->profileTable(
                    table: $shipmentsTable,
                    state: new TableQueryState(
                        perPage: 25,
                        sort: [new SortClause('id', 'desc')],
                        filters: [
                            'status' => 'in_transit',
                            'priority' => 'critical',
                            'tags' => ['cold-chain'],
                            'risk_score' => ['min' => 70],
                        ],
                        now: $nowIso,
                        timezone: 'UTC',
                    ),
                    request: $benchRequest,
                    config: $cursorConfig,
                ),
                slaEvaluator: static fn (array $stats, array $lastTelemetry): bool => $stats['p95'] <= 150.0
                    && $lastTelemetry['worst_plan'] !== StressTelemetryService::PLAN_FULL_SCAN,
            ),
            $this->runTableScenario(
                key: 'sort_dispatched_desc',
                label: 'Sort dispatched_at DESC',
                iterations: $iterations,
                slaBudgetMs: 120.0,
                telemetry: $telemetry,
                runner: static fn (): array => $telemetry->profileTable(
                    table: $shipmentsTable,
                    state: new TableQueryState(
                        perPage: 25,
                        sort: [new SortClause('dispatched_at', 'desc')],
                        now: $nowIso,
                        timezone: 'UTC',
                    ),
                    request: $benchRequest,
                    config: $cursorConfig,
                ),
                slaEvaluator: static fn (array $stats, array $lastTelemetry): bool => $stats['p95'] <= 120.0
                    && in_array($lastTelemetry['worst_plan'], [StressTelemetryService::PLAN_INDEX_SEEK, StressTelemetryService::PLAN_COVERING_INDEX], true),
            ),
            $this->runTableScenario(
                key: 'sort_reference_asc',
                label: 'Sort reference_code ASC',
                iterations: $iterations,
                slaBudgetMs: 120.0,
                telemetry: $telemetry,
                runner: static fn (): array => $telemetry->profileTable(
                    table: $shipmentsTable,
                    state: new TableQueryState(
                        perPage: 25,
                        sort: [new SortClause('reference_code', 'asc')],
                        now: $nowIso,
                        timezone: 'UTC',
                    ),
                    request: $benchRequest,
                    config: $cursorConfig,
                ),
                slaEvaluator: static fn (array $stats, array $lastTelemetry): bool => $stats['p95'] <= 120.0
                    && in_array($lastTelemetry['worst_plan'], [StressTelemetryService::PLAN_INDEX_SEEK, StressTelemetryService::PLAN_COVERING_INDEX], true),
            ),
            $this->runOffsetComparisonScenario(
                iterations: $iterations,
                telemetry: $telemetry,
                shipmentsTable: $shipmentsTable,
                request: $benchRequest,
                offsetCappedConfig: $offsetCappedConfig,
                offsetExactConfig: $offsetExactConfig,
                nowIso: $nowIso,
            ),
            $this->runTableScenario(
                key: 'wide_50_col_matrix',
                label: 'Wide 50-Col Matrix (Page 1)',
                iterations: $iterations,
                slaBudgetMs: 180.0,
                telemetry: $telemetry,
                runner: static fn (): array => $telemetry->profileTable(
                    table: $wideMatrixTable,
                    state: new TableQueryState(
                        perPage: 20,
                        sort: [new SortClause('id', 'desc')],
                        now: $nowIso,
                        timezone: 'UTC',
                    ),
                    request: $wideRequest,
                    config: $wideConfig,
                ),
                slaEvaluator: static fn (array $stats, array $lastTelemetry): bool => $stats['p95'] <= 180.0
                    && in_array($lastTelemetry['primary_plan'], [StressTelemetryService::PLAN_INDEX_SEEK, StressTelemetryService::PLAN_COVERING_INDEX], true),
            ),
            $this->runStreamingExportScenario(
                iterations: $iterations,
                exportRows: $exportRows,
                telemetry: $telemetry,
            ),
        ];

        $allSlaPassed = true;

        foreach ($scenarios as $scenario) {
            if (! $scenario['sla_passed']) {
                $allSlaPassed = false;

                break;
            }
        }

        $report = [
            'ok' => true,
            'ran_at' => CarbonImmutable::now('UTC')->toIso8601String(),
            'connection' => 'stress',
            'driver' => $driver,
            'shipments_count' => $shipmentsCount,
            'iterations' => $iterations,
            'export_rows' => $exportRows,
            'all_sla_passed' => $allSlaPassed,
            'scenarios' => $scenarios,
        ];

        if ($format === 'json') {
            $this->output->writeln(json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
        } elseif ($format === 'markdown') {
            $this->renderMarkdown($report);
        } else {
            $this->renderAsciiTable($report);
        }

        if ($failOnSla && ! $allSlaPassed) {
            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * @param  callable(): array{payload: array<string, mixed>, telemetry: array<string, mixed>}  $runner
     * @param  callable(array{p50: float, p90: float, p95: float, p99: float, min: float, max: float}, array<string, mixed>): bool  $slaEvaluator
     * @return array{
     *     key: string,
     *     label: string,
     *     p50: float,
     *     p90: float,
     *     p95: float,
     *     p99: float,
     *     min: float,
     *     max: float,
     *     queries: int,
     *     plan_badge: string,
     *     peak_ram_mb: float,
     *     ram_delta_mb: float,
     *     sla_budget_ms: float,
     *     sla_passed: bool,
     * }
     */
    private function runTableScenario(
        string $key,
        string $label,
        int $iterations,
        float $slaBudgetMs,
        StressTelemetryService $telemetry,
        callable $runner,
        callable $slaEvaluator,
    ): array {
        $samples = [];
        $lastTelemetry = [];

        // Warm up PHP autoload/opcache and OS page cache once before collecting latency samples.
        $runner();

        $peakBeforeBytes = memory_get_peak_usage(true);

        for ($i = 0; $i < $iterations; $i++) {
            $run = $runner();
            $lastTelemetry = $run['telemetry'];
            $samples[] = (float) $lastTelemetry['wall_ms'];
        }

        $peakAfterBytes = memory_get_peak_usage(true);
        $percentiles = $telemetry->percentiles($samples);

        return [
            'key' => $key,
            'label' => $label,
            ...$percentiles,
            'queries' => (int) ($lastTelemetry['query_count'] ?? 0),
            'plan_badge' => (string) ($lastTelemetry['worst_plan'] ?? StressTelemetryService::PLAN_INDEX_SEEK),
            'peak_ram_mb' => round($peakAfterBytes / 1048576, 2),
            'ram_delta_mb' => round(max(0, $peakAfterBytes - $peakBeforeBytes) / 1048576, 2),
            'sla_budget_ms' => $slaBudgetMs,
            'sla_passed' => $slaEvaluator($percentiles, $lastTelemetry),
        ];
    }

    /**
     * @return array{
     *     key: string,
     *     label: string,
     *     p50: float,
     *     p90: float,
     *     p95: float,
     *     p99: float,
     *     min: float,
     *     max: float,
     *     queries: int,
     *     plan_badge: string,
     *     peak_ram_mb: float,
     *     ram_delta_mb: float,
     *     sla_budget_ms: float,
     *     sla_passed: bool,
     *     capped_p50_ms: float,
     *     exact_p50_ms: float,
     * }
     */
    private function runOffsetComparisonScenario(
        int $iterations,
        StressTelemetryService $telemetry,
        StressShipmentsTable $shipmentsTable,
        Request $request,
        TableConfig $offsetCappedConfig,
        TableConfig $offsetExactConfig,
        string $nowIso,
    ): array {
        $samples = [];
        $cappedSamples = [];
        $exactSamples = [];
        $lastQueries = 0;
        $lastPlan = StressTelemetryService::PLAN_INDEX_SEEK;
        $peakBeforeBytes = memory_get_peak_usage(true);

        $state = new TableQueryState(
            page: 1,
            perPage: 25,
            sort: [new SortClause('id', 'desc')],
            now: $nowIso,
            timezone: 'UTC',
        );

        // Warm up once before timing.
        $telemetry->profileTable($shipmentsTable, $state, $request, $offsetCappedConfig);
        $telemetry->profileTable($shipmentsTable, $state, $request, $offsetExactConfig);

        for ($i = 0; $i < $iterations; $i++) {
            $capped = $telemetry->profileTable($shipmentsTable, $state, $request, $offsetCappedConfig);
            $exact = $telemetry->profileTable($shipmentsTable, $state, $request, $offsetExactConfig);

            $cappedMs = (float) $capped['telemetry']['wall_ms'];
            $exactMs = (float) $exact['telemetry']['wall_ms'];
            $cappedSamples[] = $cappedMs;
            $exactSamples[] = $exactMs;
            $samples[] = round($cappedMs + $exactMs, 3);

            $lastQueries = (int) $capped['telemetry']['query_count'] + (int) $exact['telemetry']['query_count'];
            $lastPlan = $this->worsePlan(
                (string) $capped['telemetry']['worst_plan'],
                (string) $exact['telemetry']['worst_plan'],
            );
        }

        $peakAfterBytes = memory_get_peak_usage(true);
        $percentiles = $telemetry->percentiles($samples);
        $cappedStats = $telemetry->percentiles($cappedSamples);
        $exactStats = $telemetry->percentiles($exactSamples);
        $slaBudgetMs = 500.0;

        return [
            'key' => 'offset_capped_vs_exact',
            'label' => 'Offset Capped (50k) vs Exact',
            ...$percentiles,
            'queries' => $lastQueries,
            'plan_badge' => $lastPlan,
            'peak_ram_mb' => round($peakAfterBytes / 1048576, 2),
            'ram_delta_mb' => round(max(0, $peakAfterBytes - $peakBeforeBytes) / 1048576, 2),
            'sla_budget_ms' => $slaBudgetMs,
            'sla_passed' => $percentiles['p95'] <= $slaBudgetMs && $lastPlan !== StressTelemetryService::PLAN_FULL_SCAN,
            'capped_p50_ms' => $cappedStats['p50'],
            'exact_p50_ms' => $exactStats['p50'],
        ];
    }

    /**
     * @return array{
     *     key: string,
     *     label: string,
     *     p50: float,
     *     p90: float,
     *     p95: float,
     *     p99: float,
     *     min: float,
     *     max: float,
     *     queries: int,
     *     plan_badge: string,
     *     peak_ram_mb: float,
     *     ram_delta_mb: float,
     *     sla_budget_ms: float,
     *     sla_passed: bool,
     * }
     */
    private function runStreamingExportScenario(
        int $iterations,
        int $exportRows,
        StressTelemetryService $telemetry,
    ): array {
        $samples = [];
        $lastTelemetry = [];
        $peakBeforeBytes = memory_get_peak_usage(true);
        $maxDeltaBytes = 0;

        $orgNames = StressOrganization::query()->pluck('name', 'id')->all();
        $warehouseCodes = StressWarehouse::query()->pluck('code', 'id')->all();
        $carrierCodes = StressCarrier::query()->pluck('code', 'id')->all();

        for ($i = 0; $i < $iterations; $i++) {
            $usageBefore = memory_get_usage(true);

            $run = $telemetry->profileCallable(static function () use ($exportRows, $orgNames, $warehouseCodes, $carrierCodes): int {
                $stream = fopen('php://temp', 'w+b');

                if ($stream === false) {
                    return 0;
                }

                try {
                    fputcsv($stream, ['id', 'reference_code', 'organization', 'warehouse', 'carrier', 'status', 'declared_value_cents'], escape: '');

                    $written = 0;
                    $lastId = 0;

                    while ($written < $exportRows) {
                        $take = min(500, $exportRows - $written);

                        $chunk = StressShipment::query()
                            ->select([
                                'id',
                                'reference_code',
                                'organization_id',
                                'warehouse_id',
                                'carrier_id',
                                'status',
                                'declared_value_cents',
                            ])
                            ->where('id', '>', $lastId)
                            ->orderBy('id')
                            ->limit($take)
                            ->get();

                        if ($chunk->isEmpty()) {
                            break;
                        }

                        foreach ($chunk as $shipment) {
                            fputcsv($stream, [
                                $shipment->id,
                                $shipment->reference_code,
                                $orgNames[$shipment->organization_id] ?? '',
                                $warehouseCodes[$shipment->warehouse_id] ?? '',
                                $carrierCodes[$shipment->carrier_id] ?? '',
                                $shipment->status,
                                $shipment->declared_value_cents,
                            ], escape: '');

                            $lastId = (int) $shipment->id;
                            $written++;
                        }
                    }

                    return $written;
                } finally {
                    fclose($stream);
                }
            });

            $usageAfter = memory_get_usage(true);
            $maxDeltaBytes = max($maxDeltaBytes, $usageAfter - $usageBefore);
            $lastTelemetry = $run['telemetry'];
            $samples[] = (float) $lastTelemetry['wall_ms'];
        }

        $peakAfterBytes = memory_get_peak_usage(true);
        $peakRamMb = round($peakAfterBytes / 1048576, 2);
        $ramDeltaMb = round(max($maxDeltaBytes, max(0, $peakAfterBytes - $peakBeforeBytes)) / 1048576, 2);
        $percentiles = $telemetry->percentiles($samples);

        return [
            'key' => 'streaming_csv_export_ram',
            'label' => sprintf('Streaming CSV Export (%s rows)', number_format($exportRows)),
            ...$percentiles,
            'queries' => (int) ($lastTelemetry['query_count'] ?? 0),
            'plan_badge' => (string) ($lastTelemetry['worst_plan'] ?? StressTelemetryService::PLAN_INDEX_SEEK),
            'peak_ram_mb' => $peakRamMb,
            'ram_delta_mb' => $ramDeltaMb,
            'sla_budget_ms' => 5000.0,
            'sla_passed' => $peakRamMb < 128.0 && $percentiles['p95'] <= 5000.0,
        ];
    }

    private function worsePlan(string $left, string $right): string
    {
        $order = [
            StressTelemetryService::PLAN_COVERING_INDEX => 0,
            StressTelemetryService::PLAN_INDEX_SEEK => 1,
            StressTelemetryService::PLAN_TEMP_BTREE => 2,
            StressTelemetryService::PLAN_FULL_SCAN => 3,
        ];

        return ($order[$left] ?? 1) >= ($order[$right] ?? 1) ? $left : $right;
    }

    private function emitUnseededFailure(string $format, string $message): int
    {
        if ($format === 'json') {
            $this->output->writeln(json_encode([
                'ok' => false,
                'message' => $message,
                'seed_command' => 'php artisan demo:seed-stress --rows=1050000',
            ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
        } else {
            $this->error("{$message} Run: php artisan demo:seed-stress --rows=1050000");
        }

        return self::FAILURE;
    }

    /**
     * @param  array<string, mixed>  $report
     */
    private function renderAsciiTable(array $report): void
    {
        $this->info(sprintf(
            'Tabula Stress Benchmark | driver=%s | rows=%s | iterations=%d | export_rows=%d',
            (string) $report['driver'],
            number_format((int) $report['shipments_count']),
            (int) $report['iterations'],
            (int) $report['export_rows'],
        ));

        /** @var list<array<string, mixed>> $scenarios */
        $scenarios = $report['scenarios'];

        $this->table(
            ['Scenario', 'p50 (ms)', 'p95 (ms)', 'p99 (ms)', 'Queries', 'Plan', 'Peak RAM (MB)', 'SLA'],
            array_map(
                static fn (array $s): array => [
                    (string) $s['label'],
                    sprintf('%.2f', (float) $s['p50']),
                    sprintf('%.2f', (float) $s['p95']),
                    sprintf('%.2f', (float) $s['p99']),
                    (string) $s['queries'],
                    (string) $s['plan_badge'],
                    sprintf('%.2f', (float) $s['peak_ram_mb']),
                    $s['sla_passed'] ? 'PASS' : 'FAIL',
                ],
                $scenarios,
            ),
        );

        $this->line($report['all_sla_passed'] ? 'Result: ALL SLA CHECKS PASSED' : 'Result: SLA FAILURE DETECTED');
    }

    /**
     * @param  array<string, mixed>  $report
     */
    private function renderMarkdown(array $report): void
    {
        $this->output->writeln(sprintf(
            '### Tabula Stress Benchmark (`%s`, `%s` rows, `%d` iterations)',
            (string) $report['driver'],
            number_format((int) $report['shipments_count']),
            (int) $report['iterations'],
        ));
        $this->output->writeln('');
        $this->output->writeln('| Scenario | p50 (ms) | p95 (ms) | p99 (ms) | Queries | Plan | Peak RAM (MB) | SLA |');
        $this->output->writeln('| --- | ---: | ---: | ---: | ---: | --- | ---: | :---: |');

        /** @var list<array<string, mixed>> $scenarios */
        $scenarios = $report['scenarios'];

        foreach ($scenarios as $s) {
            $this->output->writeln(sprintf(
                '| %s | %.2f | %.2f | %.2f | %d | `%s` | %.2f | %s |',
                (string) $s['label'],
                (float) $s['p50'],
                (float) $s['p95'],
                (float) $s['p99'],
                (int) $s['queries'],
                (string) $s['plan_badge'],
                (float) $s['peak_ram_mb'],
                $s['sla_passed'] ? 'PASS' : 'FAIL',
            ));
        }
    }
}
