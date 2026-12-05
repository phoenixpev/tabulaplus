<?php

declare(strict_types=1);

namespace Tabula\Columns;

use Tabula\Components\Cells\BadgeCell;
use Tabula\Enums\Alignment;
use Tabula\Enums\WrapMode;

/**
 * Badge column shorthand pre-wired with BadgeCell, left alignment, and nowrap.
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 *
 * @extends Column<TRow>
 */
class BadgeColumn extends Column
{
    protected function setUp(): void
    {
        $this->component = BadgeCell::make();
        $this->align = Alignment::Left;
        $this->wrap = WrapMode::Nowrap;
    }

    /**
     * @param  array<int|string, string>  $colors
     */
    public function colors(array $colors): static
    {
        if ($this->component instanceof BadgeCell) {
            $this->component->colors($colors);
        }

        return $this;
    }

    /**
     * @param  array<int|string, string>  $labels
     */
    public function labels(array $labels): static
    {
        if ($this->component instanceof BadgeCell) {
            $this->component->labels($labels);
        }

        return $this;
    }

    public function defaultTone(string $tone): static
    {
        if ($this->component instanceof BadgeCell) {
            $this->component->defaultTone($tone);
        }

        return $this;
    }
}
