<?php

declare(strict_types=1);

namespace Tabula\Query;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Grammars\Grammar;
use InvalidArgumentException;
use Tabula\Columns\Column;
use Tabula\Columns\ComputedColumn;
use Tabula\Components\Cells\MoneyCell;
use Tabula\Enums\SummaryScope;
use Tabula\Summaries\Average;
use Tabula\Summaries\Count;
use Tabula\Summaries\CustomSummary;
use Tabula\Summaries\Max;
use Tabula\Summaries\Min;
use Tabula\Summaries\Sum;
use Tabula\Summaries\Summarizer;
use Tabula\Support\JsonPathSql;

/**
 * Compiles portable SQL aggregate expressions and executes batched footer/selection summaries.
 *
 * @internal
 */
final class SqlSummaryCompiler
{
    public static function resolveSqlFunction(Summarizer $summarizer): ?string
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

    public static function resolveAggregateNameSqlFunction(string $aggregate): string
    {
        return match (strtolower($aggregate)) {
            'sum' => 'SUM',
            'avg', 'average' => 'AVG',
            'min' => 'MIN',
            'max' => 'MAX',
            'count' => 'COUNT',
            default => throw new InvalidArgumentException("Unsupported summary aggregate [{$aggregate}]."),
        };
    }

    /**
     * Resolve the wrapped SQL expression for a column/target aggregate parameter.
     *
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     * @param  Column<mixed>|null  $column
     */
    public static function resolveTargetSql(
        EloquentBuilder|QueryBuilder $query,
        ?Column $column = null,
        ?string $target = null,
        bool $forceCountStar = false,
    ): string {
        if ($forceCountStar) {
            return '*';
        }

        if ($column !== null) {
            if ($column->hasJsonPath()) {
                return JsonPathSql::extract($query, (string) $column->getJsonPath(), 'numeric');
            }

            if ($query instanceof EloquentBuilder && $column instanceof ComputedColumn && $column->getSelectRaw() !== null) {
                $stripped = preg_replace('/\s+as\s+[A-Za-z0-9_"`]+$/i', '', trim($column->getSelectRaw()));

                return is_string($stripped) && $stripped !== '' ? $stripped : $column->getAttribute();
            }

            return self::wrapColumn($query, $column->getAttribute());
        }

        if ($target === null || $target === '*') {
            return '*';
        }

        if (JsonPathSql::isJsonPath($target)) {
            return JsonPathSql::extract($query, $target, 'numeric');
        }

        return self::wrapColumn($query, $target);
    }

    /**
     * Qualify (when Eloquent) and wrap a column identifier using the builder's SQL grammar.
     *
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     */
    public static function wrapColumn(EloquentBuilder|QueryBuilder $query, string $column): string
    {
        if ($column === '*') {
            return '*';
        }

        $target = $query instanceof EloquentBuilder
            ? $query->getModel()->qualifyColumn($column)
            : $column;

        return self::grammarFor($query)->wrap($target);
    }

    /**
     * Execute batched scalar SQL summaries for DataSource::summarize().
     *
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     * @param  array<int|string, mixed>  $summaries
     * @return array<string, mixed>
     */
    public static function executeDataSourceSummaries(
        EloquentBuilder|QueryBuilder $query,
        array $summaries,
        string $aliasPrefix = 'tabula_sum_',
    ): array {
        if ($summaries === []) {
            return [];
        }

        $base = SqlQueryHelpers::stripOrderingAndSelects($query);
        $grammar = $base->getGrammar();
        $expressions = [];
        $keyMap = [];
        $index = 0;

        foreach ($summaries as $summaryKey => $definition) {
            $column = is_array($definition) && is_string($definition['column'] ?? null)
                ? $definition['column']
                : (string) $summaryKey;
            $aggregate = is_array($definition) && is_string($definition['aggregate'] ?? null)
                ? strtolower($definition['aggregate'])
                : (is_string($definition) ? strtolower($definition) : 'sum');

            $sqlFn = self::resolveAggregateNameSqlFunction($aggregate);
            $alias = "{$aliasPrefix}{$index}";
            $wrappedCol = self::resolveTargetSql($query, null, $column);

            $expressions[] = "{$sqlFn}({$wrappedCol}) AS {$grammar->wrap($alias)}";
            $keyMap[$alias] = (string) $summaryKey;
            $index++;
        }

        $row = $base->selectRaw(implode(', ', $expressions))->first();

        if ($row === null) {
            return [];
        }

        $results = [];

        foreach ($keyMap as $alias => $outputKey) {
            $val = $row->{$alias} ?? null;

            if (is_string($val) && is_numeric($val)) {
                $val = str_contains($val, '.') ? (float) $val : (int) $val;
            }

            $results[$outputKey] = $val;
        }

        return $results;
    }

