<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Tabula\Automations\ScheduleCadence;
use Tabula\Enums\ScheduleCadencePreset;
use Tabula\Tests\TestCase;

final class ScheduleCadenceTest extends TestCase
{
    public function test_compiles_all_five_presets_into_deterministic_five_field_cron_expressions(): void
    {
        $hourly = ScheduleCadence::validateInput(
            ['preset' => 'hourly', 'minute' => 25],
            'UTC',
            ScheduleCadencePreset::cases(),
            60,
        )['cadence'];
        $this->assertSame('25 * * * *', $hourly->toCronExpression());
        $this->assertNull($hourly->hour);

        $daily = ScheduleCadence::validateInput(
            ['preset' => 'daily', 'hour' => 8, 'minute' => 15],
            'UTC',
            ScheduleCadencePreset::cases(),
            60,
        )['cadence'];
        $this->assertSame('15 8 * * *', $daily->toCronExpression());

        $weekdays = ScheduleCadence::validateInput(
            ['preset' => 'weekdays', 'hour' => 9, 'minute' => 30],
            'UTC',
            ScheduleCadencePreset::cases(),
            60,
        )['cadence'];
        $this->assertSame('30 9 * * 1-5', $weekdays->toCronExpression());

        $weekly = ScheduleCadence::validateInput(
            ['preset' => 'weekly', 'hour' => 10, 'minute' => 0, 'day_of_week' => 1],
            'UTC',
            ScheduleCadencePreset::cases(),
            60,
        )['cadence'];
        $this->assertSame('0 10 * * 1', $weekly->toCronExpression());

        $monthly = ScheduleCadence::validateInput(
            ['preset' => 'monthly', 'hour' => 7, 'minute' => 45, 'day_of_month' => 28],
            'UTC',
            ScheduleCadencePreset::cases(),
            60,
        )['cadence'];
        $this->assertSame('45 7 28 * *', $monthly->toCronExpression());
    }

    public function test_rejects_raw_cron_invalid_bounds_disallowed_presets_and_invalid_timezones(): void
    {
        $invalidCases = [
            [['preset' => 'daily', 'hour' => 8, 'minute' => 0, 'cron' => '* * * * *'], 'UTC', ScheduleCadencePreset::cases(), 60, 'cadence'],
            [['preset' => 'hourly', 'minute' => 0], 'UTC', ScheduleCadencePreset::cases(), 120, 'cadence.preset'],
            [['preset' => 'hourly', 'minute' => 0], 'UTC', [ScheduleCadencePreset::Daily], 60, 'cadence.preset'],
            [['preset' => 'monthly', 'hour' => 9, 'minute' => 0, 'day_of_month' => 29], 'UTC', ScheduleCadencePreset::cases(), 60, 'cadence.day_of_month'],
            [['preset' => 'weekly', 'hour' => 9, 'minute' => 0, 'day_of_week' => 7], 'UTC', ScheduleCadencePreset::cases(), 60, 'cadence.day_of_week'],
            [['preset' => 'daily', 'hour' => 24, 'minute' => 0], 'UTC', ScheduleCadencePreset::cases(), 60, 'cadence.hour'],
            [['preset' => 'daily', 'hour' => 8, 'minute' => 60], 'UTC', ScheduleCadencePreset::cases(), 60, 'cadence.minute'],
            [['preset' => 'daily', 'hour' => 8, 'minute' => 0], 'Mars/Olympus', ScheduleCadencePreset::cases(), 60, 'timezone'],
        ];

        foreach ($invalidCases as [$cadence, $tz, $presets, $minInterval, $expectedKey]) {
            try {
                ScheduleCadence::validateInput($cadence, $tz, $presets, $minInterval);
                $this->fail("Expected ValidationException for {$expectedKey}");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($expectedKey, $e->errors());
            }
        }
    }

    public function test_forces_zero_time_when_allow_custom_time_is_false(): void
    {
        $result = ScheduleCadence::validateInput(
            ['preset' => 'daily', 'hour' => 14, 'minute' => 45],
            'UTC',
            ScheduleCadencePreset::cases(),
            60,
            allowCustomTime: false,
        );

        $this->assertSame(0, $result['cadence']->hour);
        $this->assertSame(0, $result['cadence']->minute);
        $this->assertSame('0 0 * * *', $result['cadence']->toCronExpression());
    }

    public function test_computes_next_run_at_in_schedule_timezone_converted_to_utc_across_dst(): void
    {
        $cadence = new ScheduleCadence(
            preset: ScheduleCadencePreset::Daily,
            hour: 9,
            minute: 0,
        );

        // Before US DST spring-forward (2026-03-08 02:00 local): EST is UTC-5, so 09:00 EST = 14:00 UTC.
        $beforeDst = CarbonImmutable::parse('2026-03-07T15:00:00Z');
        $nextAfterSpring = $cadence->computeNextRunAt($beforeDst, 'America/New_York');
        // 2026-03-08 is EDT (UTC-4), so 09:00 EDT = 13:00 UTC.
        $this->assertSame('2026-03-08T13:00:00+00:00', $nextAfterSpring->toIso8601String());

        // Before US DST fall-back (2026-11-01 02:00 local): EDT is UTC-4, next day 2026-11-01 09:00 is EST (UTC-5) = 14:00 UTC.
        $beforeFall = CarbonImmutable::parse('2026-10-31T14:00:00Z');
        $nextAfterFall = $cadence->computeNextRunAt($beforeFall, 'America/New_York');
        $this->assertSame('2026-11-01T14:00:00+00:00', $nextAfterFall->toIso8601String());
    }
}
