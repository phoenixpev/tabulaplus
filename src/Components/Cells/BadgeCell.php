<?php

declare(strict_types=1);

namespace Tabula\Components\Cells;

use Illuminate\Http\Request;
use Tabula\Components\CellComponent;

/**
 * Badge cell component ("tabula:badge") mapping discrete values to semantic tones and display labels.
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 *
 * @extends CellComponent<TRow>
 */
class BadgeCell extends CellComponent
{
    /** @var array<int|string, string> */
    protected array $colors = [];

    /** @var array<int|string, string> */
    protected array $labels = [];

    protected string $defaultTone = 'neutral';

    public function component(): string
    {
        return 'tabula:badge';
    }

    /**
     * @param  array<int|string, string>  $colors
     */
    public function colors(array $colors): static
    {
        $this->colors = $colors;

        return $this;
    }

    /**
     * @param  array<int|string, string>  $labels
     */
    public function labels(array $labels): static
    {
        $this->labels = $labels;

        return $this;
    }

    /**
     * @return array<int|string, string>
     */
    public function getLabels(): array
    {
        return $this->labels;
    }

    public function defaultTone(string $tone): static
    {
        $this->defaultTone = $tone;

        return $this;
    }

    /**
     * @return array{colors: array<int|string, string>, labels: array<int|string, string>, default_tone: string}
     */
    public function schemaProps(Request $request): array
    {
        return [
            'colors' => $this->colors,
            'labels' => $this->labels,
            'default_tone' => $this->defaultTone,
        ];
    }
}
