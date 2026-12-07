<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Stress\StressShipment;
use App\Tables\StressShipmentsTable;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Tabula\Components\ExpandableRow;
use Tabula\Enums\CountStrategy;
use Tabula\Enums\PaginationMode;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\Sorting\SortClause;
use Throwable;

/**
 * Serves the 1M+ Row Stress Test showcase page, runtime mode persistence, and live SQL benchmark suite.
 */
final class DemoStressTestController extends Controller
{
    public const string SEED_COMMAND = 'php artisan demo:seed-stress --rows=1050000';

    public function index(Request $request, StressShipmentsTable $table): Response
    {
        $datasetStats = $this->collectDatasetStats();

        return Inertia::render('Demo/StressTest', [
            'stressTable' => $datasetStats['ready'] ? $table->toInertiaProp($request) : null,
            'datasetStats' => $datasetStats,
            'stressConfig' => $table->showcaseOptions($request),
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
            return response()->json([
                'message' => 'Stress dataset is not seeded yet. Run the seeder command before running benchmarks.',
                'seed_command' => self::SEED_COMMAND,
            ], 422);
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
