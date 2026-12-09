<?php

declare(strict_types=1);

namespace Tabula\Query;

use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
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

    public static function applyRangeToQuery(?object $query, TableQueryContext $context, TableViewMode $viewMode): void
    {
        if (! $query instanceof EloquentBuilder && ! $query instanceof QueryBuilder) {
            return;
        }

        $resolved = self::resolve($context, $viewMode);
        $dateColumn = $resolved['date_column'];
        $utcStart = $resolved['utc_start']->toDateTimeString();
        $utcEnd = $resolved['utc_end']->toDateTimeString();

        if (JsonPathSql::isJsonPath($dateColumn)) {
            $expr = JsonPathSql::extract($query, $dateColumn);
            $query->whereRaw("{$expr} >= ?", [$utcStart]);
            $query->whereRaw("{$expr} <= ?", [$utcEnd]);

            return;
        }

        $column = $query instanceof EloquentBuilder
            ? $query->getModel()->qualifyColumn($dateColumn)
            : $dateColumn;

        $query->where($column, '>=', $utcStart);
        $query->where($column, '<=', $utcEnd);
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
            'week' => [$anchor->startOfWeek()->startOfDay(), $anchor->endOfWeek()->endOfDay()],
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
