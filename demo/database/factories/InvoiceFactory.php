<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\InvoiceStatus;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Invoice>
 */
class InvoiceFactory extends Factory
{
    protected $model = Invoice::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $issuedAt = CarbonImmutable::instance(fake()->dateTimeBetween('-60 days', '-1 day'))->utc();
        $status = fake()->randomElement(InvoiceStatus::cases());

        return [
            'order_id' => Order::factory(),
            'customer_id' => Customer::factory(),
            'invoice_number' => sprintf('INV-%06d', fake()->unique()->numberBetween(100000, 999999)),
            'status' => $status,
            'amount_cents' => fake()->numberBetween(1500, 450000),
            'currency' => 'USD',
            'issued_at' => $issuedAt,
            'due_at' => $issuedAt->addDays(30),
            'paid_at' => fn (array $attributes): ?CarbonImmutable => ($attributes['status'] ?? null) === InvoiceStatus::Paid
                ? $issuedAt->addDays(fake()->numberBetween(1, 14))
                : null,
        ];
    }
}
