<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Customer;
use App\Models\Team;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Customer>
 */
class CustomerFactory extends Factory
{
    protected $model = Customer::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'team_id' => Team::factory(),
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'company' => fake()->company(),
            'avatar_url' => null,
            'tax_id' => sprintf('TAX-%02d-%07d', fake()->numberBetween(10, 99), fake()->numberBetween(1000000, 9999999)),
            'country' => fake()->country(),
            'latitude' => fake()->latitude(),
            'longitude' => fake()->longitude(),
        ];
    }

    public function forTeam(Team|int $team): static
    {
        return $this->state(fn (array $attributes): array => [
            'team_id' => $team instanceof Team ? $team->id : $team,
        ]);
    }
}
