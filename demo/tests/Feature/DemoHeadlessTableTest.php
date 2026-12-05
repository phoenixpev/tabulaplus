<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use App\Models\Order;
use Database\Seeders\DemoShowcaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DemoHeadlessTableTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_renders_demo_headless_inertia_page_with_v1_payload(): void
    {
        $this->seed(DemoShowcaseSeeder::class);

        $shouldExist = is_file(resource_path('js/Pages/Demo/Headless.vue'));

        $this->get(route('demo.headless.page'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/Headless', shouldExist: $shouldExist)
                ->where('headlessOrdersTable.contract_version', 1)
                ->where('headlessOrdersTable.schema.name', 'headless_orders')
                ->where('headlessOrdersTable.schema.inertia_prop', 'headlessOrdersTable')
                ->where('headlessOrdersTable.schema.transport', 'fetch')
                ->where('headlessOrdersTable.schema.pagination_mode', 'offset')
                ->where('headlessOrdersTable.schema.per_page_options', [10, 25, 50])
                ->where('headlessOrdersTable.schema.default_per_page', 10)
                ->where('headlessOrdersTable.schema.default_sort', [
                    ['column' => 'ordered_at', 'direction' => 'desc'],
                ])
                ->has('headlessOrdersTable.schema.columns', 7)
                ->has('headlessOrdersTable.schema.filters', 2)
                ->has('headlessOrdersTable.data', 10)
                ->where('headlessOrdersTable.meta.total', 238)
                ->where('headlessOrdersTable.endpoints.page', '/demo/headless')
                ->where('headlessOrdersTable.endpoints.get', '/demo/headless/data')
                ->has('headlessOrdersTable.data.0.meta', fn (Assert $meta) => $meta
                    ->hasAll(['customer_email', 'currency'])
                )
            );
    }

    public function test_supports_search_status_category_filters_sorting_pagination_and_contract_header(): void
    {
        $match = Order::factory()->create([
            'order_number' => 'ORD-HDL-999',
            'customer_name' => 'Headless Pioneer',
            'customer_email' => 'headless@tabula.test',
            'status' => OrderStatus::Processing,
            'category' => OrderCategory::Services,
            'items_count' => 11,
            'amount_cents' => 89000,
            'currency' => 'USD',
        ]);
        Order::factory()->create([
            'order_number' => 'ORD-HDL-100',
            'customer_name' => 'Other Row',
            'status' => OrderStatus::Completed,
            'category' => OrderCategory::Electronics,
            'items_count' => 2,
            'amount_cents' => 12000,
            'currency' => 'EUR',
        ]);

        $this->getJson('/demo/headless/data?'.http_build_query([
            'search' => 'Headless Pioneer',
            'filters' => [
                'status' => 'processing',
                'category' => 'services',
            ],
            'sort' => [['column' => 'items_count', 'direction' => 'desc']],
        ]), ['X-Tabula-Contract' => '1'])
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.cells.order_number', $match->order_number)
            ->assertJsonPath('data.0.cells.items_count', 11)
            ->assertJsonPath('data.0.meta.customer_email', 'headless@tabula.test');

        $this->getJson('/demo/headless/data?per_page=25&page=1')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 25)
            ->assertJsonPath('meta.total', 2);

        $this->getJson('/demo/headless/data', ['X-Tabula-Contract' => '99'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'contract_mismatch');
    }
}
