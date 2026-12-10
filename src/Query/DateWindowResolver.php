<?php

declare(strict_types=1);

namespace Tabula\Query;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeZone;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Tabula\Enums\ComparisonMode;
use Tabula\Support\JsonPathSql;
use Tabula\Views\Modes\TableViewMode;
use Throwable;

/**
 * Resolves timezone-aware date windows, navigation bounds, and SQL range filters for date-paginated view modes.
 */
final class DateWindowResolver
{
    /** @var list<string> */
    public const array PERIODS = ['day', 'week', 'month', 'quarter'];

    public const int MAX_NATURAL_WINDOW_DAYS = 366;

    public const int MIN_YEAR = 1970;

    public const int MAX_YEAR = 2100;

    /** @var array<string, int> */
    private const array MONTH_NAMES = [
        'january' => 1,
        'jan' => 1,
        'february' => 2,
        'feb' => 2,
        'march' => 3,
        'mar' => 3,
        'april' => 4,
        'apr' => 4,
        'may' => 5,
        'june' => 6,
        'jun' => 6,
        'july' => 7,
        'jul' => 7,
        'august' => 8,
        'aug' => 8,
        'september' => 9,
        'sep' => 9,
        'sept' => 9,
        'october' => 10,
        'oct' => 10,
        'november' => 11,
        'nov' => 11,
        'december' => 12,
        'dec' => 12,
    ];

    /**
     * @return array{
     *     period: string,
     *     date_column: string,
     *     start: string,
     *     end: string,
     *     prev_start: string,
     *     prev_end: string,
     *     next_start: string,
     *     next_end: string,
     *     label: string,
     *     utc_start: CarbonImmutable,
     *     utc_end: CarbonImmutable,
     * }
     */
    public static function resolve(TableQueryContext $context, TableViewMode $viewMode): array
    {
        $tz = self::resolveTimezone($context->state->timezone);
        $anchor = self::resolveAnchorNow($context->state->now, $tz);

        $rawStart = self::nonEmptyString($context->state->dateStart);
        $rawEnd = self::nonEmptyString($context->state->dateEnd);
        $rawPeriod = self::nonEmptyString($context->state->datePeriod);

        $period = self::normalizePeriod($rawPeriod, $viewMode->getDefaultDatePeriod());
        $dateColumn = $viewMode->defaultSortColumn() ?? 'created_at';

        $parsedStart = self::parseLocalDate($rawStart, $tz);
        $parsedEnd = self::parseLocalDate($rawEnd, $tz);

        if ($parsedStart !== null && $parsedEnd !== null) {
            $startLocal = $parsedStart->startOfDay();
            $endLocal = $parsedEnd->endOfDay();

            if ($endLocal->lt($startLocal)) {
                $endLocal = $startLocal->endOfDay();
            }
        } elseif ($parsedStart !== null) {
            $startLocal = $parsedStart->startOfDay();
            $endLocal = self::resolveEndFromStart($startLocal, $period);
        } elseif ($parsedEnd !== null) {
            $endLocal = $parsedEnd->endOfDay();
            $startLocal = self::resolveStartFromEnd($endLocal, $period);
        } else {
            [$startLocal, $endLocal] = self::resolveDefaultPeriodBounds($anchor, $period);
        }

        $meta = self::buildWindowMeta($period, $dateColumn, $startLocal, $endLocal);

        return [
            ...$meta,
            'utc_start' => $startLocal->startOfDay()->utc(),
            'utc_end' => $endLocal->endOfDay()->utc(),
        ];
    }

    /**
     * @return array{
     *     period: string,
     *     date_column: string,
     *     start: string,
     *     end: string,
     *     prev_start: string,
     *     prev_end: string,
     *     next_start: string,
     *     next_end: string,
     *     label: string,
     * }
     */
    public static function resolveMeta(TableQueryContext $context, TableViewMode $viewMode): array
    {
        $resolved = self::resolve($context, $viewMode);

        return [
            'period' => $resolved['period'],
            'date_column' => $resolved['date_column'],
            'start' => $resolved['start'],
            'end' => $resolved['end'],
            'prev_start' => $resolved['prev_start'],
            'prev_end' => $resolved['prev_end'],
            'next_start' => $resolved['next_start'],
            'next_end' => $resolved['next_end'],
            'label' => $resolved['label'],
        ];
    }

