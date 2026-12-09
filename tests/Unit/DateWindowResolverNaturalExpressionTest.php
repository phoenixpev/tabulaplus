<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Carbon\CarbonImmutable;
use Tabula\Query\DateWindowResolver;
use Tabula\Tests\TestCase;
use Tabula\Views\Modes\CalendarView;
use Tabula\Views\Modes\CustomViewMode;
use Tabula\Views\Modes\TimelineView;

final class DateWindowResolverNaturalExpressionTest extends TestCase
{
    public function test_resolves_relative_and_named_calendar_expressions_and_month_end_no_overflow(): void
    {
        $anchor = CarbonImmutable::parse('2026-10-15T14:00:00Z');

        $today = DateWindowResolver::resolveNaturalExpression('today', 'UTC', $anchor);
        $this->assertNotNull($today);
        $this->assertSame('2026-10-15', $today['start']);
        $this->assertSame('2026-10-15', $today['end']);
        $this->assertSame('day', $today['period']);
        $this->assertFalse($today['clamped_period']);

        $tomorrow = DateWindowResolver::resolveNaturalExpression('tomorrow', 'UTC', $anchor);
        $this->assertSame('2026-10-16', $tomorrow['start']);
        $this->assertSame('2026-10-16', $tomorrow['end']);

        $yesterday = DateWindowResolver::resolveNaturalExpression('yesterday', 'UTC', $anchor);
        $this->assertSame('2026-10-14', $yesterday['start']);
        $this->assertSame('2026-10-14', $yesterday['end']);

        $isoDay = DateWindowResolver::resolveNaturalExpression('2026-11-05', 'UTC', $anchor);
        $this->assertNotNull($isoDay);
        $this->assertSame('2026-11-05', $isoDay['start']);
        $this->assertSame('day', $isoDay['period']);

        // 2026-10-15 is Thursday -> ISO Monday Oct 12 .. Sunday Oct 18
        $thisWeek = DateWindowResolver::resolveNaturalExpression('this week', 'UTC', $anchor);
        $this->assertNotNull($thisWeek);
        $this->assertSame('2026-10-12', $thisWeek['start']);
        $this->assertSame('2026-10-18', $thisWeek['end']);
        $this->assertSame('week', $thisWeek['period']);
        $this->assertSame('Oct 12 – Oct 18, 2026 (Week)', $thisWeek['label']);

        $next2Weeks = DateWindowResolver::resolveNaturalExpression('next 2 weeks', 'UTC', $anchor);
        $this->assertNotNull($next2Weeks);
        $this->assertSame('2026-10-16', $next2Weeks['start']);
        $this->assertSame('2026-10-29', $next2Weeks['end']);
        $this->assertSame('week', $next2Weeks['period']);
        $this->assertSame('Oct 16 – Oct 29, 2026 (14 days)', $next2Weeks['label']);

        $last14Days = DateWindowResolver::resolveNaturalExpression('last 14 days', 'UTC', $anchor);
        $this->assertNotNull($last14Days);
        $this->assertSame('2026-10-02', $last14Days['start']);
        $this->assertSame('2026-10-15', $last14Days['end']);
        $this->assertSame('week', $last14Days['period']);

        // Normalization of underscores/hyphens/case
        $underscored = DateWindowResolver::resolveNaturalExpression('Next_Month', 'UTC', $anchor);
        $this->assertNotNull($underscored);
        $this->assertSame('2026-11-01', $underscored['start']);
        $this->assertSame('2026-11-30', $underscored['end']);
        $this->assertSame('November 2026 (Month · 2026-11-01 – 2026-11-30)', $underscored['label']);

        // Month-end no-overflow (non-leap and leap year)
        $jan31NonLeap = DateWindowResolver::resolveNaturalExpression('next month', 'UTC', CarbonImmutable::parse('2026-01-31T10:00:00Z'));
        $this->assertSame('2026-02-01', $jan31NonLeap['start']);
        $this->assertSame('2026-02-28', $jan31NonLeap['end']);

        $jan31Leap = DateWindowResolver::resolveNaturalExpression('next month', 'UTC', CarbonImmutable::parse('2028-01-31T10:00:00Z'));
        $this->assertSame('2028-02-01', $jan31Leap['start']);
        $this->assertSame('2028-02-29', $jan31Leap['end']);

        // Year rollover
        $decNextMonth = DateWindowResolver::resolveNaturalExpression('next month', 'UTC', CarbonImmutable::parse('2026-12-20T10:00:00Z'));
        $this->assertSame('2027-01-01', $decNextMonth['start']);
        $this->assertSame('2027-01-31', $decNextMonth['end']);

        // Quarters, named months, ISO months, years
        $q4 = DateWindowResolver::resolveNaturalExpression('2026-Q4', 'UTC', $anchor);
        $this->assertNotNull($q4);
        $this->assertSame('2026-10-01', $q4['start']);
        $this->assertSame('2026-12-31', $q4['end']);
        $this->assertSame('quarter', $q4['period']);
        $this->assertSame('Q4 2026 (Quarter · 2026-10-01 – 2026-12-31)', $q4['label']);

        $q1 = DateWindowResolver::resolveNaturalExpression('Q1', 'UTC', $anchor);
        $this->assertSame('2026-01-01', $q1['start']);
        $this->assertSame('2026-03-31', $q1['end']);

        $jan2027 = DateWindowResolver::resolveNaturalExpression('January 2027', 'UTC', $anchor);
        $this->assertSame('2027-01-01', $jan2027['start']);
        $this->assertSame('2027-01-31', $jan2027['end']);
        $this->assertSame('month', $jan2027['period']);

        $isoMonth = DateWindowResolver::resolveNaturalExpression('2027-02', 'UTC', $anchor);
        $this->assertSame('2027-02-01', $isoMonth['start']);
        $this->assertSame('2027-02-28', $isoMonth['end']);

        $thisYear = DateWindowResolver::resolveNaturalExpression('this year', 'UTC', $anchor);
        $this->assertSame('2026-01-01', $thisYear['start']);
        $this->assertSame('2026-12-31', $thisYear['end']);
        $this->assertSame('quarter', $thisYear['period']);

        $leapYear = DateWindowResolver::resolveNaturalExpression('2028', 'UTC', $anchor);
        $this->assertSame('2028-01-01', $leapYear['start']);
        $this->assertSame('2028-12-31', $leapYear['end']);
    }

