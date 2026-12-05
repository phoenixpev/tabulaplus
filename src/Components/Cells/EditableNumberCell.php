<?php

declare(strict_types=1);

namespace Tabula\Components\Cells;

use Illuminate\Http\Request;
use Tabula\Components\ComponentInteraction;
use Tabula\Components\Concerns\InteractsWithModelAttribute;

/**
 * Inline editable numeric cell component ("tabula:editable-number") exposing an "update" interaction.
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 *
 * @extends NumberCell<TRow>
 */
class EditableNumberCell extends NumberCell
{
    use InteractsWithModelAttribute;

    protected int|float|null $min = null;

    protected int|float|null $max = null;

    protected int|float|null $step = null;

    protected bool $nullable = false;

    public function component(): string
    {
        return 'tabula:editable-number';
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

    public function step(int|float|null $step): static
    {
        $this->step = $step;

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
     *     min: int|float|null,
     *     max: int|float|null,
     *     step: int|float|null,
     *     nullable: bool,
     * }
     */
    public function schemaProps(Request $request): array
    {
        return [
            ...parent::schemaProps($request),
            'min' => $this->min,
            'max' => $this->max,
            'step' => $this->step,
            'nullable' => $this->nullable,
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
                    $rules = [$this->nullable ? 'nullable' : 'required', 'numeric'];

                    if ($this->min !== null) {
                        $rules[] = "min:{$this->min}";
                    }

                    if ($this->max !== null) {
                        $rules[] = "max:{$this->max}";
                    }

                    return $rules;
                },
                valueCoercer: static function (mixed $value): int|float|null {
                    if ($value === null || $value === '') {
                        return null;
                    }

                    if (is_int($value) || is_float($value)) {
                        return $value;
                    }

                    $str = (string) $value;

                    return str_contains($str, '.') ? (float) $str : (int) $str;
                },
            ),
        ];
    }
}
