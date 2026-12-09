<?php

declare(strict_types=1);

namespace Tabula\Charts;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Str;
use Tabula\Columns\Column;
use Tabula\Components\Cells\EnumCell;
use Tabula\Enums\Aggregate;
use Tabula\Query\SqlQueryHelpers;
use Tabula\Query\SqlSummaryCompiler;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Support\ContainerConfig;
use Tabula\Support\Iso4217;
use Tabula\Support\JsonPathSql;
use Tabula\Support\ScalarNormalizer;

/**
 * Executes filter-reactive GROUP BY chart queries bounded by config('tabula.charts.max_buckets', 60).
 */
final class ChartDataResolver
{
    /**
     * @param  list<ChartSeries>  $charts
     * @param  Builder<Model>|null  $scopedQuery
     * @return array<string, array<string, mixed>>
     */
    public function resolve(
        TableQueryEngine $engine,
        TableQueryContext $context,
        array $charts,
        ?Builder $scopedQuery = null,
    ): array {
        $authorized = array_values(array_filter(
            $charts,
            static fn (ChartSeries $series): bool => $series->isAuthorized($context->request),
        ));

        if ($authorized === []) {
            return [];
        }

        $baseQuery = $scopedQuery !== null
            ? clone $scopedQuery
            : $engine->buildScopedQuery($context, forListing: false, applyTab: true);

        return $this->resolveFromBuilder($baseQuery, $authorized);
    }

    /**
     * @param  Builder<Model>|QueryBuilder  $query
     * @param  list<ChartSeries>  $charts
     * @return array<string, array<string, mixed>>
     */
    public function resolveFromBuilder(Builder|QueryBuilder $query, array $charts): array
    {
        $output = [];
        $driver = $query->getConnection()->getDriverName();

        foreach ($charts as $series) {
            $groupCol = $series->getGroupColumn();

            if ($groupCol === null || $groupCol === '') {
                continue;
            }

            $base = SqlQueryHelpers::stripOrderingAndSelects($query);
            $grammar = $base->getGrammar();

            $bucket = $series->getDateBucket();
            $cast = ($bucket !== null && $driver === 'pgsql') ? 'timestamp' : null;
            $wrappedGroupCol = $series->getJsonPath() !== null
                ? JsonPathSql::extract($query, (string) $series->getJsonPath(), $cast)
                : SqlSummaryCompiler::wrapColumn($query, $groupCol);

            $groupExpr = $bucket !== null
                ? $bucket->sqlExpression($driver, $wrappedGroupCol)
                : $wrappedGroupCol;

            $aggCol = $series->getAggregateColumn();
            $wrappedAggTarget = SqlSummaryCompiler::resolveTargetSql(
                $query,
                null,
                $aggCol ?? '*',
                $series->getAggregate() === Aggregate::Count && $aggCol === null,
            );

            $aggSql = "{$series->getAggregate()->sqlFunction()}({$wrappedAggTarget})";
            $maxBuckets = $series->getMaxBuckets() ?? $this->resolveMaxBuckets();

            $statement = (clone $base)
                ->selectRaw("({$groupExpr}) AS {$grammar->wrap('tabula_chart_key')}, {$aggSql} AS {$grammar->wrap('tabula_chart_value')}")
                ->groupByRaw("({$groupExpr})");

            if ($bucket !== null) {
                $statement->orderByRaw('tabula_chart_key ASC');
            } else {
                $statement->orderByRaw('tabula_chart_value DESC, tabula_chart_key ASC');
            }

            $rows = $statement->limit($maxBuckets)->get();

            $output[$series->getKey()] = $this->formatSeriesRows($series, $rows);
        }

        return $output;
    }

    /**
     * @param  Builder<Model>  $query
     * @param  list<ChartSeries>  $charts
     * @return array<string, array<string, mixed>>
     */
    public function resolveFromEloquentBuilder(Builder $query, array $charts): array
    {
        return $this->resolveFromBuilder($query, $charts);
    }

    /**
     * @param  list<ChartSeries>  $charts
     * @return array<string, array<string, mixed>>
     */
    public function resolveFromQueryBuilder(QueryBuilder $query, array $charts): array
    {
        return $this->resolveFromBuilder($query, $charts);
    }

