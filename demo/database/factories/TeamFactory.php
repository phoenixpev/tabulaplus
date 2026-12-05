<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Team;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Team>
 */
class TeamFactory extends Factory
{
    protected $model = Team::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $seq = fake()->unique()->numberBetween(1, 999999);
        $name = sprintf('%s Division %d', fake()->city(), $seq);

        return [
            'name' => $name,
            'slug' => Str::slug($name),
            'region' => fake()->randomElement(['North America', 'Europe', 'APAC', 'LATAM']),
        ];
    }
}