    /**
     * Execute batched SQL summaries for Filtered/Both summarizers (1 scalar query + 1 GROUP BY query per currency column).
     *
     * @param  EloquentBuilder<Model>  $query
     * @param  list<Column<mixed>>  $summaryColumns
     * @return array<string, array<int, mixed>>
     */
    public static function executeBatchedColumnSummaries(EloquentBuilder $query, array $summaryColumns): array
    {
        $base = SqlQueryHelpers::stripOrderingAndSelects($query);
        $grammar = $base->getGrammar();

        $results = [];
        $scalarExpressions = [];
        $scalarMeta = [];
        $groupedByCurrencyCol = [];
        $scalarIndex = 0;

        foreach ($summaryColumns as $column) {
            $colKey = $column->getKey();

            foreach ($column->getSummarizers() as $idx => $summarizer) {
                if (! in_array($summarizer->getScope(), [SummaryScope::Filtered, SummaryScope::Both], true)) {
                    continue;
                }

                if ($summarizer instanceof CustomSummary) {
                    $results[$colKey][$idx] = ($summarizer->getResolver())(clone $query, $colKey);

                    continue;
                }

                $sqlFn = self::resolveSqlFunction($summarizer);

                if ($sqlFn === null) {
                    continue;
                }

                $targetSql = self::resolveTargetSql($query, $column, null, $summarizer instanceof Count);

                if ($summarizer->isGroupByCurrency()) {
                    $component = $column->getComponent();
                    $currencyCol = $component instanceof MoneyCell ? $component->getCurrencyColumn() : null;

                    if ($currencyCol !== null) {
                        $groupedByCurrencyCol[$currencyCol][] = [
                            'colKey' => $colKey,
                            'idx' => $idx,
                            'sqlFn' => $sqlFn,
                            'targetSql' => $targetSql,
                        ];

                        continue;
                    }
                }

                $alias = "tabula_sum_{$scalarIndex}";
                $scalarExpressions[] = "{$sqlFn}({$targetSql}) AS {$grammar->wrap($alias)}";
                $scalarMeta[$alias] = [
                    'colKey' => $colKey,
                    'idx' => $idx,
                    'column' => $column,
                    'summarizer' => $summarizer,
                ];
                $scalarIndex++;
            }
        }

        if ($scalarExpressions !== []) {
            $row = (clone $base)->selectRaw(implode(', ', $scalarExpressions))->first();

            foreach ($scalarMeta as $alias => $meta) {
                $val = self::normalizeNumeric($row?->{$alias} ?? null);

                if ($meta['summarizer']->isGroupByCurrency()) {
                    $component = $meta['column']->getComponent();
                    $currency = $component instanceof MoneyCell ? $component->getCurrency() : 'USD';
                    $val = $val === null ? [] : [$currency => $val];
                }

                $results[$meta['colKey']][$meta['idx']] = $val;
            }
        }

        foreach ($groupedByCurrencyCol as $currencyCol => $items) {
            $qualifiedCurrency = $query->getModel()->qualifyColumn($currencyCol);
            $wrappedCurrency = $grammar->wrap($qualifiedCurrency);
            $selects = ["{$wrappedCurrency} AS tabula_currency"];

            foreach ($items as $itemIdx => $item) {
                $alias = "tabula_gsum_{$itemIdx}";
                $selects[] = "{$item['sqlFn']}({$item['targetSql']}) AS {$grammar->wrap($alias)}";
                $results[$item['colKey']][$item['idx']] = [];
            }

            $rows = (clone $base)
                ->selectRaw(implode(', ', $selects))
                ->groupBy($qualifiedCurrency)
                ->get();

            foreach ($rows as $row) {
                $currency = $row->tabula_currency ?? null;
                $currencyKey = $currency !== null && $currency !== '' ? (string) $currency : 'UNKNOWN';

                foreach ($items as $itemIdx => $item) {
                    $alias = "tabula_gsum_{$itemIdx}";
                    $val = self::normalizeNumeric($row->{$alias} ?? null);

                    if ($val !== null) {
                        $results[$item['colKey']][$item['idx']][$currencyKey] = $val;
                    }
                }
            }
        }

        return $results;
    }