    /**
     * Resolve a single ChartSeries with bounded top-N truncation, explicit sort direction, and optional "Other" rollup.
     *
     * @param  Builder<Model>|QueryBuilder  $query
     * @param  Column<mixed>|null  $metricColumn
     * @return array<string, mixed>
     */
    public function resolveWithRollup(
        Builder|QueryBuilder $query,
        ChartSeries $series,
        bool $includeOther,
        string $sortDirection = 'desc',
        string $otherLabel = 'Other',
        ?Column $metricColumn = null,
    ): array {
        $groupCol = $series->getGroupColumn();

        if ($groupCol === null || $groupCol === '') {
            return $this->formatSeriesRows($series, []);
        }

        $driver = $query->getConnection()->getDriverName();
        $base = SqlQueryHelpers::stripOrderingAndSelects($query);
        $grammar = $base->getGrammar();

        $bucket = $series->getDateBucket();
        $cast = ($bucket !== null && $driver === 'pgsql') ? 'timestamp' : null;
        $wrappedGroupCol = $series->getJsonPath() !== null
            ? JsonPathSql::extract($query, (string) $series->getJsonPath(), $cast)
            : SqlSummaryCompiler::wrapColumn($query, $groupCol);

        $groupExpr = $bucket !== null
            ? $bucket->sqlExpression($driver, $wrappedGroupCol)
            : $wrappedGroupCol;

        $aggCol = $series->getAggregateColumn();
        $isCountStar = $series->getAggregate() === Aggregate::Count && $aggCol === null;
        $wrappedAggTarget = SqlSummaryCompiler::resolveTargetSql(
            $query,
            $metricColumn,
            $aggCol ?? '*',
            $isCountStar,
        );

        $aggSql = "{$series->getAggregate()->sqlFunction()}({$wrappedAggTarget})";
        $maxBuckets = $series->getMaxBuckets() ?? $this->resolveMaxBuckets();
        $dirSql = strtolower($sortDirection) === 'asc' ? 'ASC' : 'DESC';

        $statement = (clone $base)
            ->selectRaw("({$groupExpr}) AS {$grammar->wrap('tabula_chart_key')}, {$aggSql} AS {$grammar->wrap('tabula_chart_value')}")
            ->groupByRaw("({$groupExpr})");

        if ($bucket !== null) {
            $statement->orderByRaw('tabula_chart_key ASC');
        } else {
            $statement->orderByRaw("tabula_chart_value {$dirSql}, tabula_chart_key ASC");
        }

        $rows = $statement->limit($maxBuckets + 1)->get()->all();
        $truncated = count($rows) > $maxBuckets;

        if ($truncated) {
            $rows = array_slice($rows, 0, $maxBuckets);
        }

        $formatted = $this->formatSeriesRows($series, $rows);
        $effectiveIncludeOther = $truncated
            && $includeOther
            && $bucket === null
            && in_array($series->getAggregate(), [Aggregate::Sum, Aggregate::Count], true);

        if ($effectiveIncludeOther) {
            $totalRow = (clone $base)
                ->selectRaw("{$aggSql} AS {$grammar->wrap('tabula_chart_total')}")
                ->first();
            $totalValue = SqlSummaryCompiler::normalizeChartNumber($totalRow->tabula_chart_total ?? 0);
            $topSum = array_sum($formatted['values']);
            $remainder = $totalValue - $topSum;

            if ($remainder < 0 && $totalValue >= 0 && $topSum >= 0) {
                $remainder = 0;
            } elseif (is_float($remainder)) {
                $remainder = round($remainder, 6);
            }

            $otherNumeric = SqlSummaryCompiler::normalizeChartNumber($remainder);

            $formatted['labels'][] = $otherLabel;
            $formatted['values'][] = $otherNumeric;
            $formatted['tones'][] = 'muted';
            $formatted['points'][] = [
                'key' => '__tabula_other__',
                'label' => $otherLabel,
                'value' => $otherNumeric,
                'tone' => 'muted',
            ];
        }

        $formatted['meta']['truncated'] = $truncated;

        if ($truncated && ! $effectiveIncludeOther) {
            $formatted['meta']['truncated_notice'] = trans('tabula::tabula.ai.chart_truncated_notice', ['count' => $maxBuckets]);
        }

        return $formatted;
    }

