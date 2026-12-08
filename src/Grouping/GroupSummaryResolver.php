<?php

declare(strict_types=1);

namespace Tabula\Grouping;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Tabula\Columns\Column;
use Tabula\Columns\ComputedColumn;
use Tabula\Enums\SummaryScope;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Summaries\Average;
use Tabula\Summaries\Count;
use Tabula\Summaries\CustomSummary;
use Tabula\Summaries\Max;
use Tabula\Summaries\Min;
use Tabula\Summaries\Sum;
use Tabula\Summaries\Summarizer;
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

        return $this->resolveFromEloquentBuilder($scoped, $group, $summaryColumns);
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
        $base = (clone $query)
            ->toBase()
            ->cloneWithout(['columns', 'orders', 'limit', 'offset'])
            ->cloneWithoutBindings(['select', 'order']);

        $grammar = $base->getGrammar();
        $driver = $query->getConnection()->getDriverName();
        $groupExpr = $this->resolveEloquentGroupExpression($query, $driver, $group);

        $selects = [
            "({$groupExpr}) AS {$grammar->wrap('tabula_group_key')}",
            "COUNT(*) AS {$grammar->wrap('tabula_group_count')}",
        ];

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
                    $customSummaries[] = [
                        'colKey' => $colKey,
                        'pos' => $pos,
                        'summarizer' => $summarizer,
                    ];

                    continue;
                }

                $sqlFn = $this->resolveSqlFunction($summarizer);

                if ($sqlFn === null) {
                    continue;
                }

                $targetSql = $this->resolveEloquentSummarySql($query, $column, $summarizer);
                $alias = "tabula_gs_{$index}";
                $selects[] = "{$sqlFn}({$targetSql}) AS {$grammar->wrap($alias)}";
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
            ->selectRaw(implode(', ', $selects))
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
                $val = $this->normalizeNumeric($row->{$alias} ?? null);
                $colSummaries[$meta['colKey']][$meta['pos']] = [
                    'key' => $meta['summarizer']->getKey(),
                    'label' => $meta['summarizer']->getLabel(),
                    'value' => $val,
                    'scope' => SummaryScope::Filtered->value,
                ];
            }

            foreach ($customSummaries as $custom) {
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
        $base = (clone $query)
            ->cloneWithout(['columns', 'orders', 'limit', 'offset'])
            ->cloneWithoutBindings(['select', 'order']);

        $grammar = $base->getGrammar();
        $driver = $base->getConnection()->getDriverName();
        $groupExpr = $this->resolveBaseGroupExpression($base, $driver, $group);

        $selects = [
            "({$groupExpr}) AS {$grammar->wrap('tabula_group_key')}",
            "COUNT(*) AS {$grammar->wrap('tabula_group_count')}",
        ];

        $sqlMeta = [];
        $index = 0;

        foreach ($summaryColumns as $column) {
            $colKey = $column->getKey();

            foreach ($column->getSummarizers() as $pos => $summarizer) {
                if (! in_array($summarizer->getScope(), [SummaryScope::Filtered, SummaryScope::Both], true)) {
                    continue;
                }

                $sqlFn = $this->resolveSqlFunction($summarizer);

                if ($sqlFn === null) {
                    continue;
                }

                $targetSql = $summarizer instanceof Count
                    ? '*'
                    : ($column->hasJsonPath()
                        ? JsonPathSql::extract($base, (string) $column->getJsonPath(), 'numeric')
                        : $grammar->wrap($column->getAttribute()));

                $alias = "tabula_gs_{$index}";
                $selects[] = "{$sqlFn}({$targetSql}) AS {$grammar->wrap($alias)}";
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
            ->selectRaw(implode(', ', $selects))
            ->groupByRaw("({$groupExpr})")
            ->orderByRaw("tabula_group_key {$direction}")
            ->get();

        $groups = [];

        foreach ($rows as $row) {
            $rawKey = $row->tabula_group_key ?? null;
            $strKey = $rawKey === null ? '' : (string) $rawKey;
            $colSummaries = [];

            foreach ($sqlMeta as $alias => $meta) {
                $colSummaries[$meta['colKey']][$meta['pos']] = [
                    'key' => $meta['summarizer']->getKey(),
                    'label' => $meta['summarizer']->getLabel(),
                    'value' => $this->normalizeNumeric($row->{$alias} ?? null),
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
                'count' => (int) ($row->tabula_group_count ?? 0),
                'summaries' => $colSummaries,
                'subtotals' => $subtotals,
            ];
        }

        return $groups;
    }

    /**
     * @param  Builder<Model>  $query
     */
    public function resolveEloquentGroupExpression(Builder $query, string $driver, RowGroup $group): string
    {
        $grammar = $query->getQuery()->getGrammar();
        $bucket = $group->getDateBucket();

        if ($group->getJsonPath() !== null) {
            $cast = ($bucket !== null && $driver === 'pgsql') ? 'timestamp' : null;
            $baseExpr = JsonPathSql::extract($query, (string) $group->getJsonPath(), $cast);
        } else {
            $qualified = $query->getModel()->qualifyColumn($group->getColumn());
            $baseExpr = $grammar->wrap($qualified);
        }

        return $bucket !== null
            ? $bucket->sqlExpression($driver, $baseExpr)
            : $baseExpr;
    }

    public function resolveBaseGroupExpression(QueryBuilder $query, string $driver, RowGroup $group): string
    {
        $grammar = $query->getGrammar();
        $bucket = $group->getDateBucket();
        $cast = ($bucket !== null && $driver === 'pgsql') ? 'timestamp' : null;

        $baseExpr = $group->getJsonPath() !== null
            ? JsonPathSql::extract($query, (string) $group->getJsonPath(), $cast)
            : $grammar->wrap($group->getColumn());

        return $bucket !== null
            ? $bucket->sqlExpression($driver, $baseExpr)
            : $baseExpr;
    }

    private function resolveSqlFunction(Summarizer $summarizer): ?string
    {
        return match (true) {
            $summarizer instanceof Sum => 'SUM',
            $summarizer instanceof Average => 'AVG',
            $summarizer instanceof Min => 'MIN',
            $summarizer instanceof Max => 'MAX',
            $summarizer instanceof Count => 'COUNT',
            default => null,
        };
    }

    /**
     * @param  Builder<Model>  $query
     * @param  Column<mixed>  $column
     */
    private function resolveEloquentSummarySql(Builder $query, Column $column, Summarizer $summarizer): string
    {
        if ($summarizer instanceof Count) {
            return '*';
        }

        if ($column->hasJsonPath()) {
            return JsonPathSql::extract($query, (string) $column->getJsonPath(), 'numeric');
        }

        if ($column instanceof ComputedColumn && $column->getSelectRaw() !== null) {
            $stripped = preg_replace('/\s+as\s+[A-Za-z0-9_"`]+$/i', '', trim($column->getSelectRaw()));

            return is_string($stripped) && $stripped !== '' ? $stripped : $column->getAttribute();
        }

        return $query->getQuery()->getGrammar()->wrap($query->getModel()->qualifyColumn($column->getAttribute()));
    }

    private function normalizeNumeric(mixed $value): int|float|null
    {
        if ($value === null) {
            return null;
        }

        if (is_int($value) || is_float($value)) {
            return $value;
        }

        if (is_string($value) && is_numeric($value)) {
            return str_contains($value, '.') ? (float) $value : (int) $value;
        }

        return null;
    }
}
