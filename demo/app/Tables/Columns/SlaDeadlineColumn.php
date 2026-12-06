<?php

declare(strict_types=1);

namespace App\Tables\Columns;

use App\Tables\Components\SlaCountdownCell;
use Illuminate\Database\Eloquent\Model;
use Tabula\Columns\Column;
use Tabula\Enums\Alignment;
use Tabula\Enums\NullsPosition;
use Tabula\Enums\WrapMode;

/**
 * Domain-specific SLA column pre-wired with SlaCountdownCell, sorting, alignment, and SLA thresholds.
 *
 * @template TRow of mixed = Model
 *
 * @extends Column<TRow>
 */
final class SlaDeadlineColumn extends Column
{
    protected function setUp(): void
    {
        $this->attribute = 'ordered_at';
        $this->component = SlaCountdownCell::make();
        $this->sortable = true;
        $this->nulls = NullsPosition::Last;
        $this->align = Alignment::Left;
        $this->wrap = WrapMode::Nowrap;

        $this->targetDays(3);
        $this->warnWithinHours(24);
    }

    public function targetDays(int $days = 3): static
    {
        $clamped = max(1, $days);

        if ($this->component instanceof SlaCountdownCell) {
            $this->component->targetDays($clamped);
        }

        $this->meta['sla_target_days'] = $clamped;

        return $this;
    }

    public function warnWithinHours(int $hours = 24): static
    {
        $clamped = max(1, $hours);

        if ($this->component instanceof SlaCountdownCell) {
            $this->component->warnWithinHours($clamped);
        }

        $this->meta['sla_warn_within_hours'] = $clamped;

        return $this;
    }
}
