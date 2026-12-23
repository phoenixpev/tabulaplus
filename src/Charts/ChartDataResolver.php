<?php

declare(strict_types=1);

namespace Tabula\Charts;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tabula\Columns\Column;
use Tabula\Components\Cells\EnumCell;
use Tabula\Components\Cells\MoneyCell;
use Tabula\Enums\Aggregate;
use Tabula\Filters\Filter;
use Tabula\Formulas\CompiledSqlFormula;
use Tabula\Fx\FxDecimalMath;
use Tabula\Fx\FxExecutionContext;
use Tabula\Fx\FxRateKey;
use Tabula\Fx\FxSqlCompiler;
use Tabula\Query\SqlQueryHelpers;
use Tabula\Query\SqlSummaryCompiler;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Support\ContainerConfig;
use Tabula\Support\Iso4217;
use Tabula\Support\JsonPathSql;
use Tabula\Support\ScalarNormalizer;
use Tabula\TableBuilder;
use UnitEnum;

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
        ?FxExecutionContext $fxContext = null,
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

        $stripSensitiveForEmbed = $context->endpoint === 'embed'
            && $context->config->shouldEmbedStripSensitiveColumns();
        $sensitiveAttributes = [];

        if ($stripSensitiveForEmbed) {
            $builder = TableBuilder::resolve($context->table, $context->config, $context->request);
            $sensitiveAttributes = TableQueryEngine::resolveSensitiveColumnTargets($builder)['attributes'];
        }

        return $this->resolveFromBuilder(
            query: $baseQuery,
            charts: $authorized,
            fxContext: $fxContext,
            visibleColumns: $context->visibleColumns,
            visibleFilters: $context->visibleFilters,
            stripSensitiveForEmbed: $stripSensitiveForEmbed,
            sensitiveAttributes: $sensitiveAttributes,
            request: $context->request,
            timezone: $context->state->timezone !== '' ? $context->state->timezone : 'UTC',
        );
    }

    /**
     * @param  Builder<Model>|QueryBuilder  $query
     * @param  list<ChartSeries>  $charts
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  list<Filter<mixed>>  $visibleFilters
     * @param  array<string, true>  $sensitiveAttributes
     * @return array<string, array<string, mixed>>
     */
    public function resolveFromBuilder(
        Builder|QueryBuilder $query,
        array $charts,
        ?FxExecutionContext $fxContext = null,
        array $visibleColumns = [],
        array $visibleFilters = [],
        bool $stripSensitiveForEmbed = false,
        array $sensitiveAttributes = [],
        ?Request $request = null,
        string $timezone = 'UTC',
    ): array {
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
            $metricColumn = $this->findMetricColumn($visibleColumns, $aggCol);
            $fxPlan = $this->resolveChartFxPlan($series, $metricColumn, $fxContext);
            $maxBuckets = $series->getMaxBuckets() ?? $this->resolveMaxBuckets();

            if ($fxPlan !== null && $fxContext !== null && $fxPlan['currency_column'] !== null && SqlSummaryCompiler::needsChunkedFxFallback($fxContext, $fxPlan['currency_column'], $fxPlan['in_cents'])) {
                $formatted = $this->resolveChunkedSeries($query, $groupExpr, $series, $fxPlan, $fxContext, $maxBuckets, $bucket !== null, 'desc');
            } else {
                $isCountStar = $series->getAggregate() === Aggregate::Count && $aggCol === null;
                $targetCompiled = SqlSummaryCompiler::resolveTargetSqlCompiled($query, $metricColumn, $aggCol ?? '*', $isCountStar);
                $aggBindings = $targetCompiled->bindings;

                if ($fxPlan !== null && $fxContext !== null) {
                    $targetCompiled = FxSqlCompiler::compileConvertedExpression(
                        $query,
                        $targetCompiled,
                        $fxPlan['currency_column'],
                        $fxContext,
                        $fxPlan['in_cents'],
                        $fxContext->dateColumn,
                        $fxPlan['fixed_currency'],
                    );
                    $aggBindings = $targetCompiled->bindings;
                }

                $aggSql = "{$series->getAggregate()->sqlFunction()}({$targetCompiled->sql})";
                $statement = (clone $base)
                    ->selectRaw("({$groupExpr}) AS {$grammar->wrap('tabula_chart_key')}, {$aggSql} AS {$grammar->wrap('tabula_chart_value')}", $aggBindings)
                    ->groupByRaw("({$groupExpr})");

                if ($bucket !== null) {
                    $statement->orderByRaw('tabula_chart_key ASC');
                } else {
                    $statement->orderByRaw('tabula_chart_value DESC, tabula_chart_key ASC');
                }

                $rows = $statement->limit($maxBuckets)->get();
                $formatted = $this->formatSeriesRows($series, $rows, $fxPlan, $fxContext);
            }

            $rawKeys = array_map(
                static fn (array $pt): string => (string) ($pt['key'] ?? ''),
                $formatted['points'],
            );
            $this->attachCrossFilterMeta($formatted, $series, $visibleFilters, $stripSensitiveForEmbed, $sensitiveAttributes, $request, $rawKeys);

            $output[$series->getKey()] = $formatted;
        }

        return $output;
    }

    /**
     * @param  Builder<Model>  $query
     * @param  list<ChartSeries>  $charts
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  list<Filter<mixed>>  $visibleFilters
     * @param  array<string, true>  $sensitiveAttributes
     * @return array<string, array<string, mixed>>
     */
    public function resolveFromEloquentBuilder(
        Builder $query,
        array $charts,
        ?FxExecutionContext $fxContext = null,
        array $visibleColumns = [],
        array $visibleFilters = [],
        bool $stripSensitiveForEmbed = false,
        array $sensitiveAttributes = [],
        ?Request $request = null,
    ): array {
        return $this->resolveFromBuilder($query, $charts, $fxContext, $visibleColumns, $visibleFilters, $stripSensitiveForEmbed, $sensitiveAttributes, $request);
    }

    /**
     * @param  list<ChartSeries>  $charts
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  list<Filter<mixed>>  $visibleFilters
     * @param  array<string, true>  $sensitiveAttributes
     * @return array<string, array<string, mixed>>
     */
    public function resolveFromQueryBuilder(
        QueryBuilder $query,
        array $charts,
        ?FxExecutionContext $fxContext = null,
        array $visibleColumns = [],
        array $visibleFilters = [],
        bool $stripSensitiveForEmbed = false,
        array $sensitiveAttributes = [],
        ?Request $request = null,
    ): array {
        return $this->resolveFromBuilder($query, $charts, $fxContext, $visibleColumns, $visibleFilters, $stripSensitiveForEmbed, $sensitiveAttributes, $request);
    }

    /**
     * Resolve a single ChartSeries with bounded top-N truncation, explicit sort direction, and optional "Other" rollup.
     *
     * @param  Builder<Model>|QueryBuilder  $query
     * @param  Column<mixed>|null  $metricColumn
     * @param  list<Filter<mixed>>  $visibleFilters
     * @param  array<string, true>  $sensitiveAttributes
     * @return array<string, mixed>
     */
    public function resolveWithRollup(
        Builder|QueryBuilder $query,
        ChartSeries $series,
        bool $includeOther,
        string $sortDirection = 'desc',
        string $otherLabel = 'Other',
        ?Column $metricColumn = null,
        ?FxExecutionContext $fxContext = null,
        array $visibleFilters = [],
        bool $stripSensitiveForEmbed = false,
        array $sensitiveAttributes = [],
        ?Request $request = null,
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
        $fxPlan = $this->resolveChartFxPlan($series, $metricColumn, $fxContext);
        $maxBuckets = $series->getMaxBuckets() ?? $this->resolveMaxBuckets();

        if ($fxPlan !== null && $fxContext !== null && $fxPlan['currency_column'] !== null && SqlSummaryCompiler::needsChunkedFxFallback($fxContext, $fxPlan['currency_column'], $fxPlan['in_cents'])) {
            $chunked = $this->resolveChunkedSeries($query, $groupExpr, $series, $fxPlan, $fxContext, $maxBuckets + 1, $bucket !== null, $sortDirection);
            $truncated = count($chunked['points']) > $maxBuckets;
            $points = $truncated ? array_slice($chunked['points'], 0, $maxBuckets) : $chunked['points'];
            $formatted = [
                'key' => $series->getKey(),
                'label' => $series->getLabel(),
                'type' => $series->getType()->value,
                'labels' => array_column($points, 'label'),
                'values' => array_column($points, 'value'),
                'tones' => array_column($points, 'tone'),
                'points' => $points,
                'meta' => $chunked['meta'],
            ];
            $totalNumeric = array_sum(array_column($chunked['points'], 'value'));
        } else {
            $wrappedAggTarget = SqlSummaryCompiler::resolveTargetSqlCompiled(
                $query,
                $metricColumn,
                $aggCol ?? '*',
                $isCountStar,
            );

            if ($fxPlan !== null && $fxContext !== null) {
                $wrappedAggTarget = FxSqlCompiler::compileConvertedExpression(
                    $query,
                    $wrappedAggTarget,
                    $fxPlan['currency_column'],
                    $fxContext,
                    $fxPlan['in_cents'],
                    $fxContext->dateColumn,
                    $fxPlan['fixed_currency'],
                );
            }

            $aggSql = "{$series->getAggregate()->sqlFunction()}({$wrappedAggTarget->sql})";
            $dirSql = strtolower($sortDirection) === 'asc' ? 'ASC' : 'DESC';

            $statement = (clone $base)
                ->selectRaw("({$groupExpr}) AS {$grammar->wrap('tabula_chart_key')}, {$aggSql} AS {$grammar->wrap('tabula_chart_value')}", $wrappedAggTarget->bindings)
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

            $formatted = $this->formatSeriesRows($series, $rows, $fxPlan, $fxContext);
            $totalNumeric = null;

            if ($truncated && $includeOther && $bucket === null && in_array($series->getAggregate(), [Aggregate::Sum, Aggregate::Count], true)) {
                $totalRow = (clone $base)
                    ->selectRaw("{$aggSql} AS {$grammar->wrap('tabula_chart_total')}", $wrappedAggTarget->bindings)
                    ->first();
                $totalNumeric = $fxPlan !== null && $fxContext !== null
                    ? SqlSummaryCompiler::normalizeChartNumber(SqlSummaryCompiler::normalizeFxAggregate($totalRow->tabula_chart_total ?? 0, $fxPlan['in_cents'], $fxPlan['decimals'], $series->getAggregate()->sqlFunction(), $fxContext->reportingCurrency) ?? 0)
                    : SqlSummaryCompiler::normalizeChartNumber($totalRow->tabula_chart_total ?? 0);
            }
        }

        $effectiveIncludeOther = $truncated
            && $includeOther
            && $bucket === null
            && in_array($series->getAggregate(), [Aggregate::Sum, Aggregate::Count], true);

        if ($effectiveIncludeOther && $totalNumeric !== null) {
            $topSum = array_sum($formatted['values']);
            $remainder = $totalNumeric - $topSum;

            if ($remainder < 0 && $totalNumeric >= 0 && $topSum >= 0) {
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

        $rawKeys = array_map(
            static fn (array $pt): string => (string) ($pt['key'] ?? ''),
            $formatted['points'],
        );
        $this->attachCrossFilterMeta($formatted, $series, $visibleFilters, $stripSensitiveForEmbed, $sensitiveAttributes, $request, $rawKeys);

        return $formatted;
    }

    /**
     * Resolve a bounded multi-series (or per-currency split) chart via bounded SQL aggregation (zero N+1).
     *
     * @param  Builder<Model>|QueryBuilder  $query
     * @param  Column<mixed>|null  $metricColumn
     * @param  Column<mixed>|null  $seriesColumnDef
     * @param  list<Filter<mixed>>  $visibleFilters
     * @param  array<string, true>  $sensitiveAttributes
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
        ?FxExecutionContext $fxContext = null,
        array $visibleFilters = [],
        bool $stripSensitiveForEmbed = false,
        array $sensitiveAttributes = [],
        ?Request $request = null,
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
        $fxPlan = $this->resolveChartFxPlan($series, $metricColumn, $fxContext);
        $amountTarget = SqlSummaryCompiler::resolveTargetSqlCompiled(
            $query,
            $metricColumn,
            $aggCol ?? '*',
            $isCountStar,
        );
        $useChunkedFx = $fxPlan !== null
            && $fxContext !== null
            && $fxPlan['currency_column'] !== null
            && SqlSummaryCompiler::needsChunkedFxFallback($fxContext, $fxPlan['currency_column'], $fxPlan['in_cents']);

        $bucket = $series->getDateBucket();
        $cast = ($bucket !== null && $driver === 'pgsql') ? 'timestamp' : null;
        $wrappedGroupCol = $series->getJsonPath() !== null
            ? JsonPathSql::extract($query, (string) $series->getJsonPath(), $cast)
            : SqlSummaryCompiler::wrapColumn($query, $groupCol);
        $groupExpr = $bucket !== null
            ? $bucket->sqlExpression($driver, $wrappedGroupCol)
            : $wrappedGroupCol;

        if ($useChunkedFx) {
            $chunked = $this->resolveChunkedMultiSeries(
                query: $query,
                groupExpr: $groupExpr,
                seriesExpr: $seriesExpr,
                amountTarget: $amountTarget,
                series: $series,
                fxPlan: $fxPlan,
                fxContext: $fxContext,
                maxSeries: $maxSeries,
                maxBuckets: $maxBuckets,
                isDateBucket: $bucket !== null,
                sortDirection: $sortDirection,
                seriesIsCurrency: $seriesIsCurrency,
            );
            $topSeriesKeys = $chunked['top_series_keys'];
            $orderedBuckets = $chunked['ordered_buckets'];
            $matrix = $chunked['matrix'];
            $truncated = $chunked['truncated'];

            if ($topSeriesKeys === [] || $orderedBuckets === []) {
                return [
                    'multi_series' => [],
                    'truncated' => false,
                    'bucket_count' => 0,
                ];
            }
        } else {
            $wrappedAggTarget = $amountTarget;

            if ($fxPlan !== null && $fxContext !== null) {
                $wrappedAggTarget = FxSqlCompiler::compileConvertedExpression(
                    $query,
                    $wrappedAggTarget,
                    $fxPlan['currency_column'],
                    $fxContext,
                    $fxPlan['in_cents'],
                    $fxContext->dateColumn,
                    $fxPlan['fixed_currency'],
                );
            }

            $aggSql = "{$series->getAggregate()->sqlFunction()}({$wrappedAggTarget->sql})";
            $aggBindings = $wrappedAggTarget->bindings;

            $topSeriesStmt = (clone $base)
                ->selectRaw("({$seriesExpr}) AS {$grammar->wrap('tabula_series_key')}, {$aggSql} AS {$grammar->wrap('tabula_series_mag')}", $aggBindings)
                ->whereRaw("({$seriesExpr}) IS NOT NULL");

            if ($seriesIsCurrency) {
                $topSeriesStmt->whereRaw("({$seriesExpr}) <> ''");
            }

            $topSeriesRows = $topSeriesStmt
                ->groupByRaw("({$seriesExpr})")
                ->orderByRaw("ABS({$aggSql}) DESC, tabula_series_key ASC", $aggBindings)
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
            $dirSql = strtolower($sortDirection) === 'asc' ? 'ASC' : 'DESC';

            $bucketStmt = (clone $base)
                ->selectRaw("({$groupExpr}) AS {$grammar->wrap('tabula_chart_key')}, {$aggSql} AS {$grammar->wrap('tabula_chart_value')}", $aggBindings)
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
                ->selectRaw("({$groupExpr}) AS {$grammar->wrap('tabula_chart_key')}, ({$seriesExpr}) AS {$grammar->wrap('tabula_series_key')}, {$aggSql} AS {$grammar->wrap('tabula_chart_value')}", $aggBindings)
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
                $rawVal = $cRow->tabula_chart_value ?? 0;

                if ($fxPlan !== null && $fxContext !== null) {
                    $normFx = SqlSummaryCompiler::normalizeFxAggregate($rawVal, $fxPlan['in_cents'], $fxPlan['decimals'], $series->getAggregate()->sqlFunction(), $fxContext->reportingCurrency);
                    $matrix[$sKey][$bKey] = SqlSummaryCompiler::normalizeChartNumber($normFx ?? 0);
                } else {
                    $matrix[$sKey][$bKey] = SqlSummaryCompiler::normalizeChartNumber($rawVal);
                }
            }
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

            if ($fxPlan !== null && $fxContext !== null && $fxContext->reportingCurrency !== null) {
                $meta['format'] = 'money';
                $meta['currency'] = $fxContext->reportingCurrency;
                $meta['exponent'] = Iso4217::exponent($fxContext->reportingCurrency);
                $meta['fx_normalized'] = true;

                if ($inCents !== null) {
                    $meta['in_cents'] = $inCents;
                }
            } elseif ($seriesIsCurrency) {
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

            $seriesCross = $visibleFilters !== []
                ? ChartCrossFilterResolver::resolveSeriesMeta(
                    seriesColumn: $seriesColumn,
                    seriesJsonPath: $seriesJsonPath,
                    seriesValue: $sKeyStr,
                    visibleFilters: $visibleFilters,
                    stripSensitiveForEmbed: $stripSensitiveForEmbed,
                    sensitiveAttributes: $sensitiveAttributes,
                )
                : null;

            if ($seriesCross !== null) {
                $meta['series_cross_filter'] = $seriesCross;
            }

            $entry = [
                'key' => $series->getKey().'__'.$normalizedSeriesKey,
                'label' => $seriesLabel,
                'type' => $series->getType()->value,
                'labels' => $labels,
                'values' => $values,
                'tones' => $tones,
                'points' => $points,
                'meta' => $meta,
            ];

            $rawBucketKeys = array_map('strval', array_keys($orderedBuckets));
            $this->attachCrossFilterMeta($entry, $series, $visibleFilters, $stripSensitiveForEmbed, $sensitiveAttributes, $request, $rawBucketKeys);

            $multiSeries[] = $entry;
        }

        return [
            'multi_series' => $multiSeries,
            'truncated' => $truncated,
            'bucket_count' => count($orderedBuckets),
        ];
    }

    /**
     * @param  Column<mixed>|null  $seriesColumnDef
     * @param  class-string<UnitEnum>|null  $seriesEnumClass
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
     * @param  array{currency_column: string|null, fixed_currency: string|null, in_cents: bool, decimals: int|null}|null  $fxPlan
     * @return array<string, mixed>
     */
    private function formatSeriesRows(
        ChartSeries $series,
        iterable $rows,
        ?array $fxPlan = null,
        ?FxExecutionContext $fxContext = null,
    ): array {
        $labels = [];
        $values = [];
        $tones = [];
        $points = [];
        $sqlFn = $series->getAggregate()->sqlFunction();

        foreach ($rows as $row) {
            $rawKey = $row->tabula_chart_key ?? null;
            $rawValue = $row->tabula_chart_value ?? 0;

            if ($fxPlan !== null && $fxContext !== null) {
                $norm = SqlSummaryCompiler::normalizeFxAggregate(
                    $rawValue,
                    $fxPlan['in_cents'],
                    $fxPlan['decimals'],
                    $sqlFn,
                    $fxContext->reportingCurrency,
                );
                $numericValue = SqlSummaryCompiler::normalizeChartNumber($norm ?? 0);
            } else {
                $numericValue = SqlSummaryCompiler::normalizeChartNumber($rawValue);
            }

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

        $meta = $series->buildMeta();

        if ($fxPlan !== null && $fxContext !== null && $fxContext->reportingCurrency !== null) {
            $meta['format'] = 'money';
            $meta['currency'] = $fxContext->reportingCurrency;
            $meta['exponent'] = Iso4217::exponent($fxContext->reportingCurrency);
            $meta['fx_normalized'] = true;
        }

        return [
            'key' => $series->getKey(),
            'label' => $series->getLabel(),
            'type' => $series->getType()->value,
            'labels' => $labels,
            'values' => $values,
            'tones' => $tones,
            'points' => $points,
            'meta' => $meta,
        ];
    }

    /**
     * @param  list<Column<mixed>>  $visibleColumns
     * @return Column<mixed>|null
     */
    private function findMetricColumn(array $visibleColumns, ?string $aggCol): ?Column
    {
        if ($aggCol === null || $aggCol === '' || $aggCol === '*') {
            return null;
        }

        foreach ($visibleColumns as $column) {
            if ($column->getKey() === $aggCol || $column->getAttribute() === $aggCol) {
                return $column;
            }
        }

        return null;
    }

    /**
     * @param  Column<mixed>|null  $metricColumn
     * @return array{currency_column: string|null, fixed_currency: string|null, in_cents: bool, decimals: int|null}|null
     */
    private function resolveChartFxPlan(
        ChartSeries $series,
        ?Column $metricColumn,
        ?FxExecutionContext $fxContext,
    ): ?array {
        if ($fxContext === null || ! $fxContext->active || $series->getAggregate() === Aggregate::Count || $series->getAggregateColumn() === null) {
            return null;
        }

        $component = $metricColumn?->getComponent();
        $isMoney = $component instanceof MoneyCell || $series->getMoneyCurrency() !== null;

        if (! $isMoney) {
            return null;
        }

        $currencyColumn = ($component instanceof MoneyCell ? $component->getCurrencyColumn() : null) ?? $fxContext->fxColumn;
        $fixedCurrency = $currencyColumn === null
            ? ($component instanceof MoneyCell ? $component->getCurrency() : $series->getMoneyCurrency())
            : null;

        return [
            'currency_column' => $currencyColumn,
            'fixed_currency' => $fixedCurrency,
            'in_cents' => $component instanceof MoneyCell ? $component->isInCents() : true,
            'decimals' => $component instanceof MoneyCell ? Iso4217::exponent($fxContext->reportingCurrency ?? $component->getCurrency()) : null,
        ];
    }

    /**
     * @param  Builder<Model>|QueryBuilder  $query
     * @param  array{currency_column: string|null, fixed_currency: string|null, in_cents: bool, decimals: int|null}  $fxPlan
     * @return array{points: list<array<string, mixed>>, meta: array<string, mixed>}
     */
    private function resolveChunkedSeries(
        Builder|QueryBuilder $query,
        string $groupExpr,
        ChartSeries $series,
        array $fxPlan,
        FxExecutionContext $fxContext,
        int $limit,
        bool $isDateBucket,
        string $sortDirection,
    ): array {
        $base = SqlQueryHelpers::stripOrderingAndSelects($query);
        $grammar = $base->getGrammar();
        $aggCol = $series->getAggregateColumn() ?? '*';
        $amountTarget = SqlSummaryCompiler::resolveTargetSqlCompiled($query, null, $aggCol, false);
        $currExpr = FxSqlCompiler::wrapCurrencyColumn($query, (string) $fxPlan['currency_column']);
        $dayExpr = ($fxContext->dateColumn !== null && trim($fxContext->dateColumn) !== '')
            ? FxSqlCompiler::dateDayExpression($query, $fxContext->dateColumn)
            : 'NULL';

        $selects = [
            "({$groupExpr}) AS {$grammar->wrap('tabula_ck')}",
            "({$amountTarget->sql}) AS {$grammar->wrap('tabula_fx_amount')}",
            "{$currExpr} AS {$grammar->wrap('tabula_fx_currency')}",
            "{$dayExpr} AS {$grammar->wrap('tabula_fx_date')}",
        ];

        $acc = [];
        $processed = 0;
        $reporting = (string) $fxContext->reportingCurrency;

        foreach ((clone $base)->selectRaw(implode(', ', $selects), $amountTarget->bindings)->cursor() as $row) {
            $processed++;
            FxSqlCompiler::assertRowLimit($processed, $fxContext);
            $rawAmt = $row->tabula_fx_amount ?? null;

            if ($rawAmt === null || ! is_numeric($rawAmt)) {
                continue;
            }

            $curr = is_string($row->tabula_fx_currency ?? null) ? FxRateKey::normalizeCurrency($row->tabula_fx_currency) : '';
            $date = is_string($row->tabula_fx_date ?? null) && trim($row->tabula_fx_date) !== '' ? trim($row->tabula_fx_date) : null;
            $quote = $curr !== '' ? $fxContext->quoteForDate($curr, $date) : null;

            if ($quote === null) {
                continue;
            }

            $converted = $fxContext->converter->convertDecimal(
                is_int($rawAmt) ? $rawAmt : (string) $rawAmt,
                $curr,
                $reporting,
                $quote->rate,
                $fxPlan['in_cents'],
                $fxPlan['decimals'],
            );

            if ($converted === null) {
                continue;
            }

            $bKey = ChartSeries::normalizeBucketKey($row->tabula_ck ?? null);
            $acc[$bKey] ??= ['sum' => '0', 'count' => 0, 'min' => null, 'max' => null];
            $acc[$bKey]['sum'] = FxDecimalMath::add($acc[$bKey]['sum'], $converted);
            $acc[$bKey]['count']++;

            if ($acc[$bKey]['min'] === null || FxDecimalMath::compare($converted, $acc[$bKey]['min']) < 0) {
                $acc[$bKey]['min'] = $converted;
            }

            if ($acc[$bKey]['max'] === null || FxDecimalMath::compare($converted, $acc[$bKey]['max']) > 0) {
                $acc[$bKey]['max'] = $converted;
            }
        }

        $sqlFn = $series->getAggregate()->sqlFunction();
        $points = [];

        foreach ($acc as $bKey => $bucket) {
            $raw = match ($sqlFn) {
                'AVG' => $bucket['count'] > 0 ? FxDecimalMath::div($bucket['sum'], $bucket['count'], 6) : null,
                'MIN' => $bucket['min'],
                'MAX' => $bucket['max'],
                default => $bucket['sum'],
            };
            $norm = SqlSummaryCompiler::normalizeFxAggregate($raw, $fxPlan['in_cents'], $fxPlan['decimals'], $sqlFn, $reporting);
            $val = SqlSummaryCompiler::normalizeChartNumber($norm ?? 0);
            $presentation = $series->resolveBucketPresentation($bKey === '' ? null : $bKey);
            $points[] = [
                'key' => (string) $bKey,
                'label' => $presentation['label'],
                'value' => $val,
                'tone' => $presentation['tone'],
            ];
        }

        $isAsc = strtolower($sortDirection) === 'asc';

        if ($isDateBucket) {
            usort($points, static fn (array $a, array $b): int => $a['key'] <=> $b['key']);
        } else {
            usort($points, static function (array $a, array $b) use ($isAsc): int {
                $cmp = $isAsc ? ($a['value'] <=> $b['value']) : ($b['value'] <=> $a['value']);

                return $cmp !== 0 ? $cmp : ($a['key'] <=> $b['key']);
            });
        }

        $points = array_slice($points, 0, max(1, $limit));
        $meta = $series->buildMeta();
        $meta['format'] = 'money';
        $meta['currency'] = $reporting;
        $meta['exponent'] = Iso4217::exponent($reporting);
        $meta['fx_normalized'] = true;

        return [
            'points' => $points,
            'meta' => $meta,
        ];
    }

    /**
     * Streaming exact PHP FX accumulation fallback for multi-series charts exceeding sql_case_pair_threshold.
     *
     * @param  Builder<Model>|QueryBuilder  $query
     * @param  array{currency_column: string|null, fixed_currency: string|null, in_cents: bool, decimals: int|null}  $fxPlan
     * @return array{
     *     top_series_keys: list<mixed>,
     *     ordered_buckets: array<string, mixed>,
     *     matrix: array<string, array<string, int|float>>,
     *     truncated: bool,
     * }
     */
    private function resolveChunkedMultiSeries(
        Builder|QueryBuilder $query,
        string $groupExpr,
        string $seriesExpr,
        CompiledSqlFormula $amountTarget,
        ChartSeries $series,
        array $fxPlan,
        FxExecutionContext $fxContext,
        int $maxSeries,
        int $maxBuckets,
        bool $isDateBucket,
        string $sortDirection,
        bool $seriesIsCurrency,
    ): array {
        $base = SqlQueryHelpers::stripOrderingAndSelects($query);
        $grammar = $base->getGrammar();
        $currExpr = FxSqlCompiler::wrapCurrencyColumn($query, (string) $fxPlan['currency_column']);
        $dayExpr = ($fxContext->dateColumn !== null && trim($fxContext->dateColumn) !== '')
            ? FxSqlCompiler::dateDayExpression($query, $fxContext->dateColumn)
            : 'NULL';

        $selects = [
            "({$groupExpr}) AS {$grammar->wrap('tabula_ck')}",
            "({$seriesExpr}) AS {$grammar->wrap('tabula_sk')}",
            "({$amountTarget->sql}) AS {$grammar->wrap('tabula_fx_amount')}",
            "{$currExpr} AS {$grammar->wrap('tabula_fx_currency')}",
            "{$dayExpr} AS {$grammar->wrap('tabula_fx_date')}",
        ];

        $stmt = (clone $base)
            ->selectRaw(implode(', ', $selects), $amountTarget->bindings)
            ->whereRaw("({$seriesExpr}) IS NOT NULL");

        if ($seriesIsCurrency) {
            $stmt->whereRaw("({$seriesExpr}) <> ''");
        }

        $seriesAcc = [];
        $cellAcc = [];
        $rawSeriesKeys = [];
        $rawBucketKeys = [];
        $processed = 0;
        $reporting = (string) $fxContext->reportingCurrency;

        foreach ($stmt->cursor() as $row) {
            $processed++;
            FxSqlCompiler::assertRowLimit($processed, $fxContext);
            $rawAmt = $row->tabula_fx_amount ?? null;

            if ($rawAmt === null || ! is_numeric($rawAmt)) {
                continue;
            }

            $rawSKey = $row->tabula_sk ?? null;
            $sKey = ChartSeries::normalizeBucketKey($rawSKey);

            if ($rawSKey === null || $sKey === '') {
                continue;
            }

            $curr = is_string($row->tabula_fx_currency ?? null) ? FxRateKey::normalizeCurrency($row->tabula_fx_currency) : '';
            $date = is_string($row->tabula_fx_date ?? null) && trim($row->tabula_fx_date) !== '' ? trim($row->tabula_fx_date) : null;
            $quote = $curr !== '' ? $fxContext->quoteForDate($curr, $date) : null;

            if ($quote === null) {
                continue;
            }

            $converted = $fxContext->converter->convertDecimal(
                is_int($rawAmt) ? $rawAmt : (string) $rawAmt,
                $curr,
                $reporting,
                $quote->rate,
                $fxPlan['in_cents'],
                $fxPlan['decimals'],
            );

            if ($converted === null) {
                continue;
            }

            $rawBKey = $row->tabula_ck ?? null;
            $bKey = ChartSeries::normalizeBucketKey($rawBKey);
            $rawSeriesKeys[$sKey] ??= $rawSKey;
            $rawBucketKeys[$bKey] ??= $rawBKey;

            $seriesAcc[$sKey] ??= ['sum' => '0', 'count' => 0, 'min' => null, 'max' => null];
            $seriesAcc[$sKey]['sum'] = FxDecimalMath::add($seriesAcc[$sKey]['sum'], $converted);
            $seriesAcc[$sKey]['count']++;

            if ($seriesAcc[$sKey]['min'] === null || FxDecimalMath::compare($converted, $seriesAcc[$sKey]['min']) < 0) {
                $seriesAcc[$sKey]['min'] = $converted;
            }

            if ($seriesAcc[$sKey]['max'] === null || FxDecimalMath::compare($converted, $seriesAcc[$sKey]['max']) > 0) {
                $seriesAcc[$sKey]['max'] = $converted;
            }

            $cellAcc[$sKey][$bKey] ??= ['sum' => '0', 'count' => 0, 'min' => null, 'max' => null];
            $cellAcc[$sKey][$bKey]['sum'] = FxDecimalMath::add($cellAcc[$sKey][$bKey]['sum'], $converted);
            $cellAcc[$sKey][$bKey]['count']++;

            if ($cellAcc[$sKey][$bKey]['min'] === null || FxDecimalMath::compare($converted, $cellAcc[$sKey][$bKey]['min']) < 0) {
                $cellAcc[$sKey][$bKey]['min'] = $converted;
            }

            if ($cellAcc[$sKey][$bKey]['max'] === null || FxDecimalMath::compare($converted, $cellAcc[$sKey][$bKey]['max']) > 0) {
                $cellAcc[$sKey][$bKey]['max'] = $converted;
            }
        }

        if ($seriesAcc === []) {
            return [
                'top_series_keys' => [],
                'ordered_buckets' => [],
                'matrix' => [],
                'truncated' => false,
            ];
        }

        $sqlFn = $series->getAggregate()->sqlFunction();
        $finalize = static function (array $bucket) use ($sqlFn, $fxPlan, $reporting): int|float {
            $raw = match ($sqlFn) {
                'AVG' => $bucket['count'] > 0 ? FxDecimalMath::div($bucket['sum'], $bucket['count'], 6) : null,
                'MIN' => $bucket['min'],
                'MAX' => $bucket['max'],
                default => $bucket['sum'],
            };
            $norm = SqlSummaryCompiler::normalizeFxAggregate($raw, $fxPlan['in_cents'], $fxPlan['decimals'], $sqlFn, $reporting);

            return SqlSummaryCompiler::normalizeChartNumber($norm ?? 0);
        };

        $seriesRanked = [];

        foreach ($seriesAcc as $sKey => $acc) {
            $seriesRanked[] = [
                'key' => $sKey,
                'mag' => abs((float) $finalize($acc)),
            ];
        }

        usort($seriesRanked, static function (array $a, array $b): int {
            $cmp = $b['mag'] <=> $a['mag'];

            return $cmp !== 0 ? $cmp : ($a['key'] <=> $b['key']);
        });

        $seriesRanked = array_slice($seriesRanked, 0, $maxSeries);
        $topSeriesKeys = [];
        $topSeriesKeyStrs = [];

        foreach ($seriesRanked as $entry) {
            $topSeriesKeyStrs[] = $entry['key'];
            $topSeriesKeys[] = $rawSeriesKeys[$entry['key']];
        }

        $bucketTotals = [];

        foreach ($topSeriesKeyStrs as $sKey) {
            foreach ($cellAcc[$sKey] ?? [] as $bKey => $cell) {
                $bucketTotals[$bKey] ??= ['sum' => '0', 'count' => 0, 'min' => null, 'max' => null];
                $bucketTotals[$bKey]['sum'] = FxDecimalMath::add($bucketTotals[$bKey]['sum'], $cell['sum']);
                $bucketTotals[$bKey]['count'] += $cell['count'];

                if ($cell['min'] !== null && ($bucketTotals[$bKey]['min'] === null || FxDecimalMath::compare($cell['min'], $bucketTotals[$bKey]['min']) < 0)) {
                    $bucketTotals[$bKey]['min'] = $cell['min'];
                }

                if ($cell['max'] !== null && ($bucketTotals[$bKey]['max'] === null || FxDecimalMath::compare($cell['max'], $bucketTotals[$bKey]['max']) > 0)) {
                    $bucketTotals[$bKey]['max'] = $cell['max'];
                }
            }
        }

        $bucketEntries = [];

        foreach ($bucketTotals as $bKey => $acc) {
            $bucketEntries[] = [
                'key' => (string) $bKey,
                'value' => $finalize($acc),
            ];
        }

        $isAsc = strtolower($sortDirection) === 'asc';

        if ($isDateBucket) {
            usort($bucketEntries, static fn (array $a, array $b): int => $a['key'] <=> $b['key']);
        } else {
            usort($bucketEntries, static function (array $a, array $b) use ($isAsc): int {
                $cmp = $isAsc ? ($a['value'] <=> $b['value']) : ($b['value'] <=> $a['value']);

                return $cmp !== 0 ? $cmp : ($a['key'] <=> $b['key']);
            });
        }

        $effectiveMaxBuckets = min($maxBuckets, max(1, intdiv(150, count($topSeriesKeys))));
        $truncated = count($bucketEntries) > $effectiveMaxBuckets;

        if ($truncated) {
            $bucketEntries = array_slice($bucketEntries, 0, $effectiveMaxBuckets);
        }

        $orderedBuckets = [];

        foreach ($bucketEntries as $entry) {
            $orderedBuckets[$entry['key']] = $rawBucketKeys[$entry['key']];
        }

        $matrix = [];

        foreach ($topSeriesKeyStrs as $sKey) {
            foreach (array_keys($orderedBuckets) as $bKey) {
                if (isset($cellAcc[$sKey][$bKey])) {
                    $matrix[$sKey][$bKey] = $finalize($cellAcc[$sKey][$bKey]);
                }
            }
        }

        return [
            'top_series_keys' => $topSeriesKeys,
            'ordered_buckets' => $orderedBuckets,
            'matrix' => $matrix,
            'truncated' => $truncated,
        ];
    }

    /**
     * @param  array<string, mixed>  $formatted
     * @param  list<Filter<mixed>>  $visibleFilters
     * @param  array<string, true>  $sensitiveAttributes
     * @param  list<string>  $rawKeys
     */
    public function attachCrossFilterMeta(
        array &$formatted,
        ChartSeries $series,
        array $visibleFilters,
        bool $stripSensitiveForEmbed = false,
        array $sensitiveAttributes = [],
        ?Request $request = null,
        array $rawKeys = [],
    ): void {
        if ($visibleFilters === [] || ! $series->isCrossFilterable()) {
            return;
        }

        $crossFilter = ChartCrossFilterResolver::resolveMeta(
            $series,
            $visibleFilters,
            $stripSensitiveForEmbed,
            $sensitiveAttributes,
        );

        if ($crossFilter === null) {
            return;
        }

        $formatted['meta']['cross_filter'] = $crossFilter;

        if ($series->getFilterTransform() !== null && $request !== null && is_array($formatted['points'] ?? null)) {
            foreach ($formatted['points'] as $idx => &$point) {
                if (($point['key'] ?? '') === '__tabula_other__') {
                    continue;
                }

                $rawKey = $rawKeys[$idx] ?? ($point['key'] ?? null);
                $point['filter_value'] = ChartCrossFilterResolver::resolvePointFilterValue($series, $rawKey, $request);
            }
            unset($point);
        }
    }

    public function resolveMaxBuckets(): int
    {
        return ContainerConfig::int('tabula.charts.max_buckets', 60, min: 1);
    }
}