    public function test_clamps_granularity_to_view_mode_supported_periods(): void
    {
        $calendar = CalendarView::make();
        $timeline = TimelineView::make();
        $customWeekMonth = CustomViewMode::make('sprint')->datePaginated(true, ['week', 'month'], 'due_at', 'week');

        $q4Cal = DateWindowResolver::resolveNaturalExpression('Q4 2026', 'America/New_York', null, $calendar);
        $this->assertNotNull($q4Cal);
        $this->assertSame('2026-10-01', $q4Cal['start']);
        $this->assertSame('2026-12-31', $q4Cal['end']);
        $this->assertSame('month', $q4Cal['period']);
        $this->assertSame('quarter', $q4Cal['original_period']);
        $this->assertTrue($q4Cal['clamped_period']);
        $this->assertSame('Q4 2026 (Month · 2026-10-01 – 2026-12-31)', $q4Cal['label']);

        $q4Timeline = DateWindowResolver::resolveNaturalExpression('Q4 2026', 'America/New_York', null, $timeline);
        $this->assertNotNull($q4Timeline);
        $this->assertSame('quarter', $q4Timeline['period']);
        $this->assertFalse($q4Timeline['clamped_period']);

        $dayCustom = DateWindowResolver::resolveNaturalExpression('today', 'UTC', CarbonImmutable::parse('2026-10-15T12:00:00Z'), $customWeekMonth);
        $this->assertNotNull($dayCustom);
        $this->assertSame('week', $dayCustom['period']);
        $this->assertSame('day', $dayCustom['original_period']);
        $this->assertTrue($dayCustom['clamped_period']);
    }

