<?php

declare(strict_types=1);

namespace Tabula\Columns;

use Tabula\Components\Cells\BooleanCell;
use Tabula\Enums\Alignment;
use Tabula\Enums\WrapMode;

/**
 * Boolean column shorthand pre-wired with BooleanCell, center alignment, and nowrap.
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 *
 * @extends Column<TRow>
 */
class BooleanColumn extends Column
{
    protected function setUp(): void
    {
        $this->component = BooleanCell::make();
        $this->align = Alignment::Center;
        $this->wrap = WrapMode::Nowrap;
    }

    public function trueLabel(string $label): static
    {
        if ($this->component instanceof BooleanCell) {
            $this->component->trueLabel($label);
        }

        return $this;
    }

    public function falseLabel(string $label): static
    {
        if ($this->component instanceof BooleanCell) {
            $this->component->falseLabel($label);
        }

        return $this;
    }
}
