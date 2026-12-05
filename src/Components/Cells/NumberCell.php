<?php

declare(strict_types=1);

namespace Tabula\Components\Cells;

use Illuminate\Http\Request;
use Tabula\Components\CellComponent;

/**
 * Numeric cell component ("tabula:number") preserving native int/float JSON types.
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 *
 * @extends CellComponent<TRow>
 */
class NumberCell extends CellComponent
{
    protected int $decimals = 0;

    protected ?string $prefix = null;

    protected ?string $suffix = null;

    protected ?string $locale = null;

    public function component(): string
    {
        return 'tabula:number';
    }

    public function decimals(int $decimals): static
    {
        $this->decimals = max(0, $decimals);

        return $this;
    }

    public function prefix(?string $prefix): static
    {
        $this->prefix = $prefix;

        return $this;
    }

    public function suffix(?string $suffix): static
    {
        $this->suffix = $suffix;

        return $this;
    }

    public function locale(?string $locale): static
    {
        $this->locale = $locale;

        return $this;
    }

    public function getLocale(): ?string
    {
        return $this->locale;
    }

    /**
     * @return array{decimals: int, prefix: string|null, suffix: string|null, locale: string|null}
     */
    public function schemaProps(Request $request): array
    {
        return [
            'decimals' => $this->decimals,
            'prefix' => $this->prefix,
            'suffix' => $this->suffix,
            'locale' => $this->locale,
        ];
    }

    public function serializeValue(mixed $value, mixed $row): int|float|null
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_int($value) || is_float($value)) {
            return $value;
        }

        if (is_string($value) && is_numeric($value)) {
            if (! str_contains($value, '.') && stripos($value, 'e') === false && filter_var($value, FILTER_VALIDATE_INT) !== false) {
                return (int) $value;
            }

            return (float) $value;
        }

        return is_numeric($value) ? (float) $value : null;
    }
}
