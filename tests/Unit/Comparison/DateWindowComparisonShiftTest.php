<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Comparison;

use Carbon\CarbonImmutable;
use Tabula\Enums\ComparisonMode;
use Tabula\Query\DateWindowResolver;
use Tabula\Tests\TestCase;

final class DateWindowComparisonShiftTest extends TestCase
{
    public function test_previous_period_and_mom_align_full_months_including_leap_years(): void
    {
        $mar2026Start = CarbonImmutable::parse('2026-03-01 00:00:00', 'UTC');
        $mar2026End = CarbonImmutable::parse('2026-03-31 23:59:59', 'UTC');

        foreach ([ComparisonMode::PreviousPeriod, ComparisonMode::MonthOverMonth] as $mode) {
            $window = DateWindowResolver::resolveComparisonWindow(
                $mar2026Start,
                $mar2026End,
                $mode,
                'ordered_at',
                'date_filter',
            );

            $this->assertSame('2026-03-01', $window['current_start']);
            $this->assertSame('2026-03-31', $window['current_end']);
            $this->assertSame('March 2026', $window['current_label']);
            $this->assertSame('2026-02-01', $window['compare_start']);
            $this->assertSame('2026-02-28', $window['compare_end']);
            $this->assertSame('February 2026', $window['compare_label']);
            $this->assertSame(31, $window['span_days']);
        }

        $mar2024Start = CarbonImmutable::parse('2024-03-01 00:00:00', 'UTC');
        $mar2024End = CarbonImmutable::parse('2024-03-31 23:59:59', 'UTC');

        $leapWindow = DateWindowResolver::resolveComparisonWindow(
            $mar2024Start,
            $mar2024End,
            ComparisonMode::MonthOverMonth,
            'ordered_at',
            'date_filter',
        );

        $this->assertSame('2024-02-01', $leapWindow['compare_start']);
        $this->assertSame('2024-02-29', $leapWindow['compare_end']);
    }

    public function test_month_and_quarter_shifts_do_not_overflow_month_ends(): void
    {
        $mar31 = CarbonImmutable::parse('2026-03-31 00:00:00', 'UTC');
        $momPartial = DateWindowResolver::resolveComparisonWindow(
            $mar31,
            $mar31->endOfDay(),
            ComparisonMode::MonthOverMonth,
            'ordered_at',
            'date_filter',
        );
        $this->assertSame('2026-02-28', $momPartial['compare_start']);
        $this->assertSame('2026-02-28', $momPartial['compare_end']);

        $may31 = CarbonImmutable::parse('2026-05-31 00:00:00', 'UTC');
        $qoqPartial = DateWindowResolver::resolveComparisonWindow(
            $may31,
            $may31->endOfDay(),
            ComparisonMode::QuarterOverQuarter,
            'ordered_at',
            'date_filter',
        );
        $this->assertSame('2026-02-28', $qoqPartial['compare_start']);
        $this->assertSame('2026-02-28', $qoqPartial['compare_end']);

        $q2Start = CarbonImmutable::parse('2026-04-01 00:00:00', 'UTC');
        $q2End = CarbonImmutable::parse('2026-06-30 23:59:59', 'UTC');
        foreach ([ComparisonMode::QuarterOverQuarter, ComparisonMode::PreviousPeriod] as $mode) {
            $qoq = DateWindowResolver::resolveComparisonWindow(
                $q2Start,
                $q2End,
                $mode,
                'ordered_at',
                'date_window',
            );
            $this->assertSame('Q2 2026', $qoq['current_label']);
            $this->assertSame('2026-01-01', $qoq['compare_start']);
            $this->assertSame('2026-03-31', $qoq['compare_end']);
            $this->assertSame('Q1 2026', $qoq['compare_label']);
        }
    }

    public function test_year_over_year_handles_leap_days_and_full_years(): void
    {
        $feb2024Start = CarbonImmutable::parse('2024-02-01 00:00:00', 'UTC');
        $feb2024End = CarbonImmutable::parse('2024-02-29 23:59:59', 'UTC');
        $yoyFull = DateWindowResolver::resolveComparisonWindow(
            $feb2024Start,
            $feb2024End,
            ComparisonMode::YearOverYear,
            'ordered_at',
            'date_filter',
        );
        $this->assertSame('2023-02-01', $yoyFull['compare_start']);
        $this->assertSame('2023-02-28', $yoyFull['compare_end']);

        $feb2025Start = CarbonImmutable::parse('2025-02-01 00:00:00', 'UTC');
        $feb2025End = CarbonImmutable::parse('2025-02-28 23:59:59', 'UTC');
        $yoyIntoLeap = DateWindowResolver::resolveComparisonWindow(
            $feb2025Start,
            $feb2025End,
            ComparisonMode::YearOverYear,
            'ordered_at',
            'date_filter',
        );
        $this->assertSame('2024-02-01', $yoyIntoLeap['compare_start']);
        $this->assertSame('2024-02-29', $yoyIntoLeap['compare_end']);

        $singleLeapDay = CarbonImmutable::parse('2024-02-29 00:00:00', 'UTC');
        $yoyLeapDay = DateWindowResolver::resolveComparisonWindow(
            $singleLeapDay,
            $singleLeapDay->endOfDay(),
            ComparisonMode::YearOverYear,
            'ordered_at',
            'date_filter',
        );
        $this->assertSame('2023-02-28', $yoyLeapDay['compare_start']);
        $this->assertSame('2023-02-28', $yoyLeapDay['compare_end']);

        $full2024 = DateWindowResolver::resolveComparisonWindow(
            CarbonImmutable::parse('2024-01-01 00:00:00', 'UTC'),
            CarbonImmutable::parse('2024-12-31 23:59:59', 'UTC'),
            ComparisonMode::PreviousPeriod,
            'ordered_at',
            'date_filter',
        );
        $this->assertSame('2024', $full2024['current_label']);
        $this->assertSame('2023-01-01', $full2024['compare_start']);
        $this->assertSame('2023-12-31', $full2024['compare_end']);
        $this->assertSame('2023', $full2024['compare_label']);
        $this->assertSame(366, $full2024['span_days']);
    }