    /**
     * Deterministically resolve a natural-language or structured calendar window expression
     * in the table's local timezone. Returns null if unrecognized or out of safety bounds.
     *
     * @return array{
     *     start: string,
     *     end: string,
     *     period: 'day'|'week'|'month'|'quarter',
     *     clamped_period: bool,
     *     original_period: 'day'|'week'|'month'|'quarter',
     *     label: string,
     *     expression: string,
     *     utc_start: CarbonImmutable,
     *     utc_end: CarbonImmutable,
     * }|null
     */
    public static function resolveNaturalExpression(
        string $expression,
        string $timezone,
        ?CarbonImmutable $anchorNow = null,
        ?TableViewMode $viewMode = null,
    ): ?array {
        $rawTrimmed = trim($expression);

        if ($rawTrimmed === '' || preg_match('/(?:^|\s)-\s*\d/', $rawTrimmed) === 1) {
            return null;
        }

        $tz = self::resolveTimezone($timezone);
        $anchor = ($anchorNow ?? CarbonImmutable::now('UTC'))->setTimezone($tz);
        $anchorNoon = CarbonImmutable::create($anchor->year, $anchor->month, $anchor->day, 12, 0, 0, $tz);

        if ($anchorNoon === null) {
            return null;
        }

        $normalized = strtolower(trim((string) preg_replace('/[\s_-]+/', ' ', $rawTrimmed)));

        $resolvedBounds = self::matchNaturalBounds($rawTrimmed, $normalized, $anchorNoon, $tz);

        if ($resolvedBounds === null) {
            return null;
        }

        [$startLocal, $endLocal, $originalPeriod] = $resolvedBounds;
        $startLocal = $startLocal->startOfDay();
        $endLocal = $endLocal->endOfDay();

        if ($startLocal->year < self::MIN_YEAR
            || $startLocal->year > self::MAX_YEAR
            || $endLocal->year < self::MIN_YEAR
            || $endLocal->year > self::MAX_YEAR) {
            return null;
        }

        $inclusiveDays = self::countInclusiveCalendarDays($startLocal, $endLocal);

        if ($inclusiveDays < 1 || $inclusiveDays > self::MAX_NATURAL_WINDOW_DAYS) {
            return null;
        }

        $period = $originalPeriod;
        $clampedPeriod = false;

        if ($viewMode !== null) {
            $allowed = $viewMode->supportedDatePeriods();

            if ($allowed !== [] && ! in_array($originalPeriod, $allowed, true)) {
                $clamped = self::clampPeriodToAllowed($originalPeriod, $allowed);

                if ($clamped !== $originalPeriod) {
                    $period = $clamped;
                    $clampedPeriod = true;
                }
            }
        }

        $startStr = $startLocal->toDateString();
        $endStr = $endLocal->toDateString();

        return [
            'start' => $startStr,
            'end' => $endStr,
            'period' => $period,
            'clamped_period' => $clampedPeriod,
            'original_period' => $originalPeriod,
            'label' => self::formatChipLabel($startStr, $endStr, $period, $tz),
            'expression' => $rawTrimmed,
            'utc_start' => $startLocal->startOfDay()->utc(),
            'utc_end' => $endLocal->endOfDay()->utc(),
        ];
    }

    /**
     * Format a clear human-readable preview chip label for a date window.
     * Example: "November 2026 (Month · 2026-11-01 – 2026-11-30)" or "Q4 2026 (Quarter · 2026-10-01 – 2026-12-31)".
     */
    public static function formatChipLabel(
        string $start,
        string $end,
        ?string $period,
        string $timezone = 'UTC',
    ): string {
        $tz = self::resolveTimezone($timezone);
        $startStr = trim($start);
        $endStr = trim($end);
        $normalizedPeriod = $period !== null && trim($period) !== '' ? strtolower(trim($period)) : null;
        $periodLabel = $normalizedPeriod !== null ? ucfirst($normalizedPeriod) : null;

        if ($startStr === '' && $endStr === '') {
            return $periodLabel ?? 'Cleared';
        }

        $startLocal = self::parseStrictIsoDate($startStr, $tz) ?? self::parseLocalDate($startStr, $tz);
        $endLocal = self::parseStrictIsoDate($endStr, $tz) ?? self::parseLocalDate($endStr, $tz);

        if ($startLocal === null || $endLocal === null) {
            if ($startStr !== '' && $endStr !== '') {
                return "{$startStr} – {$endStr}";
            }

            return $startStr !== '' ? "From {$startStr}" : "Until {$endStr}";
        }

        $startDay = $startLocal->startOfDay();
        $endDay = $endLocal->startOfDay();

        if ($endDay->lt($startDay)) {
            $endDay = $startDay;
        }

        $days = self::countInclusiveCalendarDays($startDay, $endDay);

        if ($startDay->isSameDay($endDay)) {
            $base = $startDay->format('M j, Y');

            return $periodLabel !== null ? "{$base} ({$periodLabel})" : $base;
        }

        $periodPrefix = $periodLabel !== null ? "{$periodLabel} · " : '';
        $isoStart = $startDay->toDateString();
        $isoEnd = $endDay->toDateString();

        if ($startDay->isStartOfMonth() && $endDay->isSameDay($startDay->endOfMonth())) {
            return sprintf('%s (%s%s – %s)', $startDay->format('F Y'), $periodPrefix, $isoStart, $isoEnd);
        }

        if ($startDay->isSameDay($startDay->startOfQuarter()) && $endDay->isSameDay($startDay->endOfQuarter())) {
            return sprintf('Q%d %s (%s%s – %s)', $startDay->quarter, $startDay->format('Y'), $periodPrefix, $isoStart, $isoEnd);
        }

        if ($startDay->month === 1 && $startDay->day === 1 && $endDay->month === 12 && $endDay->day === 31 && $startDay->year === $endDay->year) {
            return sprintf('%s (%s%s – %s)', $startDay->format('Y'), $periodPrefix, $isoStart, $isoEnd);
        }

        $rangeLabel = self::formatRangeLabel($startDay, $endDay);

        if ($days === 7 && $normalizedPeriod === 'week') {
            return "{$rangeLabel} (Week)";
        }

        return "{$rangeLabel} ({$days} days)";
    }

