<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Team;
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
            'team_id' => null,
            'customer_id' => null,
            'order_number' => sprintf('ORD-%06d', fake()->unique()->numberBetween(100000, 999999)),
            'customer_name' => fake()->name(),
            'customer_email' => fake()->safeEmail(),
            'category' => fake()->randomElement(OrderCategory::cases()),
            'status' => fake()->randomElement(OrderStatus::cases()),
            'items_count' => fake()->numberBetween(1, 12),
            'amount_cents' => fake()->numberBetween(1500, 450000),
            'currency' => 'USD',
            'ordered_at' => CarbonImmutable::instance(fake()->dateTimeBetween('-90 days', 'now'))->utc(),
            'shipped_at' => null,
            'notes' => null,
            'metadata' => null,
            'sort_order' => 0,
        ];
    }

    public function forTeam(Team|int $team): static
    {
        return $this->state(fn (array $attributes): array => [
            'team_id' => $team instanceof Team ? $team->id : $team,
        ]);
    }

    public function forCustomer(Customer $customer): static
    {
        return $this->state(fn (array $attributes): array => [
            'team_id' => $customer->team_id,
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
            'customer_email' => $customer->email,
        ]);
    }
}
