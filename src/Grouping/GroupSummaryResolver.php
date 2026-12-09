<?php

declare(strict_types=1);

namespace Tabula\Grouping;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Tabula\Columns\Column;
use Tabula\Columns\FormulaColumn;
use Tabula\Enums\SummaryScope;
use Tabula\Formulas\CompiledSqlFormula;
use Tabula\Query\SqlQueryHelpers;
use Tabula\Query\SqlSummaryCompiler;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Summaries\Count;
use Tabula\Summaries\CustomSummary;
use Tabula\Support\JsonPathSql;

/**
 * Executes a single GROUP BY aggregate query resolving group counts and per-column subtotals.
 */
final class GroupSummaryResolver
{
    /**
     * @param  list<Column<mixed>>  $summaryColumns
     * @param  Builder<Model>|null  $scopedQuery
     * @return list<array{
     *     key: string,
     *     label: string,
     *     count: int,
     *     summaries: array<string, list<array{key: string, label: string, value: mixed, scope: string}>>,
     *     subtotals: array<string, int|float|string>,
     * }>
     */
    public function resolve(
        TableQueryEngine $engine,
        TableQueryContext $context,
        RowGroup $group,
        array $summaryColumns,
        ?Builder $scopedQuery = null,
    ): array {
        $scoped = $scopedQuery !== null
            ? clone $scopedQuery
            : $engine->buildScopedQuery($context, forListing: false, applyTab: true);

        return $this->resolveFromBuilder($scoped, $group, $summaryColumns);
    }

    /**
     * @param  Builder<Model>|QueryBuilder  $query
     * @param  list<Column<mixed>>  $summaryColumns
     * @return list<array{
     *     key: string,
     *     label: string,
     *     count: int,
     *     summaries: array<string, list<array{key: string, label: string, value: mixed, scope: string}>>,
     *     subtotals: array<string, int|float|string>,
     * }>
     */
    public function resolveFromBuilder(
        Builder|QueryBuilder $query,
        RowGroup $group,
        array $summaryColumns,
    ): array {
        $base = SqlQueryHelpers::stripOrderingAndSelects($query);
        $grammar = $base->getGrammar();
        $driver = $base->getConnection()->getDriverName();
        $groupExpr = $this->resolveGroupExpression($query, $driver, $group);

        $selects = [
            "({$groupExpr}) AS {$grammar->wrap('tabula_group_key')}",
            "COUNT(*) AS {$grammar->wrap('tabula_group_count')}",
        ];
        $selectBindings = [];

        $sqlMeta = [];
        $customSummaries = [];
        $index = 0;

        foreach ($summaryColumns as $column) {
            $colKey = $column->getKey();

            foreach ($column->getSummarizers() as $pos => $summarizer) {
                if (! in_array($summarizer->getScope(), [SummaryScope::Filtered, SummaryScope::Both], true)) {
                    continue;
                }

                if ($summarizer instanceof CustomSummary) {
                    if ($query instanceof Builder) {
                        $customSummaries[] = [
                            'colKey' => $colKey,
                            'pos' => $pos,
                            'summarizer' => $summarizer,
                        ];
                    }

                    continue;
                }

                $sqlFn = SqlSummaryCompiler::resolveSqlFunction($summarizer);

                if ($sqlFn === null) {
                    continue;
                }

                $isCount = $summarizer instanceof Count;

                if ($column instanceof FormulaColumn && ! $isCount) {
                    $compiledFormula = $column->compileForQuery($query);

                    if ($compiledFormula === null) {
                        continue;
                    }

                    $compiledTarget = new CompiledSqlFormula("({$compiledFormula->sql})", $compiledFormula->bindings);
                } else {
                    $compiledTarget = SqlSummaryCompiler::resolveTargetSqlCompiled($query, $column, null, $isCount);
                }
                $alias = "tabula_gs_{$index}";
                $selects[] = "{$sqlFn}({$compiledTarget->sql}) AS {$grammar->wrap($alias)}";
                array_push($selectBindings, ...$compiledTarget->bindings);
                $sqlMeta[$alias] = [
                    'colKey' => $colKey,
                    'pos' => $pos,
                    'summarizer' => $summarizer,
                ];
                $index++;
            }
        }

        $direction = strtoupper($group->getDirection());
        $rows = (clone $base)
            ->selectRaw(implode(', ', $selects), $selectBindings)
            ->groupByRaw("({$groupExpr})")
            ->orderByRaw("tabula_group_key {$direction}")
            ->get();

        $groups = [];

        foreach ($rows as $row) {
            $rawKey = $row->tabula_group_key ?? null;
            $strKey = $rawKey === null ? '' : (string) $rawKey;
            $count = (int) ($row->tabula_group_count ?? 0);

            $colSummaries = [];

            foreach ($sqlMeta as $alias => $meta) {
                $colSummaries[$meta['colKey']][$meta['pos']] = [
                    'key' => $meta['summarizer']->getKey(),
                    'label' => $meta['summarizer']->getLabel(),
                    'value' => SqlSummaryCompiler::normalizeNumeric($row->{$alias} ?? null),
                    'scope' => SummaryScope::Filtered->value,
                ];
            }

            foreach ($customSummaries as $custom) {
                /** @var Builder<Model> $subQuery */
                $subQuery = clone $query;

                if ($rawKey === null) {
                    $subQuery->whereRaw("({$groupExpr}) IS NULL");
                } else {
                    $subQuery->whereRaw("({$groupExpr}) = ?", [$rawKey]);
                }

                $val = ($custom['summarizer']->getResolver())($subQuery, $custom['colKey']);
                $colSummaries[$custom['colKey']][$custom['pos']] = [
                    'key' => $custom['summarizer']->getKey(),
                    'label' => $custom['summarizer']->getLabel(),
                    'value' => $val,
                    'scope' => SummaryScope::Filtered->value,
                ];
            }

            $subtotals = [];

            foreach ($colSummaries as $colKey => $entries) {
                ksort($entries);
                $valuesList = array_values($entries);
                $colSummaries[$colKey] = $valuesList;
                $primary = $valuesList[0]['value'] ?? null;

                if (is_int($primary) || is_float($primary) || is_string($primary)) {
                    $subtotals[$colKey] = $primary;
                }
            }

            $groups[] = [
                'key' => $strKey,
                'label' => $group->formatGroupLabel($rawKey),
                'count' => $count,
                'summaries' => $colSummaries,
                'subtotals' => $subtotals,
            ];
        }

        return $groups;
    }

