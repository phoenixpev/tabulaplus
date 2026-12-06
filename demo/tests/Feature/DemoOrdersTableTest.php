<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderItem;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoShowcaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DemoOrdersTableTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_renders_demo_orders_inertia_page_with_v1_payload_and_showcase_props(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $shouldExist = is_file(resource_path('js/Pages/Demo/Orders.vue'));

        $this->get(route('demo.orders.page'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/Orders', shouldExist: $shouldExist)
                ->where('showcase', [
                    'pagination_mode' => 'offset',
                    'count_strategy' => 'exact',
                    'transport_mode' => 'tanstack-query',
                    'url_history_mode' => 'replace',
                ])
                ->where('ordersTable.contract_version', 1)
                ->where('ordersTable.schema.name', 'orders')
                ->where('ordersTable.schema.inertia_prop', 'ordersTable')
                ->where('ordersTable.schema.transport', 'tanstack-query')
                ->where('ordersTable.schema.pagination_mode', 'offset')
                ->where('ordersTable.schema.default_per_page', 10)
                ->where('ordersTable.schema.per_page_options', [10, 25, 50])
                ->where('ordersTable.schema.default_sort', [
                    ['column' => 'ordered_at', 'direction' => 'desc'],
                ])
                ->where('ordersTable.schema.capabilities.multi_sort', true)
                ->where('ordersTable.schema.capabilities.max_sort_columns', 3)
                ->where('ordersTable.schema.capabilities.highlight_search', true)
                ->has('ordersTable.schema.columns', 9)
                ->has('ordersTable.schema.filters', 7)
                ->has('ordersTable.data', 10)
                ->where('ordersTable.meta.total', 238)
                ->where('ordersTable.endpoints.page', '/demo/orders')
                ->where('ordersTable.endpoints.get', '/demo/orders/data')
                ->has('ordersTable.data.0.meta', fn (Assert $meta) => $meta
                    ->hasAll(['customer_email', 'currency', 'team_name'])
                )
            );
    }

    public function test_supports_search_and_all_seven_m1_filters(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        // Search across order_number, customer_name, customer_email with wildcard escaping
        $specialOrder = Order::factory()->create([
            'order_number' => 'ORD-SPEC-100%_X',
            'customer_name' => 'Zelda Vanguard',
            'customer_email' => 'zelda.unique@example.test',
            'status' => OrderStatus::Completed,
            'category' => OrderCategory::Software,
            'amount_cents' => 35000,
            'currency' => 'EUR',
            'metadata' => ['priority_tier' => 'vip'],
            'ordered_at' => CarbonImmutable::parse('2026-12-03T12:00:00Z'),
        ]);
        Order::factory()->create([
            'order_number' => 'ORD-SPEC-1000AX',
            'customer_name' => 'Bait Row',
            'customer_email' => 'bait@example.test',
            'ordered_at' => CarbonImmutable::parse('2026-10-01T12:00:00Z'),
        ]);

        $this->getJson('/demo/orders/data?'.http_build_query(['search' => '100%_X']))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.cells.order_number', 'ORD-SPEC-100%_X');

        $this->getJson('/demo/orders/data?'.http_build_query(['search' => 'zelda.unique@example.test']))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.meta.customer_email', 'zelda.unique@example.test');

        // 1. SelectFilter (status) + 2. MultiSelectFilter (category)
        $selectResponse = $this->getJson('/demo/orders/data?'.http_build_query([
            'filters' => [
                'status' => 'completed',
                'category' => ['electronics', 'software'],
            ],
            'per_page' => 50,
        ]))
            ->assertOk()
            ->assertJsonPath('state.filters.status', 'completed')
            ->assertJsonPath('state.filters.category', ['electronics', 'software']);

        $selectRows = $selectResponse->json('data');
        $this->assertNotEmpty($selectRows);
        foreach ($selectRows as $row) {
            $this->assertSame('completed', $row['cells']['status']);
            $this->assertContains($row['cells']['category'], ['electronics', 'software']);
        }

        // 3. BooleanFilter (is_priority)
        $vipResponse = $this->getJson('/demo/orders/data?'.http_build_query([
            'filters' => ['is_priority' => 'true'],
            'per_page' => 50,
        ]))->assertOk();
        foreach ($vipResponse->json('data') as $row) {
            $this->assertTrue($row['cells']['is_priority']);
        }

        $nonVipResponse = $this->getJson('/demo/orders/data?'.http_build_query([
            'filters' => ['is_priority' => 'false'],
            'per_page' => 50,
        ]))->assertOk();
        foreach ($nonVipResponse->json('data') as $row) {
            $this->assertFalse($row['cells']['is_priority']);
        }

        // 4. DateRangeFilter (DatePreset::Last7Days)
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-05T12:00:00Z'));
        $last7Response = $this->getJson('/demo/orders/data?'.http_build_query([
            'filters' => ['ordered_at' => ['preset' => 'last_7_days']],
            'per_page' => 50,
        ]))->assertOk();
        $cutoff = CarbonImmutable::parse('2026-11-29T00:00:00Z');
        foreach ($last7Response->json('data') as $row) {
            $this->assertGreaterThanOrEqual(
                $cutoff->timestamp,
                CarbonImmutable::parse($row['cells']['ordered_at'])->timestamp,
            );
        }
        $this->assertGreaterThan(0, $last7Response->json('meta.total'));
        $this->assertLessThan(238, $last7Response->json('meta.total'));

        // 5. NumberRangeFilter (amount_cents with multiplier(100): $340..$360 -> 34000..36000 cents)
        $amountResponse = $this->getJson('/demo/orders/data?'.http_build_query([
            'filters' => ['amount_cents' => ['min' => 340, 'max' => 360]],
            'per_page' => 50,
        ]))->assertOk();
        $this->assertContains(
            $specialOrder->order_number,
            array_column(array_column($amountResponse->json('data'), 'cells'), 'order_number'),
        );
        foreach ($amountResponse->json('data') as $row) {
            $this->assertGreaterThanOrEqual(34000, $row['cells']['amount_cents']);
            $this->assertLessThanOrEqual(36000, $row['cells']['amount_cents']);
        }

        // 6. TrashedFilter ('with' and 'only')
        $this->getJson('/demo/orders/data?'.http_build_query([
            'filters' => ['trashed' => 'only'],
        ]))
            ->assertOk()
            ->assertJsonPath('meta.total', 12);

        $this->getJson('/demo/orders/data?'.http_build_query([
            'filters' => ['trashed' => 'with'],
        ]))
            ->assertOk()
            ->assertJsonPath('meta.total', 252);

        // 7. HasRelationFilter ('has', 'doesnt_have', count threshold)
        $this->getJson('/demo/orders/data?'.http_build_query([
            'filters' => ['has_invoices' => 'has'],
        ]))
            ->assertOk()
            ->assertJsonPath('meta.total', 180);

        $this->getJson('/demo/orders/data?'.http_build_query([
            'filters' => ['has_invoices' => 'doesnt_have'],
        ]))
            ->assertOk()
            ->assertJsonPath('meta.total', 60);

        $invoicedOrder = Order::query()->whereHas('invoices')->firstOrFail();
        Invoice::factory()->for($invoicedOrder)->create(['customer_id' => $invoicedOrder->customer_id]);
        $this->getJson('/demo/orders/data?'.http_build_query([
            'filters' => ['has_invoices' => ['op' => 'gte', 'count' => 2]],
        ]))
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.cells.order_number', $invoicedOrder->order_number);
    }

    public function test_supports_multi_sort_count_column_sort_priority_sort_and_portable_nulls_last(): void
    {
        $shippedEarly = Order::factory()->create([
            'order_number' => 'ORD-EARLY',
            'status' => OrderStatus::Completed,
            'shipped_at' => CarbonImmutable::parse('2026-12-01T10:00:00Z'),
            'metadata' => ['priority_tier' => 'standard'],
        ]);
        $shippedLate = Order::factory()->create([
            'order_number' => 'ORD-LATE',
            'status' => OrderStatus::Completed,
            'shipped_at' => CarbonImmutable::parse('2026-12-04T10:00:00Z'),
            'metadata' => ['priority_tier' => 'vip'],
        ]);
        $unshipped = Order::factory()->create([
            'order_number' => 'ORD-NULL',
            'status' => OrderStatus::Pending,
            'shipped_at' => null,
            'metadata' => null,
        ]);

        OrderItem::factory()->count(1)->for($shippedEarly)->create();
        OrderItem::factory()->count(3)->for($shippedLate)->create();
        OrderItem::factory()->count(2)->for($unshipped)->create();

        // Portable NULLS LAST on shipped_at ASC
        $this->getJson('/demo/orders/data?'.http_build_query([
            'sort' => [['column' => 'shipped_at', 'direction' => 'asc']],
        ]))
            ->assertOk()
            ->assertJsonPath('data.0.cells.order_number', 'ORD-EARLY')
            ->assertJsonPath('data.1.cells.order_number', 'ORD-LATE')
            ->assertJsonPath('data.2.cells.order_number', 'ORD-NULL');

        // Portable NULLS LAST on shipped_at DESC (null still last!)
        $this->getJson('/demo/orders/data?'.http_build_query([
            'sort' => [['column' => 'shipped_at', 'direction' => 'desc']],
        ]))
            ->assertOk()
            ->assertJsonPath('data.0.cells.order_number', 'ORD-LATE')
            ->assertJsonPath('data.1.cells.order_number', 'ORD-EARLY')
            ->assertJsonPath('data.2.cells.order_number', 'ORD-NULL');

        // Multi-sort: status ASC, then amount_cents DESC (up to 3 columns)
        $this->getJson('/demo/orders/data?'.http_build_query([
            'sort' => [
                ['column' => 'status', 'direction' => 'asc'],
                ['column' => 'amount_cents', 'direction' => 'desc'],
                ['column' => 'order_number', 'direction' => 'asc'],
            ],
        ]))
            ->assertOk()
            ->assertJsonCount(3, 'state.sort');

        // CountColumn sort on items_count DESC (3, 2, 1)
        $this->getJson('/demo/orders/data?'.http_build_query([
            'sort' => [['column' => 'items_count', 'direction' => 'desc']],
        ]))
            ->assertOk()
            ->assertJsonPath('data.0.cells.order_number', 'ORD-LATE')
            ->assertJsonPath('data.0.cells.items_count', 3)
            ->assertJsonPath('data.1.cells.order_number', 'ORD-NULL')
            ->assertJsonPath('data.1.cells.items_count', 2)
            ->assertJsonPath('data.2.cells.order_number', 'ORD-EARLY')
            ->assertJsonPath('data.2.cells.items_count', 1);

        // JSON priority sort DESC places VIP first
        $this->getJson('/demo/orders/data?'.http_build_query([
            'sort' => [['column' => 'is_priority', 'direction' => 'desc']],
        ]))
            ->assertOk()
            ->assertJsonPath('data.0.cells.order_number', 'ORD-LATE')
            ->assertJsonPath('data.0.cells.is_priority', true);
    }

    public function test_supports_offset_simple_and_cursor_pagination_with_cursor_sort_safety(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        // Simple pagination
        $this->getJson('/demo/orders/data?pagination_mode=simple&page=2&per_page=10')
            ->assertOk()
            ->assertJsonPath('schema.pagination_mode', 'simple')
            ->assertJsonPath('meta.mode', 'simple')
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.total', null)
            ->assertJsonPath('meta.has_more', true)
            ->assertJsonPath('meta.has_previous', true)
            ->assertJsonCount(10, 'data');

        // Cursor pagination disables non-cursor-safe sorts (items_count, is_priority) and traverses cleanly
        $page1 = $this->getJson('/demo/orders/data?pagination_mode=cursor&per_page=10')
            ->assertOk()
            ->assertJsonPath('schema.pagination_mode', 'cursor')
            ->assertJsonPath('meta.mode', 'cursor')
            ->assertJsonPath('meta.has_more', true)
            ->assertJsonCount(10, 'data');

        $columns = collect($page1->json('schema.columns'))->keyBy('key');
        $this->assertFalse($columns->get('items_count')['sortable']);
        $this->assertFalse($columns->get('is_priority')['sortable']);
        $this->assertTrue($columns->get('shipped_at')['sortable']);
        $this->assertTrue($columns->get('ordered_at')['sortable']);

        $nextCursor = $page1->json('meta.next_cursor');
        $this->assertIsString($nextCursor);
        $this->assertNotSame('', $nextCursor);

        $page2 = $this->getJson('/demo/orders/data?'.http_build_query([
            'pagination_mode' => 'cursor',
            'per_page' => 10,
            'cursor' => $nextCursor,
        ]))
            ->assertOk()
            ->assertJsonPath('meta.has_previous', true)
            ->assertJsonCount(10, 'data');

        $page1Keys = array_column($page1->json('data'), '_key');
        $page2Keys = array_column($page2->json('data'), '_key');
        $this->assertEmpty(array_intersect($page1Keys, $page2Keys));
    }

    public function test_supports_all_four_count_strategies_and_contract_version_header(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Cache::flush();

        $this->getJson('/demo/orders/data?count_strategy=exact', ['X-Tabula-Contract' => '1'])
            ->assertOk()
            ->assertJsonPath('meta.total', 238)
            ->assertJsonPath('meta.total_is_estimate', false)
            ->assertJsonPath('meta.total_capped', false);

        $this->getJson('/demo/orders/data?count_strategy=capped')
            ->assertOk()
            ->assertJsonPath('meta.total', 100)
            ->assertJsonPath('meta.total_is_estimate', false)
            ->assertJsonPath('meta.total_capped', true);

        $this->getJson('/demo/orders/data?count_strategy=estimated')
            ->assertOk()
            ->assertJsonPath('meta.total', 100)
            ->assertJsonPath('meta.total_is_estimate', true)
            ->assertJsonPath('meta.total_capped', true);

        $this->getJson('/demo/orders/data?count_strategy=cached')
            ->assertOk()
            ->assertJsonPath('meta.total', 238)
            ->assertJsonPath('meta.total_is_estimate', false)
            ->assertJsonPath('meta.total_capped', false);

        // Contract version mismatch returns 409
        $this->getJson('/demo/orders/data', ['X-Tabula-Contract' => '2'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'contract_mismatch');
    }

    public function test_showcase_endpoint_persists_allowlisted_modes_in_session_and_rejects_invalid_values(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $this->postJson(route('demo.orders.showcase'), ['pagination_mode' => 'invalid'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['pagination_mode']);

        $this->postJson(route('demo.orders.showcase'), ['count_strategy' => 'bogus'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['count_strategy']);

        $this->postJson(route('demo.orders.showcase'), ['transport_mode' => 'graphql'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['transport_mode']);

        $this->postJson(route('demo.orders.showcase'), ['url_history_mode' => 'invalid'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['url_history_mode']);

        $response = $this->post(route('demo.orders.showcase'), [
            'pagination_mode' => 'cursor',
            'count_strategy' => 'capped',
            'transport_mode' => 'fetch',
            'url_history_mode' => 'push',
        ]);

        $response->assertStatus(303)
            ->assertRedirect(route('demo.orders.page'))
            ->assertSessionHas('demo.orders.showcase', [
                'pagination_mode' => 'cursor',
                'count_strategy' => 'capped',
                'transport_mode' => 'fetch',
                'url_history_mode' => 'push',
            ]);

        $shouldExist = is_file(resource_path('js/Pages/Demo/Orders.vue'));

        $this->get(route('demo.orders.page'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/Orders', shouldExist: $shouldExist)
                ->where('showcase', [
                    'pagination_mode' => 'cursor',
                    'count_strategy' => 'capped',
                    'transport_mode' => 'fetch',
                    'url_history_mode' => 'push',
                ])
                ->where('ordersTable.schema.pagination_mode', 'cursor')
                ->where('ordersTable.schema.transport', 'fetch')
                ->where('ordersTable.schema.url_history_mode', 'push')
            );

        // Partial showcase update merges with existing session values.
        $this->post(route('demo.orders.showcase'), ['count_strategy' => 'cached'])
            ->assertStatus(303)
            ->assertRedirect(route('demo.orders.page'))
            ->assertSessionHas('demo.orders.showcase', [
                'pagination_mode' => 'cursor',
                'count_strategy' => 'cached',
                'transport_mode' => 'fetch',
                'url_history_mode' => 'push',
            ]);

        // Allowlisted query parameters override session without mutating session, and invalid query falls back cleanly.
        $this->get(route('demo.orders.page', [
            'pagination_mode' => 'simple',
            'transport_mode' => 'inertia',
            'count_strategy' => 'invalid_value',
            'url_history_mode' => 'replace',
        ]))
            ->assertOk()
            ->assertSessionHas('demo.orders.showcase', [
                'pagination_mode' => 'cursor',
                'count_strategy' => 'cached',
                'transport_mode' => 'fetch',
                'url_history_mode' => 'push',
            ])
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/Orders', shouldExist: $shouldExist)
                ->where('showcase', [
                    'pagination_mode' => 'simple',
                    'count_strategy' => 'cached',
                    'transport_mode' => 'inertia',
                    'url_history_mode' => 'replace',
                ])
                ->where('ordersTable.schema.pagination_mode', 'simple')
                ->where('ordersTable.schema.transport', 'inertia')
                ->where('ordersTable.schema.url_history_mode', 'replace')
            );
    }
}
