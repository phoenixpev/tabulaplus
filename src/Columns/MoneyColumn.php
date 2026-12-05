<?php

declare(strict_types=1);

namespace Tabula\Columns;

use Tabula\Components\Cells\MoneyCell;
use Tabula\Enums\Alignment;
use Tabula\Enums\WrapMode;

/**
 * Currency column shorthand pre-wired with MoneyCell, right alignment, and nowrap.
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 *
 * @extends NumberColumn<TRow>
 */
class MoneyColumn extends NumberColumn
{
    protected function setUp(): void
    {
        $this->component = MoneyCell::make();
        $this->align = Alignment::Right;
        $this->wrap = WrapMode::Nowrap;
    }

    public function currency(string $currency): static
    {
        if ($this->component instanceof MoneyCell) {
            $this->component->currency($currency);
        }

        return $this;
    }

    public function currencyColumn(?string $column): static
    {
        if ($this->component instanceof MoneyCell) {
            $this->component->currencyColumn($column);
        }

        return $this;
    }

    public function inCents(bool $inCents = true): static
    {
        if ($this->component instanceof MoneyCell) {
            $this->component->inCents($inCents);
        }

        return $this;
    }
}
