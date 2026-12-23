<?php

declare(strict_types=1);

namespace Tabula\Grouping;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\LazyCollection;
use Tabula\Columns\Column;
use Tabula\Columns\FormulaColumn;
use Tabula\Components\Cells\MoneyCell;
use Tabula\Enums\DateBucket;
use Tabula\Enums\FxFallbackBehavior;
use Tabula\Enums\FxRateMode;
use Tabula\Enums\SummaryScope;
use Tabula\Formulas\CompiledSqlFormula;
use Tabula\Fx\FxDecimalMath;
use Tabula\Fx\FxExecutionContext;
use Tabula\Fx\FxRateKey;
use Tabula\Fx\FxSqlCompiler;
use Tabula\Query\SqlQueryHelpers;
use Tabula\Query\SqlSummaryCompiler;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Summaries\Average;
use Tabula\Summaries\Count;
use Tabula\Summaries\CustomSummary;
use Tabula\Summaries\Summarizer;
use Tabula\Support\ContainerConfig;
use Tabula\Support\JsonPathSql;
use Throwable;

/**
 * Executes a single portable GROUP BY aggregate query resolving single- and multi-level group trees and subtotals.
 */
final class GroupSummaryResolver
{
    /**
     * Encode ordered raw group segment keys into a collision-free canonical path.
     *
     * @param  list<string>  $segments
     */
    public static function encodePath(array $segments): string
    {
        return implode('/', array_map(
            static fn (string $segment): string => $segment === '' ? '__null__' : rawurlencode($segment),
            $segments,
        ));
    }

    /**
     * Format a raw date/timestamp value into a canonical DateBucket key matching SQL expressions.
     */
    public static function formatRawDateBucketKey(mixed $raw, DateBucket $bucket, string $timezone = 'UTC'): string
    {
        if ($raw === null || $raw === '') {
            return '';
        }

        if ($timezone === 'UTC' && is_string($raw) && preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[T ]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|\+00:00)?)?$/', $raw, $m) === 1) {
            $year = (int) $m[1];
            $month = (int) $m[2];
            $day = (int) $m[3];

