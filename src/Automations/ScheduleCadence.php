<?php

declare(strict_types=1);

namespace Tabula\Automations;

use Carbon\CarbonImmutable;
use Cron\CronExpression;
use DateTimeZone;
use Illuminate\Validation\ValidationException;
use Tabula\Enums\ScheduleCadencePreset;

/**
 * Validated structured cadence configuration compiled deterministically into 5-field cron expressions.
 */
final readonly class ScheduleCadence
{
    public function __construct(
        public ScheduleCadencePreset $preset,
        public ?int $hour,
        public int $minute,
        public ?int $dayOfWeek = null,
        public ?int $dayOfMonth = null,
    ) {}

    public static function isValidTimezone(string $timezone): bool
    {
        /** @var array<string, true>|null $validTimezones */
        static $validTimezones = null;

        $validTimezones ??= array_fill_keys(DateTimeZone::listIdentifiers(), true);

        return isset($validTimezones[$timezone]);
    }

    /**
     * Validate and compile request cadence & timezone inputs against allowlisted presets and min-interval floor.
     *
     * @param  list<ScheduleCadencePreset>  $allowedPresets
     * @return array{cadence: self, timezone: string}
     */
    public static function validateInput(
        mixed $cadenceInput,
        mixed $timezoneInput,
        array $allowedPresets,
        int $minIntervalMinutes,
        bool $allowCustomTime = true,
    ): array {
        if (! is_string($timezoneInput) || trim($timezoneInput) === '' || mb_strlen($timezoneInput) > 64 || ! self::isValidTimezone(trim($timezoneInput))) {
            throw ValidationException::withMessages([
                'timezone' => ['Please choose a valid time zone.'],
            ]);
        }

        $timezone = trim($timezoneInput);

        if (! is_array($cadenceInput)) {
            throw ValidationException::withMessages([
                'cadence' => ['Please provide a valid cadence configuration.'],
            ]);
        }

        if (array_key_exists('cron', $cadenceInput) || array_key_exists('cron_expression', $cadenceInput)) {
            throw ValidationException::withMessages([
                'cadence' => ['Raw cron expressions are not permitted.'],
            ]);
        }

        $rawPreset = $cadenceInput['preset'] ?? null;
        $preset = is_string($rawPreset) ? ScheduleCadencePreset::tryFrom($rawPreset) : null;

        if ($preset === null || ! in_array($preset, $allowedPresets, true)) {
            throw ValidationException::withMessages([
                'cadence.preset' => ['Please choose an allowed cadence preset.'],
            ]);
        }

        if ($preset->minIntervalMinutes() < $minIntervalMinutes) {
            throw ValidationException::withMessages([
                'cadence.preset' => ["The selected cadence exceeds the minimum interval floor of {$minIntervalMinutes} minutes."],
            ]);
        }

        if (! $allowCustomTime) {
            $minute = 0;
            $hour = $preset === ScheduleCadencePreset::Hourly ? null : 0;
        } else {
            if (array_key_exists('minute', $cadenceInput)) {
                $minute = self::parseBoundedInt($cadenceInput['minute'], 0, 59, 'cadence.minute', 'Minute must be between 0 and 59.');
            } else {
                $minute = 0;
            }

            if ($preset === ScheduleCadencePreset::Hourly) {
                $hour = null;
            } else {
                if (! array_key_exists('hour', $cadenceInput)) {
                    throw ValidationException::withMessages([
                        'cadence.hour' => ['Hour is required for the selected cadence.'],
                    ]);
                }

                $hour = self::parseBoundedInt($cadenceInput['hour'], 0, 23, 'cadence.hour', 'Hour must be between 0 and 23.');
            }
        }

        $dayOfWeek = null;

        if ($preset === ScheduleCadencePreset::Weekly) {
            if (! array_key_exists('day_of_week', $cadenceInput)) {
                throw ValidationException::withMessages([
                    'cadence.day_of_week' => ['Day of week is required for weekly schedules.'],
                ]);
            }

            $dayOfWeek = self::parseBoundedInt($cadenceInput['day_of_week'], 0, 6, 'cadence.day_of_week', 'Day of week must be between 0 (Sunday) and 6 (Saturday).');
        }

        $dayOfMonth = null;

        if ($preset === ScheduleCadencePreset::Monthly) {
            if (! array_key_exists('day_of_month', $cadenceInput)) {
                throw ValidationException::withMessages([
                    'cadence.day_of_month' => ['Day of month is required for monthly schedules.'],
                ]);
            }

            $dayOfMonth = self::parseBoundedInt($cadenceInput['day_of_month'], 1, 28, 'cadence.day_of_month', 'Day of month must be between 1 and 28.');
        }

        return [
            'cadence' => new self(
                preset: $preset,
                hour: $hour,
                minute: $minute,
                dayOfWeek: $dayOfWeek,
                dayOfMonth: $dayOfMonth,
            ),
            'timezone' => $timezone,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $preset = ScheduleCadencePreset::tryFrom((string) ($data['preset'] ?? '')) ?? ScheduleCadencePreset::Daily;
        $minute = isset($data['minute']) && is_numeric($data['minute']) ? max(0, min(59, (int) $data['minute'])) : 0;
        $hour = $preset === ScheduleCadencePreset::Hourly
            ? null
            : (isset($data['hour']) && is_numeric($data['hour']) ? max(0, min(23, (int) $data['hour'])) : 0);
        $dayOfWeek = $preset === ScheduleCadencePreset::Weekly
            ? (isset($data['day_of_week']) && is_numeric($data['day_of_week']) ? max(0, min(6, (int) $data['day_of_week'])) : 0)
            : null;
        $dayOfMonth = $preset === ScheduleCadencePreset::Monthly
            ? (isset($data['day_of_month']) && is_numeric($data['day_of_month']) ? max(1, min(28, (int) $data['day_of_month'])) : 1)
            : null;

        return new self(
            preset: $preset,
            hour: $hour,
            minute: $minute,
            dayOfWeek: $dayOfWeek,
            dayOfMonth: $dayOfMonth,
        );
    }

    public function toCronExpression(): string
    {
        return match ($this->preset) {
            ScheduleCadencePreset::Hourly => "{$this->minute} * * * *",
            ScheduleCadencePreset::Daily => "{$this->minute} ".($this->hour ?? 0).' * * *',
            ScheduleCadencePreset::Weekdays => "{$this->minute} ".($this->hour ?? 0).' * * 1-5',
            ScheduleCadencePreset::Weekly => "{$this->minute} ".($this->hour ?? 0).' * * '.($this->dayOfWeek ?? 0),
            ScheduleCadencePreset::Monthly => "{$this->minute} ".($this->hour ?? 0).' '.($this->dayOfMonth ?? 1).' * *',
        };
    }

    public function computeNextRunAt(CarbonImmutable $from, string $timezone = 'UTC'): CarbonImmutable
    {
        $tz = self::isValidTimezone($timezone) ? $timezone : 'UTC';
        $expression = new CronExpression($this->toCronExpression());
        $next = $expression->getNextRunDate(
            currentTime: $from->setTimezone($tz),
            nth: 0,
            allowCurrentDate: false,
            timeZone: $tz,
        );

        return CarbonImmutable::instance($next)->utc();
    }

    /**
     * @return array{
     *     preset: string,
     *     hour: int|null,
     *     minute: int,
     *     day_of_week: int|null,
     *     day_of_month: int|null,
     * }
     */
    public function toArray(): array
    {
        return [
            'preset' => $this->preset->value,
            'hour' => $this->hour,
            'minute' => $this->minute,
            'day_of_week' => $this->dayOfWeek,
            'day_of_month' => $this->dayOfMonth,
        ];
    }

    private static function parseBoundedInt(mixed $value, int $min, int $max, string $field, string $message): int
    {
        if (is_bool($value) || (! is_int($value) && ! (is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1))) {
            throw ValidationException::withMessages([$field => [$message]]);
        }

        $int = (int) $value;

        if ($int < $min || $int > $max) {
            throw ValidationException::withMessages([$field => [$message]]);
        }

        return $int;
    }
}