    /**
     * Clamp an incompatible granularity to the closest allowed granularity in $allowed.
     *
     * @param  'day'|'week'|'month'|'quarter'  $period
     * @param  non-empty-list<string>  $allowed
     * @return 'day'|'week'|'month'|'quarter'
     */
    public static function clampPeriodToAllowed(string $period, array $allowed): string
    {
        if (in_array($period, $allowed, true)) {
            return $period;
        }

        $fallbackMap = [
            'quarter' => ['month', 'week', 'day'],
            'month' => ['quarter', 'week', 'day'],
            'week' => ['month', 'quarter', 'day'],
            'day' => ['week', 'month', 'quarter'],
        ];

        foreach ($fallbackMap[$period] ?? ['quarter', 'month', 'week', 'day'] as $candidate) {
            if (in_array($candidate, $allowed, true)) {
                return $candidate;
            }
        }

        foreach (['quarter', 'month', 'week', 'day'] as $candidate) {
            if (in_array($candidate, $allowed, true)) {
                return $candidate;
            }
        }

        return $period;
    }

    public static function countInclusiveCalendarDays(CarbonImmutable $startLocal, CarbonImmutable $endLocal): int
    {
        $startUtc = CarbonImmutable::createFromFormat('!Y-m-d', $startLocal->toDateString(), 'UTC');
        $endUtc = CarbonImmutable::createFromFormat('!Y-m-d', $endLocal->toDateString(), 'UTC');

        if ($startUtc === null || $endUtc === null || $endUtc->lt($startUtc)) {
            return 0;
        }

        return (int) $startUtc->diffInDays($endUtc) + 1;
    }

