<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Enums\TransportMode;
use Tabula\Filters\SelectFilter;
use Tabula\Query\TableRequestValidator;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class UrlPrefixApiPaginationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();

        for ($i = 1; $i <= 12; $i++) {
            $status = match (true) {
                $i <= 6 => 'pending',
                $i <= 10 => 'completed',
                default => 'cancelled',
            };

            Order::create([
                'order_number' => sprintf('ORD-%02d', $i),
                'status' => $status,
                'amount_cents' => $i * 100,
            ]);
        }
    }

    public function test_prefixed_tanstack_and_fetch_tables_paginate_with_flat_query_params_on_json_endpoints(): void
    {
        Route::table('/api/tanstack-orders', EntAutoTanStackOrdersTable::class)->name('api.tanstack_orders');
        Route::table('/orders-page', EntAutoTanStackOrdersTable::class)
            ->name('orders_page')
            ->withPage('Orders/Index', propKey: 'ordersData');
        Route::table('/api/fetch-orders', EntAutoFetchOrdersTable::class)->name('api.fetch_orders');

        foreach (['/api/tanstack-orders', '/orders-page/data', '/api/fetch-orders'] as $endpoint) {
            $page1 = $this->getJson("{$endpoint}?page=1&per_page=5");
            $page1->assertOk()
                ->assertJsonPath('schema.url_param_prefix', 'ent_auto')
                ->assertJsonPath('meta.current_page', 1)
                ->assertJsonPath('state.page', 1)
                ->assertJsonPath('state.per_page', 5)
                ->assertJsonCount(5, 'data');

            $page2 = $this->getJson("{$endpoint}?page=2&per_page=5");
            $page2->assertOk()
                ->assertJsonPath('meta.current_page', 2)
                ->assertJsonPath('state.page', 2)
                ->assertJsonPath('state.per_page', 5)
                ->assertJsonCount(5, 'data');

            $page1Numbers = array_column(array_column($page1->json('data'), 'cells'), 'order_number');
            $page2Numbers = array_column(array_column($page2->json('data'), 'cells'), 'order_number');

            $this->assertSame(['ORD-01', 'ORD-02', 'ORD-03', 'ORD-04', 'ORD-05'], $page1Numbers);
            $this->assertSame(['ORD-06', 'ORD-07', 'ORD-08', 'ORD-09', 'ORD-10'], $page2Numbers);
            $this->assertSame([], array_intersect($page1Numbers, $page2Numbers));

            $page3 = $this->getJson("{$endpoint}?page=3&per_page=5");
            $page3->assertOk()
                ->assertJsonPath('meta.current_page', 3)
                ->assertJsonPath('state.page', 3)
                ->assertJsonCount(2, 'data');

            $page3Numbers = array_column(array_column($page3->json('data'), 'cells'), 'order_number');
            $this->assertSame(['ORD-11', 'ORD-12'], $page3Numbers);
        }
    }

    public function test_prefixed_tanstack_and_fetch_tables_honor_flat_sort_search_and_filters_on_json_endpoints(): void
    {
        Route::table('/api/tanstack-orders', EntAutoTanStackOrdersTable::class)->name('api.tanstack_orders');
        Route::table('/api/fetch-orders', EntAutoFetchOrdersTable::class)->name('api.fetch_orders');

        foreach (['/api/tanstack-orders', '/api/fetch-orders'] as $endpoint) {
            // Flat scalar sort + direction with page 2.
            $scalarSort = $this->getJson("{$endpoint}?sort=order_number&direction=desc&page=2&per_page=5");
            $scalarSort->assertOk()
                ->assertJsonPath('meta.current_page', 2)
                ->assertJsonPath('state.page', 2)
                ->assertJsonPath('state.sort.0.column', 'order_number')
                ->assertJsonPath('state.sort.0.direction', 'desc')
                ->assertJsonCount(5, 'data');

            $this->assertSame(
                ['ORD-07', 'ORD-06', 'ORD-05', 'ORD-04', 'ORD-03'],
                array_column(array_column($scalarSort->json('data'), 'cells'), 'order_number'),
            );

            // Flat structured sort array (TanStack / Fetch buildFlatQueryParams format).
            $arraySort = $this->getJson("{$endpoint}?sort[0][column]=amount_cents&sort[0][direction]=desc&per_page=5");
            $arraySort->assertOk()
                ->assertJsonPath('state.sort.0.column', 'amount_cents')
                ->assertJsonPath('state.sort.0.direction', 'desc')
                ->assertJsonPath('data.0.cells.order_number', 'ORD-12');

            // Flat search.
            $search = $this->getJson("{$endpoint}?search=ORD-1&per_page=5");
            $search->assertOk()
                ->assertJsonPath('state.search', 'ORD-1')
                ->assertJsonCount(3, 'data');
            $this->assertSame(
                ['ORD-10', 'ORD-11', 'ORD-12'],
                array_column(array_column($search->json('data'), 'cells'), 'order_number'),
            );

            // Flat filter.
            $filtered = $this->getJson("{$endpoint}?filters[status]=completed&per_page=5");
            $filtered->assertOk()
                ->assertJsonPath('state.filters.status', 'completed')
                ->assertJsonCount(4, 'data');
            $this->assertSame(
                ['ORD-07', 'ORD-08', 'ORD-09', 'ORD-10'],
                array_column(array_column($filtered->json('data'), 'cells'), 'order_number'),
            );
        }
    }

    public function test_prefixed_params_continue_to_work_and_take_precedence_on_json_endpoints(): void
    {
        Route::table('/api/tanstack-orders', EntAutoTanStackOrdersTable::class)->name('api.tanstack_orders');

        $prefixedOnly = $this->getJson('/api/tanstack-orders?ent_auto[page]=2&ent_auto[per_page]=5');
        $prefixedOnly->assertOk()
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('state.page', 2)
            ->assertJsonPath('data.0.cells.order_number', 'ORD-06');

        // Explicit prefixed array takes precedence over conflicting flat params.
        $precedence = $this->getJson('/api/tanstack-orders?ent_auto[page]=2&ent_auto[filters][status]=pending&page=1&filters[status]=completed&siblings[page]=3');
        $precedence->assertOk()
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('state.page', 2)
            ->assertJsonPath('state.filters.status', 'pending')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.cells.order_number', 'ORD-06');
    }

    public function test_web_page_visits_preserve_strict_prefix_isolation(): void
    {
        Route::table('/orders-web', EntAutoTanStackOrdersTable::class)
            ->name('orders_web')
            ->withPage('Orders/Index', propKey: 'ordersData');

        $table = $this->app->make(EntAutoTanStackOrdersTable::class);
        $config = $table->resolveConfig();
        $validator = $this->app->make(TableRequestValidator::class);

        // 1. Direct validator check in web page visit mode.
        $flatWebState = $validator->validate(
            $table,
            $config,
            Request::create('/orders-web', 'GET', ['page' => '2', 'per_page' => '5']),
            isWebPageVisit: true,
        );
        $this->assertSame(1, $flatWebState->page);

        $prefixedWebState = $validator->validate(
            $table,
            $config,
            Request::create('/orders-web', 'GET', ['ent_auto' => ['page' => '2', 'per_page' => '5']]),
            isWebPageVisit: true,
        );
        $this->assertSame(2, $prefixedWebState->page);

        // 2. AbstractTable::toInertiaProp() ignores unprefixed page=2 and honors ent_auto[page]=2.
        $flatProp = $table->toInertiaProp(Request::create('/dashboard', 'GET', ['page' => '2', 'per_page' => '5']));
        $this->assertSame(1, $flatProp['meta']['current_page']);
        $this->assertSame(1, $flatProp['state']['page']);
        $this->assertSame('ORD-01', $flatProp['data'][0]['cells']['order_number']);

        $prefixedProp = $table->toInertiaProp(Request::create('/dashboard', 'GET', ['ent_auto' => ['page' => '2', 'per_page' => '5']]));
        $this->assertSame(2, $prefixedProp['meta']['current_page']);
        $this->assertSame(2, $prefixedProp['state']['page']);
        $this->assertSame('ORD-06', $prefixedProp['data'][0]['cells']['order_number']);

        // 3. Inertia HTTP visit via TablePageController preserves strict prefix isolation.
        $this->get('/orders-web?page=2&per_page=5', ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonPath('props.ordersData.meta.current_page', 1)
            ->assertJsonPath('props.ordersData.state.page', 1)
            ->assertJsonPath('props.ordersData.data.0.cells.order_number', 'ORD-01');

        $this->get('/orders-web?ent_auto[page]=2&ent_auto[per_page]=5', ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonPath('props.ordersData.meta.current_page', 2)
            ->assertJsonPath('props.ordersData.state.page', 2)
            ->assertJsonPath('props.ordersData.data.0.cells.order_number', 'ORD-06');
    }
}

abstract class BaseEntAutoOrdersTable extends AbstractTable
{
    abstract protected function transportMode(): TransportMode;

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->sortable()->searchable(),
            TextColumn::make('status')->sortable()->searchable(),
            NumberColumn::make('amount_cents')->sortable(),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options([
                'pending' => 'Pending',
                'completed' => 'Completed',
                'cancelled' => 'Cancelled',
            ]),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->urlParamPrefix('ent_auto')
            ->transport($this->transportMode())
            ->perPageOptions([5, 10])
            ->defaultPerPage(5);
    }
}

final class EntAutoTanStackOrdersTable extends BaseEntAutoOrdersTable
{
    protected function transportMode(): TransportMode
    {
        return TransportMode::TanStackQuery;
    }
}

final class EntAutoFetchOrdersTable extends BaseEntAutoOrdersTable
{
    protected function transportMode(): TransportMode
    {
        return TransportMode::Fetch;
    }
}
