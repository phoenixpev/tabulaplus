<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use App\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Order>
 */
class OrderFactory extends Factory
{
    protected $model = Order::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'order_number' => sprintf('ORD-%06d', fake()->unique()->numberBetween(100000, 999999)),
            'customer_name' => fake()->name(),
            'customer_email' => fake()->safeEmail(),
            'category' => fake()->randomElement(OrderCategory::cases()),
            'status' => fake()->randomElement(OrderStatus::cases()),
            'items_count' => fake()->numberBetween(1, 12),
            'amount_cents' => fake()->numberBetween(1500, 450000),
            'ordered_at' => CarbonImmutable::instance(fake()->dateTimeBetween('-90 days', 'now'))->utc(),
        ];
    }
}