    public function test_dst_transitions_and_arbitrary_and_custom_spans(): void
    {
        $dstSpringStart = CarbonImmutable::parse('2026-03-08 00:00:00', 'America/New_York');
        $dstSpringEnd = CarbonImmutable::parse('2026-03-14 23:59:59', 'America/New_York');

        $dstWindow = DateWindowResolver::resolveComparisonWindow(
            $dstSpringStart,
            $dstSpringEnd,
            ComparisonMode::PreviousPeriod,
            'ordered_at',
            'date_filter',
        );

        $this->assertSame('2026-03-01', $dstWindow['compare_start']);
        $this->assertSame('2026-03-07', $dstWindow['compare_end']);
        // 2026-03-08 00:00:00 EST (-05:00) == 05:00:00 UTC; 2026-03-14 23:59:59 EDT (-04:00) == 2026-03-15 03:59:59 UTC
        $this->assertSame('2026-03-08 05:00:00', $dstWindow['current_utc_start']->toDateTimeString());
        $this->assertSame('2026-03-15 03:59:59', $dstWindow['current_utc_end']->toDateTimeString());
        $this->assertSame('2026-03-01 05:00:00', $dstWindow['compare_utc_start']->toDateTimeString());
        $this->assertSame('2026-03-08 04:59:59', $dstWindow['compare_utc_end']->toDateTimeString());

        // Fall-back DST week in America/New_York (2026-11-01 is 25-hour day, EDT -> EST)
        $fallStart = CarbonImmutable::parse('2026-11-01 00:00:00', 'America/New_York');
        $fallEnd = CarbonImmutable::parse('2026-11-07 23:59:59', 'America/New_York');
        $fallWindow = DateWindowResolver::resolveComparisonWindow(
            $fallStart,
            $fallEnd,
            ComparisonMode::PreviousPeriod,
            'ordered_at',
            'date_filter',
        );
        $this->assertSame('2026-10-25', $fallWindow['compare_start']);
        $this->assertSame('2026-10-31', $fallWindow['compare_end']);
        $this->assertSame('2026-11-01 04:00:00', $fallWindow['current_utc_start']->toDateTimeString());
        $this->assertSame('2026-11-08 04:59:59', $fallWindow['current_utc_end']->toDateTimeString());

        $arbitrary = DateWindowResolver::resolveComparisonWindow(
            CarbonImmutable::parse('2026-03-11 00:00:00', 'UTC'),
            CarbonImmutable::parse('2026-03-20 23:59:59', 'UTC'),
            ComparisonMode::PreviousPeriod,
            'ordered_at',
            'date_filter',
        );
        $this->assertSame('2026-03-01', $arbitrary['compare_start']);
        $this->assertSame('2026-03-10', $arbitrary['compare_end']);
        $this->assertSame(10, $arbitrary['span_days']);

        $customExplicit = DateWindowResolver::resolveComparisonWindow(
            CarbonImmutable::parse('2026-03-01 00:00:00', 'UTC'),
            CarbonImmutable::parse('2026-03-31 23:59:59', 'UTC'),
            ComparisonMode::Custom,
            'ordered_at',
            'date_filter',
            customStartRaw: '2025-11-01',
            customEndRaw: '2025-11-30',
        );
        $this->assertSame('2025-11-01', $customExplicit['compare_start']);
        $this->assertSame('2025-11-30', $customExplicit['compare_end']);

        $customOffset = DateWindowResolver::resolveComparisonWindow(
            CarbonImmutable::parse('2026-03-01 00:00:00', 'UTC'),
            CarbonImmutable::parse('2026-03-28 23:59:59', 'UTC'),
            ComparisonMode::Custom,
            'ordered_at',
            'date_filter',
            customOffsetDays: 28,
        );
        $this->assertSame('2026-02-01', $customOffset['compare_start']);
        $this->assertSame('2026-02-28', $customOffset['compare_end']);
    }
}
