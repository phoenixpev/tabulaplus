<?php

declare(strict_types=1);

namespace Tabula\Columns;

use Tabula\Components\Cells\TextCell;
use Tabula\Enums\Alignment;
use Tabula\Enums\WrapMode;

/**
 * Text column shorthand pre-wired with TextCell, left alignment, and truncate wrapping.
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 *
 * @extends Column<TRow>
 */
class TextColumn extends Column
{
    protected function setUp(): void
    {
        $this->component = TextCell::make();
        $this->align = Alignment::Left;
        $this->wrap = WrapMode::Truncate;
    }

    public function monospace(bool $enabled = true): static
    {
        if ($this->component instanceof TextCell) {
            $this->component->monospace($enabled);
        }

        return $this;
    }

    public function copyable(bool $enabled = true): static
    {
        if ($this->component instanceof TextCell) {
            $this->component->copyable($enabled);
        }

        return $this;
    }

    public function emptyText(?string $text): static
    {
        if ($this->component instanceof TextCell) {
            $this->component->emptyText($text);
        }

        return $this;
    }
}
