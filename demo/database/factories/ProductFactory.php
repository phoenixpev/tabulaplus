<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\OrderCategory;
use App\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Product>
 */
class ProductFactory extends Factory
{
    protected $model = Product::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $maxStock = fake()->numberBetween(40, 200);

        return [
            'sku' => sprintf('SKU-%06d', fake()->unique()->numberBetween(100000, 999999)),
            'name' => ucfirst(fake()->words(3, true)),
            'category' => fake()->randomElement(OrderCategory::values()),
            'unit_price_cents' => fake()->numberBetween(500, 150000),
            'currency' => 'USD',
            'stock_qty' => fake()->numberBetween(0, $maxStock),
            'max_stock' => $maxStock,
            'is_active' => true,
            'attributes' => [
                'weight_kg' => fake()->randomFloat(2, 0.2, 25.0),
                'warranty_months' => fake()->randomElement([12, 24, 36]),
            ],
            'sort_order' => 0,
        ];
    }
}
