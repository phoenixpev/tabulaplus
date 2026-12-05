<?php

declare(strict_types=1);

namespace Tabula\Columns;

use BackedEnum;
use Tabula\Components\Cells\EnumCell;
use Tabula\Enums\Alignment;
use Tabula\Enums\WrapMode;

/**
 * BackedEnum badge column shorthand pre-wired with EnumCell.
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 *
 * @extends BadgeColumn<TRow>
 */
class EnumColumn extends BadgeColumn
{
    protected function setUp(): void
    {
        $this->component = EnumCell::make();
        $this->align = Alignment::Left;
        $this->wrap = WrapMode::Nowrap;
    }

    /**
     * @param  class-string<BackedEnum>  $enumClass
     */
    public function enum(string $enumClass): static
    {
        if ($this->component instanceof EnumCell) {
            $this->component->enum($enumClass);
        }

        return $this;
    }
}
