<?php

declare(strict_types=1);

namespace App\Tables\Columns;

use App\Tables\Components\OrderMarginCell;
use Illuminate\Database\Eloquent\Model;
use Tabula\Columns\MoneyColumn;
use Tabula\Enums\Alignment;
use Tabula\Enums\WrapMode;

/**
 * Extended MoneyColumn pre-wired with OrderMarginCell, cents mode, dynamic currency column, and margin config.
 *
 * @template TRow of mixed = Model
 *
 * @extends MoneyColumn<TRow>
 */
final class OrderMarginColumn extends MoneyColumn
{
    protected function setUp(): void
    {
        $this->component = OrderMarginCell::make();
        $this->align = Alignment::Right;
        $this->wrap = WrapMode::Nowrap;
        $this->inCents(true);
        $this->currencyColumn('currency');
        $this->sortable(true);
    }

    public function marginPercent(float $percent = 28.0): static
    {
        if ($this->component instanceof OrderMarginCell) {
            $this->component->marginPercent($percent);
        }

        return $this;
    }

    public function highlightAboveCents(int $threshold = 50000): static
    {
        if ($this->component instanceof OrderMarginCell) {
            $this->component->highlightAboveCents($threshold);
        }

        return $this;
    }
}
