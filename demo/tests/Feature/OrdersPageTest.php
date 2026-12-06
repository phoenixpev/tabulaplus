<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use App\Models\Order;
use Database\Seeders\OrderSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class OrdersPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_renders_orders_index_inertia_page_with_initial_data_and_filter_options(): void
    {
        $this->seed(OrderSeeder::class);

        $shouldCheckPageFile = is_file(resource_path('js/Pages/Orders/Index.vue'));

        $response = $this->get(route('orders.index'));

        $response->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Orders/Index', shouldExist: $shouldCheckPageFile)
                ->where('appName', config('app.name'))
                ->has('initialData.data', 10)
                ->where('initialData.meta', [
                    'current_page' => 1,
                    'per_page' => 10,
                    'total' => 60,
                    'last_page' => 6,
                    'from' => 1,
                    'to' => 10,
                ])
                ->where('initialData.query', [
                    'page' => 1,
                    'per_page' => 10,
                    'sort' => 'ordered_at',
                    'direction' => 'desc',
                    'search' => '',
                    'status' => '',
                    'category' => '',
                ])
                ->where('filterOptions', [
                    'statuses' => [
                        ['value' => 'pending', 'label' => 'Pending'],
                        ['value' => 'processing', 'label' => 'Processing'],
                        ['value' => 'completed', 'label' => 'Completed'],
                        ['value' => 'cancelled', 'label' => 'Cancelled'],
                    ],
                    'categories' => [
                        ['value' => 'electronics', 'label' => 'Electronics'],
                        ['value' => 'software', 'label' => 'Software'],
                        ['value' => 'furniture', 'label' => 'Furniture'],
                        ['value' => 'services', 'label' => 'Services'],
                    ],
                    'per_page_options' => [10, 25, 50],
                ])
                ->has('initialData.data.0', fn (Assert $row) => $row
                    ->hasAll([
                        'id',
                        'order_number',
                        'customer_name',
                        'customer_email',
                        'category',
                        'status',
                        'items_count',
                        'amount_cents',
                        'ordered_at',
                    ])
                    ->missing('created_at')
                    ->missing('updated_at')
                )
            );
    }

    public function test_passes_url_query_parameters_into_initial_data_props(): void
    {
        $match = Order::factory()->create([
            'customer_name' => 'Elena Rostova',
            'category' => OrderCategory::Electronics,
            'status' => OrderStatus::Completed,
            'amount_cents' => 42000,
        ]);

        Order::factory()->create([
            'customer_name' => 'Other Customer',
            'category' => OrderCategory::Furniture,
            'status' => OrderStatus::Pending,
            'amount_cents' => 15000,
        ]);

        $shouldCheckPageFile = is_file(resource_path('js/Pages/Orders/Index.vue'));

        $response = $this->get('/orders?'.http_build_query([
            'page' => 1,
            'per_page' => 25,
            'sort' => 'amount_cents',
            'direction' => 'asc',
            'search' => 'elena',
            'status' => 'completed',
            'category' => 'electronics',
        ]));

        $response->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Orders/Index', shouldExist: $shouldCheckPageFile)
                ->has('initialData.data', 1)
                ->where('initialData.data.0.id', $match->id)
                ->where('initialData.meta.per_page', 25)
                ->where('initialData.meta.total', 1)
                ->where('initialData.query', [
                    'page' => 1,
                    'per_page' => 25,
                    'sort' => 'amount_cents',
                    'direction' => 'asc',
                    'search' => 'elena',
                    'status' => 'completed',
                    'category' => 'electronics',
                ])
            );
    }

    public function test_root_blade_template_renders_inertia_root_markup(): void
    {
        $this->get(route('orders.index'))
            ->assertOk()
            ->assertSee('<div id="app"></div>', false)
            ->assertSee('data-page="app"', false);
    }

    public function test_invalid_query_parameters_with_matching_referer_redirect_cleanly_to_orders_index(): void
    {
        $invalidUrl = url('/orders?status=shipped');

        $response = $this
            ->withServerVariables(['HTTP_REFERER' => $invalidUrl])
            ->get('/orders?status=shipped');

        $response->assertRedirect(route('orders.index'));
        $this->assertNotSame($invalidUrl, $response->headers->get('Location'));
        $this->assertNull(parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY));
    }
}
