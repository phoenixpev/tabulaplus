<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\AuditLog;
use App\Models\Order;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AuditLog>
 */
class AuditLogFactory extends Factory
{
    protected $model = AuditLog::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'order_id' => null,
            'user_id' => null,
            'event' => fake()->randomElement([
                'order.created',
                'order.status_updated',
                'order.exported',
                'customer.tax_id_revealed',
            ]),
            'actor_name' => fake()->name(),
            'description' => fake()->sentence(),
            'context' => [
                'ip' => fake()->ipv4(),
                'source' => 'demo',
            ],
            'created_at' => CarbonImmutable::instance(fake()->dateTimeBetween('-30 days', 'now'))->utc(),
        ];
    }

    public function forOrder(Order|int $order): static
    {
        return $this->state(fn (array $attributes): array => [
            'order_id' => $order instanceof Order ? $order->id : $order,
        ]);
    }

    public function forUser(User $user): static
    {
        return $this->state(fn (array $attributes): array => [
            'user_id' => $user->id,
            'actor_name' => $user->name,
        ]);
    }
}
