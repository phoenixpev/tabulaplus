<?php

declare(strict_types=1);

namespace App\Tables\Components;

use App\Models\Order;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Tabula\Components\CellComponent;
use Tabula\Components\ComponentInteraction;
use Tabula\Components\ComponentInteractionResult;

/**
 * Interactive 1-5 star priority rating cell component ("demo:priority-rating") persisting to Order::metadata.
 *
 * @template TRow of mixed = Model
 *
 * @extends CellComponent<TRow>
 */
final class PriorityRatingCell extends CellComponent
{
    protected int $maxStars = 5;

    protected bool|Closure $authorize = true;

    public function component(): string
    {
        return 'demo:priority-rating';
    }

    public function maxStars(int $max = 5): static
    {
        $this->maxStars = max(1, $max);

        return $this;
    }

    public function authorize(bool|Closure $auth): static
    {
        $this->authorize = $auth;

        return $this;
    }

    /**
     * @return array{max_stars: int}
     */
    public function schemaProps(Request $request): array
    {
        return [
            'max_stars' => $this->maxStars,
        ];
    }

    public function serializeValue(mixed $value, mixed $row): ?int
    {
        if (! is_numeric($value)) {
            return null;
        }

        return max(1, min($this->maxStars, (int) $value));
    }

    /**
     * @return list<ComponentInteraction<TRow>>
     */
    public function interactions(): array
    {
        return [
            ComponentInteraction::make('rate')
                ->authorize($this->authorize)
                ->rules([
                    'rating' => ['required', 'integer', 'min:1', "max:{$this->maxStars}"],
                ])
                ->transactional(true)
                ->handle(function (mixed $row, array $payload): ComponentInteractionResult {
                    if (! $row instanceof Order) {
                        throw ValidationException::withMessages([
                            'rating' => ['Priority rating can only be updated on Order records.'],
                        ]);
                    }

                    $rating = (int) $payload['rating'];
                    $metadata = is_array($row->metadata) ? $row->metadata : [];
                    $metadata['priority_rating'] = $rating;

                    $row->forceFill(['metadata' => $metadata])->save();
                    $fresh = $row->fresh(['customer', 'team']) ?? $row;

                    return ComponentInteractionResult::updated($fresh)
                        ->message("Rated {$fresh->order_number} {$rating}/{$this->maxStars} priority stars.")
                        ->meta(['rating' => $rating]);
                }),
        ];
    }
}
