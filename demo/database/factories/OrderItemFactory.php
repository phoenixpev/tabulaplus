<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OrderItem>
 */
class OrderItemFactory extends Factory
{
    protected $model = OrderItem::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'product_id' => Product::factory(),
            'sku' => sprintf('SKU-%06d', fake()->numberBetween(100000, 999999)),
            'name' => ucfirst(fake()->words(3, true)),
            'quantity' => fake()->numberBetween(1, 5),
            'unit_price_cents' => fake()->numberBetween(500, 50000),
            'currency' => 'USD',
        ];
    }
}
