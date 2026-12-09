<?php

declare(strict_types=1);

namespace Tabula\Enums;

/**
 * Allowlisted recurring cadence presets available for self-service scheduled reports and alerts.
 */
enum ScheduleCadencePreset: string
{
    case Hourly = 'hourly';
    case Daily = 'daily';
    case Weekdays = 'weekdays';
    case Weekly = 'weekly';
    case Monthly = 'monthly';

    public function minIntervalMinutes(): int
    {
        return match ($this) {
            self::Hourly => 60,
            self::Daily, self::Weekdays => 1440,
            self::Weekly => 10080,
            self::Monthly => 40320,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Hourly => 'Hourly',
            self::Daily => 'Daily',
            self::Weekdays => 'Weekdays',
            self::Weekly => 'Weekly',
            self::Monthly => 'Monthly',
        };
    }
}
