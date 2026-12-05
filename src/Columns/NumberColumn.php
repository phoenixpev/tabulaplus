<?php

declare(strict_types=1);

namespace Tabula\Columns;

use Tabula\Components\Cells\NumberCell;
use Tabula\Enums\Alignment;
use Tabula\Enums\WrapMode;

/**
 * Numeric column shorthand pre-wired with NumberCell, right alignment, and nowrap.
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 *
 * @extends Column<TRow>
 */
class NumberColumn extends Column
{
    protected function setUp(): void
    {
        $this->component = NumberCell::make();
        $this->align = Alignment::Right;
        $this->wrap = WrapMode::Nowrap;
    }

    public function decimals(int $decimals): static
    {
        if ($this->component instanceof NumberCell) {
            $this->component->decimals($decimals);
        }

        return $this;
    }

    public function prefix(?string $prefix): static
    {
        if ($this->component instanceof NumberCell) {
            $this->component->prefix($prefix);
        }

        return $this;
    }

    public function suffix(?string $suffix): static
    {
        if ($this->component instanceof NumberCell) {
            $this->component->suffix($suffix);
        }

        return $this;
    }

    public function locale(?string $locale): static
    {
        if ($this->component instanceof NumberCell) {
            $this->component->locale($locale);
        }

        return $this;
    }
}