            if (checkdate($month, $day, $year)) {
                return match ($bucket) {
                    DateBucket::Year => $m[1],
                    DateBucket::Month => "{$m[1]}-{$m[2]}",
                    DateBucket::Day => "{$m[1]}-{$m[2]}-{$m[3]}",
                    DateBucket::Quarter => sprintf('%s-Q%d', $m[1], intdiv($month - 1, 3) + 1),
                    DateBucket::Week => (new DateTimeImmutable("{$m[1]}-{$m[2]}-{$m[3]}", new DateTimeZone('UTC')))->format('o-\WW'),
                };
            }
        }

        if ($raw instanceof DateTimeInterface) {
            try {
                $tzObj = new DateTimeZone($timezone !== '' ? $timezone : 'UTC');
                $dt = ($raw instanceof DateTimeImmutable ? $raw : DateTimeImmutable::createFromInterface($raw))->setTimezone($tzObj);

                return match ($bucket) {
                    DateBucket::Day => $dt->format('Y-m-d'),
                    DateBucket::Week => $dt->format('o-\WW'),
                    DateBucket::Month => $dt->format('Y-m'),
                    DateBucket::Quarter => sprintf('%s-Q%d', $dt->format('Y'), intdiv((int) $dt->format('n') - 1, 3) + 1),
                    DateBucket::Year => $dt->format('Y'),
                };
            } catch (Throwable) {
                // Fall through to CarbonImmutable handler below.
            }
        }

        try {
            $dt = $raw instanceof DateTimeInterface
                ? CarbonImmutable::instance($raw)->setTimezone($timezone !== '' ? $timezone : 'UTC')
                : CarbonImmutable::parse((string) $raw, 'UTC')->setTimezone($timezone !== '' ? $timezone : 'UTC');

            return $bucket->formatKey($dt);
        } catch (Throwable) {
            return (string) $raw;
        }
    }

    /**
     * @param  list<Column<mixed>>  $summaryColumns
     * @param  Builder<Model>|null  $scopedQuery
     * @return list<array{
     *     key: string,
     *     label: string,
     *     count: int,
     *     summaries: array<string, list<array<string, mixed>>>,
     *     subtotals: array<string, int|float|string|array<string, int|float>>,
     * }>
     */
    public function resolve(
        TableQueryEngine $engine,
        TableQueryContext $context,
        RowGroup $group,
        array $summaryColumns,
        ?Builder $scopedQuery = null,
        ?FxExecutionContext $fxContext = null,
    ): array {
        $scoped = $scopedQuery !== null
            ? clone $scopedQuery
            : $engine->buildScopedQuery($context, forListing: false, applyTab: true);

        return $this->resolveFromBuilder($scoped, $group, $summaryColumns, $fxContext);
    }

    /**
     * Resolve single- or multi-level row grouping with exact weighted ancestor rollups and leaf truncation flag.
     *
     * @param  list<RowGroup>  $groups
     * @param  list<Column<mixed>>  $summaryColumns
     * @param  Builder<Model>|null  $scopedQuery
     * @return array{groups: list<array<string, mixed>>, truncated: bool}
     */
    public function resolveMulti(
        TableQueryEngine $engine,
        TableQueryContext $context,
        array $groups,
        array $summaryColumns,
        ?Builder $scopedQuery = null,
        ?FxExecutionContext $fxContext = null,
    ): array {
        if ($groups === []) {
            return ['groups' => [], 'truncated' => false];
        }

        $scoped = $scopedQuery !== null
            ? clone $scopedQuery
            : $engine->buildScopedQuery($context, forListing: false, applyTab: true);

        return $this->resolveMultiFromBuilder($scoped, $groups, $summaryColumns, $fxContext);
    }

    /**
     * @param  Builder<Model>|QueryBuilder  $query
     * @param  list<RowGroup>  $groups
     * @param  list<Column<mixed>>  $summaryColumns
     * @return array{groups: list<array<string, mixed>>, truncated: bool}
     */
    public function resolveMultiFromBuilder(
        Builder|QueryBuilder $query,
        array $groups,
        array $summaryColumns,
        ?FxExecutionContext $fxContext = null,
    ): array {
        $groups = array_values($groups);

        if ($groups === []) {
            return ['groups' => [], 'truncated' => false];
        }

        $maxGroups = ContainerConfig::int('tabula.grouping.max_groups', 500, 1);

        if (count($groups) === 1) {
            $truncated = false;
            $resolved = $this->resolveSingleFromBuilderInternal($query, $groups[0], $summaryColumns, $fxContext, $maxGroups, $truncated);

            return [
                'groups' => $resolved,
                'truncated' => $truncated,
            ];
        }

        $base = SqlQueryHelpers::stripOrderingAndSelects($query);
        $grammar = $base->getGrammar();
        $driver = $base->getConnection()->getDriverName();
        $groupExprs = [];
        $selects = [];
        $groupByParts = [];
        $orderByParts = [];

        foreach ($groups as $level => $group) {
            $expr = $this->resolveGroupExpression($query, $driver, $group);
            $groupExprs[$level] = $expr;
            $alias = "tabula_group_key_{$level}";
            $selects[] = "({$expr}) AS {$grammar->wrap($alias)}";
            $groupByParts[] = "({$expr})";
            $orderByParts[] = "{$grammar->wrap($alias)} ".strtoupper($group->getDirection());
        }

        $selects[] = "COUNT(*) AS {$grammar->wrap('tabula_group_count')}";
        $selectBindings = [];

        $sqlMeta = [];
        $chunkedItems = [];
        $keepNativeItems = [];
        $currencyGroupedItems = [];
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

                $fxMeta = ! $isCount ? SqlSummaryCompiler::resolveMoneyColumnMeta($column, $fxContext) : null;

                if ($fxMeta !== null && $fxContext !== null) {
                    $currCol = $fxMeta['currency_column'];
                    $inCents = $fxMeta['in_cents'];
                    $decimals = $fxMeta['decimals'];

                    if ($fxContext->fallbackBehavior === FxFallbackBehavior::KeepNative && $fxContext->hasMissingRates() && $currCol !== null) {
                        $keepNativeItems[] = [
                            'colKey' => $colKey,
                            'pos' => $pos,
                            'column' => $column,
                            'summarizer' => $summarizer,
                            'sqlFn' => $sqlFn,
                            'compiledTarget' => $compiledTarget,
                            'fxMeta' => $fxMeta,
                        ];

                        continue;
                    }

                    if ($currCol !== null && SqlSummaryCompiler::needsChunkedFxFallback($fxContext, $currCol, $inCents)) {
                        $chunkedItems[] = [
                            'colKey' => $colKey,
                            'pos' => $pos,
                            'column' => $column,
                            'summarizer' => $summarizer,
                            'sqlFn' => $sqlFn,
                            'compiledTarget' => $compiledTarget,
                            'fxMeta' => $fxMeta,
                        ];

                        continue;
                    }

                    $compiledTarget = FxSqlCompiler::compileConvertedExpression(
                        $query,
                        $compiledTarget,
                        $currCol,
                        $fxContext,
                        $inCents,
                        $fxContext->dateColumn,
                        $fxMeta['fixed_currency'],
                    );
                } elseif ($summarizer->isGroupByCurrency()) {
                    $component = $column->getComponent();
                    $currCol = $component instanceof MoneyCell ? $component->getCurrencyColumn() : null;

                    if ($currCol !== null) {
                        $currencyGroupedItems[] = [
                            'colKey' => $colKey,
                            'pos' => $pos,
                            'column' => $column,
                            'summarizer' => $summarizer,
                            'sqlFn' => $sqlFn,
                            'compiledTarget' => $compiledTarget,
                            'currencyColumn' => $currCol,
                        ];

                        continue;
                    }
                }

                if ($summarizer instanceof Average) {
                    $sumAlias = "tabula_gs_{$index}_sum";
                    $cntAlias = "tabula_gs_{$index}_cnt";
                    $selects[] = "SUM({$compiledTarget->sql}) AS {$grammar->wrap($sumAlias)}";
                    $selects[] = "COUNT({$compiledTarget->sql}) AS {$grammar->wrap($cntAlias)}";
                    array_push($selectBindings, ...$compiledTarget->bindings, ...$compiledTarget->bindings);
                    $sqlMeta[$index] = [
                        'colKey' => $colKey,
                        'pos' => $pos,
                        'column' => $column,
                        'summarizer' => $summarizer,
                        'sqlFn' => 'AVG',
                        'sumAlias' => $sumAlias,
                        'cntAlias' => $cntAlias,
                        'fxMeta' => $fxMeta,
                    ];
                } else {
                    $alias = "tabula_gs_{$index}";
                    $selects[] = "{$sqlFn}({$compiledTarget->sql}) AS {$grammar->wrap($alias)}";
                    array_push($selectBindings, ...$compiledTarget->bindings);
                    $sqlMeta[$index] = [
                        'colKey' => $colKey,
                        'pos' => $pos,
                        'column' => $column,
                        'summarizer' => $summarizer,
                        'sqlFn' => $sqlFn,
                        'alias' => $alias,
                        'fxMeta' => $fxMeta,
                    ];
                }

                $index++;
            }
        }

        $rows = (clone $base)
            ->selectRaw(implode(', ', $selects), $selectBindings)
            ->groupByRaw(implode(', ', $groupByParts))
            ->orderByRaw(implode(', ', $orderByParts))
            ->limit($maxGroups + 1)
            ->get();

        $truncated = $rows->count() > $maxGroups;
        $keptRows = $truncated ? $rows->take($maxGroups) : $rows;

        $leaves = [];
        $leafIndexByPath = [];

        foreach ($keptRows as $row) {
            $pathKeys = [];

            foreach ($groups as $level => $group) {
                $rawKey = $row->{"tabula_group_key_{$level}"} ?? null;
                $pathKeys[] = $rawKey === null ? '' : (string) $rawKey;
            }

            $encodedPath = self::encodePath($pathKeys);
            $metrics = [];

            foreach ($sqlMeta as $meta) {
                $mKey = $meta['colKey'].':'.$meta['pos'];
                $fxMeta = $meta['fxMeta'];

                if ($meta['sqlFn'] === 'AVG') {
                    $sumRaw = $row->{$meta['sumAlias']} ?? null;
                    $cntRaw = (int) ($row->{$meta['cntAlias']} ?? 0);
                    $sumVal = is_numeric($sumRaw) ? (float) $sumRaw : null;

                    $metrics[$mKey] = [
                        'kind' => 'avg',
                        'colKey' => $meta['colKey'],
                        'pos' => $meta['pos'],
                        'summarizer' => $meta['summarizer'],
                        'sum' => $sumVal,
                        'count' => $cntRaw,
                        'fxMeta' => $fxMeta,
                    ];
                } else {
                    $rawVal = $row->{$meta['alias']} ?? null;
                    $val = $rawVal === null ? null : (is_numeric($rawVal) ? (float) $rawVal : null);
                    $groupByCurrSingle = $fxMeta === null && $meta['summarizer']->isGroupByCurrency();

                    if ($groupByCurrSingle) {
                        $comp = $meta['column']->getComponent();
                        $curr = $comp instanceof MoneyCell ? $comp->getCurrency() : 'USD';
                        $metrics[$mKey] = [
                            'kind' => 'currency_map',
                            'colKey' => $meta['colKey'],
                            'pos' => $meta['pos'],
                            'summarizer' => $meta['summarizer'],
                            'sqlFn' => $meta['sqlFn'],
                            'buckets' => $val !== null ? [$curr => ['sum' => $val, 'count' => 1, 'min' => $val, 'max' => $val]] : [],
                            'fxMeta' => null,
                        ];
                    } else {
                        $metrics[$mKey] = [
                            'kind' => match ($meta['sqlFn']) {
                                'MIN' => 'min',
                                'MAX' => 'max',
                                'COUNT' => 'count',
                                default => 'sum',
                            },
                            'colKey' => $meta['colKey'],
                            'pos' => $meta['pos'],
                            'summarizer' => $meta['summarizer'],
                            'value' => $meta['sqlFn'] === 'COUNT' ? (int) ($rawVal ?? 0) : $val,
                            'fxMeta' => $fxMeta,
                        ];
                    }
                }
            }

            $leafIndex = count($leaves);
            $leaves[$leafIndex] = [
                'path_keys' => $pathKeys,
                'encoded_path' => $encodedPath,
                'count' => (int) ($row->tabula_group_count ?? 0),
                'metrics' => $metrics,
            ];
            $leafIndexByPath[$encodedPath] = $leafIndex;
        }

        if ($leaves !== [] && $chunkedItems !== [] && $fxContext !== null) {
            $this->mergeChunkedFxIntoLeaves($query, $groupExprs, $chunkedItems, $fxContext, $leaves, $leafIndexByPath);
        }

        if ($leaves !== [] && $keepNativeItems !== [] && $fxContext !== null) {
            $this->mergeKeepNativeFxIntoLeaves($query, $groupExprs, $keepNativeItems, $fxContext, $leaves, $leafIndexByPath);
        }

        if ($leaves !== [] && $currencyGroupedItems !== []) {
            $this->mergeCurrencyGroupedIntoLeaves($query, $groupExprs, $currencyGroupedItems, $leaves, $leafIndexByPath);
        }

        $customSummaryBudget = ContainerConfig::int('tabula.grouping.max_custom_summary_nodes', 50, 1);

        $tree = $this->foldLeavesIntoTree(
            groups: $groups,
            leaves: $leaves,
            depth: 0,
            parentPathKeys: [],
            fxContext: $fxContext,
            customSummaries: $customSummaries,
            baseEloquentQuery: $query instanceof Builder ? $query : null,
            groupExprs: $groupExprs,
            customSummaryBudget: $customSummaryBudget,
        );

        return [
            'groups' => $tree,
            'truncated' => $truncated,
        ];
    }

    /**
     * @param  Builder<Model>|QueryBuilder  $query
     * @param  list<Column<mixed>>  $summaryColumns
     * @return list<array{
     *     key: string,
     *     label: string,
     *     count: int,
     *     summaries: array<string, list<array<string, mixed>>>,
     *     subtotals: array<string, int|float|string|array<string, int|float>>,
     * }>
     */
    public function resolveFromBuilder(
        Builder|QueryBuilder $query,
        RowGroup $group,
        array $summaryColumns,
        ?FxExecutionContext $fxContext = null,
    ): array {
        $truncated = false;
        $maxGroups = ContainerConfig::int('tabula.grouping.max_groups', 500, 1);

        return $this->resolveSingleFromBuilderInternal($query, $group, $summaryColumns, $fxContext, $maxGroups, $truncated);
    }

    /**
     * @param  Builder<Model>|QueryBuilder  $query
     * @param  list<Column<mixed>>  $summaryColumns
     * @return list<array{
     *     key: string,
     *     label: string,
     *     count: int,
     *     summaries: array<string, list<array<string, mixed>>>,
     *     subtotals: array<string, int|float|string|array<string, int|float>>,
     * }>
     */
    private function resolveSingleFromBuilderInternal(
        Builder|QueryBuilder $query,
        RowGroup $group,
        array $summaryColumns,
        ?FxExecutionContext $fxContext,
        ?int $maxGroups,
        bool &$truncated,
    ): array {
        $truncated = false;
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
        $chunkedItems = [];
        $keepNativeItems = [];
        $currencyGroupedItems = [];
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

                $fxMeta = ! $isCount ? SqlSummaryCompiler::resolveMoneyColumnMeta($column, $fxContext) : null;

                if ($fxMeta !== null && $fxContext !== null) {
                    $currCol = $fxMeta['currency_column'];
                    $inCents = $fxMeta['in_cents'];

                    if ($fxContext->fallbackBehavior === FxFallbackBehavior::KeepNative && $fxContext->hasMissingRates() && $currCol !== null) {
                        $keepNativeItems[] = [
                            'colKey' => $colKey,
                            'pos' => $pos,
                            'column' => $column,
                            'summarizer' => $summarizer,
                            'sqlFn' => $sqlFn,
                            'compiledTarget' => $compiledTarget,
                            'fxMeta' => $fxMeta,
                        ];

                        continue;
                    }

                    if ($currCol !== null && SqlSummaryCompiler::needsChunkedFxFallback($fxContext, $currCol, $inCents)) {
                        $chunkedItems[] = [
                            'colKey' => $colKey,
                            'pos' => $pos,
                            'column' => $column,
                            'summarizer' => $summarizer,
                            'sqlFn' => $sqlFn,
                            'compiledTarget' => $compiledTarget,
                            'fxMeta' => $fxMeta,
                        ];

                        continue;
                    }

                    $compiledTarget = FxSqlCompiler::compileConvertedExpression(
                        $query,
                        $compiledTarget,
                        $currCol,
                        $fxContext,
                        $inCents,
                        $fxContext->dateColumn,
                        $fxMeta['fixed_currency'],
                    );
                } elseif ($summarizer->isGroupByCurrency()) {
                    $component = $column->getComponent();
                    $currCol = $component instanceof MoneyCell ? $component->getCurrencyColumn() : null;

                    if ($currCol !== null) {
                        $currencyGroupedItems[] = [
                            'colKey' => $colKey,
                            'pos' => $pos,
                            'column' => $column,
                            'summarizer' => $summarizer,
                            'sqlFn' => $sqlFn,
                            'compiledTarget' => $compiledTarget,
                            'currencyColumn' => $currCol,
                        ];

                        continue;
                    }
                }

                $alias = "tabula_gs_{$index}";
                $selects[] = "{$sqlFn}({$compiledTarget->sql}) AS {$grammar->wrap($alias)}";
                array_push($selectBindings, ...$compiledTarget->bindings);
                $sqlMeta[$alias] = [
                    'colKey' => $colKey,
                    'pos' => $pos,
                    'column' => $column,
                    'summarizer' => $summarizer,
                    'sqlFn' => $sqlFn,
                    'fxMeta' => $fxMeta,
                ];
                $index++;
            }
        }

        $direction = strtoupper($group->getDirection());
        $stmt = (clone $base)
            ->selectRaw(implode(', ', $selects), $selectBindings)
            ->groupByRaw("({$groupExpr})")
            ->orderByRaw("tabula_group_key {$direction}");

        if ($maxGroups !== null && $maxGroups > 0) {
            $stmt->limit($maxGroups + 1);
        }

        $rows = $stmt->get();

        if ($maxGroups !== null && $maxGroups > 0 && $rows->count() > $maxGroups) {
            $truncated = true;
            $rows = $rows->take($maxGroups);
        }

        $chunkedByKey = [];

        if ($chunkedItems !== [] && $fxContext !== null) {
            $chunkedByKey = $this->computeChunkedSingleLevel($query, $groupExpr, $chunkedItems, $fxContext);
        }

        $keepNativeByKey = [];

        if ($keepNativeItems !== [] && $fxContext !== null) {
            $keepNativeByKey = $this->computeKeepNativeSingleLevel($query, $groupExpr, $keepNativeItems, $fxContext);
        }

        $currencyGroupedByKey = [];

        if ($currencyGroupedItems !== []) {
            $currencyGroupedByKey = $this->computeCurrencyGroupedSingleLevel($query, $groupExpr, $currencyGroupedItems);
        }

        $customSummaryBudget = ContainerConfig::int('tabula.grouping.max_custom_summary_nodes', 50, 1);
        $groups = [];

        foreach ($rows as $row) {
            $rawKey = $row->tabula_group_key ?? null;
            $strKey = $rawKey === null ? '' : (string) $rawKey;
            $count = (int) ($row->tabula_group_count ?? 0);

            $colSummaries = [];

            foreach ($sqlMeta as $alias => $meta) {
                $rawVal = $row->{$alias} ?? null;

                if ($meta['fxMeta'] !== null && $fxContext !== null) {
                    $val = SqlSummaryCompiler::normalizeFxAggregate(
                        $rawVal,
                        $meta['fxMeta']['in_cents'],
                        $meta['fxMeta']['decimals'],
                        $meta['sqlFn'],
                        $fxContext->reportingCurrency,
                    );
                    $colSummaries[$meta['colKey']][$meta['pos']] = [
                        'key' => $meta['summarizer']->getKey(),
                        'label' => $meta['summarizer']->getLabel(),
                        'value' => $val,
                        'scope' => SummaryScope::Filtered->value,
                        'currency' => $fxContext->reportingCurrency,
                        'fx_normalized' => true,
                    ];

                    continue;
                }

                $val = SqlSummaryCompiler::normalizeNumeric($rawVal);

                if ($meta['summarizer']->isGroupByCurrency()) {
                    $component = $meta['column']->getComponent();
                    $curr = $component instanceof MoneyCell ? $component->getCurrency() : 'USD';
                    $val = $val === null ? [] : [$curr => $val];
                }

                $colSummaries[$meta['colKey']][$meta['pos']] = [
                    'key' => $meta['summarizer']->getKey(),
                    'label' => $meta['summarizer']->getLabel(),
                    'value' => $val,
                    'scope' => SummaryScope::Filtered->value,
                ];
            }

            foreach ($chunkedItems as $item) {
                $mKey = $item['colKey'].':'.$item['pos'];
                $colSummaries[$item['colKey']][$item['pos']] = [
                    'key' => $item['summarizer']->getKey(),
                    'label' => $item['summarizer']->getLabel(),
                    'value' => $chunkedByKey[$strKey][$mKey] ?? null,
                    'scope' => SummaryScope::Filtered->value,
                    'currency' => $fxContext?->reportingCurrency,
                    'fx_normalized' => true,
                ];
            }

            foreach ($keepNativeItems as $item) {
                $mKey = $item['colKey'].':'.$item['pos'];
                $colSummaries[$item['colKey']][$item['pos']] = [
                    'key' => $item['summarizer']->getKey(),
                    'label' => $item['summarizer']->getLabel(),
                    'value' => $keepNativeByKey[$strKey][$mKey] ?? [],
                    'scope' => SummaryScope::Filtered->value,
                    'fx_normalized' => false,
                ];
            }

            foreach ($currencyGroupedItems as $item) {
                $mKey = $item['colKey'].':'.$item['pos'];
                $colSummaries[$item['colKey']][$item['pos']] = [
                    'key' => $item['summarizer']->getKey(),
                    'label' => $item['summarizer']->getLabel(),
                    'value' => $currencyGroupedByKey[$strKey][$mKey] ?? [],
                    'scope' => SummaryScope::Filtered->value,
                ];
            }

            if ($customSummaries !== [] && $customSummaryBudget > 0) {
                $customSummaryBudget--;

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
            }

            $subtotals = [];

            foreach ($colSummaries as $colKey => $entries) {
                ksort($entries);
                $valuesList = array_values($entries);
                $colSummaries[$colKey] = $valuesList;
                $primary = $valuesList[0]['value'] ?? null;

                if (is_int($primary) || is_float($primary) || is_string($primary) || is_array($primary)) {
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
     * @return list<array<string, mixed>>
     */
    public function resolveFromEloquentBuilder(
        Builder $query,
        RowGroup $group,
        array $summaryColumns,
        ?FxExecutionContext $fxContext = null,
    ): array {
        return $this->resolveFromBuilder($query, $group, $summaryColumns, $fxContext);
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
        ?FxExecutionContext $fxContext = null,
    ): array {
        return $this->resolveFromBuilder($query, $group, $summaryColumns, $fxContext);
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

    /**
     * Fold pre-aggregated leaf tuples into a nested multi-level group tree with exact weighted ancestor rollups.
     *
     * @param  list<RowGroup>  $groups
     * @param  list<array{path_keys: list<string>, encoded_path: string, count: int, metrics: array<string, array<string, mixed>>}>  $leaves
     * @param  list<string>  $parentPathKeys
     * @param  list<array{colKey: string, pos: int, summarizer: CustomSummary}>  $customSummaries
     * @param  Builder<Model>|null  $baseEloquentQuery
     * @param  array<int, string>  $groupExprs
     * @return list<array<string, mixed>>
     */
    public function foldLeavesIntoTree(
        array $groups,
        array $leaves,
        int $depth,
        array $parentPathKeys,
        ?FxExecutionContext $fxContext = null,
        array $customSummaries = [],
        ?Builder $baseEloquentQuery = null,
        array $groupExprs = [],
        int &$customSummaryBudget = 50,
    ): array {
        $group = $groups[$depth] ?? null;

        if ($group === null) {
            return [];
        }

        $isLeafLevel = $depth === count($groups) - 1;
        $buckets = [];

        foreach ($leaves as $leaf) {
            $segment = $leaf['path_keys'][$depth] ?? '';
            $buckets[$segment][] = $leaf;
        }

        $nodes = [];

        foreach ($buckets as $segmentKey => $bucketLeaves) {
            $strKey = (string) $segmentKey;
            $pathKeys = [...$parentPathKeys, $strKey];
            $encodedPath = self::encodePath($pathKeys);
            $totalCount = 0;
            $mergedMetrics = [];

            foreach ($bucketLeaves as $leaf) {
                $totalCount += $leaf['count'];

                foreach ($leaf['metrics'] as $mKey => $metric) {
                    $mergedMetrics[$mKey] = $this->mergeMetricAccumulator($mergedMetrics[$mKey] ?? null, $metric);
                }
            }

            $colSummaries = [];

            foreach ($mergedMetrics as $metric) {
                $colSummaries[$metric['colKey']][$metric['pos']] = $this->finalizeMetricEntry($metric, $fxContext);
            }

            if ($customSummaries !== [] && $baseEloquentQuery !== null && $customSummaryBudget > 0) {
                $customSummaryBudget--;

                foreach ($customSummaries as $custom) {
                    /** @var Builder<Model> $subQuery */
                    $subQuery = clone $baseEloquentQuery;

                    foreach ($pathKeys as $d => $pVal) {
                        $expr = $groupExprs[$d] ?? null;

                        if ($expr === null) {
                            continue;
                        }

                        if ($pVal === '') {
                            $subQuery->whereRaw("({$expr}) IS NULL");
                        } else {
                            $subQuery->whereRaw("({$expr}) = ?", [$pVal]);
                        }
                    }

                    $val = ($custom['summarizer']->getResolver())($subQuery, $custom['colKey']);
                    $colSummaries[$custom['colKey']][$custom['pos']] = [
                        'key' => $custom['summarizer']->getKey(),
                        'label' => $custom['summarizer']->getLabel(),
                        'value' => $val,
                        'scope' => SummaryScope::Filtered->value,
                    ];
                }
            }

            $subtotals = [];

            foreach ($colSummaries as $colKey => $entries) {
                ksort($entries);
                $valuesList = array_values($entries);
                $colSummaries[$colKey] = $valuesList;
                $primary = $valuesList[0]['value'] ?? null;

                if (is_int($primary) || is_float($primary) || is_string($primary) || is_array($primary)) {
                    $subtotals[$colKey] = $primary;
                }
            }

            $node = [
                'key' => $strKey,
                'label' => $group->formatGroupLabel($strKey === '' ? null : $strKey),
                'count' => $totalCount,
                'summaries' => $colSummaries,
                'subtotals' => $subtotals,
                'depth' => $depth,
                'path' => $encodedPath,
                'path_keys' => $pathKeys,
                'group_by_key' => $group->getKey(),
            ];

            if (! $isLeafLevel) {
                $node['children'] = $this->foldLeavesIntoTree(
                    groups: $groups,
                    leaves: $bucketLeaves,
                    depth: $depth + 1,
                    parentPathKeys: $pathKeys,
                    fxContext: $fxContext,
                    customSummaries: $customSummaries,
                    baseEloquentQuery: $baseEloquentQuery,
                    groupExprs: $groupExprs,
                    customSummaryBudget: $customSummaryBudget,
                );
            }

            $nodes[] = $node;
        }

        return $nodes;
    }

    /**
     * @param  array<string, mixed>|null  $acc
     * @param  array<string, mixed>  $incoming
     * @return array<string, mixed>
     */
    private function mergeMetricAccumulator(?array $acc, array $incoming): array
    {
        if ($acc === null) {
            return $incoming;
        }

        $kind = $incoming['kind'];

        if ($kind === 'avg') {
            $sum = ($acc['sum'] === null && $incoming['sum'] === null)
                ? null
                : ((float) ($acc['sum'] ?? 0) + (float) ($incoming['sum'] ?? 0));
            $acc['sum'] = $sum;
            $acc['count'] = (int) $acc['count'] + (int) $incoming['count'];

            return $acc;
        }

        if ($kind === 'sum') {
            $acc['value'] = ($acc['value'] === null && $incoming['value'] === null)
                ? null
                : ((float) ($acc['value'] ?? 0) + (float) ($incoming['value'] ?? 0));

            return $acc;
        }

        if ($kind === 'count') {
            $acc['value'] = (int) $acc['value'] + (int) $incoming['value'];

            return $acc;
        }

        if ($kind === 'min') {
            if ($incoming['value'] !== null && ($acc['value'] === null || $incoming['value'] < $acc['value'])) {
                $acc['value'] = $incoming['value'];
            }

            return $acc;
        }

        if ($kind === 'max') {
            if ($incoming['value'] !== null && ($acc['value'] === null || $incoming['value'] > $acc['value'])) {
                $acc['value'] = $incoming['value'];
            }

            return $acc;
        }

        if ($kind === 'currency_map') {
            foreach ($incoming['buckets'] as $curr => $b) {
                if (! isset($acc['buckets'][$curr])) {
                    $acc['buckets'][$curr] = $b;

                    continue;
                }

                $acc['buckets'][$curr]['count'] += $b['count'];
                $acc['buckets'][$curr]['sum'] = ($acc['buckets'][$curr]['sum'] === null && $b['sum'] === null)
                    ? null
                    : ((float) ($acc['buckets'][$curr]['sum'] ?? 0) + (float) ($b['sum'] ?? 0));

                if ($b['min'] !== null && ($acc['buckets'][$curr]['min'] === null || $b['min'] < $acc['buckets'][$curr]['min'])) {
                    $acc['buckets'][$curr]['min'] = $b['min'];
                }

                if ($b['max'] !== null && ($acc['buckets'][$curr]['max'] === null || $b['max'] > $acc['buckets'][$curr]['max'])) {
                    $acc['buckets'][$curr]['max'] = $b['max'];
                }
            }

            return $acc;
        }

        return $acc;
    }

    /**
     * @param  array<string, mixed>  $metric
     * @return array<string, mixed>
     */
    private function finalizeMetricEntry(array $metric, ?FxExecutionContext $fxContext): array
    {
        $kind = $metric['kind'];
        /** @var Summarizer $summarizer */
        $summarizer = $metric['summarizer'];
        $fxMeta = $metric['fxMeta'] ?? null;

        if ($kind === 'currency_map') {
            $sqlFn = strtoupper((string) ($metric['sqlFn'] ?? 'SUM'));
            $out = [];

            foreach ($metric['buckets'] as $curr => $b) {
                if ($b['count'] <= 0 && $sqlFn !== 'COUNT') {
                    continue;
                }

                $raw = match ($sqlFn) {
                    'AVG' => $b['count'] > 0 && $b['sum'] !== null ? ((float) $b['sum'] / (int) $b['count']) : null,
                    'MIN' => $b['min'],
                    'MAX' => $b['max'],
                    'COUNT' => (int) $b['count'],
                    default => $b['sum'],
                };

                if ($raw === null) {
                    continue;
                }

                if ($fxMeta !== null) {
                    $out[$curr] = SqlSummaryCompiler::normalizeFxAggregate($raw, $fxMeta['in_cents'], $fxMeta['decimals'], $sqlFn, $curr);
                } else {
                    $out[$curr] = SqlSummaryCompiler::normalizeNumeric(is_float($raw) ? round($raw, 6) : $raw);
                }
            }

            ksort($out);

            $entry = [
                'key' => $summarizer->getKey(),
                'label' => $summarizer->getLabel(),
                'value' => $out,
                'scope' => SummaryScope::Filtered->value,
            ];

            if ($fxMeta !== null) {
                $entry['fx_normalized'] = false;
            }

            return $entry;
        }

        if ($kind === 'avg') {
            $rawVal = ((int) $metric['count'] > 0 && $metric['sum'] !== null)
                ? ((float) $metric['sum'] / (int) $metric['count'])
                : null;
            $sqlFn = 'AVG';
        } elseif ($kind === 'count') {
            $rawVal = (int) $metric['value'];
            $sqlFn = 'COUNT';
        } else {
            $rawVal = $metric['value'];
            $sqlFn = strtoupper($kind);
        }

        if ($fxMeta !== null && $fxContext !== null && $sqlFn !== 'COUNT') {
            return [
                'key' => $summarizer->getKey(),
                'label' => $summarizer->getLabel(),
                'value' => SqlSummaryCompiler::normalizeFxAggregate(
                    $rawVal,
                    $fxMeta['in_cents'],
                    $fxMeta['decimals'],
                    $sqlFn,
                    $fxContext->reportingCurrency,
                ),
                'scope' => SummaryScope::Filtered->value,
                'currency' => $fxContext->reportingCurrency,
                'fx_normalized' => true,
            ];
        }

        if (is_float($rawVal)) {
            $rawVal = fmod($rawVal, 1.0) === 0.0 ? (int) $rawVal : round($rawVal, 6);
        }

        return [
            'key' => $summarizer->getKey(),
            'label' => $summarizer->getLabel(),
            'value' => $rawVal,
            'scope' => SummaryScope::Filtered->value,
        ];
    }

    /**
     * @param  Builder<Model>|QueryBuilder  $query
     * @param  array<int, string>  $groupExprs
     * @param  list<array<string, mixed>>  $chunkedItems
     * @param  list<array{path_keys: list<string>, encoded_path: string, count: int, metrics: array<string, array<string, mixed>>}>  $leaves
     * @param  array<string, int>  $leafIndexByPath
     */
    private function mergeChunkedFxIntoLeaves(
        Builder|QueryBuilder $query,
        array $groupExprs,
        array $chunkedItems,
        FxExecutionContext $fxContext,
        array &$leaves,
        array $leafIndexByPath,
    ): void {
        $base = SqlQueryHelpers::stripOrderingAndSelects($query);
        $grammar = $base->getGrammar();
        $groupedItems = [];

        foreach ($chunkedItems as $item) {
            /** @var CompiledSqlFormula $amountTarget */
            $amountTarget = $item['compiledTarget'];
            $fxMeta = $item['fxMeta'];
            $scanKey = implode('|', [
                $amountTarget->sql,
                json_encode($amountTarget->bindings, JSON_THROW_ON_ERROR),
                (string) $fxMeta['currency_column'],
                $fxMeta['in_cents'] ? '1' : '0',
                (string) ($fxMeta['decimals'] ?? ''),
            ]);
            $groupedItems[$scanKey][] = $item;
        }

        $reporting = (string) $fxContext->reportingCurrency;

        foreach ($groupedItems as $groupItems) {
            $first = $groupItems[0];
            /** @var CompiledSqlFormula $amountTarget */
            $amountTarget = $first['compiledTarget'];
            $fxMeta = $first['fxMeta'];
            $currExpr = FxSqlCompiler::wrapCurrencyColumn($query, (string) $fxMeta['currency_column']);

            $selects = [];
            $bindings = [];

            foreach ($groupExprs as $level => $expr) {
                $selects[] = "({$expr}) AS {$grammar->wrap("tabula_gk_{$level}")}";
            }

            $selects[] = "({$amountTarget->sql}) AS {$grammar->wrap('tabula_fx_amount')}";
            array_push($bindings, ...$amountTarget->bindings);
            $selects[] = "{$currExpr} AS {$grammar->wrap('tabula_fx_currency')}";

            if ($fxContext->dateColumn !== null && trim($fxContext->dateColumn) !== '') {
                $dayExpr = FxSqlCompiler::dateDayExpression($query, $fxContext->dateColumn);
                $selects[] = "{$dayExpr} AS {$grammar->wrap('tabula_fx_date')}";
            } else {
                $selects[] = "NULL AS {$grammar->wrap('tabula_fx_date')}";
            }

            /** @var LazyCollection<int, object> $cursor */
            $cursor = (clone $base)->selectRaw(implode(', ', $selects), $bindings)->cursor();
            $processed = 0;
            $perLeaf = [];

            foreach ($cursor as $row) {
                $processed++;
                FxSqlCompiler::assertRowLimit($processed, $fxContext);

                $amount = $row->tabula_fx_amount ?? null;

                if ($amount === null || ! is_numeric($amount)) {
                    continue;
                }

                $pathKeys = [];

                foreach (array_keys($groupExprs) as $level) {
                    $rawKey = $row->{"tabula_gk_{$level}"} ?? null;
                    $pathKeys[] = $rawKey === null ? '' : (string) $rawKey;
                }

                $path = self::encodePath($pathKeys);

                if (! isset($leafIndexByPath[$path])) {
                    continue;
                }

                $curr = is_string($row->tabula_fx_currency ?? null) ? FxRateKey::normalizeCurrency($row->tabula_fx_currency) : '';
                $date = is_string($row->tabula_fx_date ?? null) && trim($row->tabula_fx_date) !== '' ? trim($row->tabula_fx_date) : null;
                $quote = $curr !== '' ? $fxContext->quoteForDate($curr, $date) : null;

                if ($quote === null) {
                    continue;
                }

                $converted = $fxContext->converter->convertDecimal(
                    is_int($amount) ? $amount : (string) $amount,
                    $curr,
                    $reporting,
                    $quote->rate,
                    $fxMeta['in_cents'],
                    $fxMeta['decimals'],
                );

                if ($converted === null) {
                    continue;
                }

                $num = (float) $converted;
                $perLeaf[$path] ??= ['sum' => 0.0, 'count' => 0, 'min' => null, 'max' => null];
                $perLeaf[$path]['sum'] += $num;
                $perLeaf[$path]['count']++;

                if ($perLeaf[$path]['min'] === null || $num < $perLeaf[$path]['min']) {
                    $perLeaf[$path]['min'] = $num;
                }

                if ($perLeaf[$path]['max'] === null || $num > $perLeaf[$path]['max']) {
                    $perLeaf[$path]['max'] = $num;
                }
            }

            foreach ($groupItems as $item) {
                $mKey = $item['colKey'].':'.$item['pos'];
                $sqlFn = strtoupper((string) $item['sqlFn']);
                $itemFxMeta = $item['fxMeta'];

                foreach ($leafIndexByPath as $path => $leafIdx) {
                    $acc = $perLeaf[$path] ?? null;
                    $leaves[$leafIdx]['metrics'][$mKey] = match ($sqlFn) {
                        'AVG' => [
                            'kind' => 'avg',
                            'colKey' => $item['colKey'],
                            'pos' => $item['pos'],
                            'summarizer' => $item['summarizer'],
                            'sum' => $acc['sum'] ?? null,
                            'count' => $acc['count'] ?? 0,
                            'fxMeta' => $itemFxMeta,
                        ],
                        'MIN' => [
                            'kind' => 'min',
                            'colKey' => $item['colKey'],
                            'pos' => $item['pos'],
                            'summarizer' => $item['summarizer'],
                            'value' => $acc['min'] ?? null,
                            'fxMeta' => $itemFxMeta,
                        ],
                        'MAX' => [
                            'kind' => 'max',
                            'colKey' => $item['colKey'],
                            'pos' => $item['pos'],
                            'summarizer' => $item['summarizer'],
                            'value' => $acc['max'] ?? null,
                            'fxMeta' => $itemFxMeta,
                        ],
                        default => [
                            'kind' => 'sum',
                            'colKey' => $item['colKey'],
                            'pos' => $item['pos'],
                            'summarizer' => $item['summarizer'],
                            'value' => $acc['sum'] ?? null,
                            'fxMeta' => $itemFxMeta,
                        ],
                    };
                }
            }
        }
    }

    /**
     * @param  Builder<Model>|QueryBuilder  $query
     * @param  array<int, string>  $groupExprs
     * @param  list<array<string, mixed>>  $keepNativeItems
     * @param  list<array{path_keys: list<string>, encoded_path: string, count: int, metrics: array<string, array<string, mixed>>}>  $leaves
     * @param  array<string, int>  $leafIndexByPath
     */
    private function mergeKeepNativeFxIntoLeaves(
        Builder|QueryBuilder $query,
        array $groupExprs,
        array $keepNativeItems,
        FxExecutionContext $fxContext,
        array &$leaves,
        array $leafIndexByPath,
    ): void {
        $base = SqlQueryHelpers::stripOrderingAndSelects($query);
        $grammar = $base->getGrammar();
        $isDated = $fxContext->rateMode === FxRateMode::TransactionDate
            && $fxContext->dateColumn !== null
            && trim($fxContext->dateColumn) !== '';
        $reporting = (string) $fxContext->reportingCurrency;
        $groupedItems = [];

        foreach ($keepNativeItems as $item) {
            /** @var CompiledSqlFormula $amountTarget */
            $amountTarget = $item['compiledTarget'];
            $fxMeta = $item['fxMeta'];
            $scanKey = implode('|', [
                $amountTarget->sql,
                json_encode($amountTarget->bindings, JSON_THROW_ON_ERROR),
                (string) $fxMeta['currency_column'],
                $fxMeta['in_cents'] ? '1' : '0',
                (string) ($fxMeta['decimals'] ?? ''),
            ]);
            $groupedItems[$scanKey][] = $item;
        }

        foreach ($groupedItems as $groupItems) {
            $first = $groupItems[0];
            /** @var CompiledSqlFormula $amountTarget */
            $amountTarget = $first['compiledTarget'];
            $fxMeta = $first['fxMeta'];
            $currCol = (string) $fxMeta['currency_column'];
            $normCurrSql = FxSqlCompiler::normalizedCurrencyExpression($query, $currCol);
            $daySql = $isDated ? FxSqlCompiler::dateDayExpression($query, (string) $fxContext->dateColumn) : null;

            if (SqlSummaryCompiler::needsChunkedFxFallback($fxContext, $currCol, $fxMeta['in_cents'])) {
                $selects = [];
                $bindings = [];

                foreach ($groupExprs as $level => $expr) {
                    $selects[] = "({$expr}) AS {$grammar->wrap("tabula_gk_{$level}")}";
                }

                $selects[] = "({$amountTarget->sql}) AS {$grammar->wrap('tabula_fx_amount')}";
                array_push($bindings, ...$amountTarget->bindings);
                $selects[] = "{$normCurrSql} AS {$grammar->wrap('tabula_fx_curr')}";
                $selects[] = $daySql !== null ? "{$daySql} AS {$grammar->wrap('tabula_fx_date')}" : "NULL AS {$grammar->wrap('tabula_fx_date')}";

                $perLeafBuckets = [];
                $processed = 0;

                foreach ((clone $base)->selectRaw(implode(', ', $selects), $bindings)->cursor() as $row) {
                    $processed++;
                    FxSqlCompiler::assertRowLimit($processed, $fxContext);
                    $rawAmt = $row->tabula_fx_amount ?? null;

                    if ($rawAmt === null || ! is_numeric($rawAmt)) {
                        continue;
                    }

                    $pathKeys = [];

                    foreach (array_keys($groupExprs) as $level) {
                        $rawKey = $row->{"tabula_gk_{$level}"} ?? null;
                        $pathKeys[] = $rawKey === null ? '' : (string) $rawKey;
                    }

                    $path = self::encodePath($pathKeys);

                    if (! isset($leafIndexByPath[$path])) {
                        continue;
                    }

                    $curr = is_string($row->tabula_fx_curr ?? null) ? FxRateKey::normalizeCurrency($row->tabula_fx_curr) : '';
                    $date = $isDated && is_string($row->tabula_fx_date ?? null) && trim($row->tabula_fx_date) !== '' ? trim($row->tabula_fx_date) : null;
                    $quote = $curr !== '' ? ($isDated ? $fxContext->quoteForDate($curr, $date) : $fxContext->quoteFor($curr)) : null;

                    if ($quote !== null) {
                        $targetCurr = $reporting;
                        $val = (float) $fxContext->converter->convertDecimal((string) $rawAmt, $curr, $reporting, $quote->rate, $fxMeta['in_cents'], $fxMeta['decimals']);
                    } else {
                        $targetCurr = $curr !== '' ? $curr : 'UNKNOWN';
                        $val = (float) $rawAmt;
                    }

                    $perLeafBuckets[$path][$targetCurr] ??= ['sum' => 0.0, 'count' => 0, 'min' => null, 'max' => null];
                    $perLeafBuckets[$path][$targetCurr]['sum'] += $val;
                    $perLeafBuckets[$path][$targetCurr]['count']++;

                    if ($perLeafBuckets[$path][$targetCurr]['min'] === null || $val < $perLeafBuckets[$path][$targetCurr]['min']) {
                        $perLeafBuckets[$path][$targetCurr]['min'] = $val;
                    }

                    if ($perLeafBuckets[$path][$targetCurr]['max'] === null || $val > $perLeafBuckets[$path][$targetCurr]['max']) {
                        $perLeafBuckets[$path][$targetCurr]['max'] = $val;
                    }
                }
            } else {
                $selects = [];
                $groupBy = [];

                foreach ($groupExprs as $level => $expr) {
                    $selects[] = "({$expr}) AS {$grammar->wrap("tabula_gk_{$level}")}";
                    $groupBy[] = "({$expr})";
                }

                $selects[] = "{$normCurrSql} AS {$grammar->wrap('tabula_fx_curr')}";
                $groupBy[] = $normCurrSql;

                if ($daySql !== null) {
                    $selects[] = "{$daySql} AS {$grammar->wrap('tabula_fx_date')}";
                    $groupBy[] = $daySql;
                }

                $selects[] = "SUM({$amountTarget->sql}) AS {$grammar->wrap('tabula_fx_sum')}";
                $selects[] = "COUNT({$amountTarget->sql}) AS {$grammar->wrap('tabula_fx_cnt')}";
                $selects[] = "MIN({$amountTarget->sql}) AS {$grammar->wrap('tabula_fx_min')}";
                $selects[] = "MAX({$amountTarget->sql}) AS {$grammar->wrap('tabula_fx_max')}";
                $bindings = [
                    ...$amountTarget->bindings,
                    ...$amountTarget->bindings,
                    ...$amountTarget->bindings,
                    ...$amountTarget->bindings,
                ];

                $rows = (clone $base)
                    ->selectRaw(implode(', ', $selects), $bindings)
                    ->groupByRaw(implode(', ', $groupBy))
                    ->get();

                $perLeafBuckets = [];

                foreach ($rows as $row) {
                    $cnt = (int) ($row->tabula_fx_cnt ?? 0);

                    if ($cnt <= 0) {
                        continue;
                    }

                    $pathKeys = [];

                    foreach (array_keys($groupExprs) as $level) {
                        $rawKey = $row->{"tabula_gk_{$level}"} ?? null;
                        $pathKeys[] = $rawKey === null ? '' : (string) $rawKey;
                    }

                    $path = self::encodePath($pathKeys);

                    if (! isset($leafIndexByPath[$path])) {
                        continue;
                    }

                    $curr = is_string($row->tabula_fx_curr ?? null) ? FxRateKey::normalizeCurrency($row->tabula_fx_curr) : '';
                    $date = $isDated && is_string($row->tabula_fx_date ?? null) && trim($row->tabula_fx_date) !== '' ? trim($row->tabula_fx_date) : null;
                    $quote = $curr !== '' ? ($isDated ? $fxContext->quoteForDate($curr, $date) : $fxContext->quoteFor($curr)) : null;

                    if ($quote !== null) {
                        $targetCurr = $reporting;
                        $sumVal = $row->tabula_fx_sum !== null ? (float) $fxContext->converter->convertDecimal((string) $row->tabula_fx_sum, $curr, $reporting, $quote->rate, $fxMeta['in_cents'], $fxMeta['decimals']) : null;
                        $minVal = $row->tabula_fx_min !== null ? (float) $fxContext->converter->convertDecimal((string) $row->tabula_fx_min, $curr, $reporting, $quote->rate, $fxMeta['in_cents'], $fxMeta['decimals']) : null;
                        $maxVal = $row->tabula_fx_max !== null ? (float) $fxContext->converter->convertDecimal((string) $row->tabula_fx_max, $curr, $reporting, $quote->rate, $fxMeta['in_cents'], $fxMeta['decimals']) : null;
                    } else {
                        $targetCurr = $curr !== '' ? $curr : 'UNKNOWN';
                        $sumVal = $row->tabula_fx_sum !== null ? (float) $row->tabula_fx_sum : null;
                        $minVal = $row->tabula_fx_min !== null ? (float) $row->tabula_fx_min : null;
                        $maxVal = $row->tabula_fx_max !== null ? (float) $row->tabula_fx_max : null;
                    }

                    $perLeafBuckets[$path][$targetCurr] ??= ['sum' => 0.0, 'count' => 0, 'min' => null, 'max' => null];
                    $perLeafBuckets[$path][$targetCurr]['count'] += $cnt;

                    if ($sumVal !== null) {
                        $perLeafBuckets[$path][$targetCurr]['sum'] += $sumVal;
                    }

                    if ($minVal !== null && ($perLeafBuckets[$path][$targetCurr]['min'] === null || $minVal < $perLeafBuckets[$path][$targetCurr]['min'])) {
                        $perLeafBuckets[$path][$targetCurr]['min'] = $minVal;
                    }

                    if ($maxVal !== null && ($perLeafBuckets[$path][$targetCurr]['max'] === null || $maxVal > $perLeafBuckets[$path][$targetCurr]['max'])) {
                        $perLeafBuckets[$path][$targetCurr]['max'] = $maxVal;
                    }
                }
            }

            foreach ($groupItems as $item) {
                $mKey = $item['colKey'].':'.$item['pos'];

                foreach ($leafIndexByPath as $path => $leafIdx) {
                    $leaves[$leafIdx]['metrics'][$mKey] = [
                        'kind' => 'currency_map',
                        'colKey' => $item['colKey'],
                        'pos' => $item['pos'],
                        'summarizer' => $item['summarizer'],
                        'sqlFn' => $item['sqlFn'],
                        'buckets' => $perLeafBuckets[$path] ?? [],
                        'fxMeta' => $item['fxMeta'],
                    ];
                }
            }
        }
    }

    /**
     * @param  Builder<Model>|QueryBuilder  $query
     * @param  array<int, string>  $groupExprs
     * @param  list<array<string, mixed>>  $currencyGroupedItems
     * @param  list<array{path_keys: list<string>, encoded_path: string, count: int, metrics: array<string, array<string, mixed>>}>  $leaves
     * @param  array<string, int>  $leafIndexByPath
     */
    private function mergeCurrencyGroupedIntoLeaves(
        Builder|QueryBuilder $query,
        array $groupExprs,
        array $currencyGroupedItems,
        array &$leaves,
        array $leafIndexByPath,
    ): void {
        $base = SqlQueryHelpers::stripOrderingAndSelects($query);
        $grammar = $base->getGrammar();
        $groupedItems = [];

        foreach ($currencyGroupedItems as $item) {
            /** @var CompiledSqlFormula $amountTarget */
            $amountTarget = $item['compiledTarget'];
            $scanKey = implode('|', [
                $amountTarget->sql,
                json_encode($amountTarget->bindings, JSON_THROW_ON_ERROR),
                (string) $item['currencyColumn'],
            ]);
            $groupedItems[$scanKey][] = $item;
        }

        foreach ($groupedItems as $groupItems) {
            $first = $groupItems[0];
            /** @var CompiledSqlFormula $amountTarget */
            $amountTarget = $first['compiledTarget'];
            $wrappedCurr = SqlSummaryCompiler::wrapColumn($query, (string) $first['currencyColumn']);
            $selects = [];
            $groupBy = [];

            foreach ($groupExprs as $level => $expr) {
                $selects[] = "({$expr}) AS {$grammar->wrap("tabula_gk_{$level}")}";
                $groupBy[] = "({$expr})";
            }

            $selects[] = "{$wrappedCurr} AS {$grammar->wrap('tabula_curr')}";
            $groupBy[] = $wrappedCurr;
            $selects[] = "SUM({$amountTarget->sql}) AS {$grammar->wrap('tabula_c_sum')}";
            $selects[] = "COUNT({$amountTarget->sql}) AS {$grammar->wrap('tabula_c_cnt')}";
            $selects[] = "MIN({$amountTarget->sql}) AS {$grammar->wrap('tabula_c_min')}";
            $selects[] = "MAX({$amountTarget->sql}) AS {$grammar->wrap('tabula_c_max')}";
            $bindings = [
                ...$amountTarget->bindings,
                ...$amountTarget->bindings,
                ...$amountTarget->bindings,
                ...$amountTarget->bindings,
            ];

            $rows = (clone $base)
                ->selectRaw(implode(', ', $selects), $bindings)
                ->groupByRaw(implode(', ', $groupBy))
                ->get();

            $perLeaf = [];

            foreach ($rows as $row) {
                $cnt = (int) ($row->tabula_c_cnt ?? 0);

                if ($cnt <= 0) {
                    continue;
                }

                $pathKeys = [];

                foreach (array_keys($groupExprs) as $level) {
                    $rawKey = $row->{"tabula_gk_{$level}"} ?? null;
                    $pathKeys[] = $rawKey === null ? '' : (string) $rawKey;
                }

                $path = self::encodePath($pathKeys);

                if (! isset($leafIndexByPath[$path])) {
                    continue;
                }

                $curr = ($row->tabula_curr ?? null) !== null && $row->tabula_curr !== '' ? (string) $row->tabula_curr : 'UNKNOWN';
                $perLeaf[$path][$curr] = [
                    'sum' => $row->tabula_c_sum !== null ? (float) $row->tabula_c_sum : null,
                    'count' => $cnt,
                    'min' => $row->tabula_c_min !== null ? (float) $row->tabula_c_min : null,
                    'max' => $row->tabula_c_max !== null ? (float) $row->tabula_c_max : null,
                ];
            }

            foreach ($groupItems as $item) {
                $mKey = $item['colKey'].':'.$item['pos'];

                foreach ($leafIndexByPath as $path => $leafIdx) {
                    $leaves[$leafIdx]['metrics'][$mKey] = [
                        'kind' => 'currency_map',
                        'colKey' => $item['colKey'],
                        'pos' => $item['pos'],
                        'summarizer' => $item['summarizer'],
                        'sqlFn' => $item['sqlFn'],
                        'buckets' => $perLeaf[$path] ?? [],
                        'fxMeta' => null,
                    ];
                }
            }
        }
    }

    /**
     * @param  Builder<Model>|QueryBuilder  $query
     * @param  list<array<string, mixed>>  $chunkedItems
     * @return array<string, array<string, int|float|null>>
     */
    private function computeChunkedSingleLevel(
        Builder|QueryBuilder $query,
        string $groupExpr,
        array $chunkedItems,
        FxExecutionContext $fxContext,
    ): array {
        $base = SqlQueryHelpers::stripOrderingAndSelects($query);
        $grammar = $base->getGrammar();
        $out = [];
        $reporting = (string) $fxContext->reportingCurrency;
        $groupedItems = [];

        foreach ($chunkedItems as $item) {
            /** @var CompiledSqlFormula $amountTarget */
            $amountTarget = $item['compiledTarget'];
            $fxMeta = $item['fxMeta'];
            $scanKey = implode('|', [
                $amountTarget->sql,
                json_encode($amountTarget->bindings, JSON_THROW_ON_ERROR),
                (string) $fxMeta['currency_column'],
                $fxMeta['in_cents'] ? '1' : '0',
                (string) ($fxMeta['decimals'] ?? ''),
            ]);
            $groupedItems[$scanKey][] = $item;
        }

        foreach ($groupedItems as $groupItems) {
            $first = $groupItems[0];
            /** @var CompiledSqlFormula $amountTarget */
            $amountTarget = $first['compiledTarget'];
            $fxMeta = $first['fxMeta'];
            $currExpr = FxSqlCompiler::wrapCurrencyColumn($query, (string) $fxMeta['currency_column']);
            $dayExpr = ($fxContext->dateColumn !== null && trim($fxContext->dateColumn) !== '')
                ? FxSqlCompiler::dateDayExpression($query, $fxContext->dateColumn)
                : 'NULL';

            $selects = [
                "({$groupExpr}) AS {$grammar->wrap('tabula_gk')}",
                "({$amountTarget->sql}) AS {$grammar->wrap('tabula_fx_amount')}",
                "{$currExpr} AS {$grammar->wrap('tabula_fx_currency')}",
                "{$dayExpr} AS {$grammar->wrap('tabula_fx_date')}",
            ];

            $acc = [];
            $processed = 0;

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
                    $fxMeta['in_cents'],
                    $fxMeta['decimals'],
                );

                if ($converted === null) {
                    continue;
                }

                $gKey = $row->tabula_gk === null ? '' : (string) $row->tabula_gk;
                $acc[$gKey] ??= ['sum' => '0', 'count' => 0, 'min' => null, 'max' => null];
                $acc[$gKey]['sum'] = FxDecimalMath::add($acc[$gKey]['sum'], $converted);
                $acc[$gKey]['count']++;

                if ($acc[$gKey]['min'] === null || FxDecimalMath::compare($converted, $acc[$gKey]['min']) < 0) {
                    $acc[$gKey]['min'] = $converted;
                }

                if ($acc[$gKey]['max'] === null || FxDecimalMath::compare($converted, $acc[$gKey]['max']) > 0) {
                    $acc[$gKey]['max'] = $converted;
                }
            }

            foreach ($groupItems as $item) {
                $mKey = $item['colKey'].':'.$item['pos'];
                $sqlFn = strtoupper((string) $item['sqlFn']);
                $itemFxMeta = $item['fxMeta'];

                foreach ($acc as $gKey => $bucket) {
                    $raw = match ($sqlFn) {
                        'AVG' => $bucket['count'] > 0 ? FxDecimalMath::div($bucket['sum'], $bucket['count'], 6) : null,
                        'MIN' => $bucket['min'],
                        'MAX' => $bucket['max'],
                        default => $bucket['sum'],
                    };
                    $out[$gKey][$mKey] = SqlSummaryCompiler::normalizeFxAggregate($raw, $itemFxMeta['in_cents'], $itemFxMeta['decimals'], $sqlFn, $reporting);
                }
            }
        }

        return $out;
    }

    /**
     * @param  Builder<Model>|QueryBuilder  $query
     * @param  list<array<string, mixed>>  $keepNativeItems
     * @return array<string, array<string, array<string, int|float>>>
     */
    private function computeKeepNativeSingleLevel(
        Builder|QueryBuilder $query,
        string $groupExpr,
        array $keepNativeItems,
        FxExecutionContext $fxContext,
    ): array {
        $leaves = [];
        $leafIndexByPath = [];
        $base = SqlQueryHelpers::stripOrderingAndSelects($query);
        $grammar = $base->getGrammar();

        foreach ((clone $base)->selectRaw("({$groupExpr}) AS {$grammar->wrap('tabula_gk')}")->groupByRaw("({$groupExpr})")->get() as $row) {
            $gKey = $row->tabula_gk === null ? '' : (string) $row->tabula_gk;
            $path = self::encodePath([$gKey]);
            $leafIndexByPath[$path] = count($leaves);
            $leaves[] = ['path_keys' => [$gKey], 'encoded_path' => $path, 'count' => 0, 'metrics' => []];
        }

        $this->mergeKeepNativeFxIntoLeaves($query, [0 => $groupExpr], $keepNativeItems, $fxContext, $leaves, $leafIndexByPath);
        $out = [];

        foreach ($leaves as $leaf) {
            $gKey = $leaf['path_keys'][0];

            foreach ($leaf['metrics'] as $mKey => $metric) {
                $final = $this->finalizeMetricEntry($metric, $fxContext);
                $out[$gKey][$mKey] = is_array($final['value']) ? $final['value'] : [];
            }
        }

        return $out;
    }

    /**
     * @param  Builder<Model>|QueryBuilder  $query
     * @param  list<array<string, mixed>>  $currencyGroupedItems
     * @return array<string, array<string, array<string, int|float>>>
     */
    private function computeCurrencyGroupedSingleLevel(
        Builder|QueryBuilder $query,
        string $groupExpr,
        array $currencyGroupedItems,
    ): array {
        $leaves = [];
        $leafIndexByPath = [];
        $base = SqlQueryHelpers::stripOrderingAndSelects($query);
        $grammar = $base->getGrammar();

        foreach ((clone $base)->selectRaw("({$groupExpr}) AS {$grammar->wrap('tabula_gk')}")->groupByRaw("({$groupExpr})")->get() as $row) {
            $gKey = $row->tabula_gk === null ? '' : (string) $row->tabula_gk;
            $path = self::encodePath([$gKey]);
            $leafIndexByPath[$path] = count($leaves);
            $leaves[] = ['path_keys' => [$gKey], 'encoded_path' => $path, 'count' => 0, 'metrics' => []];
        }

        $this->mergeCurrencyGroupedIntoLeaves($query, [0 => $groupExpr], $currencyGroupedItems, $leaves, $leafIndexByPath);
        $out = [];

        foreach ($leaves as $leaf) {
            $gKey = $leaf['path_keys'][0];

            foreach ($leaf['metrics'] as $mKey => $metric) {
                $final = $this->finalizeMetricEntry($metric, null);
                $out[$gKey][$mKey] = is_array($final['value']) ? $final['value'] : [];
            }
        }

        return $out;
    }
}
