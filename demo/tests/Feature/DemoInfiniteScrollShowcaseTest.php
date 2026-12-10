<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use App\Models\Order;
use App\Tables\InfiniteScrollOrdersTable;
use Database\Seeders\DemoShowcaseSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Inertia\Testing\AssertableInertia as Assert;
use Tabula\Testing\InteractsWithTables;
use Tests\TestCase;

class DemoInfiniteScrollShowcaseTest extends TestCase
{
    use InteractsWithTables;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    protected function tearDown(): void
    {
        Model::preventLazyLoading(false);

        parent::tearDown();
    }

    public function test_infinite_scroll_page_renders_schema_pins_and_deferred_skeleton_table_without_n_plus_one(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);

        $ensurePagesExist = (bool) config('inertia.testing.ensure_pages_exist', true);
        $shouldExist = is_file(resource_path('js/Pages/Demo/InfiniteScroll.vue'));
        config(['inertia.testing.ensure_pages_exist' => $shouldExist]);

        $schema = null;

        try {
            $this->get('/demo/infinite-scroll')
                ->assertOk()
                ->assertInertia(function (Assert $page) use ($shouldExist, &$schema): void {
                    $page->component('Demo/InfiniteScroll', shouldExist: $shouldExist)
                        ->has('demoNav', 21)
                        ->where('demoNav.15', [
                            'key' => 'infinite-scroll',
                            'label' => 'Infinite Scroll & Pinning',
                            'href' => '/demo/infinite-scroll',
                            'milestone' => 'M11',
                            'description' => 'Auto-Load Scroll, Zero-Jump Skeletons & Multi-Pin',
                            'status' => 'live',
                            'active' => true,
                        ])
                        ->where('demoNav.16.key', 'unpaginated')
                        ->where('demoNav.16.active', false)
                        ->where('demoNav.17.key', 'ai-assistant')
                        ->where('demoNav.17.active', false)
                        ->where('infiniteTable.schema.name', 'infinite_scroll_orders')
                        ->where('infiniteTable.schema.pagination_mode', 'load_more')
                        ->where('infiniteTable.schema.auto_load_on_scroll', true)
                        ->where('infiniteTable.schema.top_scrollbar', true)
                        ->where('infiniteTable.schema.max_height', '460px')
                        ->where('infiniteTable.schema.per_page_options', [15, 25, 50])
                        ->where('infiniteTable.schema.default_per_page', 15)
                        ->where('infiniteTable.schema.transport', 'tanstack-query')
                        ->where('infiniteTable.schema.url_param_prefix', 'inf')
                        ->where('infiniteTable.schema.inertia_prop', 'infiniteTable')
                        ->where('infiniteTable.schema.capabilities.column_visibility', true)
                        ->where('infiniteTable.schema.capabilities.column_ordering', true)
                        ->where('infiniteTable.schema.capabilities.column_pinning', true)
                        ->where('infiniteTable.schema.capabilities.column_resizing', true)
                        ->where('infiniteTable.schema.capabilities.context_menu', true)
                        ->where('infiniteTable.schema.search.placeholder', 'Search order # or customer...')
                        ->where('infiniteTable.endpoints.get', '/demo/infinite-scroll/orders')
                        ->where('infiniteTable.meta.mode', 'load_more')
                        ->where('infiniteTable.meta.total', 238)
                        ->where('infiniteTable.meta.per_page', 15)
                        ->where('infiniteTable.meta.has_more', true)
                        ->has('infiniteTable.data', 15)
                        ->has('infiniteTable.schema.columns', 14)
                        ->has('infiniteTable.schema.filters', 2)
                        ->has('infiniteTable.schema.row_actions', 2)
                        ->missing('deferredSkeletonTable')
                        ->loadDeferredProps(fn (Assert $reload) => $reload
                            ->where('deferredSkeletonTable.schema.name', 'infinite_scroll_orders')
                            ->where('deferredSkeletonTable.schema.url_param_prefix', 'inf_def')
                            ->where('deferredSkeletonTable.schema.pagination_mode', 'load_more')
                            ->where('deferredSkeletonTable.endpoints.get', '/demo/infinite-scroll/orders')
                            ->where('deferredSkeletonTable.meta.mode', 'load_more')
                            ->where('deferredSkeletonTable.meta.total', 238)
                            ->where('deferredSkeletonTable.meta.has_more', true)
                            ->has('deferredSkeletonTable.data', 15)
                        );

                    $schema = $page->toArray()['props']['infiniteTable']['schema'];
                });
        } finally {
            config(['inertia.testing.ensure_pages_exist' => $ensurePagesExist]);
        }

        $this->assertIsArray($schema);
        $columns = collect($schema['columns'])->keyBy('key');