    public static function parseStrictIsoDate(string $value, string $timezone = 'UTC'): ?CarbonImmutable
    {
        $trimmed = trim($value);

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $trimmed, $m) !== 1) {
            return null;
        }

        $year = (int) $m[1];
        $month = (int) $m[2];
        $day = (int) $m[3];

        if ($year < self::MIN_YEAR || $year > self::MAX_YEAR || ! checkdate($month, $day, $year)) {
            return null;
        }

        $tz = self::resolveTimezone($timezone);

        return CarbonImmutable::create($year, $month, $day, 12, 0, 0, $tz);
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: 'day'|'week'|'month'|'quarter'}|null
     */
    private static function matchNaturalBounds(
        string $rawTrimmed,
        string $normalized,
        CarbonImmutable $anchorNoon,
        string $tz,
    ): ?array {
        if ($normalized === 'today') {
            return [$anchorNoon, $anchorNoon, 'day'];
        }

        if ($normalized === 'tomorrow') {
            $day = $anchorNoon->addDay();

            return [$day, $day, 'day'];
        }

        if ($normalized === 'yesterday') {
            $day = $anchorNoon->subDay();

            return [$day, $day, 'day'];
        }

        $explicitDate = self::parseStrictIsoDate($rawTrimmed, $tz);

        if ($explicitDate !== null) {
            return [$explicitDate, $explicitDate, 'day'];
        }

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $rawTrimmed) === 1) {
            return null;
        }

        if ($normalized === 'this week' || $normalized === 'current week') {
            return [
                $anchorNoon->startOfWeek(CarbonInterface::MONDAY),
                $anchorNoon->endOfWeek(CarbonInterface::SUNDAY),
                'week',
            ];
        }

        if ($normalized === 'next week') {
            $target = $anchorNoon->addWeek();

            return [
                $target->startOfWeek(CarbonInterface::MONDAY),
                $target->endOfWeek(CarbonInterface::SUNDAY),
                'week',
            ];
        }

        if ($normalized === 'last week' || $normalized === 'previous week') {
            $target = $anchorNoon->subWeek();

            return [
                $target->startOfWeek(CarbonInterface::MONDAY),
                $target->endOfWeek(CarbonInterface::SUNDAY),
                'week',
            ];
        }

        if (preg_match('/^(next|last|past)\s+(\d+)\s+weeks?$/', $normalized, $m) === 1) {
            $dir = $m[1];
            $n = (int) $m[2];

            if ($n < 1 || $n > 52) {
                return null;
            }

            $period = $n <= 4 ? 'week' : 'month';

            if ($dir === 'next') {
                return [$anchorNoon->addDay(), $anchorNoon->addWeeks($n), $period];
            }

            return [$anchorNoon->subWeeks($n)->addDay(), $anchorNoon, $period];
        }

        if (preg_match('/^(next|last|past)\s+(\d+)\s+days?$/', $normalized, $m) === 1) {
            $dir = $m[1];
            $n = (int) $m[2];

            if ($n < 1 || $n > self::MAX_NATURAL_WINDOW_DAYS) {
                return null;
            }

            $period = match (true) {
                $n <= 3 => 'day',
                $n <= 14 => 'week',
                $n <= 62 => 'month',
                default => 'quarter',
            };

            if ($dir === 'next') {
                return [$anchorNoon, $anchorNoon->addDays($n - 1), $period];
            }

            return [$anchorNoon->subDays($n - 1), $anchorNoon, $period];
        }

        if ($normalized === 'this month' || $normalized === 'current month') {
            return [$anchorNoon->startOfMonth(), $anchorNoon->endOfMonth(), 'month'];
        }

        if ($normalized === 'next month') {
            $target = $anchorNoon->startOfMonth()->addMonthNoOverflow();

            return [$target->startOfMonth(), $target->endOfMonth(), 'month'];
        }

        if ($normalized === 'last month' || $normalized === 'previous month') {
            $target = $anchorNoon->startOfMonth()->subMonthNoOverflow();

            return [$target->startOfMonth(), $target->endOfMonth(), 'month'];
        }

        if (preg_match('/^(next|last|past)\s+(\d+)\s+months?$/', $normalized, $m) === 1) {
            $dir = $m[1];
            $n = (int) $m[2];

            if ($n < 1 || $n > 12) {
                return null;
            }

            $period = $n === 1 ? 'month' : 'quarter';
            $anchorMonthStart = $anchorNoon->startOfMonth();

            if ($dir === 'next') {
                return [
                    $anchorMonthStart->addMonthNoOverflow()->startOfMonth(),
                    $anchorMonthStart->addMonthsNoOverflow($n)->endOfMonth(),
                    $period,
                ];
            }

            return [
                $anchorMonthStart->subMonthsNoOverflow($n)->startOfMonth(),
                $anchorMonthStart->subMonthNoOverflow()->endOfMonth(),
                $period,
            ];
        }

        if (preg_match('/^(\d{4})-(\d{2})$/', $rawTrimmed, $m) === 1) {
            $year = (int) $m[1];
            $month = (int) $m[2];

            if ($year < self::MIN_YEAR || $year > self::MAX_YEAR || $month < 1 || $month > 12) {
                return null;
            }

            $target = CarbonImmutable::create($year, $month, 1, 12, 0, 0, $tz);

            return $target !== null ? [$target->startOfMonth(), $target->endOfMonth(), 'month'] : null;
        }

        if ($normalized === 'this quarter' || $normalized === 'current quarter') {
            return [$anchorNoon->startOfQuarter(), $anchorNoon->endOfQuarter(), 'quarter'];
        }

        if ($normalized === 'next quarter') {
            $target = $anchorNoon->startOfQuarter()->addMonthsNoOverflow(3)->startOfQuarter();

            return [$target->startOfQuarter(), $target->endOfQuarter(), 'quarter'];
        }

        if ($normalized === 'last quarter' || $normalized === 'previous quarter') {
            $target = $anchorNoon->startOfQuarter()->subMonthsNoOverflow(3)->startOfQuarter();

            return [$target->startOfQuarter(), $target->endOfQuarter(), 'quarter'];
        }

        if (preg_match('/^(next|last|past)\s+(\d+)\s+quarters?$/', $normalized, $m) === 1) {
            $dir = $m[1];
            $n = (int) $m[2];

            if ($n < 1 || $n > 4) {
                return null;
            }

            $anchorQuarterStart = $anchorNoon->startOfQuarter();

            if ($dir === 'next') {
                return [
                    $anchorQuarterStart->addMonthsNoOverflow(3)->startOfQuarter(),
                    $anchorQuarterStart->addMonthsNoOverflow(3 * $n)->endOfQuarter(),
                    'quarter',
                ];
            }

            return [
                $anchorQuarterStart->subMonthsNoOverflow(3 * $n)->startOfQuarter(),
                $anchorQuarterStart->subMonthsNoOverflow(3)->endOfQuarter(),
                'quarter',
            ];
        }

        if (preg_match('/^q([1-4])(?:\s+(\d{4}))?$/', $normalized, $m) === 1
            || preg_match('/^(\d{4})\s+q([1-4])$/', $normalized, $mRev) === 1) {
            if (isset($mRev) && $mRev !== []) {
                $year = (int) $mRev[1];
                $quarter = (int) $mRev[2];
            } else {
                $quarter = (int) $m[1];
                $year = isset($m[2]) ? (int) $m[2] : $anchorNoon->year;
            }

            if ($year < self::MIN_YEAR || $year > self::MAX_YEAR) {
                return null;
            }

            $target = CarbonImmutable::create($year, (($quarter - 1) * 3) + 1, 1, 12, 0, 0, $tz);

            return $target !== null ? [$target->startOfQuarter(), $target->endOfQuarter(), 'quarter'] : null;
        }

        if (preg_match('/^(this|current|next|last|previous)\s+year$/', $normalized, $m) === 1) {
            $year = match ($m[1]) {
                'next' => $anchorNoon->year + 1,
                'last', 'previous' => $anchorNoon->year - 1,
                default => $anchorNoon->year,
            };

            if ($year < self::MIN_YEAR || $year > self::MAX_YEAR) {
                return null;
            }

            $start = CarbonImmutable::create($year, 1, 1, 12, 0, 0, $tz);
            $end = CarbonImmutable::create($year, 12, 31, 12, 0, 0, $tz);

            return ($start !== null && $end !== null) ? [$start, $end, 'quarter'] : null;
        }

        if (preg_match('/^(\d{4})$/', $normalized, $m) === 1) {
            $year = (int) $m[1];

            if ($year < self::MIN_YEAR || $year > self::MAX_YEAR) {
                return null;
            }

            $start = CarbonImmutable::create($year, 1, 1, 12, 0, 0, $tz);
            $end = CarbonImmutable::create($year, 12, 31, 12, 0, 0, $tz);

            return ($start !== null && $end !== null) ? [$start, $end, 'quarter'] : null;
        }

        if (preg_match('/^([a-z]+)(?:\s+(\d{4}))?$/', $normalized, $m) === 1 && isset(self::MONTH_NAMES[$m[1]])) {
            $month = self::MONTH_NAMES[$m[1]];
            $year = isset($m[2]) ? (int) $m[2] : $anchorNoon->year;

            if ($year < self::MIN_YEAR || $year > self::MAX_YEAR) {
                return null;
            }

            $target = CarbonImmutable::create($year, $month, 1, 12, 0, 0, $tz);

            return $target !== null ? [$target->startOfMonth(), $target->endOfMonth(), 'month'] : null;
        }

        if (preg_match('/^(\d{4})\s+([a-z]+)$/', $normalized, $m) === 1 && isset(self::MONTH_NAMES[$m[2]])) {
            $year = (int) $m[1];
            $month = self::MONTH_NAMES[$m[2]];

            if ($year < self::MIN_YEAR || $year > self::MAX_YEAR) {
                return null;
            }

            $target = CarbonImmutable::create($year, $month, 1, 12, 0, 0, $tz);

            return $target !== null ? [$target->startOfMonth(), $target->endOfMonth(), 'month'] : null;
        }

        return null;
    }

    public static function applyRangeToQuery(?object $query, TableQueryContext $context, TableViewMode $viewMode): void
    {
        if (! $query instanceof EloquentBuilder && ! $query instanceof QueryBuilder) {
            return;
        }

        $resolved = self::resolve($context, $viewMode);
        self::applyExplicitBoundsToQuery($query, $resolved['date_column'], $resolved['utc_start'], $resolved['utc_end']);
    }

    /**
     * Resolve timezone-aware, DST-safe, month-end-safe, and leap-year-safe local and UTC bounds for comparisons.
     *
     * @param  'date_filter'|'date_window'|'default_window'  $source
     * @return array{
     *     mode: string,
     *     date_column: string,
     *     source: 'date_filter'|'date_window'|'default_window',
     *     current_start: string,
     *     current_end: string,
     *     current_label: string,
     *     current_utc_start: CarbonImmutable,
     *     current_utc_end: CarbonImmutable,
     *     compare_start: string,
     *     compare_end: string,
     *     compare_label: string,
     *     compare_utc_start: CarbonImmutable,
     *     compare_utc_end: CarbonImmutable,
     *     span_days: int,
     * }
     */
    public static function resolveComparisonWindow(
        CarbonImmutable $currentStartLocal,
        CarbonImmutable $currentEndLocal,
        ComparisonMode $mode,
        string $dateColumn,
        string $source,
        ?string $customStartRaw = null,
        ?string $customEndRaw = null,
        ?int $customOffsetDays = null,
    ): array {
        $tz = self::resolveTimezone($currentStartLocal->getTimezone()->getName());
        $startDay = $currentStartLocal->setTimezone($tz)->startOfDay();
        $endDay = $currentEndLocal->setTimezone($tz)->endOfDay();

        if ($endDay->lt($startDay)) {
            $endDay = $startDay->endOfDay();
        }

        $startNoon = CarbonImmutable::create($startDay->year, $startDay->month, $startDay->day, 12, 0, 0, $tz)
            ?? $startDay->setTime(12, 0, 0);
        $endNoon = CarbonImmutable::create($endDay->year, $endDay->month, $endDay->day, 12, 0, 0, $tz)
            ?? $endDay->setTime(12, 0, 0);

        $isFullMonth = $startNoon->isStartOfMonth() && $endNoon->isSameDay($startNoon->endOfMonth());
        $isFullQuarter = $startNoon->isSameDay($startNoon->startOfQuarter()) && $endNoon->isSameDay($startNoon->endOfQuarter());
        $isFullYear = $startNoon->month === 1
            && $startNoon->day === 1
            && $endNoon->month === 12
            && $endNoon->day === 31
            && $startNoon->year === $endNoon->year;
        $spanDays = max(1, self::countInclusiveCalendarDays($startNoon, $endNoon));

        if ($mode === ComparisonMode::Custom) {
            $parsedCustomStart = $customStartRaw !== null ? self::parseStrictIsoDate($customStartRaw, $tz) : null;
            $parsedCustomEnd = $customEndRaw !== null ? self::parseStrictIsoDate($customEndRaw, $tz) : null;

            if ($parsedCustomStart !== null && $parsedCustomEnd !== null) {
                $compStartNoon = CarbonImmutable::create($parsedCustomStart->year, $parsedCustomStart->month, $parsedCustomStart->day, 12, 0, 0, $tz)
                    ?? $parsedCustomStart->setTime(12, 0, 0);
                $compEndNoon = CarbonImmutable::create($parsedCustomEnd->year, $parsedCustomEnd->month, $parsedCustomEnd->day, 12, 0, 0, $tz)
                    ?? $parsedCustomEnd->setTime(12, 0, 0);

                if ($compEndNoon->lt($compStartNoon)) {
                    $compEndNoon = $compStartNoon;
                }
            } elseif ($customOffsetDays !== null && $customOffsetDays > 0) {
                $compStartNoon = $startNoon->subDays($customOffsetDays);
                $compEndNoon = $endNoon->subDays($customOffsetDays);
            } else {
                $compStartNoon = $startNoon->subDays($spanDays);
                $compEndNoon = $startNoon->subDay();
            }
        } elseif ($mode === ComparisonMode::MonthOverMonth) {
            if ($isFullMonth) {
                $compStartNoon = $startNoon->subMonthNoOverflow()->startOfMonth()->setTime(12, 0, 0);
                $compEndNoon = $compStartNoon->endOfMonth()->setTime(12, 0, 0);
            } else {
                $compStartNoon = $startNoon->subMonthNoOverflow();
                $compEndNoon = $endNoon->subMonthNoOverflow();
            }
        } elseif ($mode === ComparisonMode::QuarterOverQuarter) {
            if ($isFullQuarter) {
                $compStartNoon = $startNoon->subMonthsNoOverflow(3)->startOfQuarter()->setTime(12, 0, 0);
                $compEndNoon = $compStartNoon->endOfQuarter()->setTime(12, 0, 0);
            } else {
                $compStartNoon = $startNoon->subMonthsNoOverflow(3);
                $compEndNoon = $endNoon->subMonthsNoOverflow(3);
            }
        } elseif ($mode === ComparisonMode::YearOverYear) {
            if ($isFullMonth) {
                $compStartNoon = $startNoon->subYearNoOverflow()->startOfMonth()->setTime(12, 0, 0);
                $compEndNoon = $compStartNoon->endOfMonth()->setTime(12, 0, 0);
            } else {
                $compStartNoon = $startNoon->subYearNoOverflow();
                $compEndNoon = $endNoon->subYearNoOverflow();
            }
        } else {
            if ($isFullMonth) {
                $compStartNoon = $startNoon->subMonthNoOverflow()->startOfMonth()->setTime(12, 0, 0);
                $compEndNoon = $compStartNoon->endOfMonth()->setTime(12, 0, 0);
            } elseif ($isFullQuarter) {
                $compStartNoon = $startNoon->subMonthsNoOverflow(3)->startOfQuarter()->setTime(12, 0, 0);
                $compEndNoon = $compStartNoon->endOfQuarter()->setTime(12, 0, 0);
            } elseif ($isFullYear) {
                $compStartNoon = $startNoon->subYearNoOverflow()->startOfYear()->setTime(12, 0, 0);
                $compEndNoon = $compStartNoon->endOfYear()->setTime(12, 0, 0);
            } else {
                $compStartNoon = $startNoon->subDays($spanDays);
                $compEndNoon = $startNoon->subDay();
            }
        }

        $compareStartLocal = $compStartNoon->startOfDay();
        $compareEndLocal = $compEndNoon->endOfDay();

        return [
            'mode' => $mode->value,
            'date_column' => $dateColumn,
            'source' => $source,
            'current_start' => $startDay->toDateString(),
            'current_end' => $endDay->toDateString(),
            'current_label' => self::formatComparisonWindowLabel($startDay, $endDay),
            'current_utc_start' => $startDay->startOfDay()->setMicrosecond(0)->utc(),
            'current_utc_end' => $endDay->endOfDay()->setMicrosecond(0)->utc(),
            'compare_start' => $compareStartLocal->toDateString(),
            'compare_end' => $compareEndLocal->toDateString(),
            'compare_label' => self::formatComparisonWindowLabel($compareStartLocal, $compareEndLocal),
            'compare_utc_start' => $compareStartLocal->setMicrosecond(0)->utc(),
            'compare_utc_end' => $compareEndLocal->setMicrosecond(0)->utc(),
            'span_days' => $spanDays,
        ];
    }

    /**
     * Apply explicit UTC timestamp or local calendar-date bounds to a standard, qualified, or JSON-path SQL column.
     */
    public static function applyExplicitBoundsToQuery(
        ?object $query,
        string $dateColumn,
        CarbonImmutable $utcStart,
        CarbonImmutable $utcEnd,
        bool $useWhereDate = false,
        ?string $localStart = null,
        ?string $localEnd = null,
    ): void {
        if (! $query instanceof EloquentBuilder && ! $query instanceof QueryBuilder) {
            return;
        }

        if ($useWhereDate) {
            $startDate = $localStart ?? $utcStart->toDateString();
            $endDate = $localEnd ?? $utcEnd->toDateString();

            if (JsonPathSql::isJsonPath($dateColumn)) {
                $expr = JsonPathSql::expression($query, $dateColumn);
                $query->whereDate($expr, '>=', $startDate);
                $query->whereDate($expr, '<=', $endDate);

                return;
            }

            $column = $query instanceof EloquentBuilder
                ? $query->getModel()->qualifyColumn($dateColumn)
                : $dateColumn;

            $query->whereDate($column, '>=', $startDate);
            $query->whereDate($column, '<=', $endDate);

            return;
        }

        $utcStartStr = $utcStart->setMicrosecond(0)->utc()->toDateTimeString();
        $utcEndStr = $utcEnd->setMicrosecond(0)->utc()->toDateTimeString();

        if (JsonPathSql::isJsonPath($dateColumn)) {
            $expr = JsonPathSql::extract($query, $dateColumn);
            $query->whereRaw("{$expr} >= ?", [$utcStartStr]);
            $query->whereRaw("{$expr} <= ?", [$utcEndStr]);

            return;
        }

        $column = $query instanceof EloquentBuilder
            ? $query->getModel()->qualifyColumn($dateColumn)
            : $dateColumn;

        $query->where($column, '>=', $utcStartStr);
        $query->where($column, '<=', $utcEndStr);
    }

    public static function applyOverlapRangeToQuery(
        ?object $query,
        TableQueryContext $context,
        TableViewMode $viewMode,
        string $startColumn,
        ?string $endColumn = null,
    ): void {
        if (! $query instanceof EloquentBuilder && ! $query instanceof QueryBuilder) {
            return;
        }

        if ($endColumn === null) {
            self::applyRangeToQuery($query, $context, $viewMode);

            return;
        }

        $resolved = self::resolve($context, $viewMode);
        $utcStart = $resolved['utc_start']->toDateTimeString();
        $utcEnd = $resolved['utc_end']->toDateTimeString();

        $startIsJson = JsonPathSql::isJsonPath($startColumn);
        $endIsJson = JsonPathSql::isJsonPath($endColumn);

        $qualify = static fn (string $col): string => $query instanceof EloquentBuilder
            ? $query->getModel()->qualifyColumn($col)
            : $col;

        if ($startIsJson) {
            $startExpr = JsonPathSql::extract($query, $startColumn);
            $query->whereRaw("{$startExpr} <= ?", [$utcEnd]);
        } else {
            $query->where($qualify($startColumn), '<=', $utcEnd);
        }

        $query->where(static function (EloquentBuilder|QueryBuilder $nested) use (
            $query,
            $startColumn,
            $endColumn,
            $startIsJson,
            $endIsJson,
            $qualify,
            $utcStart,
        ): void {
            if ($endIsJson) {
                $endExpr = JsonPathSql::extract($query, $endColumn);
                $nested->whereRaw("{$endExpr} >= ?", [$utcStart])
                    ->orWhere(static function (EloquentBuilder|QueryBuilder $open) use ($query, $endExpr, $startColumn, $startIsJson, $qualify, $utcStart): void {
                        $open->whereRaw("{$endExpr} IS NULL");

                        if ($startIsJson) {
                            $startExpr = JsonPathSql::extract($query, $startColumn);
                            $open->whereRaw("{$startExpr} >= ?", [$utcStart]);
                        } else {
                            $open->where($qualify($startColumn), '>=', $utcStart);
                        }
                    });

                return;
            }

            $qualifiedEnd = $qualify($endColumn);
            $nested->where($qualifiedEnd, '>=', $utcStart)
                ->orWhere(static function (EloquentBuilder|QueryBuilder $open) use ($query, $qualifiedEnd, $startColumn, $startIsJson, $qualify, $utcStart): void {
                    $open->whereNull($qualifiedEnd);

                    if ($startIsJson) {
                        $startExpr = JsonPathSql::extract($query, $startColumn);
                        $open->whereRaw("{$startExpr} >= ?", [$utcStart]);
                    } else {
                        $open->where($qualify($startColumn), '>=', $utcStart);
                    }
                });
        });
    }

    /**
     * @return array{
     *     period: string,
     *     date_column: string,
     *     start: string,
     *     end: string,
     *     prev_start: string,
     *     prev_end: string,
     *     next_start: string,
     *     next_end: string,
     *     label: string,
     * }
     */
    private static function buildWindowMeta(
        string $period,
        string $dateColumn,
        CarbonImmutable $startLocal,
        CarbonImmutable $endLocal,
    ): array {
        if ($period === 'month' && $startLocal->isStartOfMonth() && $endLocal->isSameDay($startLocal->endOfMonth())) {
            $prevStart = $startLocal->subMonthNoOverflow()->startOfMonth()->startOfDay();
            $prevEnd = $prevStart->endOfMonth()->endOfDay();
            $nextStart = $startLocal->addMonthNoOverflow()->startOfMonth()->startOfDay();
            $nextEnd = $nextStart->endOfMonth()->endOfDay();
            $label = $startLocal->format('F Y');
        } elseif ($period === 'quarter' && $startLocal->isSameDay($startLocal->startOfQuarter()) && $endLocal->isSameDay($startLocal->endOfQuarter())) {
            $prevStart = $startLocal->subMonthsNoOverflow(3)->startOfQuarter()->startOfDay();
            $prevEnd = $prevStart->endOfQuarter()->endOfDay();
            $nextStart = $startLocal->addMonthsNoOverflow(3)->startOfQuarter()->startOfDay();
            $nextEnd = $nextStart->endOfQuarter()->endOfDay();
            $label = sprintf('Q%d %s', $startLocal->quarter, $startLocal->format('Y'));
        } elseif ($period === 'day' && $startLocal->isSameDay($endLocal)) {
            $prevStart = $startLocal->subDay()->startOfDay();
            $prevEnd = $prevStart->endOfDay();
            $nextStart = $startLocal->addDay()->startOfDay();
            $nextEnd = $nextStart->endOfDay();
            $label = $startLocal->format('M j, Y');
        } elseif ($period === 'week' && (int) round($startLocal->startOfDay()->diffInDays($endLocal->startOfDay())) === 6) {
            $prevStart = $startLocal->subWeek()->startOfDay();
            $prevEnd = $endLocal->subWeek()->endOfDay();
            $nextStart = $startLocal->addWeek()->startOfDay();
            $nextEnd = $endLocal->addWeek()->endOfDay();
            $label = self::formatRangeLabel($startLocal, $endLocal);
        } else {
            $spanDays = max(1, (int) round($startLocal->startOfDay()->diffInDays($endLocal->startOfDay())) + 1);
            $prevEnd = $startLocal->subDay()->endOfDay();
            $prevStart = $startLocal->subDays($spanDays)->startOfDay();
            $nextStart = $endLocal->addDay()->startOfDay();
            $nextEnd = $endLocal->addDays($spanDays)->endOfDay();
            $label = self::formatRangeLabel($startLocal, $endLocal);
        }

        return [
            'period' => $period,
            'date_column' => $dateColumn,
            'start' => $startLocal->toDateString(),
            'end' => $endLocal->toDateString(),
            'prev_start' => $prevStart->toDateString(),
            'prev_end' => $prevEnd->toDateString(),
            'next_start' => $nextStart->toDateString(),
            'next_end' => $nextEnd->toDateString(),
            'label' => $label,
        ];
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private static function resolveDefaultPeriodBounds(CarbonImmutable $anchor, string $period): array
    {
        return match ($period) {
            'day' => [$anchor->startOfDay(), $anchor->endOfDay()],
            'week' => [$anchor->startOfWeek(CarbonInterface::MONDAY)->startOfDay(), $anchor->endOfWeek(CarbonInterface::SUNDAY)->endOfDay()],
            'quarter' => [$anchor->startOfQuarter()->startOfDay(), $anchor->endOfQuarter()->endOfDay()],
            default => [$anchor->startOfMonth()->startOfDay(), $anchor->endOfMonth()->endOfDay()],
        };
    }

    private static function resolveEndFromStart(CarbonImmutable $startLocal, string $period): CarbonImmutable
    {
        return match ($period) {
            'day' => $startLocal->endOfDay(),
            'week' => $startLocal->addDays(6)->endOfDay(),
            'quarter' => $startLocal->isSameDay($startLocal->startOfQuarter())
                ? $startLocal->endOfQuarter()->endOfDay()
                : $startLocal->addMonthsNoOverflow(3)->subDay()->endOfDay(),
            default => $startLocal->isStartOfMonth()
                ? $startLocal->endOfMonth()->endOfDay()
                : $startLocal->addMonthNoOverflow()->subDay()->endOfDay(),
        };
    }

    private static function resolveStartFromEnd(CarbonImmutable $endLocal, string $period): CarbonImmutable
    {
        return match ($period) {
            'day' => $endLocal->startOfDay(),
            'week' => $endLocal->subDays(6)->startOfDay(),
            'quarter' => $endLocal->isSameDay($endLocal->endOfQuarter())
                ? $endLocal->startOfQuarter()->startOfDay()
                : $endLocal->subMonthsNoOverflow(3)->addDay()->startOfDay(),
            default => $endLocal->isSameDay($endLocal->endOfMonth())
                ? $endLocal->startOfMonth()->startOfDay()
                : $endLocal->subMonthNoOverflow()->addDay()->startOfDay(),
        };
    }

    private static function formatComparisonWindowLabel(CarbonImmutable $startLocal, CarbonImmutable $endLocal): string
    {
        if ($startLocal->isStartOfMonth() && $endLocal->isSameDay($startLocal->endOfMonth())) {
            return $startLocal->format('F Y');
        }

        if ($startLocal->isSameDay($startLocal->startOfQuarter()) && $endLocal->isSameDay($startLocal->endOfQuarter())) {
            return sprintf('Q%d %s', $startLocal->quarter, $startLocal->format('Y'));
        }

        if ($startLocal->month === 1 && $startLocal->day === 1 && $endLocal->month === 12 && $endLocal->day === 31 && $startLocal->year === $endLocal->year) {
            return $startLocal->format('Y');
        }

        return self::formatRangeLabel($startLocal, $endLocal);
    }

    private static function formatRangeLabel(CarbonImmutable $startLocal, CarbonImmutable $endLocal): string
    {
        if ($startLocal->isSameDay($endLocal)) {
            return $startLocal->format('M j, Y');
        }

        if ($startLocal->year === $endLocal->year) {
            return $startLocal->format('M j').' – '.$endLocal->format('M j, Y');
        }

        return $startLocal->format('M j, Y').' – '.$endLocal->format('M j, Y');
    }

    private static function normalizePeriod(?string $raw, string $default): string
    {
        if ($raw !== null) {
            $normalized = strtolower(trim($raw));

            if (in_array($normalized, self::PERIODS, true)) {
                return $normalized;
            }
        }

        $normalizedDefault = strtolower(trim($default));

        return in_array($normalizedDefault, self::PERIODS, true) ? $normalizedDefault : 'month';
    }

    private static function resolveTimezone(string $timezone): string
    {
        if ($timezone === '') {
            return 'UTC';
        }

        try {
            new DateTimeZone($timezone);

            return $timezone;
        } catch (Throwable) {
            return 'UTC';
        }
    }

    private static function resolveAnchorNow(string $frozenNow, string $timezone): CarbonImmutable
    {
        try {
            $utc = $frozenNow !== ''
                ? CarbonImmutable::parse($frozenNow, 'UTC')
                : CarbonImmutable::now('UTC');

            return $utc->setTimezone($timezone);
        } catch (Throwable) {
            return CarbonImmutable::now('UTC')->setTimezone($timezone);
        }
    }

    private static function parseLocalDate(?string $value, string $timezone): ?CarbonImmutable
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse(trim($value), $timezone)->setTimezone($timezone);
        } catch (Throwable) {
            return null;
        }
    }

    private static function nonEmptyString(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }
}
