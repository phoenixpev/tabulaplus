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

    public function highlightWhenPast(string $tone, ?string $tooltip = null): static
    {
        $this->highlightRules[] = [
            'kind' => 'date_past',
            'operator' => '',
            'value' => null,
            'tone' => $tone,
            'tooltip' => $tooltip,
        ];

        return $this;
    }

    public function highlightWhenFuture(string $tone, ?string $tooltip = null): static
    {
        $this->highlightRules[] = [
            'kind' => 'date_future',
            'operator' => '',
            'value' => null,
            'tone' => $tone,
            'tooltip' => $tooltip,
        ];

        return $this;
    }

    public function highlightWhenToday(string $tone, ?string $tooltip = null): static
    {
        $this->highlightRules[] = [
            'kind' => 'date_today',
            'operator' => '',
            'value' => null,
            'tone' => $tone,
            'tooltip' => $tooltip,
        ];

        return $this;
    }

    public function highlightWhenWithinDays(int $days, string $tone, ?string $tooltip = null): static
    {
        $this->highlightRules[] = [
            'kind' => 'date_within_days',
            'operator' => '',
            'value' => null,
            'tone' => $tone,
            'tooltip' => $tooltip,
            'days' => $days,
        ];

        return $this;
    }
}
