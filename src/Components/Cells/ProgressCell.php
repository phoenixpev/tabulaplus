<?php

declare(strict_types=1);

namespace Tabula\Components\Cells;

use Illuminate\Http\Request;

/**
 * Horizontal progress bar cell component ("tabula:progress") with tone threshold mapping.
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 *
 * @extends NumberCell<TRow>
 */
class ProgressCell extends NumberCell
{
    protected int|float $min = 0;

    protected int|float $max = 100;

    protected bool $showValue = true;

    protected bool $asPercentage = true;

    /** @var list<array{min: int|float, tone: string}> */
    protected array $thresholds = [];

    public function component(): string
    {
        return 'tabula:progress';
    }

    public function min(int|float $min = 0): static
    {
        $this->min = $min;

        return $this;
    }

    public function max(int|float $max = 100): static
    {
        $this->max = $max;

        return $this;
    }

    public function showValue(bool $show = true): static
    {
        $this->showValue = $show;

        return $this;
    }

    public function asPercentage(bool $enabled = true): static
    {
        $this->asPercentage = $enabled;

        return $this;
    }

    /**
     * @param  array<int|string, string>|list<array{min: int|float, tone: string}>  $map
     */
    public function thresholds(array $map): static
    {
        $normalized = [];

        foreach ($map as $key => $entry) {
            if (is_array($entry) && isset($entry['min'], $entry['tone'])) {
                $normalized[] = [
                    'min' => is_int($entry['min']) || is_float($entry['min']) ? $entry['min'] : (float) $entry['min'],
                    'tone' => (string) $entry['tone'],
                ];

                continue;
            }

            if (is_numeric($key) && is_string($entry)) {
                $minVal = str_contains((string) $key, '.') ? (float) $key : (int) $key;
                $normalized[] = [
                    'min' => $minVal,
                    'tone' => $entry,
                ];
            }
        }

        usort($normalized, static fn (array $a, array $b): int => $a['min'] <=> $b['min']);
        $this->thresholds = $normalized;

        return $this;
    }

    /**
     * @return array{
     *     decimals: int,
     *     prefix: string|null,
     *     suffix: string|null,
     *     locale: string|null,
     *     min: int|float,
     *     max: int|float,
     *     show_value: bool,
     *     as_percentage: bool,
     *     thresholds: list<array{min: int|float, tone: string}>,
     * }
     */
    public function schemaProps(Request $request): array
    {
        return [
            ...parent::schemaProps($request),
            'min' => $this->min,
            'max' => $this->max,
            'show_value' => $this->showValue,
            'as_percentage' => $this->asPercentage,
            'thresholds' => $this->thresholds,
        ];
    }
}
