<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Stress\StressShipment;
use App\Services\StressTelemetryService;
use App\Tables\StressShipmentsTable;
use App\Tables\StressVirtualizedShipmentsTable;
use App\Tables\StressWideMatrixTable;
use App\Tables\UnpaginatedStressSliceTable;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Tabula\Components\ExpandableRow;
use Tabula\Enums\CountStrategy;
use Tabula\Enums\PaginationMode;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Query\TableRequestValidator;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\Sorting\SortClause;
use Throwable;

/**
 * Serves the 1M+ Row Stress Test showcase page, runtime mode persistence, live EXPLAIN/drift/burst endpoints, and SQL benchmarks.
 */
final class DemoStressTestController extends Controller
{
    public const string SEED_COMMAND = 'php artisan demo:seed-stress --rows=1050000';

    public function index(
        Request $request,
        StressShipmentsTable $table,
    ): Response {
        $datasetStats = $this->collectDatasetStats();

        return Inertia::render('Demo/StressTest', [
            'stressTable' => $datasetStats['ready'] ? $table->toInertiaProp($request) : null,
            'datasetStats' => $datasetStats,
            'stressConfig' => $table->showcaseOptions($request),
            'seedCommand' => self::SEED_COMMAND,
        ]);
    }

    public function wideMatrix(
        Request $request,
        StressWideMatrixTable $wideTable,
    ): Response {
        $datasetStats = $this->collectDatasetStats();

        return Inertia::render('Demo/Scale/WideMatrix', [
            'wideMatrixTable' => $datasetStats['ready'] ? $wideTable->toInertiaProp($request) : null,
            'datasetStats' => $datasetStats,
            'seedCommand' => self::SEED_COMMAND,
        ]);
    }

    public function chaosLab(): Response
    {
        return Inertia::render('Demo/Scale/ChaosLab', [
            'datasetStats' => $this->collectDatasetStats(),
            'seedCommand' => self::SEED_COMMAND,
        ]);
    }

    public function virtualized(
        Request $request,
        StressVirtualizedShipmentsTable $virtualizedTable,
        UnpaginatedStressSliceTable $sliceTable,
    ): Response {
        $datasetStats = $this->collectDatasetStats();

        return Inertia::render('Demo/Scale/Virtualized', [
            'virtualizedTable' => $datasetStats['ready'] ? $virtualizedTable->toInertiaProp($request) : null,
            'unpaginatedStressTable' => $sliceTable->toDeferredInertiaProp($request),
            'activeSlice' => UnpaginatedStressSliceTable::resolveSlice($request),
            'datasetStats' => $datasetStats,
            'seedCommand' => self::SEED_COMMAND,
        ]);
    }

    public function storeMode(Request $request): RedirectResponse
    {
        /** @var array{pagination_mode?: string, count_strategy?: string} $validated */
        $validated = $request->validate([
            'pagination_mode' => ['sometimes', 'string', Rule::in(StressShipmentsTable::ALLOWED_PAGINATION_MODES)],
            'count_strategy' => ['sometimes', 'string', Rule::in(StressShipmentsTable::ALLOWED_COUNT_STRATEGIES)],
        ]);

        if ($request->hasSession()) {
            if (isset($validated['pagination_mode'])) {
                $request->session()->put(StressShipmentsTable::SESSION_PAGINATION_KEY, $validated['pagination_mode']);
            }

            if (isset($validated['count_strategy'])) {
                $request->session()->put(StressShipmentsTable::SESSION_COUNT_STRATEGY_KEY, $validated['count_strategy']);
            }
        }

        return redirect()->route('demo.stress-test', status: 303);
    }