        $expectedWidths = [
            'order_number' => '150px',
            'customer_name' => '180px',
            'team_name' => '150px',
            'category' => '140px',
            'items_count' => '110px',
            'is_priority' => '115px',
            'currency' => '110px',
            'channel' => '120px',
            'region' => '150px',
            'ordered_at' => '185px',
            'shipped_at' => '185px',
            'notes' => '260px',
            'amount_cents' => '130px',
            'status' => '135px',
        ];

        $this->assertSame(array_keys($expectedWidths), $columns->keys()->all());

        foreach ($expectedWidths as $key => $width) {
            $column = $columns->get($key);
            $this->assertTrue($column['pinnable'] ?? false, "Column [{$key}] should be pinnable.");
            $this->assertSame($width, $column['width'] ?? null, "Column [{$key}] width mismatch.");
        }

        $this->assertSame('left', $columns['order_number']['default_pin']);
        $this->assertSame('left', $columns['customer_name']['default_pin']);
        $this->assertSame('right', $columns['amount_cents']['default_pin']);
        $this->assertSame('right', $columns['status']['default_pin']);

        foreach (['team_name', 'category', 'items_count', 'is_priority', 'currency', 'channel', 'region', 'ordered_at', 'shipped_at', 'notes'] as $centerKey) {
            $this->assertNull($columns[$centerKey]['default_pin'], "Center column [{$centerKey}] should not be pinned by default.");
        }

        $filterKeys = array_column($schema['filters'], 'key');
        $this->assertSame(['status', 'category'], $filterKeys);