    /**
     * @param  Builder<Model>  $query
     * @param  list<Column<mixed>>  $summaryColumns
     * @return list<array{
     *     key: string,
     *     label: string,
     *     count: int,
     *     summaries: array<string, list<array{key: string, label: string, value: mixed, scope: string}>>,
     *     subtotals: array<string, int|float|string>,
     * }>
     */
    public function resolveFromEloquentBuilder(
        Builder $query,
        RowGroup $group,
        array $summaryColumns,
    ): array {
        return $this->resolveFromBuilder($query, $group, $summaryColumns);
    }

    /**
     * Resolve grouping directly on a raw database QueryBuilder (shared by QueryBuilderDataSource).
     *
     * @param  list<Column<mixed>>  $summaryColumns
     * @return list<array<string, mixed>>
     */
    public function resolveFromQueryBuilder(
        QueryBuilder $query,
        RowGroup $group,
        array $summaryColumns,
    ): array {
        return $this->resolveFromBuilder($query, $group, $summaryColumns);
    }

    /**
     * @param  Builder<Model>|QueryBuilder  $query
     */
    public function resolveGroupExpression(Builder|QueryBuilder $query, string $driver, RowGroup $group): string
    {
        $bucket = $group->getDateBucket();
        $cast = ($bucket !== null && $driver === 'pgsql') ? 'timestamp' : null;
        $baseExpr = $group->getJsonPath() !== null
            ? JsonPathSql::extract($query, (string) $group->getJsonPath(), $cast)
            : SqlSummaryCompiler::wrapColumn($query, $group->getColumn());

        return $bucket !== null
            ? $bucket->sqlExpression($driver, $baseExpr)
            : $baseExpr;
    }

    /**
     * @param  Builder<Model>  $query
     */
    public function resolveEloquentGroupExpression(Builder $query, string $driver, RowGroup $group): string
    {
        return $this->resolveGroupExpression($query, $driver, $group);
    }

    public function resolveBaseGroupExpression(QueryBuilder $query, string $driver, RowGroup $group): string
    {
        return $this->resolveGroupExpression($query, $driver, $group);
    }
}
