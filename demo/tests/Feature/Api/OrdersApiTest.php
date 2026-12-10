<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use App\Models\Order;
use Carbon\CarbonImmutable;
use Database\Seeders\OrderSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrdersApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_returns_paginated_orders_with_default_query_and_exact_contract_structure(): void
    {
        $this->seed(OrderSeeder::class);

        $response = $this->getJson(route('api.orders.index'));

        $response->assertOk()
            ->assertJsonCount(10, 'data')
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.per_page', 10)
            ->assertJsonPath('meta.total', 60)
            ->assertJsonPath('meta.last_page', 6)
            ->assertJsonPath('meta.from', 1)
            ->assertJsonPath('meta.to', 10)
            ->assertJsonPath('query', [
                'page' => 1,
                'per_page' => 10,
                'sort' => 'ordered_at',
                'direction' => 'desc',
                'search' => '',
                'status' => '',
                'category' => '',
            ]);

        $firstRow = $response->json('data.0');
        $this->assertSame([
            'id',
            'order_number',
            'customer_name',
            'customer_email',
            'category',
            'status',
            'items_count',
            'amount_cents',
            'ordered_at',
        ], array_keys($firstRow));
    }

    public function test_normalizes_empty_string_query_params_and_trims_search(): void
    {
        Order::factory()->create([
            'customer_name' => 'Alice Mercer',
            'status' => OrderStatus::Completed,
        ]);
        Order::factory()->create([
            'customer_name' => 'Bob Vance',
            'status' => OrderStatus::Pending,
        ]);

        $response = $this->getJson('/api/orders?search=%20%20&status=&category=&sort=&direction=');

        $response->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('query', [
                'page' => 1,
                'per_page' => 10,
                'sort' => 'ordered_at',
                'direction' => 'desc',
                'search' => '',
                'status' => '',
                'category' => '',
            ]);

        $trimmedSearch = $this->getJson('/api/orders?search=%20Alice%20');
        $trimmedSearch->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('query.search', 'Alice')
            ->assertJsonPath('data.0.customer_name', 'Alice Mercer');
    }

    public function test_supports_pagination_and_allowed_per_page_sizes(): void
    {
        $this->seed(OrderSeeder::class);

        $pageTwo = $this->getJson('/api/orders?page=2&per_page=25');
        $pageTwo->assertOk()
            ->assertJsonCount(25, 'data')
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.per_page', 25)
            ->assertJsonPath('meta.total', 60)
            ->assertJsonPath('meta.last_page', 3)
            ->assertJsonPath('meta.from', 26)
            ->assertJsonPath('meta.to', 50);

        $pageTwoOfFifty = $this->getJson('/api/orders?page=2&per_page=50');
        $pageTwoOfFifty->assertOk()
            ->assertJsonCount(10, 'data')
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.per_page', 50)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.from', 51)
            ->assertJsonPath('meta.to', 60);
    }

    public function test_supports_sorting_across_all_allowed_columns_with_id_tie_breaker(): void
    {
        $sameTime = CarbonImmutable::parse('2026-11-10T10:00:00+00:00');

        $a = Order::factory()->create([
            'order_number' => 'ORD-B',
            'customer_name' => 'Zoe',
            'category' => OrderCategory::Software,
            'status' => OrderStatus::Pending,
            'items_count' => 5,
            'amount_cents' => 20000,
            'ordered_at' => $sameTime,
        ]);

        $b = Order::factory()->create([
            'order_number' => 'ORD-A',
            'customer_name' => 'Amy',
            'category' => OrderCategory::Electronics,
            'status' => OrderStatus::Completed,
            'items_count' => 1,
            'amount_cents' => 20000,
            'ordered_at' => $sameTime,
        ]);

        $this->getJson('/api/orders?sort=customer_name&direction=asc')
            ->assertOk()
            ->assertJsonPath('data.0.id', $b->id)
            ->assertJsonPath('data.1.id', $a->id);

        $this->getJson('/api/orders?sort=items_count&direction=desc')
            ->assertOk()
            ->assertJsonPath('data.0.id', $a->id)
            ->assertJsonPath('data.1.id', $b->id);

        // Same amount_cents -> id tie-breaker matches direction
        $this->getJson('/api/orders?sort=amount_cents&direction=asc')
            ->assertOk()
            ->assertJsonPath('data.0.id', $a->id)
            ->assertJsonPath('data.1.id', $b->id);

        $this->getJson('/api/orders?sort=amount_cents&direction=desc')
            ->assertOk()
            ->assertJsonPath('data.0.id', $b->id)
            ->assertJsonPath('data.1.id', $a->id);
    }

    public function test_filters_by_status_category_and_escaped_search(): void
    {
        $target = Order::factory()->create([
            'order_number' => 'ORD-100%_SPECIAL',
            'customer_name' => 'Target Customer',
            'customer_email' => 'target@example.com',
            'category' => OrderCategory::Services,
            'status' => OrderStatus::Processing,
        ]);

        Order::factory()->create([
            'order_number' => 'ORD-1000XSPECIAL',
            'customer_name' => 'Wildcard Bait',
            'customer_email' => 'bait@example.com',
            'category' => OrderCategory::Services,
            'status' => OrderStatus::Processing,
        ]);

        Order::factory()->create([
            'order_number' => 'ORD-100%_SPECIAL_2',
            'customer_name' => 'Wrong Status',
            'category' => OrderCategory::Services,
            'status' => OrderStatus::Completed,
        ]);

        $response = $this->getJson('/api/orders?'.http_build_query([
            'search' => '100%_special',
            'status' => 'processing',
            'category' => 'services',
        ]));

        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $target->id)
            ->assertJsonPath('query.search', '100%_special')
            ->assertJsonPath('query.status', 'processing')
            ->assertJsonPath('query.category', 'services');
    }

    public function test_returns_422_json_with_validation_errors_for_invalid_query_parameters(): void
    {
        $invalidQueries = [
            ['status' => 'shipped'],
            ['category' => 'hardware'],
            ['sort' => 'created_at'],
            ['direction' => 'sideways'],
            ['page' => 0],
            ['page' => 'abc'],
            ['per_page' => 15],
            ['search' => str_repeat('a', 101)],
            ['search' => ['nested']],
            ['status' => ['pending']],
        ];

        foreach ($invalidQueries as $params) {
            $key = array_key_first($params);

            $this->getJson('/api/orders?'.http_build_query($params))
                ->assertUnprocessable()
                ->assertJsonStructure(['message', 'errors' => [$key]]);
        }
    }

    public function test_rejects_excessive_page_numbers_while_allowing_the_upper_bound(): void
    {
        foreach (['10001', '9223372036854775807'] as $invalidPage) {
            $this->getJson('/api/orders?page='.$invalidPage)
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['page'])
                ->assertJsonStructure(['message', 'errors' => ['page']]);
        }

        $this->getJson('/api/orders?page=10000')
            ->assertOk()
            ->assertJsonPath('query.page', 10000);
    }

    public function test_preserves_zero_search_and_allows_hundred_chars_after_trimming(): void
    {
        $zeroOrder = Order::factory()->create([
            'order_number' => 'ORD-007',
            'customer_name' => 'Zero Match',
        ]);
        Order::factory()->create([
            'order_number' => 'ORD-111',
            'customer_name' => 'No Digit Match',
            'customer_email' => 'nodigit@example.test',
        ]);

        $this->getJson('/api/orders?search=0')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $zeroOrder->id)
            ->assertJsonPath('query.search', '0');

        $paddedMax = '  '.str_repeat('z', 100).'  ';
        $this->getJson('/api/orders?'.http_build_query(['search' => $paddedMax]))
            ->assertOk()
            ->assertJsonPath('query.search', str_repeat('z', 100));
    }

    public function test_database_seeder_is_idempotent_and_covers_all_statuses_and_categories(): void
    {
        $this->seed();
        $this->seed();

        $this->assertDatabaseCount('orders', 250);

        foreach (OrderStatus::cases() as $status) {
            $this->assertGreaterThan(0, Order::query()->where('status', $status)->count());
        }

        foreach (OrderCategory::cases() as $category) {
            $this->assertGreaterThan(0, Order::query()->where('category', $category)->count());
        }
    }

    public function test_order_seeder_is_idempotent_and_covers_all_statuses_and_categories(): void
    {
        $this->seed(OrderSeeder::class);
        $this->seed(OrderSeeder::class);

        $this->assertDatabaseCount('orders', 60);

        foreach (OrderStatus::cases() as $status) {
            $this->assertGreaterThan(0, Order::query()->where('status', $status)->count());
        }

        foreach (OrderCategory::cases() as $category) {
            $this->assertGreaterThan(0, Order::query()->where('category', $category)->count());
        }
    }
}
