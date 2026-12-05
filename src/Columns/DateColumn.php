<?php

declare(strict_types=1);

namespace Tabula\Columns;

use Tabula\Components\Cells\DateCell;
use Tabula\Enums\Alignment;
use Tabula\Enums\WrapMode;

/**
 * Date/datetime column shorthand pre-wired with DateCell, right alignment, and nowrap.
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 *
 * @extends Column<TRow>
 */
class DateColumn extends Column
{
    protected function setUp(): void
    {
        $this->component = DateCell::make();
        $this->align = Alignment::Right;
        $this->wrap = WrapMode::Nowrap;
    }

    public function format(string $format = 'date'): static
    {
        if ($this->component instanceof DateCell) {
            $this->component->format($format);
        }

        return $this;
    }

    public function timezone(?string $timezone): static
    {
        if ($this->component instanceof DateCell) {
            $this->component->timezone($timezone);
        }

        return $this;
    }

    public function tooltipFormat(?string $tooltipFormat): static
    {
        if ($this->component instanceof DateCell) {
            $this->component->tooltipFormat($tooltipFormat);
        }

        return $this;
    }
}
