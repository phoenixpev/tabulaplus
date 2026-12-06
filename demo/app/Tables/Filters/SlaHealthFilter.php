<?php

declare(strict_types=1);

namespace App\Tables\Filters;

use App\Enums\OrderStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Tabula\Filters\SelectFilter;
use Tabula\Query\TableQueryContext;

/**
 * Reusable SLA health filter translating domain states into driver-safe timestamp clauses.
 *
 * @template TRow of Model = Model
 *
 * @extends SelectFilter<TRow>
 */
final class SlaHealthFilter extends SelectFilter
{
    protected int $targetDays = 3;

    protected int $warnWithinHours = 24;

    protected function setUp(): void
    {
        $this->options([
            'breached' => 'SLA Breached',
            'due_soon' => 'Due Soon',
            'on_track' => 'On Track',
            'shipped' => 'Shipped',
        ]);
    }

    public function targetDays(int $days = 3): static
    {
        $this->targetDays = max(1, $days);

        return $this;
    }

    public function warnWithinHours(int $hours = 24): static
    {
        $this->warnWithinHours = max(1, $hours);

        return $this;
    }

    public function apply(Builder $query, mixed $value, TableQueryContext $context): void
    {
        if (! is_string($value) || $value === '') {
            return;
        }

        if ($this->queryCallback !== null) {
            ($this->queryCallback)($query, $value, $context);

            return;
        }

        $model = $query->getModel();
        $shippedColumn = $model->qualifyColumn('shipped_at');
        $statusColumn = $model->qualifyColumn('status');
        $orderedColumn = $model->qualifyColumn('ordered_at');
        $completedValue = OrderStatus::Completed->value;

        if ($value === 'shipped') {
            $query->where(static function (Builder $nested) use ($shippedColumn, $statusColumn, $completedValue): void {
                $nested->whereNotNull($shippedColumn)
                    ->orWhere($statusColumn, $completedValue);
            });

            return;
        }

        $now = CarbonImmutable::parse($context->state->now !== '' ? $context->state->now : 'now', 'UTC')
            ->utc()
            ->setMicrosecond(0);
        $breachCutoff = $now->subDays($this->targetDays);
        $warnCutoff = $breachCutoff->addHours($this->warnWithinHours);

        $query->whereNull($shippedColumn)
            ->where(static function (Builder $nested) use ($statusColumn, $completedValue): void {
                $nested->whereNull($statusColumn)
                    ->orWhere($statusColumn, '!=', $completedValue);
            });

        match ($value) {
            'breached' => $query
                ->whereNotNull($orderedColumn)
                ->where($orderedColumn, '<', $breachCutoff),
            'due_soon' => $query
                ->whereNotNull($orderedColumn)
                ->where($orderedColumn, '>=', $breachCutoff)
                ->where($orderedColumn, '<=', $warnCutoff),
            'on_track' => $query->where(static function (Builder $nested) use ($orderedColumn, $warnCutoff): void {
                $nested->where($orderedColumn, '>', $warnCutoff)
                    ->orWhereNull($orderedColumn);
            }),
            default => null,
        };
    }
}