    /**
     * Resolve a bounded multi-series (or per-currency split) chart via bounded SQL aggregation (zero N+1).
     *
     * @param  Builder<Model>|QueryBuilder  $query
     * @param  Column<mixed>|null  $metricColumn
     * @param  Column<mixed>|null  $seriesColumnDef
     * @return array{
     *     multi_series: list<array<string, mixed>>,
     *     truncated: bool,
     *     bucket_count: int,
     * }
     */
    public function resolveMultiSeries(
        Builder|QueryBuilder $query,
        ChartSeries $series,
        string $seriesColumn,
        ?string $seriesJsonPath = null,
        int $maxSeries = 6,
        string $sortDirection = 'desc',
        bool $seriesIsCurrency = false,
        ?Column $metricColumn = null,
        ?Column $seriesColumnDef = null,
        ?bool $inCents = null,
        ?string $seriesEnumClass = null,
    ): array {
        $groupCol = $series->getGroupColumn();

        if ($groupCol === null || $groupCol === '') {
            return [
                'multi_series' => [],
                'truncated' => false,
                'bucket_count' => 0,
            ];
        }

        $driver = $query->getConnection()->getDriverName();
        $base = SqlQueryHelpers::stripOrderingAndSelects($query);
        $grammar = $base->getGrammar();
        $maxSeries = max(1, min(6, $maxSeries));
        $maxBuckets = $series->getMaxBuckets() ?? $this->resolveMaxBuckets();

        $seriesExpr = $seriesJsonPath !== null
            ? JsonPathSql::extract($query, $seriesJsonPath)
            : SqlSummaryCompiler::wrapColumn($query, $seriesColumn);

        $aggCol = $series->getAggregateColumn();
        $isCountStar = $series->getAggregate() === Aggregate::Count && $aggCol === null;
        $wrappedAggTarget = SqlSummaryCompiler::resolveTargetSql(
            $query,
            $metricColumn,
            $aggCol ?? '*',
            $isCountStar,
        );
        $aggSql = "{$series->getAggregate()->sqlFunction()}({$wrappedAggTarget})";

        $topSeriesStmt = (clone $base)
            ->selectRaw("({$seriesExpr}) AS {$grammar->wrap('tabula_series_key')}, {$aggSql} AS {$grammar->wrap('tabula_series_mag')}")
            ->whereRaw("({$seriesExpr}) IS NOT NULL");

        if ($seriesIsCurrency) {
            $topSeriesStmt->whereRaw("({$seriesExpr}) <> ''");
        }

        $topSeriesRows = $topSeriesStmt
            ->groupByRaw("({$seriesExpr})")
            ->orderByRaw("ABS({$aggSql}) DESC, tabula_series_key ASC")
            ->limit($maxSeries)
            ->get();

        $topSeriesKeys = [];

        foreach ($topSeriesRows as $row) {
            $rawSKey = $row->tabula_series_key ?? null;
            $strSKey = ChartSeries::normalizeBucketKey($rawSKey);

            if ($rawSKey !== null && $strSKey !== '') {
                $topSeriesKeys[] = $rawSKey;
            }
        }

        if ($topSeriesKeys === []) {
            return [
                'multi_series' => [],
                'truncated' => false,
                'bucket_count' => 0,
            ];
        }

        $effectiveMaxBuckets = min($maxBuckets, max(1, intdiv(150, count($topSeriesKeys))));
        $seriesPlaceholders = implode(', ', array_fill(0, count($topSeriesKeys), '?'));

        $bucket = $series->getDateBucket();
        $cast = ($bucket !== null && $driver === 'pgsql') ? 'timestamp' : null;
        $wrappedGroupCol = $series->getJsonPath() !== null
            ? JsonPathSql::extract($query, (string) $series->getJsonPath(), $cast)
            : SqlSummaryCompiler::wrapColumn($query, $groupCol);
        $groupExpr = $bucket !== null
            ? $bucket->sqlExpression($driver, $wrappedGroupCol)
            : $wrappedGroupCol;
        $dirSql = strtolower($sortDirection) === 'asc' ? 'ASC' : 'DESC';

        $bucketStmt = (clone $base)
            ->selectRaw("({$groupExpr}) AS {$grammar->wrap('tabula_chart_key')}, {$aggSql} AS {$grammar->wrap('tabula_chart_value')}")
            ->whereRaw("({$seriesExpr}) IN ({$seriesPlaceholders})", $topSeriesKeys)
            ->groupByRaw("({$groupExpr})");

        if ($bucket !== null) {
            $bucketStmt->orderByRaw('tabula_chart_key ASC');
        } else {
            $bucketStmt->orderByRaw("tabula_chart_value {$dirSql}, tabula_chart_key ASC");
        }

        $bucketRows = $bucketStmt->limit($effectiveMaxBuckets + 1)->get()->all();
        $truncated = count($bucketRows) > $effectiveMaxBuckets;

        if ($truncated) {
            $bucketRows = array_slice($bucketRows, 0, $effectiveMaxBuckets);
        }

        if ($bucketRows === []) {
            return [
                'multi_series' => [],
                'truncated' => false,
                'bucket_count' => 0,
            ];
        }

        $orderedBuckets = [];
        $nonNullBucketKeys = [];
        $hasNullBucket = false;

        foreach ($bucketRows as $bRow) {
            $rawBKey = $bRow->tabula_chart_key ?? null;
            $strBKey = ChartSeries::normalizeBucketKey($rawBKey);
            $orderedBuckets[$strBKey] = $rawBKey;

            if ($rawBKey === null) {
                $hasNullBucket = true;
            } else {
                $nonNullBucketKeys[] = $rawBKey;
            }
        }

        $cellQuery = (clone $base)
            ->selectRaw("({$groupExpr}) AS {$grammar->wrap('tabula_chart_key')}, ({$seriesExpr}) AS {$grammar->wrap('tabula_series_key')}, {$aggSql} AS {$grammar->wrap('tabula_chart_value')}")
            ->whereRaw("({$seriesExpr}) IN ({$seriesPlaceholders})", $topSeriesKeys);

        if ($hasNullBucket && $nonNullBucketKeys !== []) {
            $bPlaceholders = implode(', ', array_fill(0, count($nonNullBucketKeys), '?'));
            $cellQuery->whereRaw("(($groupExpr) IS NULL OR ({$groupExpr}) IN ({$bPlaceholders}))", $nonNullBucketKeys);
        } elseif ($hasNullBucket) {
            $cellQuery->whereRaw("({$groupExpr}) IS NULL");
        } else {
            $bPlaceholders = implode(', ', array_fill(0, count($nonNullBucketKeys), '?'));
            $cellQuery->whereRaw("({$groupExpr}) IN ({$bPlaceholders})", $nonNullBucketKeys);
        }

        $cellRows = $cellQuery->groupByRaw("({$groupExpr}), ({$seriesExpr})")->get();

        $matrix = [];

        foreach ($cellRows as $cRow) {
            $bKey = ChartSeries::normalizeBucketKey($cRow->tabula_chart_key ?? null);
            $sKey = ChartSeries::normalizeBucketKey($cRow->tabula_series_key ?? null);
            $matrix[$sKey][$bKey] = SqlSummaryCompiler::normalizeChartNumber($cRow->tabula_chart_value ?? 0);
        }

        $bucketPresentations = [];

        foreach ($orderedBuckets as $bKeyStr => $rawBKey) {
            $bucketPresentations[$bKeyStr] = $series->resolveBucketPresentation($rawBKey);
        }

        $multiSeries = [];

        foreach ($topSeriesKeys as $rawSKey) {
            $sKeyStr = ChartSeries::normalizeBucketKey($rawSKey);
            $normalizedSeriesKey = $seriesIsCurrency ? strtoupper($sKeyStr) : $sKeyStr;
            $seriesLabel = $this->resolveSeriesLabel($rawSKey, $seriesIsCurrency, $seriesColumnDef, $seriesEnumClass);

            $labels = [];
            $values = [];
            $tones = [];
            $points = [];

            foreach ($orderedBuckets as $bKeyStr => $rawBKey) {
                $presentation = $bucketPresentations[$bKeyStr];
                $val = $matrix[$sKeyStr][$bKeyStr] ?? 0;

                $labels[] = $presentation['label'];
                $values[] = $val;
                $tones[] = $presentation['tone'];
                $points[] = [
                    'key' => (string) $bKeyStr,
                    'label' => $presentation['label'],
                    'value' => $val,
                    'tone' => $presentation['tone'],
                ];
            }

            $meta = [
                'aggregate' => $series->getAggregate()->value,
                'aggregate_column' => $series->getAggregateColumn(),
                'group_by' => $series->getGroupColumn(),
                'bucket' => $series->getDateBucket()?->value,
                'series_column' => $seriesColumn,
                'series_key' => $normalizedSeriesKey,
                'composed_by_ai' => true,
                'truncated' => $truncated,
            ];

            if ($seriesIsCurrency) {
                $meta['format'] = 'money';
                $meta['currency'] = $normalizedSeriesKey;
                $meta['exponent'] = Iso4217::exponent($normalizedSeriesKey);

                if ($inCents !== null) {
                    $meta['in_cents'] = $inCents;
                }
            } elseif ($series->getMoneyCurrency() !== null) {
                $currencyCode = $series->getMoneyCurrency();
                $meta['format'] = 'money';
                $meta['currency'] = $currencyCode;
                $meta['exponent'] = Iso4217::exponent($currencyCode);

                if ($inCents !== null) {
                    $meta['in_cents'] = $inCents;
                }
            }

            $multiSeries[] = [
                'key' => $series->getKey().'__'.$normalizedSeriesKey,
                'label' => $seriesLabel,
                'type' => $series->getType()->value,
                'labels' => $labels,
                'values' => $values,
                'tones' => $tones,
                'points' => $points,
                'meta' => $meta,
            ];
        }

        return [
            'multi_series' => $multiSeries,
            'truncated' => $truncated,
            'bucket_count' => count($orderedBuckets),
        ];
    }