    public function benchmark(
        Request $request,
        StressShipmentsTable $table,
        TableQueryEngine $engine,
        TablePayloadSerializer $serializer,
        RowKeyEncoderManager $rowKeyEncoders,
    ): JsonResponse {
        $datasetStats = $this->collectDatasetStats();

        if (! $datasetStats['seeded']) {
            return $this->unseededResponse('Stress dataset is not seeded yet. Run the seeder command before running benchmarks.');
        }

        $cursorConfig = $table->resolveConfig()
            ->paginationMode(PaginationMode::Cursor)
            ->countStrategy(CountStrategy::Capped, cap: 50000, cacheTtl: 60);

        $nowIso = CarbonImmutable::now('UTC')->toIso8601ZuluString();
        $benchRequest = Request::create('/demo/stress-test/shipments', 'GET');
        $benchRequest->setUserResolver(static fn (): mixed => $request->user());

        $benchmarks = [
            $this->measureBenchmark(
                key: 'cursor_first_page',
                label: 'First Page (Cursor)',
                description: 'Keyset pagination (id DESC, perPage=25) with 5 eager-loaded relations + 2 withCount subqueries.',
                runner: static function () use ($table, $cursorConfig, $engine, $serializer, $benchRequest, $nowIso): int {
                    $state = new TableQueryState(
                        perPage: 25,
                        sort: [new SortClause('id', 'desc')],
                        now: $nowIso,
                        timezone: 'UTC',
                    );
                    $execution = $engine->execute($table, $cursorConfig, $state, $benchRequest, ['endpoint' => 'get']);
                    $payload = $serializer->serialize($table, $cursorConfig, $state, $execution, $benchRequest, includeSchema: false);

                    return count($payload['data']);
                },
            ),
            $this->measureBenchmark(
                key: 'filtered_multi_column',
                label: 'Filtered Multi-Column',
                description: "Composite index scan for status='in_transit', priority='express', is_insured=true (cursor, perPage=25).",
                runner: static function () use ($table, $cursorConfig, $engine, $serializer, $benchRequest, $nowIso): int {
                    $state = new TableQueryState(
                        perPage: 25,
                        sort: [new SortClause('id', 'desc')],
                        filters: [
                            'status' => 'in_transit',
                            'priority' => 'express',
                            'is_insured' => true,
                        ],
                        now: $nowIso,
                        timezone: 'UTC',
                    );
                    $execution = $engine->execute($table, $cursorConfig, $state, $benchRequest, ['endpoint' => 'get']);
                    $payload = $serializer->serialize($table, $cursorConfig, $state, $execution, $benchRequest, includeSchema: false);

                    return count($payload['data']);
                },
            ),
            $this->measureBenchmark(
                key: 'prefix_reference_search',
                label: 'Prefix Reference Search',
                description: "Starts-with index range search on reference_code='SHP-0000' (cursor, perPage=25).",
                runner: static function () use ($table, $cursorConfig, $engine, $serializer, $benchRequest, $nowIso): int {
                    $state = new TableQueryState(
                        perPage: 25,
                        sort: [new SortClause('id', 'desc')],
                        search: 'SHP-0000',
                        now: $nowIso,
                        timezone: 'UTC',
                    );
                    $execution = $engine->execute($table, $cursorConfig, $state, $benchRequest, ['endpoint' => 'get']);
                    $payload = $serializer->serialize($table, $cursorConfig, $state, $execution, $benchRequest, includeSchema: false);

                    return count($payload['data']);
                },
            ),
            $this->measureBenchmark(
                key: 'sorted_high_value',
                label: 'High-Value Sorted',
                description: 'Reverse index scan ordered by declared_value_cents DESC (cursor, perPage=25).',
                runner: static function () use ($table, $cursorConfig, $engine, $serializer, $benchRequest, $nowIso): int {
                    $state = new TableQueryState(
                        perPage: 25,
                        sort: [new SortClause('declared_value_cents', 'desc')],
                        now: $nowIso,
                        timezone: 'UTC',
                    );
                    $execution = $engine->execute($table, $cursorConfig, $state, $benchRequest, ['endpoint' => 'get']);
                    $payload = $serializer->serialize($table, $cursorConfig, $state, $execution, $benchRequest, includeSchema: false);

                    return count($payload['data']);
                },
            ),
            $this->measureBenchmark(
                key: 'row_detail_hydration',
                label: 'Row Detail Hydration',
                description: 'Full ExpandableRow SlideOver hydration across organization.region, warehouse, carrier, customs, legs, tags, and auditNotes.',
                runner: static function () use ($table, $cursorConfig, $serializer, $rowKeyEncoders, $benchRequest): int {
                    $shipment = StressShipment::query()
                        ->with(['organization.region', 'warehouse', 'carrier', 'customsDeclaration', 'tags'])
                        ->withCount(['legs', 'auditNotes'])
                        ->orderByDesc('id')
                        ->first();

                    if (! $shipment instanceof StressShipment) {
                        return 0;
                    }

                    $expandable = $table->rowComponent();

                    if (! $expandable instanceof ExpandableRow) {
                        return 0;
                    }

                    $encodedKey = $rowKeyEncoders
                        ->encoder($cursorConfig->getRowKeyEncoder())
                        ->encode(
                            (string) $shipment->getKey(),
                            $rowKeyEncoders->tableScope($table),
                            $rowKeyEncoders->routeScope($table),
                            $rowKeyEncoders->actorScope($benchRequest),
                        );

                    $serializer->serializeRowDetail(
                        table: $table,
                        config: $cursorConfig,
                        expandable: $expandable,
                        row: $shipment,
                        encodedRowKey: $encodedKey,
                        request: $benchRequest,
                    );

                    return 1;
                },
            ),
        ];

        $totalDurationMs = round(array_sum(array_column($benchmarks, 'duration_ms')), 3);
        $totalQueries = (int) array_sum(array_column($benchmarks, 'query_count'));

        return response()->json([
            'ran_at' => now()->toIso8601String(),
            'total_duration_ms' => $totalDurationMs,
            'total_queries' => $totalQueries,
            'benchmarks' => $benchmarks,
        ]);
    }

