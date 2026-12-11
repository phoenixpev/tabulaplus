<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\User;
use App\Tables\UnpaginatedOrdersTable;
use App\Tables\UnpaginatedStressSliceTable;
use Database\Seeders\DemoShowcaseSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tabula\Testing\InteractsWithTables;
use Tests\TestCase;

class DemoUnpaginatedShowcaseTest extends TestCase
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
        DB::connection()->disableQueryLog();
        DB::connection()->flushQueryLog();
        DB::connection('stress')->disableQueryLog();
        DB::connection('stress')->flushQueryLog();

        parent::tearDown();
    }

    public function test_unpaginated_page_renders_schema_all_238_rows_pins_selection_and_graceful_deferred_stress_table(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);

        $ensurePagesExist = (bool) config('inertia.testing.ensure_pages_exist', true);
        $shouldExist = is_file(resource_path('js/Pages/Demo/Unpaginated.vue'));
        config(['inertia.testing.ensure_pages_exist' => $shouldExist]);

        $schema = null;
        $stressSchema = null;

        try {
            $this->get('/demo/unpaginated')
                ->assertOk()
                ->assertInertia(function (Assert $page) use ($shouldExist, &$schema): void {
                    $page->component('Demo/Unpaginated', shouldExist: $shouldExist)
                        ->has('demoNav', 43)
                        ->where('demoNav.3', [
                            'key' => 'unpaginated',
                            'group' => 'core',
                            'label' => 'Unpaginated (All Rows)',
                            'href' => '/demo/unpaginated',
                            'description' => 'PaginationMode::None, zero LIMIT/OFFSET',
                            'active' => true,
                        ])
                        ->where('demoNav.37.key', 'ai-assistant')
                        ->where('demoNav.37.active', false)
                        ->where('totalOrdersCount', 238)
                        ->where('unpaginatedTable.schema.name', 'unpaginated_orders')
                        ->where('unpaginatedTable.schema.inertia_prop', 'unpaginatedTable')
                        ->where('unpaginatedTable.schema.url_param_prefix', 'unpag')
                        ->where('unpaginatedTable.schema.transport', 'tanstack-query')
                        ->where('unpaginatedTable.schema.pagination_mode', 'none')
                        ->where('unpaginatedTable.schema.top_scrollbar', true)
                        ->where('unpaginatedTable.schema.max_height', '540px')
                        ->where('unpaginatedTable.schema.capabilities.search', true)
                        ->where('unpaginatedTable.schema.capabilities.multi_sort', true)
                        ->where('unpaginatedTable.schema.capabilities.max_sort_columns', 3)
                        ->where('unpaginatedTable.schema.capabilities.column_visibility', true)
                        ->where('unpaginatedTable.schema.capabilities.column_ordering', true)
                        ->where('unpaginatedTable.schema.capabilities.column_pinning', true)
                        ->where('unpaginatedTable.schema.capabilities.column_resizing', true)
                        ->where('unpaginatedTable.schema.capabilities.row_selection', true)
                        ->where('unpaginatedTable.schema.capabilities.select_all_matching', false)
                        ->where('unpaginatedTable.schema.capabilities.clipboard_copy', true)
                        ->where('unpaginatedTable.schema.capabilities.context_menu', true)
                        ->where('unpaginatedTable.schema.selection', [
                            'enabled' => true,
                            'select_all_matching' => false,
                            'pin_selected_rows' => true,
                            'summaries' => [],
                            'match_columns' => [],
                            'match_reason' => null,
                        ])
                        ->where('unpaginatedTable.schema.search.placeholder', 'Search order #, customer, or email...')
                        ->where('unpaginatedTable.endpoints.get', '/demo/unpaginated/orders')
                        ->where('unpaginatedTable.endpoints.set', '/demo/unpaginated/orders/set')
                        ->where('unpaginatedTable.endpoints.action', '/demo/unpaginated/orders/action')
                        ->where('unpaginatedTable.meta', [
                            'mode' => 'none',
                            'current_page' => 1,
                            'per_page' => 238,
                            'total' => 238,
                            'total_is_estimate' => false,
                            'total_capped' => false,
                            'last_page' => 1,
                            'from' => 1,
                            'to' => 238,
                            'next_cursor' => null,
                            'prev_cursor' => null,
                            'has_more' => false,
                            'has_previous' => false,
                        ])
                        ->has('unpaginatedTable.data', 238)
                        ->has('unpaginatedTable.schema.columns', 12)
                        ->has('unpaginatedTable.schema.filters', 3)
                        ->has('unpaginatedTable.schema.row_actions', 2)
                        ->has('unpaginatedTable.debug.duration_ms')
                        ->has('unpaginatedTable.debug.query_count');

                    $schema = $page->toArray()['props']['unpaginatedTable']['schema'];
                });

            $virtualizedShouldExist = is_file(resource_path('js/Pages/Demo/Scale/Virtualized.vue'));
            config(['inertia.testing.ensure_pages_exist' => $virtualizedShouldExist]);

            $this->get('/demo/scale/virtualized')
                ->assertOk()
                ->assertInertia(function (Assert $page) use ($virtualizedShouldExist, &$stressSchema): void {
                    $page->component('Demo/Scale/Virtualized', shouldExist: $virtualizedShouldExist)
                        ->where('demoNav.42.key', 'scale-virtualized')
                        ->where('demoNav.42.active', true)
                        ->where('activeSlice', 500)
                        ->missing('unpaginatedStressTable')
                        ->loadDeferredProps(function (Assert $reload) use (&$stressSchema): void {
                            $reload->where('unpaginatedStressTable.schema.name', 'unpaginated_stress_slice')
                                ->where('unpaginatedStressTable.schema.inertia_prop', 'unpaginatedStressTable')
                                ->where('unpaginatedStressTable.schema.url_param_prefix', 'unpag_stress')
                                ->where('unpaginatedStressTable.schema.transport', 'tanstack-query')
                                ->where('unpaginatedStressTable.schema.pagination_mode', 'none')
                                ->where('unpaginatedStressTable.schema.top_scrollbar', true)
                                ->where('unpaginatedStressTable.schema.max_height', '520px')
                                ->where('unpaginatedStressTable.schema.capabilities.search', true)
                                ->where('unpaginatedStressTable.schema.capabilities.multi_sort', true)
                                ->where('unpaginatedStressTable.schema.capabilities.max_sort_columns', 3)
                                ->where('unpaginatedStressTable.schema.capabilities.column_visibility', true)
                                ->where('unpaginatedStressTable.schema.capabilities.column_pinning', true)
                                ->where('unpaginatedStressTable.schema.capabilities.column_resizing', true)
                                ->where('unpaginatedStressTable.endpoints.get', '/demo/unpaginated/stress-slice')
                                ->where('unpaginatedStressTable.endpoints.set', '/demo/unpaginated/stress-slice/set')
                                ->where('unpaginatedStressTable.meta', [
                                    'mode' => 'none',
                                    'current_page' => 1,
                                    'per_page' => 0,
                                    'total' => 0,
                                    'total_is_estimate' => false,
                                    'total_capped' => false,
                                    'last_page' => 1,
                                    'from' => null,
                                    'to' => null,
                                    'next_cursor' => null,
                                    'prev_cursor' => null,
                                    'has_more' => false,
                                    'has_previous' => false,
                                ])
                                ->has('unpaginatedStressTable.data', 0)
                                ->has('unpaginatedStressTable.schema.columns', 10)
                                ->has('unpaginatedStressTable.schema.filters', 3)
                                ->has('unpaginatedStressTable.debug.duration_ms')
                                ->has('unpaginatedStressTable.debug.query_count');

                            $stressSchema = $reload->toArray()['props']['unpaginatedStressTable']['schema'];
                        });
                });
        } finally {
            config(['inertia.testing.ensure_pages_exist' => $ensurePagesExist]);
        }

        $this->assertIsArray($schema);
        $columns = collect($schema['columns'])->keyBy('key');

        $expectedColumns = [
            'order_number' => ['pin' => 'left', 'component' => 'tabula:text'],
            'customer_name' => ['pin' => 'left', 'component' => 'tabula:text'],
            'customer_email' => ['pin' => null, 'component' => 'tabula:text'],
            'team_name' => ['pin' => null, 'component' => 'tabula:text'],
            'category' => ['pin' => null, 'component' => 'tabula:badge'],
            'is_priority' => ['pin' => null, 'component' => 'tabula:toggle'],
            'items_count' => ['pin' => null, 'component' => 'tabula:number'],
            'amount_cents' => ['pin' => null, 'component' => 'tabula:money'],
            'channel' => ['pin' => null, 'component' => 'tabula:text'],
            'ordered_at' => ['pin' => null, 'component' => 'tabula:date'],
            'notes' => ['pin' => null, 'component' => 'tabula:text'],
            'status' => ['pin' => 'right', 'component' => 'tabula:select'],
        ];

        $this->assertSame(array_keys($expectedColumns), $columns->keys()->all());

        foreach ($expectedColumns as $key => $spec) {
            $column = $columns->get($key);
            $this->assertTrue($column['pinnable'] ?? false, "Column [{$key}] should be pinnable.");
            $this->assertSame($spec['pin'], $column['default_pin'] ?? null, "Column [{$key}] default_pin mismatch.");
            $this->assertSame($spec['component'], $column['component']['name'] ?? null, "Column [{$key}] component mismatch.");
        }

        $this->assertSame(['status', 'category', 'is_priority'], array_column($schema['filters'], 'key'));
        $this->assertSame(['copy_order_ref', 'more_like_this'], array_column($schema['row_actions'], 'key'));

        $this->assertIsArray($stressSchema);
        $stressColumns = collect($stressSchema['columns'])->keyBy('key');
        $expectedStressColumns = [
            'id' => ['pin' => 'left', 'component' => 'tabula:number'],
            'reference_code' => ['pin' => 'left', 'component' => 'tabula:text'],
            'organization_name' => ['pin' => null, 'component' => 'tabula:text'],
            'region_code' => ['pin' => null, 'component' => 'tabula:badge'],
            'warehouse_code' => ['pin' => null, 'component' => 'tabula:text'],
            'carrier_name' => ['pin' => null, 'component' => 'tabula:text'],
            'priority' => ['pin' => null, 'component' => 'tabula:badge'],
            'declared_value_cents' => ['pin' => null, 'component' => 'tabula:money'],
            'is_insured' => ['pin' => null, 'component' => 'tabula:boolean'],
            'status' => ['pin' => 'right', 'component' => 'tabula:badge'],
        ];

        $this->assertSame(array_keys($expectedStressColumns), $stressColumns->keys()->all());
        foreach ($expectedStressColumns as $key => $spec) {
            $column = $stressColumns->get($key);
            $this->assertTrue($column['pinnable'] ?? false, "Stress column [{$key}] should be pinnable.");
            $this->assertSame($spec['pin'], $column['default_pin'] ?? null, "Stress column [{$key}] default_pin mismatch.");
            $this->assertSame($spec['component'], $column['component']['name'] ?? null, "Stress column [{$key}] component mismatch.");
        }
        $this->assertSame(['status', 'priority', 'is_insured'], array_column($stressSchema['filters'], 'key'));
    }

    public function test_unpaginated_orders_executes_zero_limit_offset_count_supports_search_filters_multi_sort_and_ignores_page_params(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);

        $conn = DB::connection();
        $conn->flushQueryLog();
        $conn->enableQueryLog();

        $allRes = $this->getJson('/demo/unpaginated/orders')->assertOk();
        $queries = array_column($conn->getQueryLog(), 'query');
        $conn->disableQueryLog();
        $conn->flushQueryLog();

        $this->assertNotEmpty($queries);
        foreach ($queries as $sql) {
            $normalized = strtolower((string) $sql);
            $this->assertDoesNotMatchRegularExpression('/\blimit\s+\d+/i', $normalized, "Unexpected LIMIT clause in unpaginated query: {$sql}");
            $this->assertDoesNotMatchRegularExpression('/\boffset\s+\d+/i', $normalized, "Unexpected OFFSET clause in unpaginated query: {$sql}");
            $this->assertDoesNotMatchRegularExpression('/\bcount\s*\(/i', $normalized, "Unexpected COUNT() query in unpaginated query: {$sql}");
        }

        $allRes->assertJsonPath('meta.mode', 'none')
            ->assertJsonPath('meta.total', 238)
            ->assertJsonPath('meta.per_page', 238)
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.last_page', 1)
            ->assertJsonPath('meta.has_more', false)
            ->assertJsonPath('meta.has_previous', false)
            ->assertJsonCount(238, 'data');

        // Harmless page/per_page params still return all 238 rows
        $withPageRes = $this->getJson('/demo/unpaginated/orders?'.http_build_query([
            'unpag' => ['page' => 99, 'per_page' => 25],
        ]))->assertOk();
        $withPageRes->assertJsonPath('meta.mode', 'none')
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.per_page', 238)
            ->assertJsonPath('meta.total', 238)
            ->assertJsonPath('meta.has_more', false)
            ->assertJsonPath('meta.has_previous', false)
            ->assertJsonCount(238, 'data');

        // Zero-round-trip row action metadata for ClipboardAction and FilterByRowAction
        $firstRow = $allRes->json('data.0');
        $this->assertSame($firstRow['cells']['order_number'], $firstRow['_action_meta']['copy_order_ref']['data']['value'] ?? null);
        $this->assertSame($firstRow['cells']['status'], $firstRow['_action_meta']['more_like_this']['filters']['status'] ?? null);
        $this->assertSame($firstRow['cells']['category'], $firstRow['_action_meta']['more_like_this']['filters']['category'] ?? null);

        // SearchConfig::auto() searches order_number, customer_name, and customer_email
        $targetOrder = Order::query()->orderByDesc('ordered_at')->firstOrFail();
        $searchRes = $this->getJson('/demo/unpaginated/orders?'.http_build_query([
            'unpag' => ['search' => $targetOrder->customer_email],
        ]))->assertOk();
        $this->assertGreaterThanOrEqual(1, count($searchRes->json('data')));
        $this->assertSame(count($searchRes->json('data')), $searchRes->json('meta.total'));
        $this->assertContains($targetOrder->order_number, array_column(array_column($searchRes->json('data'), 'cells'), 'order_number'));

        // Empty search result sets from/to null and total 0
        $emptyRes = $this->getJson('/demo/unpaginated/orders?'.http_build_query([
            'unpag' => ['search' => 'NO-MATCH-ORDER-XYZ-99999'],
        ]))->assertOk();
        $emptyRes->assertJsonPath('meta.mode', 'none')
            ->assertJsonPath('meta.total', 0)
            ->assertJsonPath('meta.per_page', 0)
            ->assertJsonPath('meta.from', null)
            ->assertJsonPath('meta.to', null)
            ->assertJsonCount(0, 'data');

        // SelectFilter (status, category) + BooleanFilter (is_priority)
        $vipCompleted = $this->getJson('/demo/unpaginated/orders?'.http_build_query([
            'unpag' => [
                'filters' => [
                    'status' => OrderStatus::Completed->value,
                    'category' => OrderCategory::Electronics->value,
                    'is_priority' => '1',
                ],
            ],
        ]))->assertOk();
        $this->assertNotEmpty($vipCompleted->json('data'));
        $this->assertSame(count($vipCompleted->json('data')), $vipCompleted->json('meta.total'));
        foreach ($vipCompleted->json('data') as $row) {
            $this->assertSame(OrderStatus::Completed->value, $row['cells']['status']);
            $this->assertSame(OrderCategory::Electronics->value, $row['cells']['category']);
            $this->assertTrue($row['cells']['is_priority']);
        }

        $standardFiltered = $this->table(UnpaginatedOrdersTable::class)
            ->filter('is_priority', '0')
            ->get()
            ->assertOk();
        $this->assertNotEmpty($standardFiltered->rows());
        foreach ($standardFiltered->rows() as $row) {
            $this->assertFalse($row['cells']['is_priority']);
        }

        // Multi-sort (up to 3 columns) including custom is_priority sort
        $multiSorted = $this->getJson('/demo/unpaginated/orders?'.http_build_query([
            'unpag' => [
                'sort' => [
                    ['column' => 'is_priority', 'direction' => 'desc'],
                    ['column' => 'amount_cents', 'direction' => 'desc'],
                    ['column' => 'order_number', 'direction' => 'asc'],
                ],
            ],
        ]))->assertOk();
        $rows = $multiSorted->json('data');
        $this->assertCount(238, $rows);
        $this->assertTrue($rows[0]['cells']['is_priority']);

        $seenStandard = false;
        foreach ($rows as $row) {
            if (! $row['cells']['is_priority']) {
                $seenStandard = true;
            } elseif ($seenStandard) {
                $this->fail('Expected all VIP rows before Standard rows when sorting is_priority:desc.');
            }
        }
    }

    public function test_unpaginated_orders_inline_select_and_toggle_cells_enforce_roles_and_prevent_lazy_loading(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);

        $targetOrder = Order::query()->with(['team', 'customer'])->orderByDesc('ordered_at')->firstOrFail();

        // Guest: interactions omitted and POST /set returns 403
        $guestRes = $this->getJson('/demo/unpaginated/orders?'.http_build_query([
            'unpag' => ['search' => $targetOrder->order_number],
        ]))->assertOk();
        $guestRow = $guestRes->json('data.0');
        $guestKey = (string) $guestRow['_key'];
        $this->assertArrayNotHasKey('status', $guestRow['_interactions'] ?? []);
        $this->assertArrayNotHasKey('is_priority', $guestRow['_interactions'] ?? []);

        $this->postJson('/demo/unpaginated/orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $guestKey,
            'column' => 'status',
            'interaction' => 'update',
            'payload' => ['value' => OrderStatus::Completed->value],
        ])->assertForbidden();

        $this->postJson('/demo/unpaginated/orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $guestKey,
            'column' => 'is_priority',
            'interaction' => 'toggle',
            'payload' => ['value' => true],
        ])->assertForbidden();

        // Viewer: interactions omitted and POST /set returns 403
        $viewer = User::query()->where('email', 'viewer@tabula.test')->firstOrFail();
        $this->actingAs($viewer);

        $viewerRes = $this->getJson('/demo/unpaginated/orders?'.http_build_query([
            'unpag' => ['search' => $targetOrder->order_number],
        ]))->assertOk();
        $viewerRow = $viewerRes->json('data.0');
        $viewerKey = (string) $viewerRow['_key'];
        $this->assertArrayNotHasKey('status', $viewerRow['_interactions'] ?? []);
        $this->assertArrayNotHasKey('is_priority', $viewerRow['_interactions'] ?? []);

        $this->postJson('/demo/unpaginated/orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $viewerKey,
            'column' => 'status',
            'interaction' => 'update',
            'payload' => ['value' => OrderStatus::Completed->value],
        ])->assertForbidden();

        $this->postJson('/demo/unpaginated/orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $viewerKey,
            'column' => 'is_priority',
            'interaction' => 'toggle',
            'payload' => ['value' => true],
        ])->assertForbidden();

        // Manager: inline ToggleCell + SelectCell succeed under preventLazyLoading(true)
        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();
        $this->actingAs($manager);

        $managerRes = $this->getJson('/demo/unpaginated/orders?'.http_build_query([
            'unpag' => ['search' => $targetOrder->order_number],
        ]))->assertOk();
        $managerRow = $managerRes->json('data.0');
        $managerKey = (string) $managerRow['_key'];
        $this->assertSame(['update'], $managerRow['_interactions']['status'] ?? null);
        $this->assertSame(['toggle'], $managerRow['_interactions']['is_priority'] ?? null);

        $nextVip = ($targetOrder->metadata['priority_tier'] ?? 'standard') !== 'vip';
        $toggleRes = $this->postJson('/demo/unpaginated/orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $managerKey,
            'column' => 'is_priority',
            'interaction' => 'toggle',
            'payload' => ['value' => $nextVip],
        ])->assertOk();
        $toggleRes->assertJsonPath('ok', true)
            ->assertJsonPath('row.cells.is_priority', $nextVip)
            ->assertJsonPath('row.cells.team_name', $targetOrder->team?->name);
        $this->assertSame($nextVip ? 'vip' : 'standard', $targetOrder->fresh()?->metadata['priority_tier'] ?? null);

        $nextStatus = $targetOrder->status === OrderStatus::Completed
            ? OrderStatus::Processing->value
            : OrderStatus::Completed->value;
        $statusRes = $this->postJson('/demo/unpaginated/orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $managerKey,
            'column' => 'status',
            'interaction' => 'update',
            'payload' => ['value' => $nextStatus],
        ])->assertOk();
        $statusRes->assertJsonPath('ok', true)
            ->assertJsonPath('row.cells.status', $nextStatus)
            ->assertJsonPath('row.cells.team_name', $targetOrder->team?->name);
        $this->assertSame($nextStatus, $targetOrder->fresh()?->status->value);

        // Invalid status returns 422
        $this->postJson('/demo/unpaginated/orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $managerKey,
            'column' => 'status',
            'interaction' => 'update',
            'payload' => ['value' => 'non_existent_status'],
        ])->assertUnprocessable();

        // Admin can also mutate
        $admin = User::query()->where('email', 'admin@tabula.test')->firstOrFail();
        $this->actingAs($admin);

        $adminRes = $this->getJson('/demo/unpaginated/orders?'.http_build_query([
            'unpag' => ['search' => $targetOrder->order_number],
        ]))->assertOk();
        $adminKey = (string) $adminRes->json('data.0._key');

        $this->postJson('/demo/unpaginated/orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $adminKey,
            'column' => 'status',
            'interaction' => 'update',
            'payload' => ['value' => OrderStatus::Pending->value],
        ])->assertOk()->assertJsonPath('row.cells.status', OrderStatus::Pending->value);
    }

    public function test_unpaginated_stress_slice_whitelists_slice_applies_primary_key_bound_and_handles_empty_and_seeded_tables(): void
    {
        // Strict ?slice= whitelist verification
        $this->assertSame(500, UnpaginatedStressSliceTable::resolveSlice(Request::create('/demo/unpaginated/stress-slice')));
        $this->assertSame(500, UnpaginatedStressSliceTable::resolveSlice(Request::create('/demo/unpaginated/stress-slice', 'GET', ['slice' => '500'])));
        $this->assertSame(1000, UnpaginatedStressSliceTable::resolveSlice(Request::create('/demo/unpaginated/stress-slice', 'GET', ['slice' => '1000'])));
        $this->assertSame(2500, UnpaginatedStressSliceTable::resolveSlice(Request::create('/demo/unpaginated/stress-slice', 'GET', ['slice' => '2500'])));
        $this->assertSame(5000, UnpaginatedStressSliceTable::resolveSlice(Request::create('/demo/unpaginated/stress-slice', 'GET', ['slice' => '5000'])));
        $this->assertSame(500, UnpaginatedStressSliceTable::resolveSlice(Request::create('/demo/unpaginated/stress-slice', 'GET', ['slice' => '250'])));
        $this->assertSame(500, UnpaginatedStressSliceTable::resolveSlice(Request::create('/demo/unpaginated/stress-slice', 'GET', ['slice' => '9999'])));
        $this->assertSame(500, UnpaginatedStressSliceTable::resolveSlice(Request::create('/demo/unpaginated/stress-slice', 'GET', ['slice' => '-500'])));
        $this->assertSame(500, UnpaginatedStressSliceTable::resolveSlice(Request::create('/demo/unpaginated/stress-slice', 'GET', ['slice' => 'abc'])));
        $this->assertSame(500, UnpaginatedStressSliceTable::resolveSlice(Request::create('/demo/unpaginated/stress-slice', 'GET', ['slice' => '1000.5'])));
        $this->assertSame(500, UnpaginatedStressSliceTable::resolveSlice(Request::create('/demo/unpaginated/stress-slice', 'GET', ['slice' => ['2500']])));

        // Unmigrated stress connection returns 0 rows cleanly on direct endpoint
        $this->getJson('/demo/unpaginated/stress-slice')
            ->assertOk()
            ->assertJsonPath('meta.mode', 'none')
            ->assertJsonPath('meta.total', 0)
            ->assertJsonCount(0, 'data');

        // Migrated but empty stress_shipments also returns 0 rows cleanly
        Artisan::call('migrate', [
            '--database' => 'stress',
            '--path' => 'database/migrations/stress',
            '--force' => true,
        ]);

        $this->getJson('/demo/unpaginated/stress-slice?slice=1000')
            ->assertOk()
            ->assertJsonPath('meta.mode', 'none')
            ->assertJsonPath('meta.total', 0)
            ->assertJsonPath('meta.from', null)
            ->assertJsonPath('meta.to', null)
            ->assertJsonCount(0, 'data');

        // Seed 600 shipments (multiples of 50 are soft-deleted -> 490 active <= 500, 588 active <= 1000)
        $this->seed(DemoShowcaseSeeder::class);
        Artisan::call('demo:seed-stress', [
            '--rows' => 600,
            '--fresh' => true,
            '--chunk' => 600,
        ]);

        Model::preventLazyLoading(true);

        $ensurePagesExist = (bool) config('inertia.testing.ensure_pages_exist', true);
        $shouldExist = is_file(resource_path('js/Pages/Demo/Scale/Virtualized.vue'));
        config(['inertia.testing.ensure_pages_exist' => $shouldExist]);

        try {
            $this->get('/demo/scale/virtualized?slice=2500')
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('Demo/Scale/Virtualized', shouldExist: $shouldExist)
                    ->where('activeSlice', 2500)
                    ->loadDeferredProps(fn (Assert $reload) => $reload
                        ->where('unpaginatedStressTable.meta.mode', 'none')
                        ->where('unpaginatedStressTable.meta.total', 588)
                        ->has('unpaginatedStressTable.data', 588)
                    )
                );

            $this->get('/demo/scale/virtualized?slice=9999')
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('Demo/Scale/Virtualized', shouldExist: $shouldExist)
                    ->where('activeSlice', 500)
                    ->loadDeferredProps(fn (Assert $reload) => $reload
                        ->where('unpaginatedStressTable.meta.mode', 'none')
                        ->where('unpaginatedStressTable.meta.total', 490)
                        ->has('unpaginatedStressTable.data', 490)
                    )
                );
        } finally {
            config(['inertia.testing.ensure_pages_exist' => $ensurePagesExist]);
        }

        // Verify SQL on stress connection uses primary-key id <= 500 with zero LIMIT/OFFSET
        $stressConn = DB::connection('stress');
        $stressConn->flushQueryLog();
        $stressConn->enableQueryLog();

        $slice500Res = $this->getJson('/demo/unpaginated/stress-slice?slice=500')->assertOk();
        $stressQueries = $stressConn->getQueryLog();
        $stressConn->disableQueryLog();
        $stressConn->flushQueryLog();

        $mainSelect = null;
        foreach ($stressQueries as $entry) {
            $sql = (string) $entry['query'];
            $normalized = strtolower($sql);
            $this->assertDoesNotMatchRegularExpression('/\blimit\s+\d+/i', $normalized);
            $this->assertDoesNotMatchRegularExpression('/\boffset\s+\d+/i', $normalized);

            if (str_contains($normalized, 'from "stress_shipments"') && str_contains($normalized, '"id" <=')) {
                $mainSelect = $entry;
            }
        }

        $this->assertNotNull($mainSelect, 'Expected primary-key bounded id <= ? query on stress_shipments.');
        $this->assertContains(500, $mainSelect['bindings']);

        $slice500Res->assertJsonPath('meta.mode', 'none')
            ->assertJsonPath('meta.total', 490)
            ->assertJsonPath('meta.per_page', 490)
            ->assertJsonPath('meta.has_more', false)
            ->assertJsonCount(490, 'data');

        $ids500 = array_map(static fn (array $r): int => (int) $r['cells']['id'], $slice500Res->json('data'));
        $this->assertSame(1, min($ids500));
        $this->assertLessThanOrEqual(500, max($ids500));
        $this->assertNotEmpty($slice500Res->json('data.0.cells.organization_name'));
        $this->assertNotEmpty($slice500Res->json('data.0.cells.region_code'));
        $this->assertNotEmpty($slice500Res->json('data.0.cells.warehouse_code'));
        $this->assertNotEmpty($slice500Res->json('data.0.cells.carrier_name'));

        // ?slice=1000 loads all 588 active rows cleanly
        $slice1000Res = $this->getJson('/demo/unpaginated/stress-slice?slice=1000')->assertOk();
        $slice1000Res->assertJsonPath('meta.mode', 'none')
            ->assertJsonPath('meta.total', 588)
            ->assertJsonCount(588, 'data');
        $ids1000 = array_map(static fn (array $r): int => (int) $r['cells']['id'], $slice1000Res->json('data'));
        $this->assertSame(599, max($ids1000));

        // Disallowed ?slice=999999 strictly falls back to 500
        $this->getJson('/demo/unpaginated/stress-slice?slice=999999')
            ->assertOk()
            ->assertJsonPath('meta.total', 490)
            ->assertJsonCount(490, 'data');

        // Prefix search and filters on UnpaginatedStressSliceTable
        $searchRes = $this->getJson('/demo/unpaginated/stress-slice?'.http_build_query([
            'slice' => 500,
            'unpag_stress' => ['search' => 'SHP-000010'],
        ]))->assertOk();
        $this->assertCount(9, $searchRes->json('data'));
        foreach ($searchRes->json('data') as $row) {
            $this->assertStringStartsWith('SHP-000010', (string) $row['cells']['reference_code']);
        }

        $filteredRes = $this->getJson('/demo/unpaginated/stress-slice?'.http_build_query([
            'slice' => 500,
            'unpag_stress' => [
                'filters' => [
                    'status' => 'in_transit',
                    'priority' => 'express',
                    'is_insured' => '1',
                ],
            ],
        ]))->assertOk();
        $this->assertNotEmpty($filteredRes->json('data'));
        foreach ($filteredRes->json('data') as $row) {
            $this->assertSame('in_transit', $row['cells']['status']);
            $this->assertSame('express', $row['cells']['priority']);
            $this->assertTrue($row['cells']['is_insured']);
        }
    }
}
