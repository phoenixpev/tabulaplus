<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Tag;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Tag>
 */
class TagFactory extends Factory
{
    protected $model = Tag::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $seq = fake()->unique()->numberBetween(1, 999999);
        $name = sprintf('%s %d', ucfirst(fake()->word()), $seq);

        return [
            'name' => $name,
            'slug' => fn (array $attributes): string => Str::slug((string) $attributes['name']),
            'color' => fake()->randomElement(['slate', 'indigo', 'emerald', 'amber', 'rose', 'sky', 'violet']),
        ];
    }
}
