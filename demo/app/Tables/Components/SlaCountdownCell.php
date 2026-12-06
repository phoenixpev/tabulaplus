<?php

declare(strict_types=1);

namespace App\Tables\Components;

use App\Enums\OrderStatus;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Tabula\Components\CellComponent;
use Throwable;

/**
 * Display cell component ("demo:sla-countdown") computing per-row SLA status and countdown copy.
 *
 * @template TRow of mixed = Model
 *
 * @extends CellComponent<TRow>
 */
final class SlaCountdownCell extends CellComponent
{
    protected int $targetDays = 3;

    protected int $warnWithinHours = 24;

    public function component(): string
    {
        return 'demo:sla-countdown';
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

    /**
     * @return array{target_days: int, warn_within_hours: int}
     */
    public function schemaProps(Request $request): array
    {
        return [
            'target_days' => $this->targetDays,
            'warn_within_hours' => $this->warnWithinHours,
        ];
    }

    public function serializeValue(mixed $value, mixed $row): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $parsed = $this->toUtcCarbon($value);

        if ($parsed !== null) {
            return $parsed->toIso8601String();
        }

        return is_scalar($value) && trim((string) $value) !== '' ? (string) $value : null;
    }

    /**
     * @param  TRow  $row
     * @return array{state: 'shipped'|'on_track'|'due_soon'|'breached', label: string, detail: string}
     */
    public function resolveForRow(mixed $row): array
    {
        $orderedAt = data_get($row, 'ordered_at');
        $shippedAt = data_get($row, 'shipped_at');
        $rawStatus = data_get($row, 'status');

        $status = $rawStatus instanceof OrderStatus
            ? $rawStatus
            : (is_string($rawStatus) ? OrderStatus::tryFrom($rawStatus) : null);

        $orderedUtc = $this->toUtcCarbon($orderedAt);
        $shippedUtc = $this->toUtcCarbon($shippedAt);

        if ($shippedUtc !== null || ($shippedAt !== null && $shippedAt !== '') || $status === OrderStatus::Completed) {
            $detail = $orderedUtc !== null && $shippedUtc !== null
                ? 'Dispatched in '.max(0, (int) round($orderedUtc->diffInHours($shippedUtc, absolute: true))).'h'
                : 'Completed';

            return [
                'state' => 'shipped',
                'label' => 'Shipped',
                'detail' => $detail,
            ];
        }

        if ($orderedUtc === null) {
            return [
                'state' => 'on_track',
                'label' => 'Pending',
                'detail' => 'No order timestamp',
            ];
        }

        $now = CarbonImmutable::now('UTC')->setMicrosecond(0);
        $breachCutoff = $now->subDays($this->targetDays);
        $warnCutoff = $breachCutoff->addHours($this->warnWithinHours);
        $deadline = $orderedUtc->addDays($this->targetDays);

        if ($orderedUtc->lt($breachCutoff)) {
            $overdueMinutes = max(1, (int) round($deadline->diffInMinutes($now, absolute: true)));
            $overdueHours = (int) floor($overdueMinutes / 60);

            $detail = match (true) {
                $overdueMinutes < 60 => "Overdue by {$overdueMinutes}m",
                $overdueHours < 24 => "Overdue by {$overdueHours}h",
                default => sprintf('Overdue by %dd %dh', intdiv($overdueHours, 24), $overdueHours % 24),
            };

            return [
                'state' => 'breached',
                'label' => 'SLA Breached',
                'detail' => $detail,
            ];
        }

        if ($orderedUtc->lte($warnCutoff)) {
            $remainingMinutes = max(0, (int) round($now->diffInMinutes($deadline, absolute: true)));
            $detail = $remainingMinutes < 60
                ? max(1, $remainingMinutes).'m remaining'
                : ((int) ceil($remainingMinutes / 60)).'h remaining';

            return [
                'state' => 'due_soon',
                'label' => 'Due Soon',
                'detail' => $detail,
            ];
        }

        return [
            'state' => 'on_track',
            'label' => 'On Track',
            'detail' => 'Due '.$deadline->format('M j, H:i').' UTC',
        ];
    }

    /**
     * @param  TRow  $row
     * @return array{state: 'shipped'|'on_track'|'due_soon'|'breached', label: string, detail: string}
     */
    public function rowProps(mixed $row, mixed $value, Request $request): array
    {
        return $this->resolveForRow($row);
    }

    private function toUtcCarbon(mixed $value): ?CarbonImmutable
    {
        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->utc()->setMicrosecond(0);
        }

        if (is_string($value) && trim($value) !== '') {
            try {
                return CarbonImmutable::parse($value, 'UTC')->utc()->setMicrosecond(0);
            } catch (Throwable) {
                return null;
            }
        }

        return null;
    }
}
