<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Stress\StressAuditNote;
use App\Models\Stress\StressCarrier;
use App\Models\Stress\StressOrganization;
use App\Models\Stress\StressShipment;
use App\Models\Stress\StressTag;
use App\Models\Stress\StressWarehouse;
use App\Models\User;
use App\Tables\StressShipmentsTable;
use App\Tables\StressVirtualizedShipmentsTable;
use App\Tables\StressWideMatrixTable;
use Database\Seeders\DemoShowcaseSeeder;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tabula\Jobs\GenerateTableExportJob;
use Tabula\Testing\InteractsWithTables;
use Tests\TestCase;

class DemoStressTestShowcaseTest extends TestCase
{
    use InteractsWithTables;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->withoutMiddleware(ThrottleRequests::class);

        config(['database.connections.stress.database' => ':memory:']);
        DB::purge('stress');
    }

    protected function tearDown(): void
    {
        Model::preventLazyLoading(false);
        DB::connection('stress')->disableQueryLog();
        DB::connection('stress')->flushQueryLog();

        parent::tearDown();
    }

    public function test_unseeded_stress_page_and_benchmark_handle_missing_or_empty_stress_tables_gracefully(): void
    {
        $this->assertSame(':memory:', config('database.connections.stress.database'));

        $shouldExist = is_file(resource_path('js/Pages/Demo/StressTest.vue'));

        $this->get('/demo/stress-test')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/StressTest', shouldExist: $shouldExist)
                ->has('demoNav', 43)
                ->where('demoNav.39', [
                    'key' => 'stress-test',
                    'group' => 'scale',
                    'label' => '1.05M Shipments & Plans',
                    'href' => '/demo/stress-test',
                    'description' => '1.05M shipments, cursor telemetry & EXPLAIN query plans',
                    'active' => true,
                ])
                ->where('demoNav.40.key', 'scale-wide-matrix')
                ->where('demoNav.40.active', false)
                ->where('demoNav.41.key', 'scale-chaos-lab')
                ->where('demoNav.41.active', false)
                ->where('demoNav.42.key', 'scale-virtualized')
                ->where('demoNav.42.active', false)
                ->where('stressTable', null)
                ->missing('wideMatrixTable')
                ->missing('virtualizedTable')
                ->where('datasetStats.ready', false)
                ->where('datasetStats.seeded', false)
                ->where('datasetStats.connection', 'stress')
                ->where('datasetStats.total_rows', 0)
                ->where('datasetStats.shipments_total', 0)
                ->where('stressConfig.pagination_mode', 'cursor')
                ->where('stressConfig.count_strategy', 'capped')
                ->where('seedCommand', 'php artisan demo:seed-stress --rows=1050000')
            );

        $this->postJson('/demo/stress-test/benchmark')
            ->assertUnprocessable()
            ->assertJsonPath('seed_command', 'php artisan demo:seed-stress --rows=1050000');

        // Migrated but 0 rows: ready=true, seeded=false, empty table payload
        Artisan::call('migrate', [
            '--database' => 'stress',
            '--path' => 'database/migrations/stress',
            '--force' => true,
        ]);

        $this->get('/demo/stress-test')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('datasetStats.ready', true)
                ->where('datasetStats.seeded', false)
                ->where('datasetStats.shipments_total', 0)
                ->where('stressTable.schema.name', 'stress_shipments')
                ->has('stressTable.data', 0)
            );
    }

    public function test_seed_stress_command_is_idempotent_populates_all_ten_tables_and_resolves_eloquent_relations(): void
    {
        $exitCode = Artisan::call('demo:seed-stress', [
            '--rows' => 120,
            '--fresh' => true,
            '--chunk' => 50,
        ]);
        $this->assertSame(0, $exitCode);

        $conn = DB::connection('stress');
        $this->assertSame(12, $conn->table('stress_regions')->count());
        $this->assertSame(250, $conn->table('stress_organizations')->count());
        $this->assertSame(80, $conn->table('stress_warehouses')->count());
        $this->assertSame(40, $conn->table('stress_carriers')->count());
        $this->assertSame(24, $conn->table('stress_tags')->count());
        $this->assertSame(120, StressShipment::withTrashed()->count());
        $this->assertSame(2, StressShipment::onlyTrashed()->count());
        $this->assertSame(118, StressShipment::query()->count());
        $this->assertSame(42, $conn->table('stress_customs_declarations')->count());
        $this->assertSame(240, $conn->table('stress_shipment_legs')->count());
        $this->assertSame(180, $conn->table('stress_shipment_tag')->count());
        $this->assertSame(30, $conn->table('stress_audit_notes')->count());

        // Verify Eloquent relationships on shipment id=4 (divisible by 4 and 2, and 4 % 20 < 7 so all relations exist)
        $shipment = StressShipment::query()
            ->with(['organization.region', 'warehouse', 'carrier', 'customsDeclaration', 'legs', 'tags', 'auditNotes'])
            ->findOrFail(4);

        $this->assertSame('SHP-0000004', $shipment->reference_code);
        $this->assertNotNull($shipment->organization?->region);
        $this->assertNotNull($shipment->warehouse);
        $this->assertNotNull($shipment->carrier);
        $this->assertNotNull($shipment->customsDeclaration);
        $this->assertCount(2, $shipment->legs);
        $this->assertSame([1, 2], $shipment->legs->pluck('sequence')->all());
        $this->assertCount(2, $shipment->tags);
        $this->assertNotNull($shipment->tags->first()?->pivot?->assigned_by);
        $this->assertCount(1, $shipment->auditNotes);

        $note = $shipment->auditNotes->firstOrFail();
        $this->assertSame(StressShipment::class, $note->notable_type);
        $this->assertTrue($note->notable?->is($shipment) ?? false);

        // Idempotent second invocation without --fresh does not duplicate rows
        $secondExitCode = Artisan::call('demo:seed-stress', [
            '--rows' => 120,
        ]);
        $this->assertSame(0, $secondExitCode);
        $this->assertSame(120, StressShipment::withTrashed()->count());

        // Default SQLite connection remains untouched by stress tables
        $this->assertFalse(Schema::connection('sqlite')->hasTable('stress_shipments'));
    }

    public function test_stress_page_hydrates_table_with_cursor_telemetry_and_avoids_full_table_count(): void
    {
        $this->seedStressRows(120);
        Model::preventLazyLoading(true);

        $shouldExist = is_file(resource_path('js/Pages/Demo/StressTest.vue'));

        $this->get('/demo/stress-test')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/StressTest', shouldExist: $shouldExist)
                ->where('datasetStats.ready', true)
                ->where('datasetStats.seeded', true)
                ->where('datasetStats.shipments_total', 120)
                ->where('datasetStats.shipments_active', 118)
                ->where('datasetStats.shipments_trashed', 2)
                ->where('datasetStats.legs', 240)
                ->where('datasetStats.tag_assignments', 180)
                ->where('datasetStats.customs_declarations', 42)
                ->where('datasetStats.audit_notes', 30)
                ->where('datasetStats.total_rows', 1018)
                ->where('stressTable.schema.name', 'stress_shipments')
                ->where('stressTable.schema.url_param_prefix', 'stress')
                ->where('stressTable.schema.inertia_prop', 'stressTable')
                ->where('stressTable.schema.pagination_mode', 'cursor')
                ->where('stressTable.schema.per_page_options', [15, 25, 50, 100])
                ->where('stressTable.schema.default_per_page', 25)
                ->where('stressTable.schema.capabilities.multi_sort', true)
                ->where('stressTable.schema.capabilities.column_visibility', true)
                ->where('stressTable.schema.capabilities.column_ordering', true)
                ->where('stressTable.schema.capabilities.column_pinning', true)
                ->where('stressTable.schema.capabilities.column_resizing', true)
                ->where('stressTable.schema.top_scrollbar', true)
                ->where('stressTable.schema.capabilities.context_menu', true)
                ->where('stressTable.schema.capabilities.keyboard_navigation', true)
                ->where('stressTable.schema.capabilities.row_selection', true)
                ->where('stressTable.schema.capabilities.select_all_matching', true)
                ->where('stressTable.schema.capabilities.row_expanding', true)
                ->where('stressTable.schema.capabilities.exports', true)
                ->has('stressTable.schema.columns', 17)
                ->has('stressTable.schema.filters', 10)
                ->has('stressTable.schema.tabs', 5)
                ->where('stressTable.data.0._actions', ['open_detail', 'filter_same_org', 'copy_reference'])
                ->has('stressTable.dynamic.views', 3)
                ->has('stressTable.data', 25)
                ->where('stressTable.meta.mode', 'cursor')
                ->where('stressTable.meta.total', null)
                ->where('stressTable.meta.has_more', true)
                ->has('stressTable.debug.duration_ms')
                ->has('stressTable.debug.query_count')
            );

        // Manager sees all 7 row actions and 4 bulk actions in schema
        $this->seed(DemoShowcaseSeeder::class);
        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();
        $this->actingAs($manager);
        $this->get('/demo/stress-test')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('stressTable.schema.row_actions', 7)
                ->has('stressTable.schema.bulk_actions', 4)
            );
        auth()->logout();

        // Cursor GET request executes zero COUNT(*) queries on stress_shipments
        $conn = DB::connection('stress');
        $conn->flushQueryLog();
        $conn->enableQueryLog();

        $page1 = $this->getJson('/demo/stress-test/shipments')->assertOk();
        $queries = array_column($conn->getQueryLog(), 'query');
        $conn->disableQueryLog();
        $conn->flushQueryLog();

        foreach ($queries as $sql) {
            $this->assertDoesNotMatchRegularExpression('/select\s+count\(\*\)\s+as\s+aggregate\s+from\s+"?stress_shipments"?/i', (string) $sql);
            $this->assertDoesNotMatchRegularExpression('/tabula_count_cap/i', (string) $sql);
        }

        $nextCursor = (string) $page1->json('meta.next_cursor');
        $this->assertNotSame('', $nextCursor);

        $page2 = $this->getJson('/demo/stress-test/shipments?'.http_build_query([
            'stress' => ['cursor' => $nextCursor],
        ]))->assertOk();

        $page1Ids = array_map(static fn (array $r): int => (int) $r['cells']['id'], $page1->json('data'));
        $page2Ids = array_map(static fn (array $r): int => (int) $r['cells']['id'], $page2->json('data'));

        $this->assertCount(25, $page1Ids);
        $this->assertCount(25, $page2Ids);
        $this->assertSame([], array_intersect($page1Ids, $page2Ids));
        $this->assertLessThan(min($page1Ids), max($page2Ids));
    }

    public function test_mode_switcher_persists_to_session_and_supports_all_pagination_and_count_strategies(): void
    {
        $this->seedStressRows(120);

        $this->postJson('/demo/stress-test/mode', [
            'pagination_mode' => 'invalid_mode',
        ])->assertUnprocessable()->assertJsonValidationErrors(['pagination_mode']);

        $this->postJson('/demo/stress-test/mode', [
            'count_strategy' => 'invalid_strategy',
        ])->assertUnprocessable()->assertJsonValidationErrors(['count_strategy']);

        $this->post('/demo/stress-test/mode', [
            'pagination_mode' => 'offset',
            'count_strategy' => 'exact',
        ])->assertStatus(303)->assertRedirect(route('demo.stress-test'));

        $this->get('/demo/stress-test')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('stressConfig.pagination_mode', 'offset')
                ->where('stressConfig.count_strategy', 'exact')
                ->where('stressTable.schema.pagination_mode', 'offset')
                ->where('stressTable.meta.mode', 'offset')
                ->where('stressTable.meta.total', 118)
            );

        // Simple mode -> null total
        $this->getJson('/demo/stress-test/shipments?pagination_mode=simple')
            ->assertOk()
            ->assertJsonPath('schema.pagination_mode', 'simple')
            ->assertJsonPath('meta.mode', 'simple')
            ->assertJsonPath('meta.total', null)
            ->assertJsonPath('meta.has_more', true);

        // Offset + capped / estimated / cached / exact
        $this->getJson('/demo/stress-test/shipments?pagination_mode=offset&count_strategy=capped')
            ->assertOk()
            ->assertJsonPath('meta.mode', 'offset')
            ->assertJsonPath('meta.total', 118)
            ->assertJsonPath('meta.total_capped', false);

        $this->getJson('/demo/stress-test/shipments?pagination_mode=offset&count_strategy=estimated')
            ->assertOk()
            ->assertJsonPath('meta.mode', 'offset')
            ->assertJsonPath('meta.total_is_estimate', true);

        $this->getJson('/demo/stress-test/shipments?pagination_mode=offset&count_strategy=cached')
            ->assertOk()
            ->assertJsonPath('meta.mode', 'offset')
            ->assertJsonPath('meta.total', 118);

        $this->getJson('/demo/stress-test/shipments?pagination_mode=offset&count_strategy=exact')
            ->assertOk()
            ->assertJsonPath('meta.mode', 'offset')
            ->assertJsonPath('meta.total', 118);
    }

    public function test_offset_pagination_allows_pages_above_fifty_thousand_while_guarding_integer_overflow(): void
    {
        $this->seedStressRows(120);

        $this->getJson('/demo/stress-test/shipments?pagination_mode=offset&page=68600')
            ->assertOk()
            ->assertJsonPath('meta.mode', 'offset');

        $this->getJson('/demo/stress-test/shipments?pagination_mode=offset&page=100000')
            ->assertOk()
            ->assertJsonPath('meta.mode', 'offset');

        $this->getJson('/demo/stress-test/shipments?pagination_mode=offset&page=9223372036854775807')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['page']);
    }

    public function test_prefix_search_multi_relation_filters_tabs_presets_and_cursor_safe_sorting(): void
    {
        $this->seedStressRows(120);
        Model::preventLazyLoading(true);

        // Search schema emits contains mode and updated substring placeholder across all three stress tables.
        foreach ([
            '/demo/stress-test/shipments',
            '/demo/stress-test/wide-matrix',
            '/demo/stress-test/virtualized',
        ] as $endpoint) {
            $this->getJson($endpoint)
                ->assertOk()
                ->assertJsonPath('schema.search.mode', 'contains')
                ->assertJsonPath('schema.search.placeholder', 'Search reference (e.g. SHP-0999 or 1049994)...')
                ->assertJsonPath('schema.search.min_length', 1)
                ->assertJsonPath('schema.search.max_length', 100)
                ->assertJsonPath('schema.search.structured', false);
        }

        // Case-insensitive prefix and substring searches on reference_code across stress tables
        $prefixRes = $this->table(StressShipmentsTable::class)
            ->search('shp-000010')
            ->perPage(25)
            ->get()
            ->assertOk();

        // SHP-0000100 is soft-deleted (id % 50 === 0), leaving SHP-0000101..SHP-0000109 (9 active rows)
        $this->assertCount(9, $prefixRes->rows());
        foreach ($prefixRes->rows() as $row) {
            $this->assertStringStartsWith('SHP-000010', (string) $row['cells']['reference_code']);
        }

        // Substring search '000010' matches SHP-0000010 plus SHP-0000101..SHP-0000109 (10 active rows) across all 3 stress tables
        foreach ([
            StressShipmentsTable::class,
            StressWideMatrixTable::class,
            StressVirtualizedShipmentsTable::class,
        ] as $tableClass) {
            $substringRes = $this->table($tableClass)
                ->search('000010')
                ->get()
                ->assertOk();

            $this->assertCount(10, $substringRes->rows());
            foreach ($substringRes->rows() as $row) {
                $this->assertStringContainsString('000010', (string) $row['cells']['reference_code']);
            }
        }

        // Async filter options for organization_id and warehouse_id
        $org = StressOrganization::query()->orderBy('id')->firstOrFail();
        $this->table(StressShipmentsTable::class)
            ->filterOptions('organization_id', $org->code)
            ->assertOk()
            ->baseResponse()
            ->assertJsonFragment(['value' => (string) $org->id, 'label' => $org->name]);

        $wh = StressWarehouse::query()->orderBy('id')->firstOrFail();
        $this->table(StressShipmentsTable::class)
            ->filterOptions('warehouse_id', $wh->code)
            ->assertOk()
            ->baseResponse()
            ->assertJsonFragment(['value' => (string) $wh->id, 'label' => $wh->name]);

        // Multi-filter query across base, FK, BelongsToMany tag, range, and boolean
        $carrier = StressCarrier::query()->orderBy('id')->firstOrFail();
        $tag = StressTag::query()->where('slug', 'cold-chain')->firstOrFail();

        $filtered = $this->table(StressShipmentsTable::class)
            ->filters([
                'status' => 'in_transit',
                'priority' => 'express',
                'is_insured' => true,
                'risk_score' => ['min' => 10, 'max' => 95],
            ])
            ->perPage(50)
            ->get()
            ->assertOk();

        $this->assertNotEmpty($filtered->rows());
        foreach ($filtered->rows() as $row) {
            $this->assertSame('in_transit', $row['cells']['status']);
            $this->assertSame('express', $row['cells']['priority']);
            $this->assertTrue($row['cells']['is_insured']);
            $this->assertGreaterThanOrEqual(10, $row['cells']['risk_score']);
            $this->assertLessThanOrEqual(95, $row['cells']['risk_score']);
        }

        // Tag filter + carrier filter
        $tagFiltered = $this->table(StressShipmentsTable::class)
            ->filter('tags', [$tag->slug])
            ->perPage(25)
            ->get()
            ->assertOk();
        $this->assertNotEmpty($tagFiltered->rows());
        foreach ($tagFiltered->rows() as $row) {
            $this->assertContains($tag->slug, array_column($row['cells']['tags'], 'value'));
        }

        $carrierFiltered = $this->table(StressShipmentsTable::class)
            ->filter('carrier_id', (string) $carrier->id)
            ->get()
            ->assertOk();
        foreach ($carrierFiltered->rows() as $row) {
            $this->assertSame((string) $carrier->id, (string) $row['cells']['carrier_id']);
        }

        // TrashedFilter 'only' returns the 2 soft-deleted shipments (50, 100)
        $trashedOnly = $this->table(StressShipmentsTable::class)
            ->filter('trashed', 'only')
            ->get()
            ->assertOk();
        $this->assertCount(2, $trashedOnly->rows());
        $this->assertSame([100, 50], array_map(static fn (array $r): int => (int) $r['cells']['id'], $trashedOnly->rows()));

        // Tabs
        $customsHoldRes = $this->table(StressShipmentsTable::class)
            ->tab('customs_hold')
            ->get()
            ->assertOk();
        $this->assertNotEmpty($customsHoldRes->rows());
        foreach ($customsHoldRes->rows() as $row) {
            $this->assertSame('customs_hold', $row['cells']['status']);
        }

        $criticalHighRisk = $this->table(StressShipmentsTable::class)
            ->tab('critical_high_risk')
            ->get()
            ->assertOk();
        $this->assertNotEmpty($criticalHighRisk->rows());
        foreach ($criticalHighRisk->rows() as $row) {
            $this->assertTrue($row['cells']['priority'] === 'critical' || $row['cells']['risk_score'] >= 80);
        }

        // PresetView
        $presetRes = $this->getJson('/demo/stress-test/shipments?'.http_build_query([
            'stress' => ['view' => 'preset:critical_express_ops'],
        ]))->assertOk();
        $this->assertSame('preset:critical_express_ops', $presetRes->json('state.view'));
        foreach ($presetRes->json('data') as $row) {
            $this->assertSame('critical', $row['cells']['priority']);
        }

        // Cursor-safe sorting: declared_value_cents desc and nullable dispatched_at
        $valueSorted = $this->table(StressShipmentsTable::class)
            ->sort('declared_value_cents', 'desc')
            ->perPage(15)
            ->get()
            ->assertOk();
        $values = array_map(static fn (array $r): int => (int) $r['cells']['declared_value_cents'], $valueSorted->rows());
        $expectedValues = $values;
        rsort($expectedValues);
        $this->assertSame($expectedValues, $values);

        // Cursor mode supports nullable dispatched_at via coalesce() (asc puts coalesce '9999-12-31' nulls last)
        $dispatchedAscPage1 = $this->getJson('/demo/stress-test/shipments?'.http_build_query([
            'stress' => [
                'sort' => [['column' => 'dispatched_at', 'direction' => 'asc']],
                'per_page' => 100,
            ],
        ]))->assertOk();
        $nextCursor = $dispatchedAscPage1->json('meta.next_cursor');
        $this->assertNotNull($nextCursor);

        $dispatchedAscPage2 = $this->getJson('/demo/stress-test/shipments?'.http_build_query([
            'stress' => [
                'sort' => [['column' => 'dispatched_at', 'direction' => 'asc']],
                'per_page' => 100,
                'cursor' => $nextCursor,
            ],
        ]))->assertOk();

        $allAscRows = array_merge($dispatchedAscPage1->json('data'), $dispatchedAscPage2->json('data'));
        $this->assertCount(118, $allAscRows);

        $seenNull = false;
        $nullCount = 0;
        foreach ($allAscRows as $row) {
            if ($row['cells']['dispatched_at'] === null) {
                $seenNull = true;
                $nullCount++;
            } elseif ($seenNull) {
                $this->fail('Expected NULL dispatched_at values to appear last when sorting ascending with coalesce(9999-12-31).');
            }
        }
        $this->assertTrue($seenNull);
        $this->assertSame(17, $nullCount);

        // Offset mode applies NullsPosition::Last for descending dispatched_at too (all 17 active null rows appear at the end of page 2)
        $dispatchedOffsetDesc = $this->getJson('/demo/stress-test/shipments?'.http_build_query([
            'pagination_mode' => 'offset',
            'stress' => [
                'sort' => [['column' => 'dispatched_at', 'direction' => 'desc']],
                'per_page' => 100,
                'page' => 2,
            ],
        ]))->assertOk();
        $seenNullOffset = false;
        foreach ($dispatchedOffsetDesc->json('data') as $row) {
            if ($row['cells']['dispatched_at'] === null) {
                $seenNullOffset = true;
            } elseif ($seenNullOffset) {
                $this->fail('Expected NULL dispatched_at values to appear last in offset desc mode.');
            }
        }
        $this->assertTrue($seenNullOffset);
    }

    public function test_inline_cell_edits_row_actions_bulk_actions_and_role_gating(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        $this->seedStressRows(120);

        $draftShipment = StressShipment::query()->where('status', 'draft')->orderBy('id')->firstOrFail();
        $manifestedShipment = StressShipment::query()->where('status', 'manifested')->orderBy('id')->firstOrFail();
        $deliveredShipment = StressShipment::query()->where('status', 'delivered')->orderBy('id')->firstOrFail();
        $targetCarrier = StressCarrier::query()->whereKeyNot($draftShipment->carrier_id)->orderBy('id')->firstOrFail();
        $targetTag = StressTag::query()->where('slug', 'vip-sla')->firstOrFail();

        // Guest: 403 on all mutations, 200 on SlideOver rowDetails
        $this->table(StressShipmentsTable::class)
            ->interact($draftShipment, 'status', 'update', ['value' => 'manifested'])
            ->assertForbidden();
        $this->table(StressShipmentsTable::class)
            ->interact($draftShipment, 'risk_score', 'update', ['value' => 42])
            ->assertForbidden();
        $this->table(StressShipmentsTable::class)
            ->interact($draftShipment, 'is_insured', 'toggle', ['value' => true])
            ->assertForbidden();
        $this->table(StressShipmentsTable::class)
            ->rowAction('mark_in_transit', $draftShipment)
            ->assertForbidden();
        $this->table(StressShipmentsTable::class)
            ->rowAction('add_audit_note', $draftShipment, ['category' => 'compliance', 'body' => 'Guest blocked'])
            ->assertForbidden();
        $this->table(StressShipmentsTable::class)
            ->rowAction('archive', $draftShipment)
            ->assertForbidden();
        $this->table(StressShipmentsTable::class)
            ->bulkAction('bulk_set_priority', [$draftShipment], ['priority' => 'critical'])
            ->assertForbidden();
        $this->table(StressShipmentsTable::class)
            ->rowDetails($draftShipment)
            ->assertOk();

        // Viewer: 403 on all mutations
        $viewer = User::query()->where('email', 'viewer@tabula.test')->firstOrFail();
        $this->actingAs($viewer);

        $this->table(StressShipmentsTable::class)
            ->interact($draftShipment, 'carrier_id', 'update', ['value' => (string) $targetCarrier->id])
            ->assertForbidden();
        $this->table(StressShipmentsTable::class)
            ->rowAction('add_audit_note', $draftShipment, ['category' => 'compliance', 'body' => 'Viewer blocked'])
            ->assertForbidden();
        $this->table(StressShipmentsTable::class)
            ->bulkAction('bulk_assign_tag', [$draftShipment], ['tag_slug' => $targetTag->slug])
            ->assertForbidden();

        // Manager: inline cell updates + row actions + bulk actions
        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();
        $this->actingAs($manager);

        $this->table(StressShipmentsTable::class)
            ->interact($draftShipment, 'carrier_id', 'update', ['value' => (string) $targetCarrier->id])
            ->assertOk();
        $this->assertSame($targetCarrier->id, $draftShipment->fresh()?->carrier_id);

        $this->table(StressShipmentsTable::class)
            ->interact($draftShipment->fresh(), 'priority', 'update', ['value' => 'critical'])
            ->assertOk();
        $this->assertSame('critical', $draftShipment->fresh()?->priority);

        $this->table(StressShipmentsTable::class)
            ->interact($draftShipment->fresh(), 'risk_score', 'update', ['value' => 88])
            ->assertOk();
        $this->assertSame(88, $draftShipment->fresh()?->risk_score);

        $this->table(StressShipmentsTable::class)
            ->interact($draftShipment->fresh(), 'risk_score', 'update', ['value' => 150])
            ->assertUnprocessable();

        $nextInsured = ! $draftShipment->is_insured;
        $this->table(StressShipmentsTable::class)
            ->interact($draftShipment->fresh(), 'is_insured', 'toggle', ['value' => $nextInsured])
            ->assertOk();
        $this->assertSame($nextInsured, $draftShipment->fresh()?->is_insured);

        // TransitionAction mark_in_transit works on draft, denied on delivered
        $this->table(StressShipmentsTable::class)
            ->rowAction('mark_in_transit', $deliveredShipment)
            ->assertForbidden();

        $notesBeforeTransition = $draftShipment->auditNotes()->count();
        $this->table(StressShipmentsTable::class)
            ->rowAction('mark_in_transit', $draftShipment->fresh(), ['note' => 'Departed main hub'])
            ->assertActionSucceeded();
        $freshAfterTransition = $draftShipment->fresh();
        $this->assertSame('in_transit', $freshAfterTransition?->status);
        $this->assertNotNull($freshAfterTransition?->dispatched_at);
        $this->assertSame($notesBeforeTransition + 1, $freshAfterTransition?->auditNotes()->count());

        // RowAction add_audit_note creates morphMany StressAuditNote and refreshes row
        $noteRes = $this->table(StressShipmentsTable::class)
            ->rowAction('add_audit_note', $freshAfterTransition, [
                'category' => 'customs',
                'body' => 'Verified commercial invoice HS code.',
            ])
            ->assertActionSucceeded();

        $this->assertSame($notesBeforeTransition + 2, $noteRes->json('row.cells.audit_notes_count'));
        $latestNote = StressAuditNote::query()
            ->where('notable_type', StressShipment::class)
            ->where('notable_id', $draftShipment->id)
            ->orderByDesc('id')
            ->firstOrFail();
        $this->assertSame($manager->name, $latestNote->author);
        $this->assertSame('customs', $latestNote->category);
        $this->assertSame('Verified commercial invoice HS code.', $latestNote->body);

        // Archive (DeleteAction) & RestoreAction
        $this->table(StressShipmentsTable::class)
            ->rowAction('restore', $freshAfterTransition)
            ->assertForbidden();

        $this->table(StressShipmentsTable::class)
            ->rowAction('archive', $freshAfterTransition)
            ->assertActionSucceeded();
        $this->assertTrue($draftShipment->fresh()?->trashed() ?? false);

        $this->table(StressShipmentsTable::class)
            ->rowAction('restore', StressShipment::withTrashed()->findOrFail($draftShipment->id))
            ->assertActionSucceeded();
        $this->assertFalse($draftShipment->fresh()?->trashed() ?? true);

        // Bulk actions: bulk_dispatch eligibility, bulk_set_priority, bulk_assign_tag, bulk_archive
        $this->table(StressShipmentsTable::class)
            ->bulkAction('bulk_dispatch', [$deliveredShipment])
            ->assertUnprocessable();

        $this->table(StressShipmentsTable::class)
            ->bulkAction('bulk_dispatch', [$manifestedShipment])
            ->assertActionSucceeded();
        $this->assertSame('in_transit', $manifestedShipment->fresh()?->status);
        $this->assertNotNull($manifestedShipment->fresh()?->dispatched_at);

        $this->table(StressShipmentsTable::class)
            ->bulkAction('bulk_set_priority', [$manifestedShipment, $deliveredShipment], ['priority' => 'express'])
            ->assertActionSucceeded();
        $this->assertSame('express', $manifestedShipment->fresh()?->priority);
        $this->assertSame('express', $deliveredShipment->fresh()?->priority);

        $this->table(StressShipmentsTable::class)
            ->bulkAction('bulk_assign_tag', [$manifestedShipment, $deliveredShipment], ['tag_slug' => $targetTag->slug])
            ->assertActionSucceeded();
        $pivotRow = DB::connection('stress')
            ->table('stress_shipment_tag')
            ->where('shipment_id', $manifestedShipment->id)
            ->where('tag_id', $targetTag->id)
            ->first();
        $this->assertNotNull($pivotRow);
        $this->assertSame('manager', $pivotRow->assigned_by);

        $this->table(StressShipmentsTable::class)
            ->bulkAction('bulk_archive', [$manifestedShipment])
            ->assertActionSucceeded();
        $this->assertTrue($manifestedShipment->fresh()?->trashed() ?? false);

        // Admin can also mutate
        $admin = User::query()->where('email', 'admin@tabula.test')->firstOrFail();
        $this->actingAs($admin);

        $this->table(StressShipmentsTable::class)
            ->interact($deliveredShipment->fresh(), 'risk_score', 'update', ['value' => 12])
            ->assertOk();
        $this->assertSame(12, $deliveredShipment->fresh()?->risk_score);
    }

    public function test_slide_over_row_details_queued_export_and_live_benchmark_suite(): void
    {
        $this->seedStressRows(120);
        Model::preventLazyLoading(true);

        $shipment = StressShipment::query()
            ->whereHas('customsDeclaration')
            ->whereHas('auditNotes')
            ->orderByDesc('id')
            ->firstOrFail();

        $detail = $this->table(StressShipmentsTable::class)
            ->rowDetails($shipment)
            ->assertOk();

        $this->assertSame("Shipment {$shipment->reference_code}", $detail->json('heading'));
        $statsSection = collect($detail->json('sections'))->firstWhere('type', 'stats');
        $this->assertIsArray($statsSection);
        $this->assertCount(4, $statsSection['data']['items'] ?? []);

        $tabsSection = collect($detail->json('sections'))->firstWhere('type', 'tabs');
        $this->assertIsArray($tabsSection);
        $tabKeys = array_column($tabsSection['data']['tabs'] ?? [], 'key');
        $this->assertSame(['overview', 'legs', 'audit_notes'], $tabKeys);

        // Queued CSV/XLSX ExportConfig
        Queue::fake();
        $this->table(StressShipmentsTable::class)
            ->export('xlsx', 'filtered')
            ->assertStatus(202)
            ->baseResponse()
            ->assertJsonPath('mode', 'queued');
        Queue::assertPushed(GenerateTableExportJob::class);

        // Live 5-workload benchmark runner
        $benchRes = $this->postJson('/demo/stress-test/benchmark')
            ->assertOk()
            ->assertJsonStructure([
                'ran_at',
                'total_duration_ms',
                'total_queries',
                'benchmarks' => [
                    '*' => ['key', 'label', 'description', 'duration_ms', 'query_count', 'rows_returned'],
                ],
            ]);

        $benchmarks = collect($benchRes->json('benchmarks'))->keyBy('key');
        $this->assertSame([
            'cursor_first_page',
            'filtered_multi_column',
            'prefix_reference_search',
            'sorted_high_value',
            'row_detail_hydration',
        ], $benchmarks->keys()->all());

        $this->assertSame(25, $benchmarks['cursor_first_page']['rows_returned']);
        $this->assertGreaterThan(0, $benchmarks['filtered_multi_column']['rows_returned']);
        $this->assertGreaterThan(0, $benchmarks['prefix_reference_search']['rows_returned']);
        $this->assertSame(25, $benchmarks['sorted_high_value']['rows_returned']);
        $this->assertSame(1, $benchmarks['row_detail_hydration']['rows_returned']);

        foreach ($benchmarks as $item) {
            $this->assertGreaterThan(0, $item['duration_ms']);
            $this->assertGreaterThan(0, $item['query_count']);
        }
    }

    public function test_stress_indexes_and_query_plans_avoid_temp_b_tree_and_seed_command_recovers_missing_indexes(): void
    {
        $expectedIndexes = [
            'stress_shipments_active_ref_id_idx',
            'stress_shipments_active_service_tier_id_idx',
            'stress_shipments_active_status_risk_id_idx',
            'stress_shipments_active_dispatched_coalesce_id_idx',
        ];
        $expectedFtsTriggers = [
            'stress_shipments_fts_ai',
            'stress_shipments_fts_ad',
            'stress_shipments_fts_au',
        ];

        Artisan::call('migrate', [
            '--database' => 'stress',
            '--path' => 'database/migrations/stress',
            '--force' => true,
        ]);

        $conn = DB::connection('stress');
        $migratedIndexes = $this->stressIndexNames($conn);
        foreach ($expectedIndexes as $indexName) {
            $this->assertContains($indexName, $migratedIndexes, "Expected migration index [{$indexName}] to exist.");
        }
        $this->assertContains('stress_shipments_fts', $this->stressObjectNames($conn, 'table'));
        $migratedTriggers = $this->stressObjectNames($conn, 'trigger');
        foreach ($expectedFtsTriggers as $triggerName) {
            $this->assertContains($triggerName, $migratedTriggers, "Expected FTS trigger [{$triggerName}] to exist.");
        }

        // Fresh seed also retains all 4 indexes, FTS5 table + triggers, and populates sqlite_stat1 via ANALYZE.
        $this->seedStressRows(120);
        $seededIndexes = $this->stressIndexNames($conn);
        foreach ($expectedIndexes as $indexName) {
            $this->assertContains($indexName, $seededIndexes, "Expected seeded index [{$indexName}] to exist.");
        }
        $this->assertContains('stress_shipments_fts', $this->stressObjectNames($conn, 'table'));
        foreach ($expectedFtsTriggers as $triggerName) {
            $this->assertContains($triggerName, $this->stressObjectNames($conn, 'trigger'));
        }
        // '000010' matches SHP-0000010 and SHP-0000100..SHP-0000109 (11 rows in FTS).
        $this->assertSame(
            11,
            (int) $conn->selectOne('SELECT count(*) AS cnt FROM stress_shipments_fts WHERE stress_shipments_fts MATCH ?', ['"000010"'])->cnt,
        );

        // Migration rollback drops triggers + virtual table, and re-migrating on populated rows rebuilds FTS5 contents.
        $this->assertSame(0, Artisan::call('migrate:rollback', [
            '--database' => 'stress',
            '--path' => 'database/migrations/stress',
            '--step' => 1,
            '--force' => true,
        ]));
        $this->assertNotContains('stress_shipments_fts', $this->stressObjectNames($conn, 'table'));
        foreach ($expectedFtsTriggers as $triggerName) {
            $this->assertNotContains($triggerName, $this->stressObjectNames($conn, 'trigger'));
        }

        $this->assertSame(0, Artisan::call('migrate', [
            '--database' => 'stress',
            '--path' => 'database/migrations/stress',
            '--force' => true,
        ]));
        $this->assertContains('stress_shipments_fts', $this->stressObjectNames($conn, 'table'));
        foreach ($expectedFtsTriggers as $triggerName) {
            $this->assertContains($triggerName, $this->stressObjectNames($conn, 'trigger'));
        }
        $this->assertSame(
            11,
            (int) $conn->selectOne('SELECT count(*) AS cnt FROM stress_shipments_fts WHERE stress_shipments_fts MATCH ?', ['"000010"'])->cnt,
        );

        // Drop secondary indexes, FTS triggers, FTS table, and clear sqlite_stat1, then verify demo:seed-stress auto-recreates them + ANALYZE.
        foreach ($expectedIndexes as $indexName) {
            $conn->statement("DROP INDEX IF EXISTS {$indexName}");
        }
        foreach ($expectedFtsTriggers as $triggerName) {
            $conn->statement("DROP TRIGGER IF EXISTS {$triggerName}");
        }
        $conn->statement('DROP TABLE IF EXISTS stress_shipments_fts');
        $conn->delete('DELETE FROM sqlite_stat1');

        $repairExit = Artisan::call('demo:seed-stress', [
            '--rows' => 120,
        ]);
        $this->assertSame(0, $repairExit);

        $repairedIndexes = $this->stressIndexNames($conn);
        foreach ($expectedIndexes as $indexName) {
            $this->assertContains($indexName, $repairedIndexes, "Expected demo:seed-stress to recreate [{$indexName}].");
        }
        $this->assertContains('stress_shipments_fts', $this->stressObjectNames($conn, 'table'));
        foreach ($expectedFtsTriggers as $triggerName) {
            $this->assertContains($triggerName, $this->stressObjectNames($conn, 'trigger'));
        }
        $this->assertSame(
            11,
            (int) $conn->selectOne('SELECT count(*) AS cnt FROM stress_shipments_fts WHERE stress_shipments_fts MATCH ?', ['"000010"'])->cnt,
        );
        $this->assertGreaterThan(0, $conn->table('sqlite_stat1')->count());

        // --ensure-indexes refreshes ANALYZE and rebuilds FTS contents even when all indexes/triggers already exist.
        $conn->delete('DELETE FROM sqlite_stat1');
        $conn->statement("INSERT INTO stress_shipments_fts(stress_shipments_fts) VALUES('delete-all')");
        $this->assertSame(
            0,
            (int) $conn->selectOne('SELECT count(*) AS cnt FROM stress_shipments_fts WHERE stress_shipments_fts MATCH ?', ['"000010"'])->cnt,
        );

        $ensureExit = Artisan::call('demo:seed-stress', [
            '--rows' => 120,
            '--ensure-indexes' => true,
        ]);
        $this->assertSame(0, $ensureExit);
        $this->assertGreaterThan(0, $conn->table('sqlite_stat1')->count());
        $this->assertSame(
            11,
            (int) $conn->selectOne('SELECT count(*) AS cnt FROM stress_shipments_fts WHERE stress_shipments_fts MATCH ?', ['"000010"'])->cnt,
        );
        $conn->statement("INSERT INTO stress_shipments_fts(stress_shipments_fts) VALUES('integrity-check')");

        // Verify EXPLAIN QUERY PLAN for critical 1.05M-row cursor queries uses covering indexes without temp B-tree sorts.
        $planCases = [
            'cursor_dispatched_desc' => [
                'query' => ['sort' => [['column' => 'dispatched_at', 'direction' => 'desc']], 'per_page' => 25],
                'expected_index' => 'stress_shipments_active_dispatched_coalesce_id_idx',
            ],
            'cursor_dispatched_asc' => [
                'query' => ['sort' => [['column' => 'dispatched_at', 'direction' => 'asc']], 'per_page' => 25],
                'expected_index' => 'stress_shipments_active_dispatched_coalesce_id_idx',
            ],
            'cursor_reference_asc' => [
                'query' => ['sort' => [['column' => 'reference_code', 'direction' => 'asc']], 'per_page' => 25],
                'expected_index' => 'stress_shipments_active_ref_id_idx',
            ],
            'filter_service_tier' => [
                'query' => ['filters' => ['service_tier' => 'cold_chain'], 'per_page' => 25],
                'expected_index' => 'stress_shipments_active_service_tier_id_idx',
            ],
            'preset_high_risk_customs' => [
                'query' => ['view' => 'preset:high_risk_customs', 'per_page' => 25],
                'expected_index' => 'stress_shipments_active_status_risk_id_idx',
            ],
        ];

        foreach ($planCases as $caseName => $spec) {
            $conn->flushQueryLog();
            $conn->enableQueryLog();

            $response = $this->getJson('/demo/stress-test/shipments?'.http_build_query([
                'stress' => $spec['query'],
            ]))->assertOk();

            $queries = $conn->getQueryLog();
            $conn->disableQueryLog();
            $conn->flushQueryLog();

            $mainSelect = null;
            foreach ($queries as $entry) {
                $sql = (string) $entry['query'];
                if (str_contains($sql, 'from "stress_shipments"') && str_contains($sql, 'order by')) {
                    $mainSelect = $entry;
                    break;
                }
            }

            $this->assertNotNull($mainSelect, "Failed to capture main stress_shipments query for [{$caseName}].");

            $planRows = $conn->select('EXPLAIN QUERY PLAN '.$mainSelect['query'], $mainSelect['bindings']);
            $planDetails = implode("\n", array_map(static fn (object $row): string => (string) ($row->detail ?? ''), $planRows));

            $this->assertStringNotContainsString('USE TEMP B-TREE FOR ORDER BY', $planDetails, "Unexpected temp B-tree sort in [{$caseName}]: {$planDetails}");
            $this->assertStringContainsString($spec['expected_index'], $planDetails, "Expected index [{$spec['expected_index']}] in [{$caseName}], got: {$planDetails}");

            if ($caseName === 'cursor_dispatched_desc') {
                $nextCursor = $response->json('meta.next_cursor');
                $this->assertNotNull($nextCursor);
                $page2 = $this->getJson('/demo/stress-test/shipments?'.http_build_query([
                    'stress' => [
                        ...$spec['query'],
                        'cursor' => $nextCursor,
                    ],
                ]))->assertOk();
                $page1Ids = array_map(static fn (array $r): int => (int) $r['cells']['id'], $response->json('data'));
                $page2Ids = array_map(static fn (array $r): int => (int) $r['cells']['id'], $page2->json('data'));
                $this->assertSame([], array_intersect($page1Ids, $page2Ids));
            }
        }

        // Single missing FTS trigger is recovered cleanly.
        $conn->statement('DROP TRIGGER IF EXISTS stress_shipments_fts_au');
        $this->assertSame(0, Artisan::call('demo:seed-stress', ['--rows' => 120]));
        $this->assertContains('stress_shipments_fts_au', $this->stressObjectNames($conn, 'trigger'));

        // Incremental seeding drops FTS triggers for bulk CTE speed, then restores triggers and rebuilds FTS contents.
        $this->assertSame(0, Artisan::call('demo:seed-stress', ['--rows' => 140, '--chunk' => 100]));
        $this->assertSame(140, StressShipment::withTrashed()->count());
        foreach ($expectedFtsTriggers as $triggerName) {
            $this->assertContains($triggerName, $this->stressObjectNames($conn, 'trigger'));
        }
        $this->assertSame(
            1,
            (int) $conn->selectOne('SELECT count(*) AS cnt FROM stress_shipments_fts WHERE stress_shipments_fts MATCH ?', ['"0000135"'])->cnt,
        );
        $conn->statement("INSERT INTO stress_shipments_fts(stress_shipments_fts) VALUES('integrity-check')");
    }

    public function test_bulk_assign_tag_batches_pivot_inserts_idempotently_and_bulk_dispatch_wraps_updates_in_stress_transaction(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        $this->seedStressRows(120);

        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();
        $this->actingAs($manager);

        $shipments = StressShipment::query()
            ->whereIn('status', ['draft', 'manifested'])
            ->orderBy('id')
            ->take(3)
            ->get();
        $this->assertCount(3, $shipments);

        $tag = StressTag::query()->where('slug', 'vip-sla')->firstOrFail();
        $conn = DB::connection('stress');

        // bulk_assign_tag uses at most 1 insert query into stress_shipment_tag for multiple rows.
        $conn->flushQueryLog();
        $conn->enableQueryLog();

        $this->table(StressShipmentsTable::class)
            ->bulkAction('bulk_assign_tag', $shipments->all(), ['tag_slug' => $tag->slug])
            ->assertActionSucceeded();

        $tagQueries = array_values(array_filter(
            $conn->getQueryLog(),
            static fn (array $entry): bool => str_contains((string) $entry['query'], 'stress_shipment_tag')
                && str_starts_with(strtolower(ltrim((string) $entry['query'])), 'insert'),
        ));
        $conn->disableQueryLog();
        $conn->flushQueryLog();

        $this->assertCount(1, $tagQueries);

        $shipmentIds = $shipments->modelKeys();
        $this->assertSame(
            3,
            $conn->table('stress_shipment_tag')
                ->whereIn('shipment_id', $shipmentIds)
                ->where('tag_id', $tag->id)
                ->where('assigned_by', 'manager')
                ->count(),
        );

        // Re-running bulk_assign_tag on already-tagged shipments is idempotent.
        $this->table(StressShipmentsTable::class)
            ->bulkAction('bulk_assign_tag', $shipments->all(), ['tag_slug' => $tag->slug])
            ->assertActionSucceeded();

        $this->assertSame(
            3,
            $conn->table('stress_shipment_tag')
                ->whereIn('shipment_id', $shipmentIds)
                ->where('tag_id', $tag->id)
                ->count(),
        );

        // bulk_dispatch wraps its updates inside a 'stress' DB transaction.
        $begunConnections = [];
        $committedConnections = [];
        Event::listen(TransactionBeginning::class, static function (TransactionBeginning $event) use (&$begunConnections): void {
            $begunConnections[] = $event->connectionName;
        });
        Event::listen(TransactionCommitted::class, static function (TransactionCommitted $event) use (&$committedConnections): void {
            $committedConnections[] = $event->connectionName;
        });

        $this->table(StressShipmentsTable::class)
            ->bulkAction('bulk_dispatch', $shipments->all())
            ->assertActionSucceeded();

        $this->assertContains('stress', $begunConnections);
        $this->assertContains('stress', $committedConnections);

        foreach ($shipments as $shipment) {
            $fresh = $shipment->fresh();
            $this->assertSame('in_transit', $fresh?->status);
            $this->assertNotNull($fresh?->dispatched_at);
        }
    }

    /**
     * @return list<string>
     */
    private function stressIndexNames(ConnectionInterface $conn): array
    {
        /** @var list<object{name: string}> $rows */
        $rows = $conn->select("SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = 'stress_shipments'");

        return array_map(static fn (object $row): string => $row->name, $rows);
    }

    /**
     * @return list<string>
     */
    private function stressObjectNames(ConnectionInterface $conn, string $type): array
    {
        /** @var list<object{name: string}> $rows */
        $rows = $conn->select('SELECT name FROM sqlite_master WHERE type = ?', [$type]);

        return array_map(static fn (object $row): string => $row->name, $rows);
    }

    public function test_virtualized_stress_table_serves_unpaginated_chunks_with_exact_total_and_rejects_invalid_ranges(): void
    {
        $this->seedStressRows(120);

        $total = StressShipment::query()->count();
        $this->assertSame(118, $total);

        $first = $this->getJson('/demo/stress-test/virtualized')
            ->assertOk()
            ->assertJsonPath('schema.virtualization.enabled', true)
            ->assertJsonPath('schema.virtualization.row_height', 60)
            ->assertJsonPath('schema.url_param_prefix', 'stress_virt')
            ->assertJsonPath('meta.mode', 'none')
            ->assertJsonPath('meta.total', $total)
            ->assertJsonPath('meta.virtual.offset', 0)
            ->assertJsonPath('meta.virtual.total', $total);

        $expectedFirst = StressShipment::query()->orderByDesc('id')->limit(200)->pluck('reference_code')->all();
        $this->assertSame($expectedFirst, array_map(
            static fn (array $row): mixed => $row['cells']['reference_code'],
            $first->json('data'),
        ));

        $slice = $this->getJson('/demo/stress-test/virtualized?range_offset=50&range_limit=25')
            ->assertOk()
            ->assertJsonCount(25, 'data')
            ->assertJsonPath('meta.virtual.offset', 50)
            ->assertJsonPath('meta.virtual.limit', 25)
            ->assertJsonPath('meta.from', 51)
            ->assertJsonPath('meta.to', 75);

        $expectedSlice = StressShipment::query()->orderByDesc('id')->skip(50)->limit(25)->pluck('reference_code')->all();
        $this->assertSame($expectedSlice, array_map(
            static fn (array $row): mixed => $row['cells']['reference_code'],
            $slice->json('data'),
        ));

        $this->getJson('/demo/stress-test/virtualized?range_offset=-1')->assertStatus(422);
    }

    public function test_explain_endpoint_profiles_the_virtualized_table(): void
    {
        $this->seedStressRows(120);

        $this->postJson('/demo/stress-test/explain', ['table' => 'virtualized'])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('table', 'virtualized')
            ->assertJsonPath('meta.mode', 'none');
    }

    public function test_split_scale_sub_pages_render_wide_matrix_chaos_lab_and_virtualized_props(): void
    {
        $wideShouldExist = is_file(resource_path('js/Pages/Demo/Scale/WideMatrix.vue'));
        $chaosShouldExist = is_file(resource_path('js/Pages/Demo/Scale/ChaosLab.vue'));
        $virtShouldExist = is_file(resource_path('js/Pages/Demo/Scale/Virtualized.vue'));

        // Unseeded wide-matrix renders null table cleanly
        $this->get('/demo/scale/wide-matrix')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/Scale/WideMatrix', shouldExist: $wideShouldExist)
                ->where('demoNav.40.key', 'scale-wide-matrix')
                ->where('demoNav.40.active', true)
                ->where('wideMatrixTable', null)
                ->where('datasetStats.ready', false)
                ->missing('stressTable')
                ->missing('virtualizedTable')
            );

        $this->seedStressRows(120);
        Model::preventLazyLoading(true);

        $this->get('/demo/scale/wide-matrix')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/Scale/WideMatrix', shouldExist: $wideShouldExist)
                ->where('datasetStats.seeded', true)
                ->where('wideMatrixTable.schema.name', 'stress_wide_matrix')
            );

        $this->get('/demo/scale/chaos-lab')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/Scale/ChaosLab', shouldExist: $chaosShouldExist)
                ->where('demoNav.41.key', 'scale-chaos-lab')
                ->where('demoNav.41.active', true)
                ->where('datasetStats.seeded', true)
                ->missing('stressTable')
                ->missing('wideMatrixTable')
                ->missing('virtualizedTable')
            );

        $prevEnsure = config('inertia.testing.ensure_pages_exist');
        config(['inertia.testing.ensure_pages_exist' => $virtShouldExist]);

        try {
            $this->get('/demo/scale/virtualized?slice=1000')
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('Demo/Scale/Virtualized', shouldExist: $virtShouldExist)
                    ->where('demoNav.42.key', 'scale-virtualized')
                    ->where('demoNav.42.active', true)
                    ->where('virtualizedTable.schema.name', 'stress_virtualized_shipments')
                    ->where('activeSlice', 1000)
                    ->missing('unpaginatedStressTable')
                    ->loadDeferredProps(fn (Assert $reload) => $reload
                        ->where('unpaginatedStressTable.schema.name', 'unpaginated_stress_slice')
                        ->where('unpaginatedStressTable.meta.mode', 'none')
                    )
                );
        } finally {
            config(['inertia.testing.ensure_pages_exist' => $prevEnsure]);
        }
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