    public function test_dst_spring_forward_fall_back_and_utc_midnight_divergence(): void
    {
        // America/New_York spring forward: 2026-03-08 (23-hour day)
        $nySpring = DateWindowResolver::resolveNaturalExpression(
            'today',
            'America/New_York',
            CarbonImmutable::parse('2026-03-08T15:00:00Z'),
        );
        $this->assertNotNull($nySpring);
        $this->assertSame('2026-03-08', $nySpring['start']);
        $this->assertSame('2026-03-08', $nySpring['end']);
        $this->assertSame('2026-03-08 05:00:00', $nySpring['utc_start']->format('Y-m-d H:i:s'));
        $this->assertSame('2026-03-09 03:59:59', $nySpring['utc_end']->format('Y-m-d H:i:s'));
        $this->assertSame(23, (int) round($nySpring['utc_start']->diffInHours($nySpring['utc_end']->addSecond())));

        // America/New_York fall back: 2026-11-01 (25-hour day)
        $nyFall = DateWindowResolver::resolveNaturalExpression(
            'today',
            'America/New_York',
            CarbonImmutable::parse('2026-11-01T15:00:00Z'),
        );
        $this->assertNotNull($nyFall);
        $this->assertSame('2026-11-01', $nyFall['start']);
        $this->assertSame('2026-11-01 04:00:00', $nyFall['utc_start']->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-02 04:59:59', $nyFall['utc_end']->format('Y-m-d H:i:s'));
        $this->assertSame(25, (int) round($nyFall['utc_start']->diffInHours($nyFall['utc_end']->addSecond())));

        // Europe/Berlin fall back: 2026-10-25 -> "next month" from 2026-10-15 resolves Nov 1..30 in CET (+01:00)
        $berlinNextMonth = DateWindowResolver::resolveNaturalExpression(
            'next month',
            'Europe/Berlin',
            CarbonImmutable::parse('2026-10-15T14:00:00Z'),
        );
        $this->assertNotNull($berlinNextMonth);
        $this->assertSame('2026-11-01', $berlinNextMonth['start']);
        $this->assertSame('2026-11-30', $berlinNextMonth['end']);
        $this->assertSame('2026-10-31 23:00:00', $berlinNextMonth['utc_start']->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-30 22:59:59', $berlinNextMonth['utc_end']->format('Y-m-d H:i:s'));

        // Pacific/Auckland (UTC+13) at 2026-10-31T13:00:00Z is already 2026-11-01 02:00:00 local!
        $aucklandMonth = DateWindowResolver::resolveNaturalExpression(
            'this month',
            'Pacific/Auckland',
            CarbonImmutable::parse('2026-10-31T13:00:00Z'),
        );
        $this->assertNotNull($aucklandMonth);
        $this->assertSame('2026-11-01', $aucklandMonth['start']);
        $this->assertSame('2026-11-30', $aucklandMonth['end']);
    }

    public function test_rejects_out_of_bounds_unrecognized_and_excessive_spans(): void
    {
        $anchor = CarbonImmutable::parse('2026-10-15T12:00:00Z');

        $this->assertNull(DateWindowResolver::resolveNaturalExpression('', 'UTC', $anchor));
        $this->assertNull(DateWindowResolver::resolveNaturalExpression('next 500 days', 'UTC', $anchor));
        $this->assertNull(DateWindowResolver::resolveNaturalExpression('next 367 days', 'UTC', $anchor));
        $this->assertNull(DateWindowResolver::resolveNaturalExpression('next 53 weeks', 'UTC', $anchor));
        $this->assertNull(DateWindowResolver::resolveNaturalExpression('next 13 months', 'UTC', $anchor));
        $this->assertNull(DateWindowResolver::resolveNaturalExpression('next 5 quarters', 'UTC', $anchor));
        $this->assertNull(DateWindowResolver::resolveNaturalExpression('next -2 weeks', 'UTC', $anchor));
        $this->assertNull(DateWindowResolver::resolveNaturalExpression('2026-02-30', 'UTC', $anchor));
        $this->assertNull(DateWindowResolver::resolveNaturalExpression('1969-12-31', 'UTC', $anchor));
        $this->assertNull(DateWindowResolver::resolveNaturalExpression('2101-01-01', 'UTC', $anchor));
        $this->assertNull(DateWindowResolver::resolveNaturalExpression('1969', 'UTC', $anchor));
        $this->assertNull(DateWindowResolver::resolveNaturalExpression('2101', 'UTC', $anchor));
        $this->assertNull(DateWindowResolver::resolveNaturalExpression('1900-01-01..2099-12-31', 'UTC', $anchor));
        $this->assertNull(DateWindowResolver::resolveNaturalExpression('sometime later maybe', 'UTC', $anchor));
        $this->assertNull(DateWindowResolver::resolveNaturalExpression('next year', 'UTC', CarbonImmutable::parse('2100-06-01T12:00:00Z')));
        $this->assertNull(DateWindowResolver::resolveNaturalExpression('last year', 'UTC', CarbonImmutable::parse('1970-06-01T12:00:00Z')));
    }
}