    /**
     * Execute batched selection summaries across Eloquent query definitions.
     *
     * @param  EloquentBuilder<Model>  $query
     * @param  array<string, list<Summarizer>>  $definitions
     * @return array<string, list<array{key: string, label: string, value: mixed, scope: string}>>
     */
    public static function executeSelectionSummaries(
        EloquentBuilder $query,
        array $definitions,
        bool $isEmpty = false,
    ): array {
        if ($definitions === []) {
            return [];
        }

        $output = [];

        if ($isEmpty) {
            foreach ($definitions as $columnKey => $summarizers) {
                $output[$columnKey] = [];

                foreach ($summarizers as $summarizer) {
                    $output[$columnKey][] = [
                        'key' => $summarizer->getKey(),
                        'label' => $summarizer->getLabel(),
                        'value' => $summarizer instanceof Count ? 0 : null,
                        'scope' => SummaryScope::Filtered->value,
                    ];
                }
            }

            return $output;
        }

        $base = SqlQueryHelpers::stripOrderingAndSelects($query);
        $grammar = $base->getGrammar();

        $sqlExpressions = [];
        $sqlMeta = [];
        $index = 0;

        foreach ($definitions as $columnKey => $summarizers) {
            $output[$columnKey] = [];

            foreach ($summarizers as $pos => $summarizer) {
                if ($summarizer instanceof CustomSummary) {
                    $val = ($summarizer->getResolver())(clone $query, $columnKey);
                    $output[$columnKey][$pos] = [
                        'key' => $summarizer->getKey(),
                        'label' => $summarizer->getLabel(),
                        'value' => $val,
                        'scope' => SummaryScope::Filtered->value,
                    ];

                    continue;
                }

                $sqlFn = self::resolveSqlFunction($summarizer);

                if ($sqlFn === null) {
                    continue;
                }

                $alias = "tabula_sel_sum_{$index}";
                $targetCol = self::resolveTargetSql($query, null, $columnKey, $summarizer instanceof Count);

                $sqlExpressions[] = "{$sqlFn}({$targetCol}) AS {$grammar->wrap($alias)}";
                $sqlMeta[$alias] = [$columnKey, $pos, $summarizer];
                $index++;
            }
        }

        if ($sqlExpressions !== []) {
            $row = $base->selectRaw(implode(', ', $sqlExpressions))->first();

            foreach ($sqlMeta as $alias => [$columnKey, $pos, $summarizer]) {
                $val = $row?->{$alias} ?? null;

                if (is_string($val) && is_numeric($val)) {
                    $val = str_contains($val, '.') ? (float) $val : (int) $val;
                }

                $output[$columnKey][$pos] = [
                    'key' => $summarizer->getKey(),
                    'label' => $summarizer->getLabel(),
                    'value' => $val,
                    'scope' => SummaryScope::Filtered->value,
                ];
            }
        }

        foreach ($output as $columnKey => $entries) {
            ksort($entries);
            $output[$columnKey] = array_values($entries);
        }

        return $output;
    }

    public static function normalizeNumeric(mixed $value): int|float|null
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

    public static function normalizeChartNumber(mixed $value): int|float
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_float($value)) {
            return fmod($value, 1.0) === 0.0 ? (int) $value : $value;
        }

        if (is_string($value) && is_numeric($value)) {
            return str_contains($value, '.') ? (float) $value : (int) $value;
        }

        return 0;
    }

    /**
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     */
    private static function grammarFor(EloquentBuilder|QueryBuilder $query): Grammar
    {
        return $query instanceof EloquentBuilder
            ? $query->getQuery()->getGrammar()
            : $query->getGrammar();
    }
}
