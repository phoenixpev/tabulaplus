<?php

declare(strict_types=1);

namespace App\Tables\Components;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Tabula\Columns\Column;
use Tabula\Components\Cells\NumberCell;
use Tabula\Components\ComponentInteraction;
use Tabula\Components\ComponentInteractionResult;

/**
 * Consumer-extended cell component ("demo:quantity-stepper") with increment/decrement interactions.
 *
 * @template TRow of mixed = Model
 *
 * @extends NumberCell<TRow>
 */
final class QuantityStepperCell extends NumberCell
{
    protected int $min = 1;

    protected int $max = 999;

    protected ?Closure $saveUsing = null;

    protected bool|Closure $authorize = true;

    public function component(): string
    {
        return 'demo:quantity-stepper';
    }

    public function min(int $min = 1): static
    {
        $this->min = max(0, $min);

        return $this;
    }

    public function max(int $max = 999): static
    {
        $this->max = max($this->min, $max);

        return $this;
    }

    public function saveUsing(Closure $callback): static
    {
        $this->saveUsing = $callback;

        return $this;
    }

    public function authorize(bool|Closure $callback): static
    {
        $this->authorize = $callback;

        return $this;
    }

    public function usesDefaultSave(): bool
    {
        return $this->saveUsing === null;
    }

    /**
     * @return array{
     *     decimals: int,
     *     prefix: string|null,
     *     suffix: string|null,
     *     locale: string|null,
     *     min: int,
     *     max: int,
     * }
     */
    public function schemaProps(Request $request): array
    {
        return [
            ...parent::schemaProps($request),
            'min' => $this->min,
            'max' => $this->max,
        ];
    }

    /**
     * @return list<ComponentInteraction<TRow>>
     */
    public function interactions(): array
    {
        return [
            $this->buildStepInteraction('decrement', -1),
            $this->buildStepInteraction('increment', 1),
        ];
    }

    /**
     * @return ComponentInteraction<TRow>
     */
    private function buildStepInteraction(string $name, int $delta): ComponentInteraction
    {
        return ComponentInteraction::make($name)
            ->authorize($this->authorize)
            ->transactional(true)
            ->handle(function (mixed $row, array $payload, Request $request, ?Column $column) use ($delta): ComponentInteractionResult {
                $rawCurrent = $column !== null ? $column->extractValue($row) : data_get($row, 'items_count');
                $current = is_numeric($rawCurrent) ? (int) $rawCurrent : $this->min;
                $next = max($this->min, min($this->max, $current + $delta));

                if ($this->saveUsing !== null) {
                    $result = ($this->saveUsing)($row, $next, $request, $column);

                    if ($result instanceof ComponentInteractionResult) {
                        return $result;
                    }

                    $fresh = $row instanceof Model ? ($row->fresh() ?? $row) : $row;

                    return ComponentInteractionResult::updated($fresh)
                        ->message("Updated quantity to {$next}.")
                        ->meta(['quantity' => $next]);
                }

                if ($row instanceof Model && $column !== null) {
                    $targetAttribute = $column->hasJsonPath()
                        ? str_replace('.', '->', (string) $column->getJsonPath())
                        : $column->getAttribute();
                    $row->forceFill([$targetAttribute => $next])->save();
                    $fresh = $row->fresh() ?? $row;

                    return ComponentInteractionResult::updated($fresh)
                        ->message("Updated quantity to {$next}.")
                        ->meta(['quantity' => $next]);
                }

                return ComponentInteractionResult::updated($row)
                    ->message("Updated quantity to {$next}.")
                    ->meta(['quantity' => $next]);
            });
    }
}
