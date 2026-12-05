<?php

declare(strict_types=1);

namespace Tabula\Components\Cells;

use Illuminate\Http\Request;
use Tabula\Components\ComponentInteraction;
use Tabula\Components\Concerns\InteractsWithModelAttribute;
use Tabula\Support\Iso4217;

/**
 * Currency-aware inline editable money cell component ("tabula:editable-money") with ISO-4217 minor-unit exponents.
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 *
 * @extends MoneyCell<TRow>
 */
class EditableMoneyCell extends MoneyCell
{
    use InteractsWithModelAttribute;

    protected int|float|null $min = null;

    protected int|float|null $max = null;

    protected bool $allowNegative = false;

    protected bool $nullable = false;

    public function component(): string
    {
        return 'tabula:editable-money';
    }

    public function min(int|float|null $min): static
    {
        $this->min = $min;

        return $this;
    }

    public function max(int|float|null $max): static
    {
        $this->max = $max;

        return $this;
    }

    public function allowNegative(bool $enabled = true): static
    {
        $this->allowNegative = $enabled;

        return $this;
    }

    public function nullable(bool $nullable = true): static
    {
        $this->nullable = $nullable;

        return $this;
    }

    /**
     * @return array{
     *     decimals: int,
     *     prefix: string|null,
     *     suffix: string|null,
     *     locale: string|null,
     *     currency: string,
     *     currency_column: string|null,
     *     in_cents: bool,
     *     currency_exponent: int,
     *     min: int|float|null,
     *     max: int|float|null,
     *     allow_negative: bool,
     *     nullable: bool,
     * }
     */
    public function schemaProps(Request $request): array
    {
        return [
            ...parent::schemaProps($request),
            'currency_exponent' => Iso4217::exponent($this->currency),
            'min' => $this->min,
            'max' => $this->max,
            'allow_negative' => $this->allowNegative,
            'nullable' => $this->nullable,
        ];
    }

    /**
     * @return array{currency?: string, currency_exponent?: int}
     */
    public function rowProps(mixed $row, mixed $value, Request $request): array
    {
        $parent = parent::rowProps($row, $value, $request);

        if (! isset($parent['currency'])) {
            return [];
        }

        return [
            ...$parent,
            'currency_exponent' => Iso4217::exponent($parent['currency']),
        ];
    }

    /**
     * @return list<ComponentInteraction<TRow>>
     */
    public function interactions(): array
    {
        return [
            $this->buildAttributeInteraction(
                name: 'update',
                defaultRules: function (): array {
                    $rules = [
                        $this->nullable ? 'nullable' : 'required',
                        $this->inCents ? 'integer' : 'numeric',
                    ];

                    $effectiveMin = $this->min;

                    if (! $this->allowNegative) {
                        $effectiveMin = $effectiveMin !== null ? max(0, $effectiveMin) : 0;
                    }

                    if ($effectiveMin !== null) {
                        $rules[] = "min:{$effectiveMin}";
                    }

                    if ($this->max !== null) {
                        $rules[] = "max:{$this->max}";
                    }

                    return $rules;
                },
                valueCoercer: fn (mixed $value): int|float|null => ($value === null || $value === '')
                    ? null
                    : ($this->inCents ? (int) $value : (float) $value),
            ),
        ];
    }
}