    public function explain(
        Request $request,
        StressShipmentsTable $shipmentsTable,
        StressWideMatrixTable $wideMatrixTable,
        StressVirtualizedShipmentsTable $virtualizedTable,
        TableRequestValidator $validator,
        StressTelemetryService $telemetry,
    ): JsonResponse {
        /** @var array{
         *     table?: string|null,
         *     pagination_mode?: string|null,
         *     count_strategy?: string|null,
         *     sort?: string|null,
         *     direction?: string|null,
         *     search?: string|null,
         *     filters?: array<string, mixed>|null,
         *     tab?: string|null,
         *     page?: int|null,
         *     per_page?: int|null,
         *     cursor?: string|null,
         * } $validated
         */
        $validated = $request->validate([
            'table' => ['sometimes', 'nullable', 'string', Rule::in(['shipments', 'wide', 'virtualized'])],
            'pagination_mode' => ['sometimes', 'nullable', 'string', Rule::in(StressShipmentsTable::ALLOWED_PAGINATION_MODES)],
            'count_strategy' => ['sometimes', 'nullable', 'string', Rule::in(StressShipmentsTable::ALLOWED_COUNT_STRATEGIES)],
            'sort' => ['sometimes', 'nullable', 'string', 'max:64'],
            'direction' => ['sometimes', 'nullable', 'string', Rule::in(['asc', 'desc'])],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'filters' => [
                'sometimes',
                'nullable',
                'array',
                'max:32',
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_array($value)) {
                        return;
                    }

                    if (count(self::stripEmptyFilters($value)) > 8) {
                        $fail('The filters field must not have more than 8 active items.');
                    }
                },
            ],
            'tab' => ['sometimes', 'nullable', 'string', 'max:64'],
            'page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000000'],
            'per_page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
            'cursor' => ['sometimes', 'nullable', 'string', 'max:512'],
        ]);

        $datasetStats = $this->collectDatasetStats();

        if (! $datasetStats['seeded']) {
            return $this->unseededResponse('Stress dataset is not seeded yet. Run the seeder command before profiling query plans.');
        }

        /** @var 'shipments'|'wide'|'virtualized' $tableKey */
        $tableKey = $validated['table'] ?? 'shipments';
        $targetTable = match ($tableKey) {
            'wide' => $wideMatrixTable,
            'virtualized' => $virtualizedTable,
            default => $shipmentsTable,
        };
        $config = $targetTable->resolveConfig();

        if ($tableKey !== 'virtualized' && isset($validated['pagination_mode']) && is_string($validated['pagination_mode'])) {
            $config->paginationMode(PaginationMode::from($validated['pagination_mode']));
        }

        if ($tableKey !== 'virtualized' && isset($validated['count_strategy']) && is_string($validated['count_strategy'])) {
            $config->countStrategy(CountStrategy::from($validated['count_strategy']), cap: 50000, cacheTtl: 60);
        }

        $queryInput = [];

        if (isset($validated['sort']) && is_string($validated['sort']) && trim($validated['sort']) !== '') {
            $queryInput['sort'] = trim($validated['sort']);
            $queryInput['direction'] = $validated['direction'] ?? 'asc';
        }

        if (isset($validated['search']) && is_string($validated['search']) && trim($validated['search']) !== '') {
            $queryInput['search'] = trim($validated['search']);
        }

        $activeFilters = isset($validated['filters']) && is_array($validated['filters'])
            ? self::stripEmptyFilters($validated['filters'])
            : [];

        if ($activeFilters !== []) {
            $queryInput['filters'] = $activeFilters;
        }

        if (isset($validated['tab']) && is_string($validated['tab']) && trim($validated['tab']) !== '') {
            $queryInput['tab'] = trim($validated['tab']);
        }

        if (isset($validated['page'])) {
            $queryInput['page'] = (int) $validated['page'];
        }

        if (isset($validated['per_page'])) {
            $queryInput['per_page'] = (int) $validated['per_page'];
        }

        if (isset($validated['cursor']) && is_string($validated['cursor']) && $validated['cursor'] !== '') {
            $queryInput['cursor'] = $validated['cursor'];
        }

        $uri = match ($tableKey) {
            'wide' => '/demo/stress-test/wide-matrix',
            'virtualized' => '/demo/stress-test/virtualized',
            default => '/demo/stress-test/shipments',
        };
        $explainRequest = Request::create($uri, 'GET');
        $explainRequest->setUserResolver(static fn (): mixed => $request->user());

        $validateStartedAt = hrtime(true);
        $state = $validator->validateQueryStateArray($targetTable, $config, $queryInput, $explainRequest);
        $validateMs = (hrtime(true) - $validateStartedAt) / 1_000_000;

        $profiled = $telemetry->profileTable(
            table: $targetTable,
            state: $state,
            request: $explainRequest,
            config: $config,
            includeSchema: false,
            validateMs: $validateMs,
        );

        return response()->json([
            'ok' => true,
            'table' => $tableKey,
            'telemetry' => $profiled['telemetry'],
            'meta' => $profiled['payload']['meta'] ?? [],
            'row_count' => count($profiled['payload']['data'] ?? []),
        ]);
    }

    public function streamMutations(Request $request): JsonResponse
    {
        /** @var array{action: 'insert'|'cleanup', count?: int} $validated */
        $validated = $request->validate([
            'action' => ['required', 'string', Rule::in(['insert', 'cleanup'])],
            'count' => ['sometimes', 'integer', 'min:1', 'max:5'],
        ]);

        $datasetStats = $this->collectDatasetStats();

        if (! $datasetStats['ready']) {
            return $this->unseededResponse('Stress tables are not migrated yet. Run the seeder command first.');
        }

        $action = $validated['action'];
        $insertedReferences = [];
        $deletedCount = 0;

        if ($action === 'insert') {
            $conn = DB::connection('stress');
            $orgId = $conn->table('stress_organizations')->orderBy('id')->value('id');
            $warehouseId = $conn->table('stress_warehouses')->orderBy('id')->value('id');
            $carrierId = $conn->table('stress_carriers')->orderBy('id')->value('id');

            if ($orgId === null || $warehouseId === null || $carrierId === null) {
                return $this->unseededResponse('Stress dimension tables are not seeded yet. Run the seeder command before inserting synthetic drift rows.');
            }

            $count = (int) ($validated['count'] ?? 1);
            $now = CarbonImmutable::now('UTC');
            $nowStr = $now->format('Y-m-d H:i:s');
            $etaStr = $now->addHours(48)->format('Y-m-d H:i:s');
            $metadataJson = json_encode([
                'incoterms' => 'DDP',
                'hs_code' => '8471.30',
                'temperature_c' => 2,
                'broker_code' => 'BRK-001',
                'sla_breach_risk' => 'medium',
                'drift_stream' => true,
            ], JSON_THROW_ON_ERROR);

            $conn->transaction(function () use ($conn, $count, $orgId, $warehouseId, $carrierId, $nowStr, $etaStr, $metadataJson, &$insertedReferences): void {
                for ($i = 1; $i <= $count; $i++) {
                    $reference = sprintf('SHP-DRIFT-%s%d', strtoupper(Str::random(6)), $i);
                    $conn->table('stress_shipments')->insert([
                        'reference_code' => $reference,
                        'organization_id' => (int) $orgId,
                        'warehouse_id' => (int) $warehouseId,
                        'carrier_id' => (int) $carrierId,
                        'status' => 'in_transit',
                        'priority' => 'critical',
                        'service_tier' => 'cold_chain',
                        'declared_value_cents' => 125000 + ($i * 1000),
                        'weight_grams' => 15000 + ($i * 250),
                        'risk_score' => 75,
                        'is_insured' => true,
                        'requires_signature' => false,
                        'metadata' => $metadataJson,
                        'dispatched_at' => $nowStr,
                        'eta_at' => $etaStr,
                        'delivered_at' => null,
                        'created_at' => $nowStr,
                        'updated_at' => $nowStr,
                        'deleted_at' => null,
                    ]);
                    $insertedReferences[] = $reference;
                }
            });
        } else {
            $deletedCount = DB::connection('stress')
                ->table('stress_shipments')
                ->where('reference_code', 'like', 'SHP-DRIFT-%')
                ->delete();
        }

        $activeDriftCount = StressShipment::query()
            ->where('reference_code', 'like', 'SHP-DRIFT-%')
            ->count();

        return response()->json([
            'ok' => true,
            'action' => $action,
            'inserted_count' => count($insertedReferences),
            'deleted_count' => $deletedCount,
            'inserted_references' => $insertedReferences,
            'active_drift_count' => $activeDriftCount,
        ]);
    }

    public function chaosBurst(
        Request $request,
        StressShipmentsTable $shipmentsTable,
        StressWideMatrixTable $wideMatrixTable,
        StressTelemetryService $telemetry,
    ): JsonResponse {
        /** @var array{preset: 'cursor'|'fanout'|'search'|'offset_exact'|'wide', iterations?: int} $validated */
        $validated = $request->validate([
            'preset' => ['required', 'string', Rule::in(['cursor', 'fanout', 'search', 'offset_exact', 'wide'])],
            'iterations' => ['sometimes', 'integer', 'min:3', 'max:12'],
        ]);

        $datasetStats = $this->collectDatasetStats();

        if (! $datasetStats['seeded']) {
            return $this->unseededResponse('Stress dataset is not seeded yet. Run the seeder command before running chaos bursts.');
        }

        $preset = $validated['preset'];
        $iterations = (int) ($validated['iterations'] ?? 5);
        $nowIso = CarbonImmutable::now('UTC')->toIso8601ZuluString();

        $benchRequest = Request::create(
            $preset === 'wide' ? '/demo/stress-test/wide-matrix' : '/demo/stress-test/shipments',
            'GET',
        );
        $benchRequest->setUserResolver(static fn (): mixed => $request->user());

        [$targetTable, $config, $state, $slaBudgetMs] = match ($preset) {
            'fanout' => [
                $shipmentsTable,
                $shipmentsTable->resolveConfig()
                    ->paginationMode(PaginationMode::Cursor)
                    ->countStrategy(CountStrategy::Capped, cap: 50000, cacheTtl: 60),
                new TableQueryState(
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
                150.0,
            ],
            'search' => [
                $shipmentsTable,
                $shipmentsTable->resolveConfig()
                    ->paginationMode(PaginationMode::Cursor)
                    ->countStrategy(CountStrategy::Capped, cap: 50000, cacheTtl: 60),
                new TableQueryState(
                    perPage: 25,
                    sort: [new SortClause('id', 'desc')],
                    search: 'SHP-0999',
                    now: $nowIso,
                    timezone: 'UTC',
                ),
                100.0,
            ],
            'offset_exact' => [
                $shipmentsTable,
                $shipmentsTable->resolveConfig()
                    ->paginationMode(PaginationMode::Offset)
                    ->countStrategy(CountStrategy::Exact),
                new TableQueryState(
                    page: 1,
                    perPage: 25,
                    sort: [new SortClause('id', 'desc')],
                    now: $nowIso,
                    timezone: 'UTC',
                ),
                250.0,
            ],
            'wide' => [
                $wideMatrixTable,
                $wideMatrixTable->resolveConfig()
                    ->paginationMode(PaginationMode::Cursor)
                    ->countStrategy(CountStrategy::Capped, cap: 50000, cacheTtl: 60),
                new TableQueryState(
                    perPage: 20,
                    sort: [new SortClause('id', 'desc')],
                    now: $nowIso,
                    timezone: 'UTC',
                ),
                180.0,
            ],
            default => [
                $shipmentsTable,
                $shipmentsTable->resolveConfig()
                    ->paginationMode(PaginationMode::Cursor)
                    ->countStrategy(CountStrategy::Capped, cap: 50000, cacheTtl: 60),
                new TableQueryState(
                    perPage: 25,
                    sort: [new SortClause('id', 'desc')],
                    now: $nowIso,
                    timezone: 'UTC',
                ),
                120.0,
            ],
        };

        $samples = [];
        $runs = [];
        $peakMemoryMb = 0.0;
        $worstPlan = StressTelemetryService::PLAN_COVERING_INDEX;
        $planOrder = [
            StressTelemetryService::PLAN_COVERING_INDEX => 0,
            StressTelemetryService::PLAN_INDEX_SEEK => 1,
            StressTelemetryService::PLAN_TEMP_BTREE => 2,
            StressTelemetryService::PLAN_FULL_SCAN => 3,
        ];

        for ($i = 1; $i <= $iterations; $i++) {
            $profiled = $telemetry->profileTable(
                table: $targetTable,
                state: $state,
                request: $benchRequest,
                config: $config,
                includeSchema: false,
            );

            $runTelemetry = $profiled['telemetry'];
            $wallMs = (float) $runTelemetry['wall_ms'];
            $runPlan = (string) $runTelemetry['worst_plan'];
            $peakMemoryMb = max($peakMemoryMb, (float) $runTelemetry['memory_peak_mb']);

            $samples[] = $wallMs;
            $runs[] = [
                'iteration' => $i,
                'wall_ms' => $wallMs,
                'sql_total_ms' => (float) $runTelemetry['sql_total_ms'],
                'query_count' => (int) $runTelemetry['query_count'],
                'worst_plan' => $runPlan,
            ];

            if (($planOrder[$runPlan] ?? 1) > ($planOrder[$worstPlan] ?? 0)) {
                $worstPlan = $runPlan;
            }
        }

        $percentiles = $telemetry->percentiles($samples);

        return response()->json([
            'ok' => true,
            'preset' => $preset,
            'iterations' => $iterations,
            'percentiles' => $percentiles,
            'samples' => $samples,
            'runs' => $runs,
            'sla_budget_ms' => $slaBudgetMs,
            'sla_passed' => $percentiles['p95'] <= $slaBudgetMs,
            'worst_plan' => $worstPlan,
            'memory_peak_mb' => $peakMemoryMb,
        ]);
    }

    /**
     * Drop empty/inactive filter entries (null, '', [], empty maps) while keeping active falsy values (false, 0).
     *
     * @param  array<array-key, mixed>  $filters
     * @return array<string, mixed>
     */
    private static function stripEmptyFilters(array $filters): array
    {
        $active = [];

        foreach ($filters as $key => $value) {
            if (! self::isEmptyFilterValue($value)) {
                $active[(string) $key] = $value;
            }
        }

        return $active;
    }

    private static function isEmptyFilterValue(mixed $value): bool
    {
        if ($value === null || $value === '') {
            return true;
        }

        if (! is_array($value)) {
            return false;
        }

        if ($value === []) {
            return true;
        }

        if (array_key_exists('combinator', $value) && array_key_exists('rules', $value) && is_array($value['rules'])) {
            return $value['rules'] === [];
        }

        foreach ($value as $entry) {
            if (! self::isEmptyFilterValue($entry)) {
                return false;
            }
        }

        return true;
    }

    private function unseededResponse(string $message): JsonResponse
    {
        return response()->json([
            'ok' => false,
            'message' => $message,
            'seed_command' => self::SEED_COMMAND,
        ], 422);
    }

    /**
     * @param  callable(): int  $runner
     * @return array{
     *     key: string,
     *     label: string,
     *     description: string,
     *     duration_ms: float,
     *     query_count: int,
     *     rows_returned: int,
     * }
     */
    private function measureBenchmark(
        string $key,
        string $label,
        string $description,
        callable $runner,
    ): array {
        $conn = DB::connection('stress');
        $conn->flushQueryLog();
        $conn->enableQueryLog();
        $startedAt = hrtime(true);

        try {
            $rowsReturned = $runner();
        } finally {
            $durationMs = round((hrtime(true) - $startedAt) / 1_000_000, 3);
            $queryCount = count($conn->getQueryLog());
            $conn->disableQueryLog();
            $conn->flushQueryLog();
        }

        return [
            'key' => $key,
            'label' => $label,
            'description' => $description,
            'duration_ms' => $durationMs,
            'query_count' => $queryCount,
            'rows_returned' => $rowsReturned,
        ];
    }

    /**
     * @return array{
     *     ready: bool,
     *     seeded: bool,
     *     connection: 'stress',
     *     total_rows: int,
     *     shipments_total: int,
     *     shipments_active: int,
     *     shipments_trashed: int,
     *     legs: int,
     *     tag_assignments: int,
     *     customs_declarations: int,
     *     audit_notes: int,
     *     organizations: int,
     *     warehouses: int,
     *     carriers: int,
     *     regions: int,
     *     tag_definitions: int,
     *     db_size_bytes: int|null,
     * }
     */
    private function collectDatasetStats(): array
    {
        $dbPath = (string) config('database.connections.stress.database', database_path('stress.sqlite'));
        $isMemory = $dbPath === ':memory:' || str_starts_with($dbPath, 'file::memory:');
        $dbSizeBytes = ! $isMemory && is_file($dbPath) ? (int) filesize($dbPath) : null;

        try {
            $schema = Schema::connection('stress');

            if (! $schema->hasTable('stress_shipments') || ! $schema->hasTable('stress_audit_notes')) {
                return $this->emptyDatasetStats($dbSizeBytes);
            }

            $row = DB::connection('stress')->selectOne(
                'SELECT
                    (SELECT COUNT(*) FROM stress_shipments) AS shipments_total,
                    (SELECT COUNT(*) FROM stress_shipments WHERE deleted_at IS NOT NULL) AS shipments_trashed,
                    (SELECT COUNT(*) FROM stress_shipment_legs) AS legs,
                    (SELECT COUNT(*) FROM stress_shipment_tag) AS tag_assignments,
                    (SELECT COUNT(*) FROM stress_customs_declarations) AS customs_declarations,
                    (SELECT COUNT(*) FROM stress_audit_notes) AS audit_notes,
                    (SELECT COUNT(*) FROM stress_organizations) AS organizations,
                    (SELECT COUNT(*) FROM stress_warehouses) AS warehouses,
                    (SELECT COUNT(*) FROM stress_carriers) AS carriers,
                    (SELECT COUNT(*) FROM stress_regions) AS regions,
                    (SELECT COUNT(*) FROM stress_tags) AS tag_definitions',
            );
        } catch (Throwable) {
            return $this->emptyDatasetStats($dbSizeBytes);
        }

        if ($row === null) {
            return $this->emptyDatasetStats($dbSizeBytes);
        }

        $shipmentsTotal = (int) ($row->shipments_total ?? 0);
        $shipmentsTrashed = (int) ($row->shipments_trashed ?? 0);
        $shipmentsActive = max(0, $shipmentsTotal - $shipmentsTrashed);
        $legs = (int) ($row->legs ?? 0);
        $tagAssignments = (int) ($row->tag_assignments ?? 0);
        $customsDeclarations = (int) ($row->customs_declarations ?? 0);
        $auditNotes = (int) ($row->audit_notes ?? 0);
        $organizations = (int) ($row->organizations ?? 0);
        $warehouses = (int) ($row->warehouses ?? 0);
        $carriers = (int) ($row->carriers ?? 0);
        $regions = (int) ($row->regions ?? 0);
        $tagDefinitions = (int) ($row->tag_definitions ?? 0);

        $totalRows = $shipmentsTotal
            + $legs
            + $tagAssignments
            + $customsDeclarations
            + $auditNotes
            + $organizations
            + $warehouses
            + $carriers
            + $regions
            + $tagDefinitions;

        return [
            'ready' => true,
            'seeded' => $shipmentsTotal > 0,
            'connection' => 'stress',
            'total_rows' => $totalRows,
            'shipments_total' => $shipmentsTotal,
            'shipments_active' => $shipmentsActive,
            'shipments_trashed' => $shipmentsTrashed,
            'legs' => $legs,
            'tag_assignments' => $tagAssignments,
            'customs_declarations' => $customsDeclarations,
            'audit_notes' => $auditNotes,
            'organizations' => $organizations,
            'warehouses' => $warehouses,
            'carriers' => $carriers,
            'regions' => $regions,
            'tag_definitions' => $tagDefinitions,
            'db_size_bytes' => $dbSizeBytes,
        ];
    }

    /**
     * @return array{
     *     ready: false,
     *     seeded: false,
     *     connection: 'stress',
     *     total_rows: 0,
     *     shipments_total: 0,
     *     shipments_active: 0,
     *     shipments_trashed: 0,
     *     legs: 0,
     *     tag_assignments: 0,
     *     customs_declarations: 0,
     *     audit_notes: 0,
     *     organizations: 0,
     *     warehouses: 0,
     *     carriers: 0,
     *     regions: 0,
     *     tag_definitions: 0,
     *     db_size_bytes: int|null,
     * }
     */
    private function emptyDatasetStats(?int $dbSizeBytes): array
    {
        return [
            'ready' => false,
            'seeded' => false,
            'connection' => 'stress',
            'total_rows' => 0,
            'shipments_total' => 0,
            'shipments_active' => 0,
            'shipments_trashed' => 0,
            'legs' => 0,
            'tag_assignments' => 0,
            'customs_declarations' => 0,
            'audit_notes' => 0,
            'organizations' => 0,
            'warehouses' => 0,
            'carriers' => 0,
            'regions' => 0,
            'tag_definitions' => 0,
            'db_size_bytes' => $dbSizeBytes,
        ];
    }
}
