<?php

declare(strict_types=1);

namespace Tabula\Charts;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Tabula\Enums\Aggregate;
use Tabula\Query\SqlQueryHelpers;
use Tabula\Query\SqlSummaryCompiler;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Support\ContainerConfig;
use Tabula\Support\JsonPathSql;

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
                'key' => $rawKey === null ? '' : (string) $rawKey,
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
