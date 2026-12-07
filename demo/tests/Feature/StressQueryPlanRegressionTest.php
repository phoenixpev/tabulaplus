<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Stress\StressShipment;
use App\Models\User;
use App\Services\StressTelemetryService;
use App\Tables\StressShipmentsTable;
use App\Tables\StressWideMatrixTable;
use Database\Seeders\DemoShowcaseSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use ReflectionMethod;
use Tabula\Enums\CountStrategy;
use Tabula\Enums\PaginationMode;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Sorting\SortClause;
use Tabula\Testing\InteractsWithTables;
use Tests\TestCase;

class StressQueryPlanRegressionTest extends TestCase
{
    use InteractsWithTables;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->withoutMiddleware(ThrottleRequests::class);

        TableQueryEngine::clearNullableColumnCache();
        config(['database.connections.stress.database' => ':memory:']);
        DB::purge('stress');
    }

    protected function tearDown(): void
    {
        Model::preventLazyLoading(false);
        TableQueryEngine::clearNullableColumnCache();
        DB::connection('stress')->disableQueryLog();
        DB::connection('stress')->flushQueryLog();

        parent::tearDown();
    }

    public function test_constant_query_count_between_per_page_15_and_50_with_zero_n_plus_one(): void
    {
        $this->seedStressRows(600);
        Model::preventLazyLoading(true);

        $telemetry = app(StressTelemetryService::class);
        $shipmentsTable = app(StressShipmentsTable::class);
        $wideMatrixTable = app(StressWideMatrixTable::class);

        // Warm up TableQueryEngine's nullable-column schema cache before counting queries.
        $this->getJson('/demo/stress-test/shipments?stress[per_page]=15')->assertOk();
        $this->getJson('/demo/stress-test/wide-matrix?stress_wide[per_page]=15')->assertOk();

        $shipments15 = $telemetry->profileTable(
            table: $shipmentsTable,
            state: new TableQueryState(perPage: 15, sort: [new SortClause('id', 'desc')]),
            request: Request::create('/demo/stress-test/shipments', 'GET'),
        );
        $shipments50 = $telemetry->profileTable(
            table: $shipmentsTable,
            state: new TableQueryState(perPage: 50, sort: [new SortClause('id', 'desc')]),
            request: Request::create('/demo/stress-test/shipments', 'GET'),
        );

        $this->assertCount(15, $shipments15['payload']['data']);
        $this->assertCount(50, $shipments50['payload']['data']);
        $this->assertSame(
            $shipments15['telemetry']['query_count'],
            $shipments50['telemetry']['query_count'],
            'Expected constant query count on StressShipmentsTable between per_page=15 and per_page=50.',
        );

        $wide15 = $telemetry->profileTable(
            table: $wideMatrixTable,
            state: new TableQueryState(perPage: 15, sort: [new SortClause('id', 'desc')]),
            request: Request::create('/demo/stress-test/wide-matrix', 'GET'),
        );
        $wide50 = $telemetry->profileTable(
            table: $wideMatrixTable,
            state: new TableQueryState(perPage: 50, sort: [new SortClause('id', 'desc')]),
            request: Request::create('/demo/stress-test/wide-matrix', 'GET'),
        );

        $this->assertCount(15, $wide15['payload']['data']);
        $this->assertCount(50, $wide50['payload']['data']);
        $this->assertSame(
            $wide15['telemetry']['query_count'],
            $wide50['telemetry']['query_count'],
            'Expected constant query count on StressWideMatrixTable between per_page=15 and per_page=50.',
        );
    }

    public function test_telemetry_service_explain_plans_percentiles_safety_and_single_listener_guard(): void
    {
        $this->seedStressRows(600);

        $telemetry = app(StressTelemetryService::class);
        $table = app(StressShipmentsTable::class);
        $cursorConfig = $table->resolveConfig()
            ->paginationMode(PaginationMode::Cursor)
            ->countStrategy(CountStrategy::Capped, cap: 50000, cacheTtl: 60);
        $request = Request::create('/demo/stress-test/shipments', 'GET');

        // Warm up schema introspection cache.
        $telemetry->profileTable(
            table: $table,
            state: new TableQueryState(perPage: 25, sort: [new SortClause('id', 'desc')]),
            request: $request,
            config: $cursorConfig,
        );

        $indexedCases = [
            'cursor_page_1' => new TableQueryState(perPage: 25, sort: [new SortClause('id', 'desc')]),
            'sort_dispatched_desc' => new TableQueryState(perPage: 25, sort: [new SortClause('dispatched_at', 'desc')]),
            'sort_reference_asc' => new TableQueryState(perPage: 25, sort: [new SortClause('reference_code', 'asc')]),
            'multi_relation_fanout' => new TableQueryState(
                perPage: 25,
                sort: [new SortClause('id', 'desc')],
                filters: [
                    'status' => 'in_transit',
                    'priority' => 'critical',
                    'tags' => ['cold-chain'],
                    'risk_score' => ['min' => 70],
                ],
            ),
        ];

        foreach ($indexedCases as $name => $state) {
            $run = $telemetry->profileTable($table, $state, $request, $cursorConfig);
            $t = $run['telemetry'];

            $this->assertContains(
                $t['worst_plan'],
                [StressTelemetryService::PLAN_INDEX_SEEK, StressTelemetryService::PLAN_COVERING_INDEX],
                "Expected indexed plan for [{$name}], got [{$t['worst_plan']}].",
            );
            $this->assertContains(
                $t['primary_plan'],
                [StressTelemetryService::PLAN_INDEX_SEEK, StressTelemetryService::PLAN_COVERING_INDEX],
            );
            $this->assertGreaterThan(0.0, $t['memory_peak_mb']);
            $this->assertArrayHasKey('validate_ms', $t['waterfall']);
            $this->assertArrayHasKey('query_ms', $t['waterfall']);
            $this->assertArrayHasKey('count_ms', $t['waterfall']);
            $this->assertArrayHasKey('hydrate_ms', $t['waterfall']);
            $this->assertArrayHasKey('serialize_ms', $t['waterfall']);
            $this->assertArrayHasKey('total_ms', $t['waterfall']);
        }

        // Prefix search uses stress_shipments_ref_nocase_idx without falling back to FULL_SCAN.
        $prefixRun = $telemetry->profileTable(
            $table,
            new TableQueryState(perPage: 25, sort: [new SortClause('id', 'desc')], search: 'SHP-0001'),
            $request,
            $cursorConfig,
        );
        $this->assertNotSame(StressTelemetryService::PLAN_FULL_SCAN, $prefixRun['telemetry']['worst_plan']);
        $primaryPrefixQueries = array_values(array_filter(
            $prefixRun['telemetry']['queries'],
            static fn (array $q): bool => $q['plan_scope'] === 'primary',
        ));
        $this->assertNotEmpty($primaryPrefixQueries);
        $this->assertTrue($primaryPrefixQueries[0]['uses_index']);
        $this->assertStringContainsString("ESCAPE '!'", $primaryPrefixQueries[0]['sql']);
        $this->assertStringContainsString('stress_shipments_ref_nocase_idx', implode("\n", $primaryPrefixQueries[0]['plan_lines']));

        // Prefix search escapes !, %, _ via ESCAPE '!' on both StressShipmentsTable and StressWideMatrixTable.
        $wildcardShipments = $this->table(StressShipmentsTable::class)
            ->search('SHP-0001%')
            ->perPage(25)
            ->get()
            ->assertOk();
        $this->assertCount(0, $wildcardShipments->rows());

        $widePrefixRun = $telemetry->profileTable(
            app(StressWideMatrixTable::class),
            new TableQueryState(perPage: 20, sort: [new SortClause('id', 'desc')], search: 'SHP-0001'),
            Request::create('/demo/stress-test/wide-matrix', 'GET'),
        );
        $primaryWidePrefix = array_values(array_filter(
            $widePrefixRun['telemetry']['queries'],
            static fn (array $q): bool => $q['plan_scope'] === 'primary',
        ));
        $this->assertNotEmpty($primaryWidePrefix);
        $this->assertTrue($primaryWidePrefix[0]['uses_index']);
        $this->assertStringContainsString("ESCAPE '!'", $primaryWidePrefix[0]['sql']);
        $this->assertStringContainsString('stress_shipments_ref_nocase_idx', implode("\n", $primaryWidePrefix[0]['plan_lines']));

        $wildcardWide = $this->table(StressWideMatrixTable::class)
            ->search('SHP_0001')
            ->perPage(20)
            ->get()
            ->assertOk();
        $this->assertCount(0, $wildcardWide->rows());

        // Repeated profileCallable invocations keep exact query count = 1 (no listener leak) & truncate bindings safely.
        $longBinding = str_repeat('z', 200);
        for ($i = 0; $i < 3; $i++) {
            $callProfile = $telemetry->profileCallable(
                static fn () => DB::connection('stress')->select(
                    'SELECT id FROM stress_shipments WHERE reference_code = ? AND deleted_at IS NULL',
                    [$longBinding],
                ),
            );
            $this->assertSame(1, $callProfile['telemetry']['query_count']);
            $this->assertSame(120, mb_strlen((string) $callProfile['telemetry']['queries'][0]['bindings'][0]));
            $this->assertStringEndsWith('...', (string) $callProfile['telemetry']['queries'][0]['bindings'][0]);
        }

        // Direct SQLite plan classifier coverage across all 4 badges + tabula_count_cap coroutine handling.
        $this->assertSame(
            StressTelemetryService::PLAN_COVERING_INDEX,
            $telemetry->classifySqlitePlan([
                'CO-ROUTINE tabula_count_cap',
                'SEARCH stress_shipments USING COVERING INDEX stress_shipments_deleted_id_idx (deleted_at=?)',
                'SCAN tabula_count_cap',
            ])['plan_badge'],
        );
        $this->assertSame(
            StressTelemetryService::PLAN_INDEX_SEEK,
            $telemetry->classifySqlitePlan([
                'SEARCH stress_shipments USING INDEX stress_shipments_deleted_id_idx (deleted_at=?)',
            ])['plan_badge'],
        );
        $this->assertSame(
            StressTelemetryService::PLAN_TEMP_BTREE,
            $telemetry->classifySqlitePlan([
                'SEARCH stress_shipments USING INDEX stress_shipments_ref_nocase_idx (deleted_at=? AND reference_code>? AND reference_code<?)',
                'USE TEMP B-TREE FOR ORDER BY',
            ])['plan_badge'],
        );
        $this->assertSame(
            StressTelemetryService::PLAN_FULL_SCAN,
            $telemetry->classifySqlitePlan([
                'SCAN stress_shipments',
            ])['plan_badge'],
        );

        // Read-only EXPLAIN guard skips non-SELECT / stacked statements while supporting WITH CTEs.
        $cteProfile = $telemetry->profileCallable(
            static fn () => DB::connection('stress')->select(
                'WITH recent AS (SELECT id FROM stress_shipments WHERE deleted_at IS NULL ORDER BY id DESC LIMIT 5) SELECT * FROM recent',
            ),
        );
        $this->assertSame(1, $cteProfile['telemetry']['query_count']);
        $this->assertNotSame(['[non-SELECT or unsafe statement skipped]'], $cteProfile['telemetry']['queries'][0]['plan_lines']);

        $writeProfile = $telemetry->profileCallable(
            static fn () => DB::connection('stress')->statement(
                'UPDATE stress_shipments SET risk_score = risk_score WHERE id = -1',
            ),
        );
        $this->assertSame(1, $writeProfile['telemetry']['query_count']);
        $this->assertSame(['[non-SELECT or unsafe statement skipped]'], $writeProfile['telemetry']['queries'][0]['plan_lines']);

        // SQLite/PostgreSQL literal stripping must NOT treat \' inside '...' as an escaped quote.
        $escapeQuoteQueryProfile = $telemetry->profileCallable(
            static fn () => DB::connection('stress')->select(
                "SELECT 1 AS hit WHERE 'a' LIKE ? ESCAPE '\\' AND EXISTS (SELECT 1 FROM stress_shipments WHERE status = 'in_transit' AND deleted_at IS NULL)",
                ['a'],
            ),
        );
        $this->assertSame(1, $escapeQuoteQueryProfile['telemetry']['query_count']);
        $this->assertSame('primary', $escapeQuoteQueryProfile['telemetry']['queries'][0]['plan_scope']);
        $this->assertNotSame(['[non-SELECT or unsafe statement skipped]'], $escapeQuoteQueryProfile['telemetry']['queries'][0]['plan_lines']);

        $stripMethod = new ReflectionMethod(StressTelemetryService::class, 'stripLiteralsAndComments');
        $safeSelectMethod = new ReflectionMethod(StressTelemetryService::class, 'extractSafeReadOnlySelect');

        $sqliteStripped = $stripMethod->invoke(
            $telemetry,
            "where reference_code LIKE ? ESCAPE '\\' and status = 'in_transit'",
            false,
            false,
            'sqlite',
        );
        $this->assertSame("where reference_code LIKE ? ESCAPE '' and status = ''", $sqliteStripped);

        $this->assertNull($safeSelectMethod->invoke($telemetry, "SELECT '\\'; DELETE FROM stress_shipments; --", false, 'sqlite'));
        $this->assertNull($safeSelectMethod->invoke($telemetry, "SELECT '\\'; DELETE FROM stress_shipments; --", false, 'pgsql'));
        $this->assertNull($safeSelectMethod->invoke($telemetry, "SELECT E'\\''; DELETE FROM stress_shipments; --", false, 'pgsql'));
        $this->assertNull($safeSelectMethod->invoke($telemetry, "SELECT '\\'; DELETE FROM stress_shipments; --", true, 'mysql'));
        $this->assertNull($safeSelectMethod->invoke($telemetry, 'SELECT "\\""; DELETE FROM stress_shipments; --', true, 'mysql'));

        // Percentiles check with linear interpolation.
        $stats = $telemetry->percentiles([10, 20, 30, 40, 50]);
        $this->assertSame(30.0, $stats['p50']);
        $this->assertSame(46.0, $stats['p90']);
        $this->assertSame(10.0, $stats['min']);
        $this->assertSame(50.0, $stats['max']);
    }

    public function test_adversarial_and_skew_seeding_are_idempotent_and_render_cleanly(): void
    {
        $this->seedStressRows(120);

        // Run --adversarial independently when target rows already exist (even with --rows=0).
        $exit1 = Artisan::call('demo:seed-stress', [
            '--adversarial' => true,
            '--rows' => 0,
        ]);
        $this->assertSame(0, $exit1);
        $this->assertSame(132, StressShipment::withTrashed()->count());

        // Second invocation is idempotent (no duplicate SHP-ADV-* rows).
        $exit2 = Artisan::call('demo:seed-stress', [
            '--adversarial' => true,
            '--rows' => 0,
        ]);
        $this->assertSame(0, $exit2);
        $this->assertSame(132, StressShipment::withTrashed()->count());

        $adv1 = StressShipment::query()->with('auditNotes')->where('reference_code', 'SHP-ADV-0001')->firstOrFail();
        $this->assertGreaterThanOrEqual(5000, strlen((string) ($adv1->metadata['long_payload_url'] ?? '')));
        $this->assertSame(5000, strlen((string) $adv1->auditNotes->first()?->body));

        $adv2 = StressShipment::query()->with('tags')->where('reference_code', 'SHP-ADV-0002')->firstOrFail();
        $this->assertCount(24, $adv2->tags);

        $adv3 = StressShipment::query()->where('reference_code', 'SHP-ADV-0003')->firstOrFail();
        $this->assertNull($adv3->dispatched_at);
        $this->assertNull($adv3->eta_at);
        $this->assertNull($adv3->delivered_at);

        $adv4 = StressShipment::query()->with('auditNotes')->where('reference_code', 'SHP-ADV-0004')->firstOrFail();
        $this->assertStringContainsString('👨‍👩‍👧‍👦', (string) $adv4->auditNotes->first()?->body);

        $adv5 = StressShipment::query()->where('reference_code', 'SHP-ADV-0005')->firstOrFail();
        $this->assertSame(0, $adv5->declared_value_cents);
        $this->assertSame(0, $adv5->risk_score);

        $adv6 = StressShipment::query()->where('reference_code', 'SHP-ADV-0006')->firstOrFail();
        $this->assertSame(9999999999, $adv6->declared_value_cents);
        $this->assertSame(100, $adv6->risk_score);
        $this->assertSame(0, $adv6->weight_grams);

        $adv7 = StressShipment::query()->with('customsDeclaration')->where('reference_code', 'SHP-ADV-0007')->firstOrFail();
        $this->assertNull($adv7->customsDeclaration);

        $adv8 = StressShipment::withTrashed()->where('reference_code', 'SHP-ADV-0008')->firstOrFail();
        $this->assertTrue($adv8->trashed());

        $adv9 = StressShipment::query()->where('reference_code', 'SHP-ADV-0009')->firstOrFail();
        $this->assertSame('2026-03-29 01:30:00', $adv9->dispatched_at?->format('Y-m-d H:i:s'));

        $adv10 = StressShipment::query()->where('reference_code', 'SHP-ADV-0010')->firstOrFail();
        $this->assertSame('2024-02-29 23:59:59', $adv10->dispatched_at?->format('Y-m-d H:i:s'));

        // Both StressShipmentsTable and StressWideMatrixTable render all adversarial fixtures (including soft-deleted via trashed=with) cleanly.
        $shipmentsRes = $this->table(StressShipmentsTable::class)
            ->search('SHP-ADV-')
            ->filter('trashed', 'with')
            ->perPage(25)
            ->get()
            ->assertOk();
        $this->assertCount(12, $shipmentsRes->rows());

        $wideRes = $this->table(StressWideMatrixTable::class)
            ->search('SHP-ADV-')
            ->filter('trashed', 'with')
            ->perPage(25)
            ->get()
            ->assertOk();
        $this->assertCount(12, $wideRes->rows());

        // --skew mode concentrates ~80% in org #1 & status 'in_transit' and ~0.01% in 'exception'.
        $skewExit = Artisan::call('demo:seed-stress', [
            '--rows' => 10000,
            '--fresh' => true,
            '--chunk' => 5000,
            '--skew' => true,
        ]);
        $this->assertSame(0, $skewExit);
        $this->assertSame(8000, StressShipment::withTrashed()->where('organization_id', 1)->count());
        $this->assertSame(7999, StressShipment::withTrashed()->where('status', 'in_transit')->count());
        $this->assertSame(1, StressShipment::withTrashed()->where('status', 'exception')->count());
    }

    public function test_cli_stress_benchmark_outputs_valid_json_with_all_nine_scenarios(): void
    {
        $this->seedStressRows(600);

        $exitCode = Artisan::call('demo:stress-benchmark', [
            '--iterations' => 1,
            '--format' => 'json',
            '--export-rows' => 50,
        ]);

        $this->assertSame(0, $exitCode);
        $output = Artisan::output();

        /** @var array<string, mixed>|null $decoded */
        $decoded = json_decode($output, true);
        $this->assertIsArray($decoded);
        $this->assertTrue($decoded['ok']);
        $this->assertSame('stress', $decoded['connection']);
        $this->assertSame(600, $decoded['shipments_count']);
        $this->assertSame(1, $decoded['iterations']);
        $this->assertSame(50, $decoded['export_rows']);
        $this->assertTrue($decoded['all_sla_passed']);

        /** @var list<array<string, mixed>> $scenarios */
        $scenarios = $decoded['scenarios'];
        $this->assertCount(9, $scenarios);

        $expectedKeys = [
            'cursor_page_1',
            'cursor_deep_seek',
            'prefix_search',
            'multi_relation_fanout',
            'sort_dispatched_desc',
            'sort_reference_asc',
            'offset_capped_vs_exact',
            'wide_50_col_matrix',
            'streaming_csv_export_ram',
        ];
        $this->assertSame($expectedKeys, array_column($scenarios, 'key'));

        foreach ($scenarios as $scenario) {
            $this->assertArrayHasKey('p50', $scenario);
            $this->assertArrayHasKey('p90', $scenario);
            $this->assertArrayHasKey('p95', $scenario);
            $this->assertArrayHasKey('p99', $scenario);
            $this->assertArrayHasKey('min', $scenario);
            $this->assertArrayHasKey('max', $scenario);
            $this->assertArrayHasKey('queries', $scenario);
            $this->assertArrayHasKey('plan_badge', $scenario);
            $this->assertArrayHasKey('peak_ram_mb', $scenario);
            $this->assertArrayHasKey('ram_delta_mb', $scenario);
            $this->assertArrayHasKey('sla_budget_ms', $scenario);
            $this->assertTrue($scenario['sla_passed'], "Expected scenario [{$scenario['key']}] SLA to pass.");
            $this->assertLessThan(128.0, $scenario['peak_ram_mb']);
        }

        // Verify markdown and table formats exit 0 as well.
        $this->assertSame(0, Artisan::call('demo:stress-benchmark', [
            '--iterations' => 1,
            '--format' => 'markdown',
            '--export-rows' => 25,
        ]));
        $this->assertStringContainsString('| Scenario |', Artisan::output());

        $this->assertSame(0, Artisan::call('demo:stress-benchmark', [
            '--iterations' => 1,
            '--format' => 'table',
            '--export-rows' => 25,
        ]));
    }

    public function test_wide_matrix_table_exposes_50_columns_pinning_scroll_options_and_deferred_prop(): void
    {
        $this->seedStressRows(120);
        Artisan::call('demo:seed-stress', ['--adversarial' => true, '--rows' => 0]);
        Model::preventLazyLoading(true);

        $response = $this->getJson('/demo/stress-test/wide-matrix')->assertOk();

        $schema = $response->json('schema');
        $this->assertSame('stress_wide_matrix', $schema['name']);
        $this->assertSame('stress_wide', $schema['url_param_prefix']);
        $this->assertSame('wideMatrixTable', $schema['inertia_prop']);
        $this->assertSame('cursor', $schema['pagination_mode']);
        $this->assertTrue($schema['top_scrollbar']);
        $this->assertSame('520px', $schema['max_height']);
        $this->assertSame([15, 20, 25, 50], $schema['per_page_options']);
        $this->assertSame(20, $schema['default_per_page']);
        $this->assertTrue($schema['capabilities']['column_pinning']);
        $this->assertTrue($schema['capabilities']['column_ordering']);
        $this->assertTrue($schema['capabilities']['column_visibility']);
        $this->assertTrue($schema['capabilities']['column_resizing']);

        $columns = $schema['columns'];
        $this->assertCount(50, $columns);

        $pinnableCount = count(array_filter($columns, static fn (array $col): bool => (bool) ($col['pinnable'] ?? false)));
        $this->assertGreaterThanOrEqual(12, $pinnableCount);

        $leftPinned = array_values(array_map(
            static fn (array $col): string => (string) $col['key'],
            array_filter($columns, static fn (array $col): bool => ($col['default_pin'] ?? null) === 'left'),
        ));
        $rightPinned = array_values(array_map(
            static fn (array $col): string => (string) $col['key'],
            array_filter($columns, static fn (array $col): bool => ($col['default_pin'] ?? null) === 'right'),
        ));
        $this->assertSame(['reference_code', 'organization_name'], $leftPinned);
        $this->assertSame(['declared_value_cents', 'status'], $rightPinned);

        $tagsColumn = collect($columns)->firstWhere('key', 'tags');
        $this->assertIsArray($tagsColumn);
        $this->assertSame('tabula:select', $tagsColumn['component']['name']);
        $this->assertTrue($tagsColumn['component']['props']['multiple']);
        $this->assertSame(2, $tagsColumn['component']['props']['max_visible_tags']);

        $this->assertCount(20, $response->json('data'));

        // Explicit per_page=20 works via both prefixed TanStack Query params and unprefixed query params.
        $this->getJson('/demo/stress-test/wide-matrix?stress_wide[per_page]=20')
            ->assertOk()
            ->assertJsonCount(20, 'data');
        $this->getJson('/demo/stress-test/wide-matrix?per_page=20')
            ->assertOk()
            ->assertJsonCount(20, 'data');
        $this->getJson('/demo/stress-test/wide-matrix?stress_wide[per_page]=99')
            ->assertUnprocessable();

        // Verify inline SelectCell sync on tags persists pivot with assigned_by when acting as Manager.
        $this->seed(DemoShowcaseSeeder::class);
        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();
        $this->actingAs($manager);

        $targetShipment = StressShipment::query()->where('reference_code', 'SHP-ADV-0005')->firstOrFail();
        $this->table(StressWideMatrixTable::class)
            ->interact($targetShipment, 'tags', 'update', ['value' => ['cold-chain', 'vip-sla']])
            ->assertOk();

        $this->assertSame(['cold-chain', 'vip-sla'], $targetShipment->fresh(['tags'])->tags->pluck('slug')->sort()->values()->all());

        // Deferred Inertia prop check on GET /demo/stress-test
        $this->get('/demo/stress-test')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->loadDeferredProps(fn (Assert $reload) => $reload
                    ->where('wideMatrixTable.schema.name', 'stress_wide_matrix')
                    ->has('wideMatrixTable.schema.columns', 50)
                    ->has('wideMatrixTable.data', 20)
                )
            );
    }

    public function test_explain_stream_mutations_and_chaos_burst_endpoints_fulfill_contract(): void
    {
        // Unseeded returns 422 with seed_command.
        $this->postJson('/demo/stress-test/explain', [])
            ->assertUnprocessable()
            ->assertJsonPath('ok', false)
            ->assertJsonPath('seed_command', 'php artisan demo:seed-stress --rows=1050000');

        $this->postJson('/demo/stress-test/stream-mutations', ['action' => 'insert', 'count' => 1])
            ->assertUnprocessable()
            ->assertJsonPath('ok', false);

        $this->postJson('/demo/stress-test/chaos/burst', ['preset' => 'cursor', 'iterations' => 3])
            ->assertUnprocessable()
            ->assertJsonPath('ok', false);

        $this->seedStressRows(600);

        // POST /demo/stress-test/explain for shipments & wide
        $explainShipments = $this->postJson('/demo/stress-test/explain', [
            'table' => 'shipments',
            'pagination_mode' => 'cursor',
            'count_strategy' => 'capped',
            'sort' => 'dispatched_at',
            'direction' => 'desc',
        ])->assertOk();

        $explainShipments->assertJsonPath('ok', true)
            ->assertJsonPath('table', 'shipments')
            ->assertJsonPath('row_count', 25)
            ->assertJsonStructure([
                'ok',
                'table',
                'telemetry' => [
                    'wall_ms',
                    'sql_total_ms',
                    'query_count',
                    'memory_peak_mb',
                    'worst_plan',
                    'primary_plan',
                    'waterfall' => ['validate_ms', 'query_ms', 'count_ms', 'hydrate_ms', 'serialize_ms', 'total_ms'],
                    'queries' => [
                        '*' => ['sql', 'bindings', 'time_ms', 'plan_badge', 'plan_lines', 'plan_scope', 'uses_index'],
                    ],
                ],
                'meta',
                'row_count',
            ]);

        $this->postJson('/demo/stress-test/explain', [
            'table' => 'wide',
            'per_page' => 20,
        ])->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('table', 'wide')
            ->assertJsonPath('row_count', 20);

        // Invalid sort, tab, filter, or per_page rejected with 422.
        $this->postJson('/demo/stress-test/explain', [
            'table' => 'shipments',
            'sort' => 'nonexistent_column',
        ])->assertUnprocessable();

        $this->postJson('/demo/stress-test/explain', [
            'table' => 'shipments',
            'per_page' => 20,
        ])->assertUnprocessable();

        $this->postJson('/demo/stress-test/explain', [
            'table' => 'wide',
            'per_page' => 99,
        ])->assertUnprocessable();

        $this->postJson('/demo/stress-test/explain', [
            'table' => 'wide',
            'tab' => 'unknown_tab',
        ])->assertUnprocessable();

        $this->postJson('/demo/stress-test/stream-mutations', [
            'action' => 'insert',
            'count' => 6,
        ])->assertUnprocessable();

        $this->postJson('/demo/stress-test/chaos/burst', [
            'preset' => 'unknown_preset',
            'iterations' => 3,
        ])->assertUnprocessable();

        // POST /demo/stress-test/stream-mutations insert + cursor stability vs offset drift + cleanup
        $cursorPage1 = $this->getJson('/demo/stress-test/shipments?pagination_mode=cursor&stress[per_page]=15')->assertOk();
        $offsetPage1 = $this->getJson('/demo/stress-test/shipments?pagination_mode=offset&stress[per_page]=15&stress[page]=1')->assertOk();
        $cursorPage1Ids = array_map(static fn (array $r): int => (int) $r['cells']['id'], $cursorPage1->json('data'));
        $offsetPage1Ids = array_map(static fn (array $r): int => (int) $r['cells']['id'], $offsetPage1->json('data'));
        $nextCursor = (string) $cursorPage1->json('meta.next_cursor');

        $insertRes = $this->postJson('/demo/stress-test/stream-mutations', [
            'action' => 'insert',
            'count' => 2,
        ])->assertOk();

        $insertRes->assertJsonPath('ok', true)
            ->assertJsonPath('action', 'insert')
            ->assertJsonPath('inserted_count', 2)
            ->assertJsonPath('deleted_count', 0)
            ->assertJsonPath('active_drift_count', 2);

        foreach ($insertRes->json('inserted_references') as $ref) {
            $this->assertStringStartsWith('SHP-DRIFT-', (string) $ref);
        }

        // Offset page 2 drifts and duplicates 2 rows from page 1; Cursor page 2 stays duplicate-free.
        $offsetPage2 = $this->getJson('/demo/stress-test/shipments?pagination_mode=offset&stress[per_page]=15&stress[page]=2')->assertOk();
        $offsetPage2Ids = array_map(static fn (array $r): int => (int) $r['cells']['id'], $offsetPage2->json('data'));
        $this->assertCount(2, array_intersect($offsetPage1Ids, $offsetPage2Ids));

        $cursorPage2 = $this->getJson('/demo/stress-test/shipments?'.http_build_query([
            'pagination_mode' => 'cursor',
            'stress' => ['per_page' => 15, 'cursor' => $nextCursor],
        ]))->assertOk();
        $cursorPage2Ids = array_map(static fn (array $r): int => (int) $r['cells']['id'], $cursorPage2->json('data'));
        $this->assertSame([], array_intersect($cursorPage1Ids, $cursorPage2Ids));

        $cleanupRes = $this->postJson('/demo/stress-test/stream-mutations', [
            'action' => 'cleanup',
        ])->assertOk();
        $cleanupRes->assertJsonPath('ok', true)
            ->assertJsonPath('action', 'cleanup')
            ->assertJsonPath('deleted_count', 2)
            ->assertJsonPath('active_drift_count', 0);

        // POST /demo/stress-test/chaos/burst across presets
        foreach (['cursor', 'fanout', 'search', 'offset_exact', 'wide'] as $preset) {
            $burstRes = $this->postJson('/demo/stress-test/chaos/burst', [
                'preset' => $preset,
                'iterations' => 3,
            ])->assertOk();

            $burstRes->assertJsonPath('ok', true)
                ->assertJsonPath('preset', $preset)
                ->assertJsonPath('iterations', 3)
                ->assertJsonPath('sla_passed', true)
                ->assertJsonStructure([
                    'ok',
                    'preset',
                    'iterations',
                    'percentiles' => ['p50', 'p90', 'p95', 'p99', 'min', 'max'],
                    'samples',
                    'runs' => [
                        '*' => ['iteration', 'wall_ms', 'sql_total_ms', 'query_count', 'worst_plan'],
                    ],
                    'sla_budget_ms',
                    'sla_passed',
                    'worst_plan',
                    'memory_peak_mb',
                ]);
            $this->assertCount(3, $burstRes->json('samples'));
            $this->assertGreaterThan(0.0, (float) $burstRes->json('memory_peak_mb'));
        }
    }

    public function test_explain_accepts_serialized_ten_key_filters_and_active_fanout_while_enforcing_active_limit(): void
    {
        $this->seedStressRows(600);

        /** @var array<string, mixed> $shipmentsStateFilters */
        $shipmentsStateFilters = $this->getJson('/demo/stress-test/shipments')
            ->assertOk()
            ->json('state.filters');
        $this->assertCount(10, $shipmentsStateFilters);

        /** @var array<string, mixed> $wideStateFilters */
        $wideStateFilters = $this->getJson('/demo/stress-test/wide-matrix')
            ->assertOk()
            ->json('state.filters');
        $this->assertCount(10, $wideStateFilters);

        // Initial 10-key state.filters (including null / [] / empty range objects) succeeds for both tables.
        $shipmentsInitialWithEmptyRange = $shipmentsStateFilters;
        $shipmentsInitialWithEmptyRange['risk_score'] = ['min' => null, 'max' => null];
        $shipmentsInitialWithEmptyRange['trashed'] = '';

        $this->postJson('/demo/stress-test/explain', [
            'table' => 'shipments',
            'pagination_mode' => 'cursor',
            'count_strategy' => 'capped',
            'filters' => $shipmentsInitialWithEmptyRange,
        ])->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('table', 'shipments')
            ->assertJsonPath('row_count', 25);

        $this->postJson('/demo/stress-test/explain', [
            'table' => 'wide',
            'pagination_mode' => 'cursor',
            'count_strategy' => 'capped',
            'per_page' => 20,
            'filters' => $wideStateFilters,
        ])->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('table', 'wide')
            ->assertJsonPath('row_count', 20);

        // 5-relation fan-out filters (both standalone and merged into 10-key state.filters).
        $fanoutFilters = [
            'status' => 'in_transit',
            'priority' => 'critical',
            'tags' => ['cold-chain'],
            'risk_score' => ['min' => 70],
        ];
        $expectedFanoutCount = StressShipment::query()
            ->where('status', 'in_transit')
            ->where('priority', 'critical')
            ->where('risk_score', '>=', 70)
            ->whereHas('tags', static fn ($q) => $q->whereIn('stress_tags.slug', ['cold-chain']))
            ->count();

        $mergedFanoutFilters = array_merge($shipmentsStateFilters, $fanoutFilters);
        $this->assertCount(10, $mergedFanoutFilters);

        $fanoutRes = $this->postJson('/demo/stress-test/explain', [
            'table' => 'shipments',
            'pagination_mode' => 'cursor',
            'count_strategy' => 'capped',
            'filters' => $mergedFanoutFilters,
        ])->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('row_count', min(25, $expectedFanoutCount));

        $this->assertNotSame(
            StressTelemetryService::PLAN_FULL_SCAN,
            $fanoutRes->json('telemetry.worst_plan'),
        );

        // Falsy active filter values (false, 0) must not be stripped as empty.
        $expectedUninsuredCount = StressShipment::query()
            ->where('is_insured', false)
            ->where('risk_score', '>=', 0)
            ->count();
        $this->assertGreaterThan(0, $expectedUninsuredCount);

        $falsyFilters = $shipmentsStateFilters;
        $falsyFilters['is_insured'] = false;
        $falsyFilters['risk_score'] = ['min' => 0];

        $this->postJson('/demo/stress-test/explain', [
            'table' => 'shipments',
            'pagination_mode' => 'cursor',
            'count_strategy' => 'capped',
            'filters' => $falsyFilters,
        ])->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('row_count', min(25, $expectedUninsuredCount));

        // Exceeding 8 active filters (> maxFilterCount(8)) must still fail with 422.
        $nineActiveFilters = [
            'status' => 'in_transit',
            'priority' => 'critical',
            'service_tier' => 'cold_chain',
            'organization_id' => 1,
            'warehouse_id' => 1,
            'carrier_id' => 1,
            'tags' => ['cold-chain'],
            'risk_score' => ['min' => 10],
            'is_insured' => true,
        ];

        $this->postJson('/demo/stress-test/explain', [
            'table' => 'shipments',
            'filters' => $nineActiveFilters,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('filters');

        // Invalid filter value rejected with 422 by TableRequestValidator.
        $this->postJson('/demo/stress-test/explain', [
            'table' => 'shipments',
            'filters' => ['status' => 'nonexistent_status'],
        ])->assertUnprocessable();
    }

    private function seedStressRows(int $rows): void
    {
        Artisan::call('demo:seed-stress', [
            '--rows' => $rows,
            '--fresh' => true,
            '--chunk' => max(100, $rows),
        ]);
    }
}