        $rowActionKeys = array_column($schema['row_actions'], 'key');
        $this->assertSame(['copy_order_ref', 'more_like_this'], $rowActionKeys);
    }

    public function test_load_more_cursor_pagination_search_filters_sorting_and_action_meta(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);

        $page1 = $this->getJson('/demo/infinite-scroll/orders')->assertOk();
        $page1->assertJsonPath('schema.url_param_prefix', 'inf')
            ->assertJsonPath('meta.mode', 'load_more')
            ->assertJsonPath('meta.total', 238)
            ->assertJsonPath('meta.per_page', 15)
            ->assertJsonPath('meta.has_more', true);

        $nextCursor = (string) $page1->json('meta.next_cursor');
        $this->assertNotSame('', $nextCursor);

        $page2 = $this->getJson('/demo/infinite-scroll/orders?'.http_build_query([
            'inf' => ['cursor' => $nextCursor],
        ]))->assertOk();

        $page1Keys = array_column($page1->json('data'), '_key');
        $page2Keys = array_column($page2->json('data'), '_key');

        $this->assertCount(15, $page1Keys);
        $this->assertCount(15, $page2Keys);
        $this->assertSame([], array_intersect($page1Keys, $page2Keys));

        // Verify zero-round-trip row action metadata for ClipboardAction and FilterByRowAction
        $firstRow = $page1->json('data.0');
        $this->assertSame($firstRow['cells']['order_number'], $firstRow['_action_meta']['copy_order_ref']['data']['value'] ?? null);
        $this->assertSame($firstRow['cells']['status'], $firstRow['_action_meta']['more_like_this']['filters']['status'] ?? null);
        $this->assertSame($firstRow['cells']['category'], $firstRow['_action_meta']['more_like_this']['filters']['category'] ?? null);

        // SearchConfig::auto() searches order_number and customer_name
        $targetOrder = Order::query()->orderByDesc('ordered_at')->firstOrFail();
        $searchRes = $this->getJson('/demo/infinite-scroll/orders?'.http_build_query([
            'inf' => ['search' => $targetOrder->order_number],
        ]))->assertOk();
        $this->assertCount(1, $searchRes->json('data'));
        $this->assertSame($targetOrder->order_number, $searchRes->json('data.0.cells.order_number'));

        // SelectFilter on status + category
        $filteredRes = $this->getJson('/demo/infinite-scroll/orders?'.http_build_query([
            'inf' => [
                'filters' => [
                    'status' => OrderStatus::Completed->value,
                    'category' => OrderCategory::Electronics->value,
                ],
                'per_page' => 50,
            ],
        ]))->assertOk();

        $this->assertNotEmpty($filteredRes->json('data'));
        foreach ($filteredRes->json('data') as $row) {
            $this->assertSame(OrderStatus::Completed->value, $row['cells']['status']);
            $this->assertSame(OrderCategory::Electronics->value, $row['cells']['category']);
        }

        // Cursor-safe sorting across shipped_at (coalesced nulls last) and amount_cents
        $shippedAsc = $this->getJson('/demo/infinite-scroll/orders?'.http_build_query([
            'inf' => [
                'sort' => [['column' => 'shipped_at', 'direction' => 'asc']],
                'per_page' => 50,
            ],
        ]))->assertOk();
        $this->assertNotEmpty($shippedAsc->json('data'));
        $this->assertNotNull($shippedAsc->json('data.0.cells.shipped_at'));

        $amountDesc = $this->table(InfiniteScrollOrdersTable::class)
            ->sort('amount_cents', 'desc')
            ->perPage(15)
            ->get()
            ->assertOk();
        $amounts = array_map(static fn (array $r): int => (int) $r['cells']['amount_cents'], $amountDesc->rows());
        $sortedAmounts = $amounts;
        rsort($sortedAmounts);
        $this->assertSame($sortedAmounts, $amounts);
    }

    public function test_inf_and_inf_def_prefixes_are_isolated_on_page_and_orders_endpoint(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);

        $ensurePagesExist = (bool) config('inertia.testing.ensure_pages_exist', true);
        config(['inertia.testing.ensure_pages_exist' => is_file(resource_path('js/Pages/Demo/InfiniteScroll.vue'))]);

        try {
            $this->get('/demo/infinite-scroll?'.http_build_query([
                'inf' => ['search' => 'ORD-2026-0001'],
                'inf_def' => ['filters' => ['status' => OrderStatus::Pending->value]],
            ]))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->where('infiniteTable.state.search', 'ORD-2026-0001')
                    ->where('infiniteTable.state.filters.status', null)
                    ->where('infiniteTable.meta.total', 1)
                    ->loadDeferredProps(fn (Assert $reload) => $reload
                        ->where('deferredSkeletonTable.schema.url_param_prefix', 'inf_def')
                        ->where('deferredSkeletonTable.state.search', '')
                        ->where('deferredSkeletonTable.state.filters.status', OrderStatus::Pending->value)
                    )
                );
        } finally {
            config(['inertia.testing.ensure_pages_exist' => $ensurePagesExist]);
        }

        // Direct endpoint request using inf_def prefix resolves inf_def cleanly
        $defResponse = $this->getJson('/demo/infinite-scroll/orders?'.http_build_query([
            'inf_def' => [
                'filters' => ['status' => OrderStatus::Completed->value],
                'per_page' => 25,
            ],
        ]))->assertOk();

        $defResponse->assertJsonPath('schema.url_param_prefix', 'inf_def')
            ->assertJsonPath('state.filters.status', OrderStatus::Completed->value)
            ->assertJsonPath('meta.per_page', 25);

        $this->assertNotEmpty($defResponse->json('data'));
        foreach ($defResponse->json('data') as $row) {
            $this->assertSame(OrderStatus::Completed->value, $row['cells']['status']);
        }
    }

    public function test_delay_ms_clamps_inputs_strictly_and_never_sleeps_during_unit_tests(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $this->assertSame(0, InfiniteScrollOrdersTable::resolveDelayMs(Request::create('/demo/infinite-scroll/orders')));
        $this->assertSame(0, InfiniteScrollOrdersTable::resolveDelayMs(Request::create('/demo/infinite-scroll/orders', 'GET', ['delay_ms' => ''])));
        $this->assertSame(0, InfiniteScrollOrdersTable::resolveDelayMs(Request::create('/demo/infinite-scroll/orders', 'GET', ['delay_ms' => 'abc'])));
        $this->assertSame(0, InfiniteScrollOrdersTable::resolveDelayMs(Request::create('/demo/infinite-scroll/orders', 'GET', ['delay_ms' => '12.5'])));
        $this->assertSame(0, InfiniteScrollOrdersTable::resolveDelayMs(Request::create('/demo/infinite-scroll/orders', 'GET', ['delay_ms' => ['400']])));
        $this->assertSame(0, InfiniteScrollOrdersTable::resolveDelayMs(Request::create('/demo/infinite-scroll/orders', 'GET', ['delay_ms' => '-50'])));
        $this->assertSame(0, InfiniteScrollOrdersTable::resolveDelayMs(Request::create('/demo/infinite-scroll/orders', 'GET', ['delay_ms' => '0'])));
        $this->assertSame(400, InfiniteScrollOrdersTable::resolveDelayMs(Request::create('/demo/infinite-scroll/orders', 'GET', ['delay_ms' => '400'])));
        $this->assertSame(1200, InfiniteScrollOrdersTable::resolveDelayMs(Request::create('/demo/infinite-scroll/orders', 'GET', ['delay_ms' => '1200'])));
        $this->assertSame(1500, InfiniteScrollOrdersTable::resolveDelayMs(Request::create('/demo/infinite-scroll/orders', 'GET', ['delay_ms' => '9999'])));

        $startedAt = hrtime(true);
        $this->getJson('/demo/infinite-scroll/orders?delay_ms=1500')
            ->assertOk()
            ->assertJsonPath('meta.mode', 'load_more');
        $elapsedMs = (hrtime(true) - $startedAt) / 1_000_000;

        $this->assertLessThan(1000, $elapsedMs);
    }
}