    /**
     * @param  Column<mixed>|null  $seriesColumnDef
     * @param  class-string<\UnitEnum>|null  $seriesEnumClass
     */
    private function resolveSeriesLabel(
        mixed $rawKey,
        bool $seriesIsCurrency,
        ?Column $seriesColumnDef,
        ?string $seriesEnumClass = null,
    ): string {
        $strKey = ChartSeries::normalizeBucketKey($rawKey);

        if ($strKey === '') {
            return 'Unassigned';
        }

        if ($seriesIsCurrency) {
            return strtoupper($strKey);
        }

        $component = $seriesColumnDef?->getComponent();
        $enumClass = ($component instanceof EnumCell ? $component->getEnumClass() : null) ?? $seriesEnumClass;

        if ($enumClass !== null && enum_exists($enumClass)) {
            foreach ($enumClass::cases() as $case) {
                if (ScalarNormalizer::toString($case) === $strKey) {
                    return method_exists($case, 'label')
                        ? (string) $case->label()
                        : Str::headline($case->name);
                }
            }
        }

        $headline = Str::headline($strKey);

        return $headline !== '' ? $headline : $strKey;
    }

    /**
     * @param  iterable<int, object>  $rows
     * @return array<string, mixed>
     */
    private function formatSeriesRows(ChartSeries $series, iterable $rows): array
    {
        $labels = [];
        $values = [];
        $tones = [];
        $points = [];

        foreach ($rows as $row) {
            $rawKey = $row->tabula_chart_key ?? null;
            $rawValue = $row->tabula_chart_value ?? 0;
            $numericValue = SqlSummaryCompiler::normalizeChartNumber($rawValue);

            $presentation = $series->resolveBucketPresentation($rawKey);
            $labels[] = $presentation['label'];
            $values[] = $numericValue;
            $tones[] = $presentation['tone'];
            $points[] = [
                'key' => ChartSeries::normalizeBucketKey($rawKey),
                'label' => $presentation['label'],
                'value' => $numericValue,
                'tone' => $presentation['tone'],
            ];
        }

        return [
            'key' => $series->getKey(),
            'label' => $series->getLabel(),
            'type' => $series->getType()->value,
            'labels' => $labels,
            'values' => $values,
            'tones' => $tones,
            'points' => $points,
            'meta' => $series->buildMeta(),
        ];
    }

    public function resolveMaxBuckets(): int
    {
        return ContainerConfig::int('tabula.charts.max_buckets', 60, min: 1);
    }
}
