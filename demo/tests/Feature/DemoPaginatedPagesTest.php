<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Tables\PaginatedPagesOrdersTable;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoShowcaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DemoPaginatedPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_renders_paginated_pages_showcase_with_default_push_and_inertia_schema(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $shouldExist = is_file(resource_path('js/Pages/Demo/PaginatedPages.vue'));

        $this->get(route('demo.paginated-pages.page'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/PaginatedPages', shouldExist: $shouldExist)
                ->where('showcaseMode', [
                    'url_history_mode' => 'push',
                    'transport' => 'inertia',
                ])
                ->where('pageNumber', 1)
                ->where('demoNav.9', [
                    'key' => 'paginated-pages',
                    'label' => 'Paginated Pages',
                    'href' => '/demo/paginated-pages',
                    'milestone' => 'M1',
                    'description' => 'Separate Pages per Pagination & History',
                    'status' => 'live',
                    'active' => true,
                ])
                ->where('paginatedPagesTable.contract_version', 1)
                ->where('paginatedPagesTable.schema.name', 'paginated_pages_orders')
                ->where('paginatedPagesTable.schema.inertia_prop', 'paginatedPagesTable')
                ->where('paginatedPagesTable.schema.url_history_mode', 'push')
                ->where('paginatedPagesTable.schema.transport', 'inertia')
                ->where('paginatedPagesTable.schema.pagination_mode', 'offset')
                ->where('paginatedPagesTable.schema.default_per_page', 10)
                ->where('paginatedPagesTable.schema.per_page_options', [5, 10, 25])
                ->where('paginatedPagesTable.schema.default_sort', [
                    ['column' => 'ordered_at', 'direction' => 'desc'],
                ])
                ->where('paginatedPagesTable.schema.capabilities.row_pinning', true)
                ->where('paginatedPagesTable.schema.capabilities.row_selection', true)
                ->where('paginatedPagesTable.schema.selection.enabled', true)
                ->where('paginatedPagesTable.schema.selection.pin_selected_rows', true)
                ->has('paginatedPagesTable.schema.columns', 7)
                ->where('paginatedPagesTable.schema.columns.0.key', 'order_number')
                ->where('paginatedPagesTable.schema.columns.1.key', 'customer_name')
                ->where('paginatedPagesTable.schema.columns.2.key', 'team_name')
                ->where('paginatedPagesTable.schema.columns.3.key', 'status')
                ->where('paginatedPagesTable.schema.columns.4.key', 'category')
                ->where('paginatedPagesTable.schema.columns.5.key', 'amount_cents')
                ->where('paginatedPagesTable.schema.columns.6.key', 'ordered_at')
                ->has('paginatedPagesTable.schema.filters', 1)
                ->where('paginatedPagesTable.schema.filters.0.key', 'status')
                ->has('paginatedPagesTable.data', 10)
                ->where('paginatedPagesTable.meta.current_page', 1)
                ->where('paginatedPagesTable.meta.total', 238)
                ->where('paginatedPagesTable.endpoints.page', '/demo/paginated-pages')
                ->where('paginatedPagesTable.endpoints.get', '/demo/paginated-pages/data')
                ->has('paginatedPagesTable.data.0.meta', fn (Assert $meta) => $meta
                    ->hasAll(['customer_email', 'currency'])
                )
            );
    }

    public function test_direct_page_requests_return_distinct_paginated_slices_and_page_number_props(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $shouldExist = is_file(resource_path('js/Pages/Demo/PaginatedPages.vue'));
        $keysByPage = [];
        $orderNumbersByPage = [];

        foreach ([1, 2, 3] as $pageNum) {
            $url = $pageNum === 1
                ? '/demo/paginated-pages'
                : "/demo/paginated-pages?page={$pageNum}";

            $payload = null;
            $this->get($url)
                ->assertOk()
                ->assertInertia(function (Assert $page) use ($shouldExist, $pageNum, &$payload): void {
                    $page->component('Demo/PaginatedPages', shouldExist: $shouldExist)
                        ->where('pageNumber', $pageNum)
                        ->where('paginatedPagesTable.meta.current_page', $pageNum)
                        ->has('paginatedPagesTable.data', 10);

                    $payload = $page->toArray()['props']['paginatedPagesTable'];
                });

            $this->assertIsArray($payload);
            $keysByPage[$pageNum] = array_column($payload['data'], '_key');
            $orderNumbersByPage[$pageNum] = array_column(array_column($payload['data'], 'cells'), 'order_number');
        }

        $this->assertEmpty(array_intersect($keysByPage[1], $keysByPage[2]));
        $this->assertEmpty(array_intersect($keysByPage[1], $keysByPage[3]));
        $this->assertEmpty(array_intersect($keysByPage[2], $keysByPage[3]));

        $this->assertEmpty(array_intersect($orderNumbersByPage[1], $orderNumbersByPage[2]));
        $this->assertEmpty(array_intersect($orderNumbersByPage[1], $orderNumbersByPage[3]));
        $this->assertEmpty(array_intersect($orderNumbersByPage[2], $orderNumbersByPage[3]));
    }

    public function test_data_endpoint_paginates_searches_filters_and_honors_session_mode(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        Order::factory()->create([
            'order_number' => 'ORD-PAG-MATCH-900',
            'customer_name' => 'Paginated Needle',
            'customer_email' => 'needle.paginated@example.test',
            'status' => OrderStatus::Processing,
            'ordered_at' => CarbonImmutable::parse('2026-12-05T10:00:00Z'),
        ]);

        $page2Response = $this->getJson('/demo/paginated-pages/data?page=2')
            ->assertOk()
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('schema.url_history_mode', 'push')
            ->assertJsonPath('schema.transport', 'inertia')
            ->assertJsonCount(10, 'data');

        $page1Response = $this->getJson('/demo/paginated-pages/data?page=1')
            ->assertOk()
            ->assertJsonPath('meta.current_page', 1);

        $this->assertEmpty(array_intersect(
            array_column($page1Response->json('data'), '_key'),
            array_column($page2Response->json('data'), '_key'),
        ));

        // Search by customer_email and filter by status
        $this->getJson('/demo/paginated-pages/data?'.http_build_query([
            'search' => 'needle.paginated@example.test',
            'filters' => ['status' => 'processing'],
        ]))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.cells.order_number', 'ORD-PAG-MATCH-900')
            ->assertJsonPath('data.0.meta.customer_email', 'needle.paginated@example.test');
    }

    public function test_mode_endpoint_persists_allowlisted_options_merges_updates_and_rejects_invalid_values(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $this->postJson(route('demo.paginated-pages.mode'), ['url_history_mode' => 'invalid'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['url_history_mode']);

        $this->postJson(route('demo.paginated-pages.mode'), ['transport' => 'fetch'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['transport']);

        $this->post(route('demo.paginated-pages.mode'), [
            'url_history_mode' => 'replace',
            'transport' => 'tanstack-query',
        ])
            ->assertStatus(303)
            ->assertRedirect(route('demo.paginated-pages.page'))
            ->assertSessionHas(PaginatedPagesOrdersTable::SESSION_KEY, [
                'url_history_mode' => 'replace',
                'transport' => 'tanstack-query',
            ]);

        $shouldExist = is_file(resource_path('js/Pages/Demo/PaginatedPages.vue'));

        $this->get(route('demo.paginated-pages.page'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/PaginatedPages', shouldExist: $shouldExist)
                ->where('showcaseMode', [
                    'url_history_mode' => 'replace',
                    'transport' => 'tanstack-query',
                ])
                ->where('paginatedPagesTable.schema.url_history_mode', 'replace')
                ->where('paginatedPagesTable.schema.transport', 'tanstack-query')
            );

        // /data endpoint honors session-backed showcaseMode overrides
        $this->getJson('/demo/paginated-pages/data?page=2')
            ->assertOk()
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('schema.url_history_mode', 'replace')
            ->assertJsonPath('schema.transport', 'tanstack-query');

        // Partial update merges with existing session values
        $this->post(route('demo.paginated-pages.mode'), [
            'url_history_mode' => 'push',
        ])
            ->assertStatus(303)
            ->assertRedirect(route('demo.paginated-pages.page'))
            ->assertSessionHas(PaginatedPagesOrdersTable::SESSION_KEY, [
                'url_history_mode' => 'push',
                'transport' => 'tanstack-query',
            ]);

        // Allowlisted query params override session without mutating session; invalid params fall back cleanly
        $this->get(route('demo.paginated-pages.page', [
            'url_history_mode' => 'invalid_mode',
            'transport' => 'inertia',
        ]))
            ->assertOk()
            ->assertSessionHas(PaginatedPagesOrdersTable::SESSION_KEY, [
                'url_history_mode' => 'push',
                'transport' => 'tanstack-query',
            ])
            ->assertInertia(fn (Assert $page) => $page
                ->where('showcaseMode', [
                    'url_history_mode' => 'push',
                    'transport' => 'inertia',
                ])
                ->where('paginatedPagesTable.schema.url_history_mode', 'push')
                ->where('paginatedPagesTable.schema.transport', 'inertia')
            );
    }

    public function test_showcase_mode_handles_null_and_sessionless_requests_without_throwing(): void
    {
        $table = new PaginatedPagesOrdersTable;

        $this->assertSame([
            'url_history_mode' => 'push',
            'transport' => 'inertia',
        ], $table->showcaseMode(null));

        $this->assertSame([
            'url_history_mode' => 'replace',
            'transport' => 'tanstack-query',
        ], $table->showcaseMode(Request::create('/demo/paginated-pages', 'GET', [
            'url_history_mode' => 'replace',
            'transport' => 'tanstack-query',
        ])));

        $this->assertSame([
            'url_history_mode' => 'push',
            'transport' => 'inertia',
        ], $table->showcaseMode(Request::create('/demo/paginated-pages/data', 'GET', [
            'url_history_mode' => 'invalid',
            'transport' => 'fetch',
        ])));
    }
}
