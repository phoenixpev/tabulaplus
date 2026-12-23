<?php

declare(strict_types=1);

namespace Tabula\Pivot;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;
use Tabula\Contracts\DataSource;
use Tabula\DataSources\CollectionDataSource;
use Tabula\DataSources\QueryBuilderDataSource;
use Tabula\Enums\Aggregate;
use Tabula\Enums\FxFallbackBehavior;
use Tabula\Enums\FxRateMode;
use Tabula\Enums\PivotCalculation;
use Tabula\Formulas\CompiledSqlFormula;
use Tabula\Fx\FxExecutionContext;
use Tabula\Fx\FxRateKey;
use Tabula\Fx\FxSqlCompiler;
use Tabula\Grouping\GroupSummaryResolver;
use Tabula\Query\SqlQueryHelpers;
use Tabula\Query\SqlSummaryCompiler;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Search\SearchQueryApplier;
use Tabula\Support\ContainerConfig;
use Tabula\Support\JsonPathSql;
use Tabula\Support\ScalarNormalizer;
use Tabula\TableBuilder;
use Tabula\Views\Modes\PivotView;

/**
 * Resolves bounded PivotView cross-tab matrices across Eloquent, QueryBuilder, and Collection data sources.
 *
 * SQL execution runs at most 3 bounded queries:
 * 1) distinct column tuples (LIMIT maxColumns + 1),
 * 2) distinct row tuples (LIMIT maxRows + 1),
 * 3) single cell aggregation query over retained tuples.
 */
final class PivotQueryResolver
{
    public const string SYNTHETIC_ALL_ROW = '__all__';

    public const string SYNTHETIC_TOTAL_COL = '__total__';

    /**
     * @param  DataSource<mixed>|null  $customDataSource
     * @param  EloquentBuilder<Model>|null  $scopedQuery
     * @return array<string, mixed>
     */
    public function resolve(
        TableQueryEngine $engine,
        TableQueryContext $context,
        PivotView $view,
        ?DataSource $customDataSource = null,
        ?EloquentBuilder $scopedQuery = null,
        ?FxExecutionContext $fxContext = null,
    ): array {
        $config = $this->resolveRuntimeConfig($context, $view, $fxContext);

        if ($customDataSource !== null && ! $customDataSource instanceof QueryBuilderDataSource && ! $customDataSource instanceof CollectionDataSource) {
            return $this->emptyPayload($config, unsupportedReason: 'unsupported_datasource');
        }

        if ($config['active_measures'] === []) {
            return $this->emptyPayload($config);
        }

        if ($customDataSource instanceof CollectionDataSource) {
            $rows = $customDataSource->resolveScopedCollectionExcludingFilter($context);

            return $this->resolveFromCollectionInternal($rows, $context, $config, $fxContext);
        }

        if ($customDataSource instanceof QueryBuilderDataSource) {
            $query = $customDataSource->buildScopedQueryForComparison($context);

            return $this->resolveFromBuilderInternal($query, $context, $config, $fxContext);
        }

        $query = $scopedQuery !== null
            ? clone $scopedQuery
            : $engine->buildScopedQuery($context, forListing: false, applyTab: true);

        return $this->resolveFromBuilderInternal($query, $context, $config, $fxContext);
    }

    /**
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     * @return array<string, mixed>
     */
    public function resolveFromBuilder(
        EloquentBuilder|QueryBuilder $query,
        TableQueryContext $context,
        PivotView $view,
        ?FxExecutionContext $fxContext = null,
    ): array {
        $config = $this->resolveRuntimeConfig($context, $view, $fxContext);

        if ($config['active_measures'] === []) {
            return $this->emptyPayload($config);
        }

        return $this->resolveFromBuilderInternal($query, $context, $config, $fxContext);
    }

    /**
     * @param  Collection<int, mixed>  $rows
     * @return array<string, mixed>
     */
    public function resolveFromCollection(
        Collection $rows,
        TableQueryContext $context,
        PivotView $view,
        ?FxExecutionContext $fxContext = null,
    ): array {
        $config = $this->resolveRuntimeConfig($context, $view, $fxContext);

        if ($config['active_measures'] === []) {
            return $this->emptyPayload($config);
        }

        return $this->resolveFromCollectionInternal($rows, $context, $config, $fxContext);
    }

    /**
     * @return array{
     *     row_dims: list<PivotDimension>,
     *     col_dims: list<PivotDimension>,
     *     measures: list<PivotMeasure>,
     *     active_rows: list<string>,
     *     active_cols: list<string>,
     *     active_measures: list<string>,
     *     calculation: PivotCalculation,
     *     sort_by: string|null,
     *     sort_dir: 'asc'|'desc',
     *     show_row_totals: bool,
     *     show_col_totals: bool,
     *     show_grand_total: bool,
     *     max_rows: int,
     *     max_columns: int,
     *     max_cells: int,
     *     measure_schemas: list<array<string, mixed>>,
     * }
     */
    private function resolveRuntimeConfig(
        TableQueryContext $context,
        PivotView $view,
        ?FxExecutionContext $fxContext,
    ): array {
        $stripSensitiveForEmbed = $context->endpoint === 'embed'
            && $context->config->shouldEmbedStripSensitiveColumns();
        $builder = TableBuilder::resolve($context->table, $context->config, $context->request);

        $authorizedDims = $view->resolveAuthorizedDimensions($context->request, $builder, $stripSensitiveForEmbed);
        $authorizedMeasures = $view->resolveAuthorizedMeasures($context->request, $builder, $stripSensitiveForEmbed);
        $defaults = $view->resolveEffectiveDefaults($authorizedDims['row'], $authorizedDims['col'], $authorizedMeasures);

        $viewOptions = $context->state->viewOptions;
        $maxRowDims = $view->getEffectiveMaxRowDimensions();
        $maxColDims = $view->getEffectiveMaxColumnDimensions();
        $maxMeasures = $view->getEffectiveMaxMeasures();

        $activeRowKeys = array_key_exists('rows', $viewOptions)
            ? array_slice(
                array_values(array_unique(array_filter(
                    PivotView::extractRequestKeyList($viewOptions['rows']),
                    static fn (string $k): bool => isset($authorizedDims['row'][$k]),
                ))),
                0,
                $maxRowDims,
            )
            : $defaults['rows'];

        $rowKeySet = array_flip($activeRowKeys);
        $activeColKeys = array_key_exists('cols', $viewOptions)
            ? array_slice(
                array_values(array_unique(array_filter(
                    PivotView::extractRequestKeyList($viewOptions['cols']),
                    static fn (string $k): bool => isset($authorizedDims['col'][$k]) && ! isset($rowKeySet[$k]),
                ))),
                0,
                $maxColDims,
            )
            : array_values(array_filter($defaults['cols'], static fn (string $k): bool => ! isset($rowKeySet[$k])));

        $activeMeasureKeys = array_key_exists('measures', $viewOptions)
            ? array_slice(
                array_values(array_unique(array_filter(
                    PivotView::extractRequestKeyList($viewOptions['measures']),
                    static fn (string $k): bool => isset($authorizedMeasures[$k]),
                ))),
                0,
                $maxMeasures,
            )
            : $defaults['measures'];

        if ($activeMeasureKeys === [] && $defaults['measures'] !== []) {
            $activeMeasureKeys = $defaults['measures'];
        }

        $allowedCalcs = $view->getAllowedCalculations();
        $rawCalc = is_string($viewOptions['calc'] ?? null) ? $viewOptions['calc'] : null;
        $parsedCalc = $rawCalc !== null ? PivotCalculation::tryFrom($rawCalc) : null;
        $calculation = ($parsedCalc !== null && in_array($parsedCalc, $allowedCalcs, true))
            ? $parsedCalc
            : $defaults['calculation'];

        $rawSortBy = is_string($viewOptions['sort_by'] ?? null) && $viewOptions['sort_by'] !== ''
            ? $viewOptions['sort_by']
            : null;
        $sortBy = ($rawSortBy !== null && PivotView::isValidSortBy($rawSortBy, $activeMeasureKeys))
            ? $rawSortBy
            : null;

        $rawSortDir = is_string($viewOptions['sort_dir'] ?? null) ? strtolower($viewOptions['sort_dir']) : 'asc';
        $sortDir = $rawSortDir === 'desc' ? 'desc' : 'asc';

        $rowDims = array_map(static fn (string $k): PivotDimension => $authorizedDims['row'][$k], $activeRowKeys);
        $colDims = array_map(static fn (string $k): PivotDimension => $authorizedDims['col'][$k], $activeColKeys);
        $measures = array_map(static fn (string $k): PivotMeasure => $authorizedMeasures[$k], $activeMeasureKeys);

        $measureSchemas = array_map(
            static function (PivotMeasure $measure) use ($fxContext): array {
                $effectiveCurrency = null;

                if (
                    $fxContext !== null
                    && $fxContext->active
                    && $fxContext->reportingCurrency !== null
                    && $measure->getFormat() === 'money'
                    && $measure->getAggregate() !== Aggregate::Count
                    && ($measure->getCurrencyColumn() !== null || $measure->getCurrency() !== null || $fxContext->fxColumn !== null)
                ) {
                    $effectiveCurrency = $fxContext->reportingCurrency;
                }

                return $measure->toSchema($effectiveCurrency);
            },
            $measures,
        );

        return [
            'row_dims' => $rowDims,
            'col_dims' => $colDims,
            'measures' => $measures,
            'active_rows' => $activeRowKeys,
            'active_cols' => $activeColKeys,
            'active_measures' => $activeMeasureKeys,
            'calculation' => $calculation,
            'sort_by' => $sortBy,
            'sort_dir' => $sortDir,
            'show_row_totals' => $view->showsRowTotals(),
            'show_col_totals' => $view->showsColumnTotals(),
            'show_grand_total' => $view->showsGrandTotal(),
            'max_rows' => $view->getEffectiveMaxRows(),
            'max_columns' => $view->getEffectiveMaxColumns(),
            'max_cells' => $view->getEffectiveMaxCells(),
            'measure_schemas' => $measureSchemas,
        ];
    }

    /**
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function resolveFromBuilderInternal(
        EloquentBuilder|QueryBuilder $query,
        TableQueryContext $context,
        array $config,
        ?FxExecutionContext $fxContext,
    ): array {
        $base = SqlQueryHelpers::stripOrderingAndSelects($query);
        $grammar = $base->getGrammar();
        $driver = $base->getConnection()->getDriverName();

        /** @var list<PivotDimension> $rowDims */
        $rowDims = $config['row_dims'];
        /** @var list<PivotDimension> $colDims */
        $colDims = $config['col_dims'];
        /** @var list<PivotMeasure> $measures */
        $measures = $config['measures'];
        $maxRows = (int) $config['max_rows'];
        $maxCols = (int) $config['max_columns'];
        $maxCells = (int) $config['max_cells'];

        $rowExprs = array_map(
            fn (PivotDimension $dim): string => $this->resolveDimensionExpression($query, $driver, $dim),
            $rowDims,
        );
        $colExprs = array_map(
            fn (PivotDimension $dim): string => $this->resolveDimensionExpression($query, $driver, $dim),
            $colDims,
        );

        // Query 1: Distinct column tuples (bounded by maxColumns + 1).
        $truncatedCols = false;
        $colTuples = [];
        $colRawKinds = [];

        if ($colDims !== []) {
            $colSelects = [];
            $colGroup = [];
            $colOrder = [];

            foreach ($colDims as $idx => $dim) {
                $alias = "tabula_pc_{$idx}";
                $expr = $colExprs[$idx];
                $colSelects[] = "({$expr}) AS {$grammar->wrap($alias)}";
                $colGroup[] = "({$expr})";
                $colOrder[] = "{$grammar->wrap($alias)} ".strtoupper($dim->getDirection());
            }

            $colSelects[] = "COUNT(*) AS {$grammar->wrap('tabula_p_cnt')}";
            $colRows = (clone $base)
                ->selectRaw(implode(', ', $colSelects))
                ->groupByRaw(implode(', ', $colGroup))
                ->orderByRaw(implode(', ', $colOrder))
                ->limit($maxCols + 1)
                ->get();

            if ($colRows->count() > $maxCols) {
                $truncatedCols = true;
                $colRows = $colRows->take($maxCols);
            }

            foreach ($colRows as $cRow) {
                $keys = [];
                $rawKinds = [];

                foreach (array_keys($colDims) as $idx) {
                    $raw = $cRow->{"tabula_pc_{$idx}"} ?? null;

                    if ($raw === null) {
                        $keys[] = '';
                        $rawKinds[] = 'null';
                    } else {
                        $str = (string) $raw;
                        $keys[] = $str;
                        $rawKinds[] = $str === '' ? 'empty' : 'value';
                    }
                }

                $colTuples[] = $keys;
                $colRawKinds[] = $rawKinds;
            }
        }

        // Query 2: Distinct row tuples (bounded by maxRows + 1), also accumulating matched_rows.
        $truncatedRows = false;
        $rowTuples = [];
        $rowRawKinds = [];
        $matchedRows = 0;

        if ($rowDims !== []) {
            $rowSelects = [];
            $rowGroup = [];
            $rowOrder = [];

            foreach ($rowDims as $idx => $dim) {
                $alias = "tabula_pr_{$idx}";
                $expr = $rowExprs[$idx];
                $rowSelects[] = "({$expr}) AS {$grammar->wrap($alias)}";
                $rowGroup[] = "({$expr})";
                $rowOrder[] = "{$grammar->wrap($alias)} ".strtoupper($dim->getDirection());
            }

            $rowSelects[] = "COUNT(*) AS {$grammar->wrap('tabula_p_cnt')}";
            $rowRows = (clone $base)
                ->selectRaw(implode(', ', $rowSelects))
                ->groupByRaw(implode(', ', $rowGroup))
                ->orderByRaw(implode(', ', $rowOrder))
                ->limit($maxRows + 1)
                ->get();

            if ($rowRows->count() > $maxRows) {
                $truncatedRows = true;
                $rowRows = $rowRows->take($maxRows);
            }

            foreach ($rowRows as $rRow) {
                $keys = [];
                $rawKinds = [];

                foreach (array_keys($rowDims) as $idx) {
                    $raw = $rRow->{"tabula_pr_{$idx}"} ?? null;

                    if ($raw === null) {
                        $keys[] = '';
                        $rawKinds[] = 'null';
                    } else {
                        $str = (string) $raw;
                        $keys[] = $str;
                        $rawKinds[] = $str === '' ? 'empty' : 'value';
                    }
                }

                $rowTuples[] = $keys;
                $rowRawKinds[] = $rawKinds;
                $matchedRows += (int) ($rRow->tabula_p_cnt ?? 0);
            }
        }

        $truncatedCells = false;
        $this->enforceMaxCells($rowTuples, $colTuples, $maxCells, $truncatedCells);
        $rowRawKinds = array_slice($rowRawKinds, 0, count($rowTuples));
        $colRawKinds = array_slice($colRawKinds, 0, count($colTuples));

        if (($rowDims !== [] && $rowTuples === []) || ($colDims !== [] && $colTuples === [])) {
            return $this->emptyPayload(
                $config,
                matchedRows: $matchedRows,
                truncatedRows: $truncatedRows,
                truncatedColumns: $truncatedCols,
                truncatedCells: $truncatedCells,
            );
        }

        $retainedRowSet = [];

        foreach ($rowTuples as $tuple) {
            $retainedRowSet[GroupSummaryResolver::encodePath($tuple)] = true;
        }

        $retainedColSet = [];

        foreach ($colTuples as $tuple) {
            $retainedColSet[GroupSummaryResolver::encodePath($tuple)] = true;
        }

        // Check whether any active measure requires chunked PHP fallback or per-currency grouping.
        $needsChunked = false;
        $sharedCurrencyCol = null;
        $needsCurrencyGroup = false;
        $measurePlans = [];

        foreach ($measures as $mIdx => $measure) {
            $plan = $this->buildMeasurePlan($measure, $fxContext);
            $measurePlans[$mIdx] = $plan;

            if ($plan['needs_chunked']) {
                $needsChunked = true;
            }

            if ($plan['needs_currency_group']) {
                $needsCurrencyGroup = true;

                if ($sharedCurrencyCol === null) {
                    $sharedCurrencyCol = $plan['currency_column'];
                } elseif ($sharedCurrencyCol !== $plan['currency_column']) {
                    // Distinct currency columns across measures are handled accurately via streaming PHP pass.
                    $needsChunked = true;
                }
            }
        }

        $cellMap = [];
        $cellRowCounts = [];

        // Query 3: Single bounded cell aggregation query (or single streaming fallback when >100 dated FX pairs).
        if ($needsChunked) {
            $computed = $this->aggregateBuilderChunked(
                $query,
                $rowExprs,
                $colExprs,
                $measures,
                $measurePlans,
                $retainedRowSet,
                $retainedColSet,
                $rowDims === [],
                $colDims === [],
                $fxContext,
                $matchedRows,
            );
            $cellMap = $computed['cells'];
            $cellRowCounts = $computed['counts'];
            $matchedRows = $computed['matched_rows'];
        } else {
            $cellQuery = clone $base;
            $selects = [];
            $groupParts = [];
            $bindings = [];

            foreach ($rowExprs as $idx => $expr) {
                $alias = "tabula_pr_{$idx}";
                $selects[] = "({$expr}) AS {$grammar->wrap($alias)}";
                $groupParts[] = "({$expr})";
            }

            foreach ($colExprs as $idx => $expr) {
                $alias = "tabula_pc_{$idx}";
                $selects[] = "({$expr}) AS {$grammar->wrap($alias)}";
                $groupParts[] = "({$expr})";
            }

            $needsDatedCurrencyGroup = $needsCurrencyGroup
                && $sharedCurrencyCol !== null
                && $fxContext !== null
                && $fxContext->active
                && $fxContext->rateMode === FxRateMode::TransactionDate
                && $fxContext->dateColumn !== null
                && trim($fxContext->dateColumn) !== '';

            if ($needsCurrencyGroup && $sharedCurrencyCol !== null) {
                $normCurrSql = FxSqlCompiler::normalizedCurrencyExpression($query, $sharedCurrencyCol);
                $selects[] = "{$normCurrSql} AS {$grammar->wrap('tabula_p_curr')}";
                $groupParts[] = $normCurrSql;

                if ($needsDatedCurrencyGroup) {
                    $daySql = FxSqlCompiler::dateDayExpression($query, (string) $fxContext->dateColumn);
                    $selects[] = "{$daySql} AS {$grammar->wrap('tabula_p_date')}";
                    $groupParts[] = $daySql;
                }
            }

            $selects[] = "COUNT(*) AS {$grammar->wrap('tabula_p_cnt')}";

            // Apply single-axis IN filter per retained dimension value when safe to bound scanned groups.
            $allRowsFiltered = $this->applyRetainedDimensionFilters($cellQuery, $rowExprs, $rowTuples, $rowRawKinds);
            $allColsFiltered = $this->applyRetainedDimensionFilters($cellQuery, $colExprs, $colTuples, $colRawKinds);

            $measureSelectMeta = [];

            foreach ($measures as $mIdx => $measure) {
                $plan = $measurePlans[$mIdx];
                $agg = $measure->getAggregate();
                $isCount = $agg === Aggregate::Count;
                $targetCompiled = $this->resolveMeasureTargetSql($query, $measure, $isCount);

                if (! $isCount && $plan['apply_fx_sql'] && $fxContext !== null) {
                    $targetCompiled = FxSqlCompiler::compileConvertedExpression(
                        $query,
                        $targetCompiled,
                        $plan['currency_column'],
                        $fxContext,
                        $measure->isInCents(),
                        $fxContext->dateColumn,
                        $plan['fixed_currency'],
                    );
                }

                if ($agg === Aggregate::Avg) {
                    $sumAlias = "tabula_pm_{$mIdx}_sum";
                    $cntAlias = "tabula_pm_{$mIdx}_cnt";
                    $selects[] = "SUM({$targetCompiled->sql}) AS {$grammar->wrap($sumAlias)}";
                    $selects[] = "COUNT({$targetCompiled->sql}) AS {$grammar->wrap($cntAlias)}";
                    array_push($bindings, ...$targetCompiled->bindings, ...$targetCompiled->bindings);
                    $measureSelectMeta[$mIdx] = ['sum_alias' => $sumAlias, 'cnt_alias' => $cntAlias, 'plan' => $plan];
                } else {
                    $alias = "tabula_pm_{$mIdx}";
                    $sqlFn = $agg->sqlFunction();
                    $selects[] = "{$sqlFn}({$targetCompiled->sql}) AS {$grammar->wrap($alias)}";
                    array_push($bindings, ...$targetCompiled->bindings);
                    $measureSelectMeta[$mIdx] = ['alias' => $alias, 'plan' => $plan];
                }
            }

            $cellQuery->selectRaw(implode(', ', $selects), $bindings);

            if ($groupParts !== []) {
                $cellQuery->groupByRaw(implode(', ', $groupParts));
            }

            $retainedCellCount = max(1, count($rowTuples)) * max(1, count($colTuples));
            $hardMaxCells = ContainerConfig::int('tabula.pivot.hard_max_cells', 25000, 1);
            $maxCellRows = max($retainedCellCount, $hardMaxCells * 4);

            if (! $needsCurrencyGroup && $allRowsFiltered && $allColsFiltered && count($rowDims) <= 1 && count($colDims) <= 1) {
                $cellRowLimit = $retainedCellCount;
            } else {
                $currencyFactor = 1;

                if ($needsCurrencyGroup) {
                    $currencyFactor = max(1, $fxContext !== null && $fxContext->active
                        ? $fxContext->maxDistinctCurrencies
                        : ContainerConfig::int('tabula.fx.max_distinct_currencies', 200, 1));

                    if ($needsDatedCurrencyGroup && $fxContext !== null) {
                        $currencyFactor *= max(1, count($fxContext->datedMultipliers()));
                    }
                }

                $cellRowLimit = min(max($retainedCellCount * max(4, $currencyFactor), $retainedCellCount), $maxCellRows);
            }

            $cellQuery->limit($cellRowLimit + 1);
            $cellRowsSeen = 0;
            $computedMatchedFromCells = 0;

            foreach ($cellQuery->cursor() as $row) {
                $cellRowsSeen++;

                if ($cellRowsSeen > $cellRowLimit) {
                    $truncatedCells = true;

                    break;
                }

                $rKeys = [];

                foreach (array_keys($rowExprs) as $idx) {
                    $raw = $row->{"tabula_pr_{$idx}"} ?? null;
                    $rKeys[] = $raw === null ? '' : (string) $raw;
                }

                $cKeys = [];

                foreach (array_keys($colExprs) as $idx) {
                    $raw = $row->{"tabula_pc_{$idx}"} ?? null;
                    $cKeys[] = $raw === null ? '' : (string) $raw;
                }

                $rPath = $rowDims === [] ? self::SYNTHETIC_ALL_ROW : GroupSummaryResolver::encodePath($rKeys);
                $cPath = $colDims === [] ? self::SYNTHETIC_TOTAL_COL : GroupSummaryResolver::encodePath($cKeys);

                if ($rowDims !== [] && ! isset($retainedRowSet[$rPath])) {
                    continue;
                }

                if ($colDims !== [] && ! isset($retainedColSet[$cPath])) {
                    continue;
                }

                $cnt = (int) ($row->tabula_p_cnt ?? 0);
                $computedMatchedFromCells += $cnt;
                $cellRowCounts[$rPath][$cPath] = ($cellRowCounts[$rPath][$cPath] ?? 0) + $cnt;

                $rawRowCurr = $needsCurrencyGroup && is_string($row->tabula_p_curr ?? null)
                    ? FxRateKey::normalizeCurrency($row->tabula_p_curr)
                    : '';
                $rawRowDate = $needsDatedCurrencyGroup && is_string($row->tabula_p_date ?? null) && trim($row->tabula_p_date) !== ''
                    ? trim($row->tabula_p_date)
                    : null;

                foreach ($measures as $mIdx => $measure) {
                    $mKey = $measure->getKey();
                    $meta = $measureSelectMeta[$mIdx];
                    $plan = $meta['plan'];
                    $agg = $measure->getAggregate();

                    if ($agg === Aggregate::Avg) {
                        $sumRaw = $row->{$meta['sum_alias']} ?? null;
                        $cntRaw = (int) ($row->{$meta['cnt_alias']} ?? 0);
                        $sumVal = is_numeric($sumRaw) ? (float) $sumRaw : null;

                        if ($plan['needs_currency_group']) {
                            $targetCurr = $this->resolveOutputCurrencyForNativeOrKeepNative($rawRowCurr, $plan, $fxContext, $rawRowDate);
                            $this->accumulateBucket($cellMap, $rPath, $cPath, $mKey, $agg, $sumVal, $cntRaw, $targetCurr, $plan, $fxContext, $rawRowCurr, $measure->isInCents(), $measure->getDecimals(), $rawRowDate);
                        } else {
                            $this->accumulateScalarAvg($cellMap, $rPath, $cPath, $mKey, $sumVal, $cntRaw);
                        }
                    } else {
                        $rawVal = $row->{$meta['alias']} ?? null;
                        $val = $rawVal === null ? null : (is_numeric($rawVal) ? (float) $rawVal : null);

                        if ($plan['needs_currency_group']) {
                            $targetCurr = $this->resolveOutputCurrencyForNativeOrKeepNative($rawRowCurr, $plan, $fxContext, $rawRowDate);
                            $this->accumulateBucket($cellMap, $rPath, $cPath, $mKey, $agg, $val, $cnt, $targetCurr, $plan, $fxContext, $rawRowCurr, $measure->isInCents(), $measure->getDecimals(), $rawRowDate);
                        } else {
                            $this->accumulateScalar($cellMap, $rPath, $cPath, $mKey, $agg, $val, $cnt);
                        }
                    }
                }
            }

            if ($rowDims === []) {
                $matchedRows = $computedMatchedFromCells;
            }
        }

        $rowTuples = $this->deduplicateTuples($rowTuples);
        $colTuples = $this->deduplicateTuples($colTuples);

        return $this->assemblePayload(
            config: $config,
            rowTuples: $rowTuples,
            colTuples: $colTuples,
            cellMap: $cellMap,
            cellRowCounts: $cellRowCounts,
            measurePlans: $measurePlans,
            fxContext: $fxContext,
            matchedRows: $matchedRows,
            truncatedRows: $truncatedRows,
            truncatedColumns: $truncatedCols,
            truncatedCells: $truncatedCells,
        );
    }

    /**
     * @param  Collection<int, mixed>  $rows
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function resolveFromCollectionInternal(
        Collection $rows,
        TableQueryContext $context,
        array $config,
        ?FxExecutionContext $fxContext,
    ): array {
        /** @var list<PivotDimension> $rowDims */
        $rowDims = $config['row_dims'];
        /** @var list<PivotDimension> $colDims */
        $colDims = $config['col_dims'];
        /** @var list<PivotMeasure> $measures */
        $measures = $config['measures'];
        $maxRows = (int) $config['max_rows'];
        $maxCols = (int) $config['max_columns'];
        $maxCells = (int) $config['max_cells'];
        $tz = $context->state->timezone !== '' ? $context->state->timezone : 'UTC';

        $matchedRows = $rows->count();
        $rowTupleMap = [];
        $colTupleMap = [];
        $preparedRows = [];

        foreach ($rows as $row) {
            $rKeys = [];

            foreach ($rowDims as $dim) {
                $rKeys[] = $this->extractDimensionKeyFromRow($row, $dim, $tz);
            }

            $cKeys = [];

            foreach ($colDims as $dim) {
                $cKeys[] = $this->extractDimensionKeyFromRow($row, $dim, $tz);
            }

            $rPath = $rowDims === [] ? self::SYNTHETIC_ALL_ROW : GroupSummaryResolver::encodePath($rKeys);
            $cPath = $colDims === [] ? self::SYNTHETIC_TOTAL_COL : GroupSummaryResolver::encodePath($cKeys);

            if ($rowDims !== [] && ! isset($rowTupleMap[$rPath])) {
                $rowTupleMap[$rPath] = $rKeys;
            }

            if ($colDims !== [] && ! isset($colTupleMap[$cPath])) {
                $colTupleMap[$cPath] = $cKeys;
            }

            $preparedRows[] = [$rPath, $cPath, $row];
        }

        $rowTuples = array_values($rowTupleMap);
        $colTuples = array_values($colTupleMap);

        $this->sortTuplesByDimensions($rowTuples, $rowDims);
        $this->sortTuplesByDimensions($colTuples, $colDims);

        $truncatedCols = false;

        if ($colDims !== [] && count($colTuples) > $maxCols) {
            $truncatedCols = true;
            $colTuples = array_slice($colTuples, 0, $maxCols);
        }

        $truncatedRows = false;

        if ($rowDims !== [] && count($rowTuples) > $maxRows) {
            $truncatedRows = true;
            $rowTuples = array_slice($rowTuples, 0, $maxRows);
        }

        $truncatedCells = false;
        $this->enforceMaxCells($rowTuples, $colTuples, $maxCells, $truncatedCells);

        if (($rowDims !== [] && $rowTuples === []) || ($colDims !== [] && $colTuples === [])) {
            return $this->emptyPayload(
                $config,
                matchedRows: $matchedRows,
                truncatedRows: $truncatedRows,
                truncatedColumns: $truncatedCols,
                truncatedCells: $truncatedCells,
            );
        }

        $retainedRowSet = [];

        foreach ($rowTuples as $tuple) {
            $retainedRowSet[GroupSummaryResolver::encodePath($tuple)] = true;
        }

        $retainedColSet = [];

        foreach ($colTuples as $tuple) {
            $retainedColSet[GroupSummaryResolver::encodePath($tuple)] = true;
        }

        $measurePlans = [];

        foreach ($measures as $mIdx => $measure) {
            $measurePlans[$mIdx] = $this->buildMeasurePlan($measure, $fxContext);
        }

        $cellMap = [];
        $cellRowCounts = [];

        foreach ($preparedRows as [$rPath, $cPath, $row]) {
            if ($rowDims !== [] && ! isset($retainedRowSet[$rPath])) {
                continue;
            }

            if ($colDims !== [] && ! isset($retainedColSet[$cPath])) {
                continue;
            }

            $cellRowCounts[$rPath][$cPath] = ($cellRowCounts[$rPath][$cPath] ?? 0) + 1;

            foreach ($measures as $mIdx => $measure) {
                $plan = $measurePlans[$mIdx];
                $this->accumulateRowMeasure($cellMap, $rPath, $cPath, $measure, $plan, $row, $fxContext);
            }
        }

        return $this->assemblePayload(
            config: $config,
            rowTuples: $rowTuples,
            colTuples: $colTuples,
            cellMap: $cellMap,
            cellRowCounts: $cellRowCounts,
            measurePlans: $measurePlans,
            fxContext: $fxContext,
            matchedRows: $matchedRows,
            truncatedRows: $truncatedRows,
            truncatedColumns: $truncatedCols,
            truncatedCells: $truncatedCells,
        );
    }

    /**
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     * @param  list<string>  $rowExprs
     * @param  list<string>  $colExprs
     * @param  list<PivotMeasure>  $measures
     * @param  array<int, array<string, mixed>>  $measurePlans
     * @param  array<string, true>  $retainedRowSet
     * @param  array<string, true>  $retainedColSet
     * @return array{cells: array<string, array<string, array<string, array<string, mixed>>>>, counts: array<string, array<string, int>>, matched_rows: int}
     */
    private function aggregateBuilderChunked(
        EloquentBuilder|QueryBuilder $query,
        array $rowExprs,
        array $colExprs,
        array $measures,
        array $measurePlans,
        array $retainedRowSet,
        array $retainedColSet,
        bool $allRowsSynthetic,
        bool $allColsSynthetic,
        ?FxExecutionContext $fxContext,
        int $initialMatchedRows,
    ): array {
        $base = SqlQueryHelpers::stripOrderingAndSelects($query);
        $grammar = $base->getGrammar();
        $selects = [];
        $bindings = [];

        foreach ($rowExprs as $idx => $expr) {
            $selects[] = "({$expr}) AS {$grammar->wrap("tabula_pr_{$idx}")}";
        }

        foreach ($colExprs as $idx => $expr) {
            $selects[] = "({$expr}) AS {$grammar->wrap("tabula_pc_{$idx}")}";
        }

        foreach ($measures as $mIdx => $measure) {
            $agg = $measure->getAggregate();
            $target = $this->resolveMeasureTargetSql($query, $measure, $agg === Aggregate::Count);
            $selects[] = $agg === Aggregate::Count && $measure->getColumn() === null
                ? "1 AS {$grammar->wrap("tabula_pm_{$mIdx}")}"
                : "({$target->sql}) AS {$grammar->wrap("tabula_pm_{$mIdx}")}";

            if (! ($agg === Aggregate::Count && $measure->getColumn() === null)) {
                array_push($bindings, ...$target->bindings);
            }

            $currCol = $measurePlans[$mIdx]['currency_column'];

            if ($currCol !== null) {
                $currExpr = FxSqlCompiler::wrapCurrencyColumn($query, $currCol);
                $selects[] = "{$currExpr} AS {$grammar->wrap("tabula_pmc_{$mIdx}")}";
            }
        }

        if ($fxContext !== null && $fxContext->dateColumn !== null && trim($fxContext->dateColumn) !== '') {
            $dayExpr = FxSqlCompiler::dateDayExpression($query, $fxContext->dateColumn);
            $selects[] = "{$dayExpr} AS {$grammar->wrap('tabula_pfx_date')}";
        }

        /** @var LazyCollection<int, object> $cursor */
        $cursor = (clone $base)->selectRaw(implode(', ', $selects), $bindings)->cursor();
        $cells = [];
        $counts = [];
        $processed = 0;

        foreach ($cursor as $row) {
            $processed++;

            if ($fxContext !== null) {
                FxSqlCompiler::assertRowLimit($processed, $fxContext);
            }

            $rKeys = [];

            foreach (array_keys($rowExprs) as $idx) {
                $raw = $row->{"tabula_pr_{$idx}"} ?? null;
                $rKeys[] = $raw === null ? '' : (string) $raw;
            }

            $cKeys = [];

            foreach (array_keys($colExprs) as $idx) {
                $raw = $row->{"tabula_pc_{$idx}"} ?? null;
                $cKeys[] = $raw === null ? '' : (string) $raw;
            }

            $rPath = $allRowsSynthetic ? self::SYNTHETIC_ALL_ROW : GroupSummaryResolver::encodePath($rKeys);
            $cPath = $allColsSynthetic ? self::SYNTHETIC_TOTAL_COL : GroupSummaryResolver::encodePath($cKeys);

            if (! $allRowsSynthetic && ! isset($retainedRowSet[$rPath])) {
                continue;
            }

            if (! $allColsSynthetic && ! isset($retainedColSet[$cPath])) {
                continue;
            }

            $counts[$rPath][$cPath] = ($counts[$rPath][$cPath] ?? 0) + 1;
            $date = isset($row->tabula_pfx_date) && is_string($row->tabula_pfx_date) && trim($row->tabula_pfx_date) !== ''
                ? trim($row->tabula_pfx_date)
                : null;

            foreach ($measures as $mIdx => $measure) {
                $plan = $measurePlans[$mIdx];
                $rawVal = $row->{"tabula_pm_{$mIdx}"} ?? null;
                $rawCurr = $plan['currency_column'] !== null && isset($row->{"tabula_pmc_{$mIdx}"}) && is_string($row->{"tabula_pmc_{$mIdx}"})
                    ? FxRateKey::normalizeCurrency($row->{"tabula_pmc_{$mIdx}"})
                    : (string) ($plan['fixed_currency'] ?? '');

                $this->accumulateSingleMeasureValue($cells, $rPath, $cPath, $measure, $plan, $rawVal, $rawCurr, $date, $fxContext);
            }
        }

        return [
            'cells' => $cells,
            'counts' => $counts,
            'matched_rows' => $allRowsSynthetic ? $processed : $initialMatchedRows,
        ];
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  list<list<string>>  $rowTuples
     * @param  list<list<string>>  $colTuples
     * @param  array<string, array<string, array<string, array<string, mixed>>>>  $cellMap
     * @param  array<string, array<string, int>>  $cellRowCounts
     * @param  array<int, array<string, mixed>>  $measurePlans
     * @return array<string, mixed>
     */
    private function assemblePayload(
        array $config,
        array $rowTuples,
        array $colTuples,
        array $cellMap,
        array $cellRowCounts,
        array $measurePlans,
        ?FxExecutionContext $fxContext,
        int $matchedRows,
        bool $truncatedRows,
        bool $truncatedColumns,
        bool $truncatedCells,
    ): array {
        /** @var list<PivotDimension> $rowDims */
        $rowDims = $config['row_dims'];
        /** @var list<PivotDimension> $colDims */
        $colDims = $config['col_dims'];
        /** @var list<PivotMeasure> $measures */
        $measures = $config['measures'];
        /** @var PivotCalculation $calculation */
        $calculation = $config['calculation'];
        $showRowTotals = (bool) $config['show_row_totals'];
        $showColTotals = (bool) $config['show_col_totals'];
        $showGrandTotal = (bool) $config['show_grand_total'];

        $measuresByKey = [];
        $plansByKey = [];

        foreach ($measures as $mIdx => $measure) {
            $measuresByKey[$measure->getKey()] = $measure;
            $plansByKey[$measure->getKey()] = $measurePlans[$mIdx];
        }

        // Build column header tree and ordered leaf columns.
        if ($colDims === []) {
            $columnHeaders = [];
            $leafColumns = [[
                'path' => self::SYNTHETIC_TOTAL_COL,
                'path_keys' => [],
                'label' => 'Total',
            ]];
        } else {
            $colTree = $this->buildColumnHeaderTree($colDims, $colTuples, 0, []);
            $columnHeaders = $colTree['nodes'];
            $leafColumns = $colTree['leaves'];
        }

        // Precompute raw accumulators for column totals and grand total across all retained row tuples.
        $effectiveRowTuples = $rowDims === [] ? [[]] : $rowTuples;
        $rowPaths = [];
        $colTotalAcc = [];
        $grandTotalAcc = [];

        foreach ($effectiveRowTuples as $rIdx => $rTuple) {
            $rPath = $rowDims === [] ? self::SYNTHETIC_ALL_ROW : GroupSummaryResolver::encodePath($rTuple);
            $rowPaths[$rIdx] = $rPath;

            foreach ($leafColumns as $leaf) {
                $cPath = $leaf['path'];

                foreach ($measures as $measure) {
                    $mKey = $measure->getKey();
                    $cellAcc = $cellMap[$rPath][$cPath][$mKey] ?? null;

                    if ($cellAcc === null) {
                        continue;
                    }

                    $colTotalAcc[$cPath][$mKey] = $this->mergeAccumulators($colTotalAcc[$cPath][$mKey] ?? null, $cellAcc, $measure->getAggregate());
                    $grandTotalAcc[$mKey] = $this->mergeAccumulators($grandTotalAcc[$mKey] ?? null, $cellAcc, $measure->getAggregate());
                }
            }
        }

        $grandTotalsFinal = [];

        foreach ($measures as $measure) {
            $mKey = $measure->getKey();
            $grandTotalsFinal[$mKey] = $this->finalizeAccumulator($grandTotalAcc[$mKey] ?? null, $measure, $plansByKey[$mKey], $fxContext);
        }

        $colTotalsFinal = [];

        foreach ($leafColumns as $leaf) {
            $cPath = $leaf['path'];

            foreach ($measures as $measure) {
                $mKey = $measure->getKey();
                $colTotalsFinal[$cPath][$mKey] = $this->finalizeAccumulator($colTotalAcc[$cPath][$mKey] ?? null, $measure, $plansByKey[$mKey], $fxContext);
            }
        }

        // Build row tree (or synthetic single '__all__' row when active_rows === []).
        if ($rowDims === []) {
            $rowAccByCol = [];
            $rowTotalAcc = [];
            $rowCount = 0;

            foreach ($leafColumns as $leaf) {
                $cPath = $leaf['path'];
                $rowCount += $cellRowCounts[self::SYNTHETIC_ALL_ROW][$cPath] ?? 0;

                foreach ($measures as $measure) {
                    $mKey = $measure->getKey();
                    $acc = $cellMap[self::SYNTHETIC_ALL_ROW][$cPath][$mKey] ?? null;
                    $rowAccByCol[$cPath][$mKey] = $acc;

                    if ($acc !== null) {
                        $rowTotalAcc[$mKey] = $this->mergeAccumulators($rowTotalAcc[$mKey] ?? null, $acc, $measure->getAggregate());
                    }
                }
            }

            $cellsPayload = [];
            $rowTotalsPayload = [];

            foreach ($measures as $measure) {
                $mKey = $measure->getKey();
                $rowTotalsPayload[$mKey] = $this->finalizeAccumulator($rowTotalAcc[$mKey] ?? null, $measure, $plansByKey[$mKey], $fxContext);
            }

            foreach ($leafColumns as $leaf) {
                $cPath = $leaf['path'];

                foreach ($measures as $measure) {
                    $mKey = $measure->getKey();
                    $rawCell = $this->finalizeAccumulator($rowAccByCol[$cPath][$mKey] ?? null, $measure, $plansByKey[$mKey], $fxContext);
                    $cellCnt = $cellRowCounts[self::SYNTHETIC_ALL_ROW][$cPath] ?? 0;
                    $cellsPayload[$cPath][$mKey] = $this->formatCellValue(
                        raw: $rawCell,
                        rowTotal: $rowTotalsPayload[$mKey] ?? null,
                        colTotal: $colTotalsFinal[$cPath][$mKey] ?? null,
                        grandTotal: $grandTotalsFinal[$mKey] ?? null,
                        calc: $calculation,
                        count: $cellCnt,
                    );
                }
            }

            $totalsFormatted = [];

            if ($showRowTotals) {
                foreach ($measures as $measure) {
                    $mKey = $measure->getKey();
                    $totalsFormatted[$mKey] = $this->formatCellValue(
                        raw: $rowTotalsPayload[$mKey] ?? null,
                        rowTotal: $rowTotalsPayload[$mKey] ?? null,
                        colTotal: $grandTotalsFinal[$mKey] ?? null,
                        grandTotal: $grandTotalsFinal[$mKey] ?? null,
                        calc: $calculation,
                        count: $rowCount,
                    );
                }
            }

            $rowNode = [
                'key' => self::SYNTHETIC_ALL_ROW,
                'path' => self::SYNTHETIC_ALL_ROW,
                'path_keys' => [],
                'label' => 'Total',
                'depth' => 0,
                'dimension_key' => '',
                'row_count' => $rowCount,
                'cells' => $cellsPayload,
            ];

            if ($showRowTotals) {
                $rowNode['totals'] = $totalsFormatted;
            }

            $rowNodes = [$rowNode];
        } else {
            $rowNodes = $this->buildRowTree(
                rowDims: $rowDims,
                rowTuples: $rowTuples,
                depth: 0,
                parentPathKeys: [],
                leafColumns: $leafColumns,
                measures: $measures,
                plansByKey: $plansByKey,
                cellMap: $cellMap,
                cellRowCounts: $cellRowCounts,
                colTotalsFinal: $colTotalsFinal,
                grandTotalsFinal: $grandTotalsFinal,
                calculation: $calculation,
                showRowTotals: $showRowTotals,
                fxContext: $fxContext,
                rowPaths: $rowPaths,
            );

            if ($config['sort_by'] !== null) {
                $this->sortRowNodes($rowNodes, (string) $config['sort_by'], $config['sort_dir']);
            }
        }

        $payload = [
            'active_rows' => $config['active_rows'],
            'active_cols' => $config['active_cols'],
            'active_measures' => $config['active_measures'],
            'calculation' => $calculation->value,
            'sort_by' => $config['sort_by'],
            'sort_dir' => $config['sort_dir'],
            'measures' => $config['measure_schemas'],
            'column_headers' => $columnHeaders,
            'leaf_columns' => $leafColumns,
            'rows' => $rowNodes,
            'matched_rows' => $matchedRows,
            'truncated_rows' => $truncatedRows,
            'truncated_columns' => $truncatedColumns,
            'truncated_cells' => $truncatedCells,
        ];

        if ($showColTotals) {
            $formattedColTotals = [];

            foreach ($leafColumns as $leaf) {
                $cPath = $leaf['path'];

                foreach ($measures as $measure) {
                    $mKey = $measure->getKey();
                    $formattedColTotals[$cPath][$mKey] = $this->formatCellValue(
                        raw: $colTotalsFinal[$cPath][$mKey] ?? null,
                        rowTotal: $grandTotalsFinal[$mKey] ?? null,
                        colTotal: $colTotalsFinal[$cPath][$mKey] ?? null,
                        grandTotal: $grandTotalsFinal[$mKey] ?? null,
                        calc: $calculation,
                    );
                }
            }

            $payload['column_totals'] = $formattedColTotals;
        }

        if ($showGrandTotal) {
            $formattedGrand = [];

            foreach ($measures as $measure) {
                $mKey = $measure->getKey();
                $formattedGrand[$mKey] = $this->formatCellValue(
                    raw: $grandTotalsFinal[$mKey] ?? null,
                    rowTotal: $grandTotalsFinal[$mKey] ?? null,
                    colTotal: $grandTotalsFinal[$mKey] ?? null,
                    grandTotal: $grandTotalsFinal[$mKey] ?? null,
                    calc: $calculation,
                    count: $matchedRows,
                );
            }

            $payload['grand_total'] = $formattedGrand;
        }

        return $payload;
    }

    /**
     * @param  list<PivotDimension>  $colDims
     * @param  list<list<string>>  $colTuples
     * @param  list<string>  $parentPathKeys
     * @return array{nodes: list<array<string, mixed>>, leaves: list<array{path: string, path_keys: list<string>, label: string}>}
     */
    private function buildColumnHeaderTree(
        array $colDims,
        array $colTuples,
        int $depth,
        array $parentPathKeys,
    ): array {
        $dim = $colDims[$depth];
        $isLeaf = $depth === count($colDims) - 1;
        $buckets = [];

        foreach ($colTuples as $tuple) {
            $buckets[$tuple[$depth] ?? ''][] = $tuple;
        }

        $nodes = [];
        $leaves = [];

        foreach ($buckets as $segKey => $bucketTuples) {
            $strKey = (string) $segKey;
            $pathKeys = [...$parentPathKeys, $strKey];
            $path = GroupSummaryResolver::encodePath($pathKeys);
            $label = $dim->formatValueLabel($strKey === '' ? null : $strKey);

            if ($isLeaf) {
                $nodes[] = [
                    'key' => $strKey,
                    'path' => $path,
                    'path_keys' => $pathKeys,
                    'label' => $label,
                    'depth' => $depth,
                    'dimension_key' => $dim->getKey(),
                    'col_span' => 1,
                ];
                $leaves[] = [
                    'path' => $path,
                    'path_keys' => $pathKeys,
                    'label' => $label,
                ];

                continue;
            }

            $child = $this->buildColumnHeaderTree($colDims, $bucketTuples, $depth + 1, $pathKeys);
            $nodes[] = [
                'key' => $strKey,
                'path' => $path,
                'path_keys' => $pathKeys,
                'label' => $label,
                'depth' => $depth,
                'dimension_key' => $dim->getKey(),
                'col_span' => max(1, count($child['leaves'])),
                'children' => $child['nodes'],
            ];
            array_push($leaves, ...$child['leaves']);
        }

        return ['nodes' => $nodes, 'leaves' => $leaves];
    }

    /**
     * @param  list<PivotDimension>  $rowDims
     * @param  array<int, list<string>>  $rowTuples
     * @param  list<string>  $parentPathKeys
     * @param  list<array{path: string, path_keys: list<string>, label: string}>  $leafColumns
     * @param  list<PivotMeasure>  $measures
     * @param  array<string, array<string, mixed>>  $plansByKey
     * @param  array<string, array<string, array<string, array<string, mixed>>>>  $cellMap
     * @param  array<string, array<string, int>>  $cellRowCounts
     * @param  array<string, array<string, int|float|array<string, int|float>|null>>  $colTotalsFinal
     * @param  array<string, int|float|array<string, int|float>|null>  $grandTotalsFinal
     * @param  array<int, string>  $rowPaths
     * @return list<array<string, mixed>>
     */
    private function buildRowTree(
        array $rowDims,
        array $rowTuples,
        int $depth,
        array $parentPathKeys,
        array $leafColumns,
        array $measures,
        array $plansByKey,
        array $cellMap,
        array $cellRowCounts,
        array $colTotalsFinal,
        array $grandTotalsFinal,
        PivotCalculation $calculation,
        bool $showRowTotals,
        ?FxExecutionContext $fxContext,
        array $rowPaths = [],
    ): array {
        $dim = $rowDims[$depth];
        $isLeaf = $depth === count($rowDims) - 1;
        $buckets = [];

        foreach ($rowTuples as $idx => $tuple) {
            $buckets[$tuple[$depth] ?? ''][$idx] = $tuple;
        }

        $nodes = [];

        foreach ($buckets as $segKey => $bucketTuples) {
            $strKey = (string) $segKey;
            $pathKeys = [...$parentPathKeys, $strKey];
            $path = GroupSummaryResolver::encodePath($pathKeys);
            $label = $dim->formatValueLabel($strKey === '' ? null : $strKey);

            $nodeAccByCol = [];
            $nodeRowTotalAcc = [];
            $nodeCellCount = [];
            $nodeCount = 0;

            foreach ($bucketTuples as $tupleIdx => $tuple) {
                $leafRowPath = $rowPaths[$tupleIdx] ?? GroupSummaryResolver::encodePath($tuple);

                foreach ($leafColumns as $leaf) {
                    $cPath = $leaf['path'];
                    $cnt = $cellRowCounts[$leafRowPath][$cPath] ?? 0;
                    $nodeCount += $cnt;
                    $nodeCellCount[$cPath] = ($nodeCellCount[$cPath] ?? 0) + $cnt;

                    foreach ($measures as $measure) {
                        $mKey = $measure->getKey();
                        $acc = $cellMap[$leafRowPath][$cPath][$mKey] ?? null;

                        if ($acc === null) {
                            continue;
                        }

                        $nodeAccByCol[$cPath][$mKey] = $this->mergeAccumulators($nodeAccByCol[$cPath][$mKey] ?? null, $acc, $measure->getAggregate());
                        $nodeRowTotalAcc[$mKey] = $this->mergeAccumulators($nodeRowTotalAcc[$mKey] ?? null, $acc, $measure->getAggregate());
                    }
                }
            }

            $nodeTotalsRaw = [];

            foreach ($measures as $measure) {
                $mKey = $measure->getKey();
                $nodeTotalsRaw[$mKey] = $this->finalizeAccumulator($nodeRowTotalAcc[$mKey] ?? null, $measure, $plansByKey[$mKey], $fxContext);
            }

            $cellsPayload = [];

            foreach ($leafColumns as $leaf) {
                $cPath = $leaf['path'];
                $cellCount = $nodeCellCount[$cPath] ?? 0;

                foreach ($measures as $measure) {
                    $mKey = $measure->getKey();
                    $rawCell = $this->finalizeAccumulator($nodeAccByCol[$cPath][$mKey] ?? null, $measure, $plansByKey[$mKey], $fxContext);

                    $cellsPayload[$cPath][$mKey] = $this->formatCellValue(
                        raw: $rawCell,
                        rowTotal: $nodeTotalsRaw[$mKey] ?? null,
                        colTotal: $colTotalsFinal[$cPath][$mKey] ?? null,
                        grandTotal: $grandTotalsFinal[$mKey] ?? null,
                        calc: $calculation,
                        count: $cellCount,
                    );
                }
            }

            $node = [
                'key' => $strKey,
                'path' => $path,
                'path_keys' => $pathKeys,
                'label' => $label,
                'depth' => $depth,
                'dimension_key' => $dim->getKey(),
                'row_count' => $nodeCount,
                'cells' => $cellsPayload,
            ];

            if ($showRowTotals) {
                $formattedTotals = [];

                foreach ($measures as $measure) {
                    $mKey = $measure->getKey();
                    $formattedTotals[$mKey] = $this->formatCellValue(
                        raw: $nodeTotalsRaw[$mKey] ?? null,
                        rowTotal: $nodeTotalsRaw[$mKey] ?? null,
                        colTotal: $grandTotalsFinal[$mKey] ?? null,
                        grandTotal: $grandTotalsFinal[$mKey] ?? null,
                        calc: $calculation,
                        count: $nodeCount,
                    );
                }

                $node['totals'] = $formattedTotals;
            }

            if (! $isLeaf) {
                $node['children'] = $this->buildRowTree(
                    rowDims: $rowDims,
                    rowTuples: $bucketTuples,
                    depth: $depth + 1,
                    parentPathKeys: $pathKeys,
                    leafColumns: $leafColumns,
                    measures: $measures,
                    plansByKey: $plansByKey,
                    cellMap: $cellMap,
                    cellRowCounts: $cellRowCounts,
                    colTotalsFinal: $colTotalsFinal,
                    grandTotalsFinal: $grandTotalsFinal,
                    calculation: $calculation,
                    showRowTotals: $showRowTotals,
                    fxContext: $fxContext,
                    rowPaths: $rowPaths,
                );
            }

            $nodes[] = $node;
        }

        return $nodes;
    }

    /**
     * @param  list<list<string>>  $tuples
     * @return list<list<string>>
     */
    private function deduplicateTuples(array $tuples): array
    {
        $seen = [];
        $unique = [];

        foreach ($tuples as $tuple) {
            $encoded = GroupSummaryResolver::encodePath($tuple);

            if (isset($seen[$encoded])) {
                continue;
            }

            $seen[$encoded] = true;
            $unique[] = $tuple;
        }

        return $unique;
    }

    /**
     * @param  list<array<string, mixed>>  $nodes
     */
    private function sortRowNodes(array &$nodes, string $sortBy, string $sortDir): void
    {
        $isDesc = strtolower($sortDir) === 'desc';

        usort($nodes, static function (array $a, array $b) use ($sortBy, $isDesc): int {
            if ($sortBy === 'label') {
                $cmp = strnatcasecmp((string) $a['label'], (string) $b['label']);

                return $isDesc ? -$cmp : $cmp;
            }

            $valA = null;
            $valB = null;

            if (str_starts_with($sortBy, 'total:')) {
                $mKey = substr($sortBy, 6);
                $rawA = $a['totals'][$mKey]['display_value'] ?? ($a['totals'][$mKey]['value'] ?? null);
                $rawB = $b['totals'][$mKey]['display_value'] ?? ($b['totals'][$mKey]['value'] ?? null);
                $valA = is_int($rawA) || is_float($rawA) ? (float) $rawA : null;
                $valB = is_int($rawB) || is_float($rawB) ? (float) $rawB : null;
            } elseif (str_starts_with($sortBy, 'col:')) {
                $rest = substr($sortBy, 4);
                $lastColon = strrpos($rest, ':');

                if ($lastColon !== false) {
                    $colPath = substr($rest, 0, $lastColon);
                    $mKey = substr($rest, $lastColon + 1);
                    $rawA = $a['cells'][$colPath][$mKey]['display_value'] ?? ($a['cells'][$colPath][$mKey]['value'] ?? null);
                    $rawB = $b['cells'][$colPath][$mKey]['display_value'] ?? ($b['cells'][$colPath][$mKey]['value'] ?? null);
                    $valA = is_int($rawA) || is_float($rawA) ? (float) $rawA : null;
                    $valB = is_int($rawB) || is_float($rawB) ? (float) $rawB : null;
                }
            }

            if ($valA === null && $valB === null) {
                return strnatcasecmp((string) $a['label'], (string) $b['label']);
            }

            if ($valA === null || $valB === null) {
                return $valA === null ? 1 : -1;
            }

            $cmp = $valA <=> $valB;

            if ($cmp === 0) {
                return strnatcasecmp((string) $a['label'], (string) $b['label']);
            }

            return $isDesc ? -$cmp : $cmp;
        });

        foreach ($nodes as &$node) {
            if (isset($node['children']) && is_array($node['children'])) {
                $this->sortRowNodes($node['children'], $sortBy, $sortDir);
            }
        }
    }

    /**
     * @param  int|float|array<string, int|float>|null  $raw
     * @param  int|float|array<string, int|float>|null  $rowTotal
     * @param  int|float|array<string, int|float>|null  $colTotal
     * @param  int|float|array<string, int|float>|null  $grandTotal
     * @return array{value: int|float|array<string, int|float>|null, display_value: int|float|null, count?: int}
     */
    private function formatCellValue(
        int|float|array|null $raw,
        int|float|array|null $rowTotal,
        int|float|array|null $colTotal,
        int|float|array|null $grandTotal,
        PivotCalculation $calc,
        ?int $count = null,
    ): array {
        $display = null;

        if (! is_array($raw) && $raw !== null) {
            if ($calc === PivotCalculation::Value) {
                $display = $raw;
            } else {
                $denom = match ($calc) {
                    PivotCalculation::PercentOfRow => $rowTotal,
                    PivotCalculation::PercentOfColumn => $colTotal,
                    PivotCalculation::PercentOfGrandTotal => $grandTotal,
                    default => null,
                };

                if (! is_array($denom) && $denom !== null && (float) $denom !== 0.0) {
                    $display = round(((float) $raw / (float) $denom) * 100.0, 2);
                }
            }
        }

        $cell = [
            'value' => $raw,
            'display_value' => $display,
        ];

        if ($count !== null) {
            $cell['count'] = $count;
        }

        return $cell;
    }

    /**
     * @return array{
     *     is_money: bool,
     *     currency_column: string|null,
     *     fixed_currency: string|null,
     *     apply_fx_sql: bool,
     *     needs_chunked: bool,
     *     needs_currency_group: bool,
     * }
     */
    private function buildMeasurePlan(PivotMeasure $measure, ?FxExecutionContext $fxContext): array
    {
        $isCount = $measure->getAggregate() === Aggregate::Count;
        $isMoney = ! $isCount && $measure->getFormat() === 'money';
        $fxActive = $fxContext !== null && $fxContext->active;
        $currencyCol = $isMoney ? ($measure->getCurrencyColumn() ?? ($fxActive ? $fxContext->fxColumn : null)) : null;
        $fixedCurrency = ($isMoney && $measure->getCurrencyColumn() === null) ? $measure->getCurrency() : null;

        if (! $isMoney) {
            return [
                'is_money' => false,
                'currency_column' => null,
                'fixed_currency' => null,
                'apply_fx_sql' => false,
                'needs_chunked' => false,
                'needs_currency_group' => false,
            ];
        }

        if ($fxActive) {
            if ($fxContext->fallbackBehavior === FxFallbackBehavior::KeepNative && $fxContext->hasMissingRates() && $currencyCol !== null) {
                return [
                    'is_money' => true,
                    'currency_column' => $currencyCol,
                    'fixed_currency' => $fixedCurrency,
                    'apply_fx_sql' => false,
                    'needs_chunked' => SqlSummaryCompiler::needsChunkedFxFallback($fxContext, $currencyCol, $measure->isInCents()),
                    'needs_currency_group' => true,
                ];
            }

            if ($currencyCol !== null && SqlSummaryCompiler::needsChunkedFxFallback($fxContext, $currencyCol, $measure->isInCents())) {
                return [
                    'is_money' => true,
                    'currency_column' => $currencyCol,
                    'fixed_currency' => $fixedCurrency,
                    'apply_fx_sql' => false,
                    'needs_chunked' => true,
                    'needs_currency_group' => false,
                ];
            }

            return [
                'is_money' => true,
                'currency_column' => $currencyCol,
                'fixed_currency' => $fixedCurrency,
                'apply_fx_sql' => true,
                'needs_chunked' => false,
                'needs_currency_group' => false,
            ];
        }

        return [
            'is_money' => true,
            'currency_column' => $currencyCol,
            'fixed_currency' => $fixedCurrency,
            'apply_fx_sql' => false,
            'needs_chunked' => false,
            'needs_currency_group' => $currencyCol !== null,
        ];
    }

    /**
     * @param  array<string, mixed>  $plan
     */
    private function resolveOutputCurrencyForNativeOrKeepNative(
        string $rawRowCurr,
        array $plan,
        ?FxExecutionContext $fxContext,
        ?string $rawRowDate = null,
    ): string {
        $curr = $rawRowCurr !== '' ? $rawRowCurr : (string) ($plan['fixed_currency'] ?? '');

        if ($curr === '') {
            return 'UNKNOWN';
        }

        if ($fxContext !== null && $fxContext->active && $fxContext->reportingCurrency !== null) {
            $quote = $fxContext->rateMode === FxRateMode::TransactionDate
                ? $fxContext->quoteForDate($curr, $rawRowDate)
                : $fxContext->quoteFor($curr);

            if ($quote !== null) {
                return $fxContext->reportingCurrency;
            }
        }

        return $curr;
    }

    /**
     * @param  array<string, array<string, array<string, array<string, mixed>>>>  $cellMap
     * @param  array<string, mixed>  $plan
     */
    private function accumulateBucket(
        array &$cellMap,
        string $rPath,
        string $cPath,
        string $mKey,
        Aggregate $agg,
        ?float $val,
        int $cnt,
        string $targetCurr,
        array $plan,
        ?FxExecutionContext $fxContext,
        string $rawRowCurr,
        bool $inCents = true,
        ?int $decimals = null,
        ?string $rawRowDate = null,
    ): void {
        if ($val === null) {
            return;
        }

        // In KeepNative SQL path, convert known spot or transaction-date rates into reporting currency.
        if (
            $fxContext !== null
            && $fxContext->active
            && $fxContext->reportingCurrency !== null
            && $targetCurr === $fxContext->reportingCurrency
            && $rawRowCurr !== ''
            && $rawRowCurr !== $fxContext->reportingCurrency
        ) {
            $quote = $fxContext->rateMode === FxRateMode::TransactionDate
                ? $fxContext->quoteForDate($rawRowCurr, $rawRowDate)
                : $fxContext->quoteFor($rawRowCurr);

            if ($quote !== null) {
                $val = (float) $fxContext->converter->convertDecimal((string) $val, $rawRowCurr, $fxContext->reportingCurrency, $quote->rate, $inCents, $decimals);
            }
        }

        $cellMap[$rPath][$cPath][$mKey] ??= ['type' => 'currency_map', 'buckets' => []];
        $b = &$cellMap[$rPath][$cPath][$mKey]['buckets'][$targetCurr];

        if ($b === null) {
            $b = ['sum' => 0.0, 'count' => 0, 'min' => null, 'max' => null];
        }

        $effectiveCnt = $agg === Aggregate::Avg ? $cnt : max(1, $cnt);

        if ($agg === Aggregate::Sum || $agg === Aggregate::Avg) {
            $b['sum'] += $val;
        }

        if ($agg === Aggregate::Avg) {
            $b['count'] += $cnt;
        } else {
            $b['count'] += $effectiveCnt;
        }

        if ($b['min'] === null || $val < $b['min']) {
            $b['min'] = $val;
        }

        if ($b['max'] === null || $val > $b['max']) {
            $b['max'] = $val;
        }
    }

    /**
     * @param  array<string, array<string, array<string, array<string, mixed>>>>  $cellMap
     */
    private function accumulateScalarAvg(array &$cellMap, string $rPath, string $cPath, string $mKey, ?float $sum, int $cnt): void
    {
        if ($cnt <= 0) {
            return;
        }

        $cellMap[$rPath][$cPath][$mKey] ??= ['type' => 'avg', 'sum' => 0.0, 'count' => 0];
        $cellMap[$rPath][$cPath][$mKey]['sum'] += (float) ($sum ?? 0.0);
        $cellMap[$rPath][$cPath][$mKey]['count'] += $cnt;
    }

    /**
     * @param  array<string, array<string, array<string, array<string, mixed>>>>  $cellMap
     */
    private function accumulateScalar(array &$cellMap, string $rPath, string $cPath, string $mKey, Aggregate $agg, ?float $val, int $cnt): void
    {
        if ($agg === Aggregate::Count) {
            $cellMap[$rPath][$cPath][$mKey] ??= ['type' => 'count', 'value' => 0];
            $cellMap[$rPath][$cPath][$mKey]['value'] += (int) ($val ?? 0);

            return;
        }

        if ($val === null) {
            return;
        }

        if ($agg === Aggregate::Sum) {
            $cellMap[$rPath][$cPath][$mKey] ??= ['type' => 'sum', 'value' => 0.0];
            $cellMap[$rPath][$cPath][$mKey]['value'] += $val;
        } elseif ($agg === Aggregate::Min) {
            $cellMap[$rPath][$cPath][$mKey] ??= ['type' => 'min', 'value' => $val];

            if ($val < $cellMap[$rPath][$cPath][$mKey]['value']) {
                $cellMap[$rPath][$cPath][$mKey]['value'] = $val;
            }
        } elseif ($agg === Aggregate::Max) {
            $cellMap[$rPath][$cPath][$mKey] ??= ['type' => 'max', 'value' => $val];

            if ($val > $cellMap[$rPath][$cPath][$mKey]['value']) {
                $cellMap[$rPath][$cPath][$mKey]['value'] = $val;
            }
        }
    }

    /**
     * @param  array<string, array<string, array<string, array<string, mixed>>>>  $cellMap
     * @param  array<string, mixed>  $plan
     */
    private function accumulateRowMeasure(
        array &$cellMap,
        string $rPath,
        string $cPath,
        PivotMeasure $measure,
        array $plan,
        mixed $row,
        ?FxExecutionContext $fxContext,
    ): void {
        $agg = $measure->getAggregate();
        $colPath = $measure->getJsonPath() ?? $measure->getColumn();
        $rawVal = null;

        if ($agg === Aggregate::Count && $colPath === null) {
            $rawVal = 1;
        } elseif ($colPath !== null) {
            $dotPath = str_replace('->', '.', $colPath);
            $rawVal = $this->readDotValueWithJsonFallback($row, $dotPath, str_contains($colPath, '->'));
        }

        $rawCurr = '';

        if ($plan['currency_column'] !== null) {
            $currDot = str_replace('->', '.', (string) $plan['currency_column']);
            $extracted = ScalarNormalizer::enumValue($this->readDotValueWithJsonFallback($row, $currDot, str_contains((string) $plan['currency_column'], '->')));
            $rawCurr = is_string($extracted) ? FxRateKey::normalizeCurrency($extracted) : '';
        } elseif ($plan['fixed_currency'] !== null) {
            $rawCurr = (string) $plan['fixed_currency'];
        }

        $date = null;

        if ($fxContext !== null && $fxContext->dateColumn !== null && trim($fxContext->dateColumn) !== '') {
            $dateDot = str_replace('->', '.', $fxContext->dateColumn);
            $extractedDate = ScalarNormalizer::enumValue($this->readDotValueWithJsonFallback($row, $dateDot, str_contains($fxContext->dateColumn, '->')));
            $date = $extractedDate !== null ? substr((string) $extractedDate, 0, 10) : null;
        }

        $this->accumulateSingleMeasureValue($cellMap, $rPath, $cPath, $measure, $plan, $rawVal, $rawCurr, $date, $fxContext);
    }

    /**
     * @param  array<string, array<string, array<string, array<string, mixed>>>>  $cellMap
     * @param  array<string, mixed>  $plan
     */
    private function accumulateSingleMeasureValue(
        array &$cellMap,
        string $rPath,
        string $cPath,
        PivotMeasure $measure,
        array $plan,
        mixed $rawVal,
        string $rawCurr,
        ?string $date,
        ?FxExecutionContext $fxContext,
    ): void {
        $agg = $measure->getAggregate();
        $mKey = $measure->getKey();

        if ($agg === Aggregate::Count) {
            if ($rawVal !== null) {
                $this->accumulateScalar($cellMap, $rPath, $cPath, $mKey, Aggregate::Count, 1.0, 1);
            }

            return;
        }

        if ($rawVal === null || ! is_numeric($rawVal)) {
            return;
        }

        $num = (float) $rawVal;

        if ($plan['is_money'] && $fxContext !== null && $fxContext->active && $fxContext->reportingCurrency !== null) {
            $quote = $rawCurr !== '' ? $fxContext->quoteForDate($rawCurr, $date) : null;

            if ($quote === null) {
                if ($fxContext->fallbackBehavior === FxFallbackBehavior::KeepNative) {
                    $bucketCurr = $rawCurr !== '' ? $rawCurr : 'UNKNOWN';
                    $this->accumulateRawBucket($cellMap, $rPath, $cPath, $mKey, $bucketCurr, $agg, $num);
                }

                return;
            }

            $converted = $fxContext->converter->convertDecimal(
                is_int($rawVal) ? $rawVal : (string) $rawVal,
                $rawCurr,
                $fxContext->reportingCurrency,
                $quote->rate,
                $measure->isInCents(),
                $measure->getDecimals(),
            );

            if ($converted === null) {
                return;
            }

            $convNum = (float) $converted;

            if ($plan['needs_currency_group']) {
                $this->accumulateRawBucket($cellMap, $rPath, $cPath, $mKey, $fxContext->reportingCurrency, $agg, $convNum);
            } elseif ($agg === Aggregate::Avg) {
                $this->accumulateScalarAvg($cellMap, $rPath, $cPath, $mKey, $convNum, 1);
            } else {
                $this->accumulateScalar($cellMap, $rPath, $cPath, $mKey, $agg, $convNum, 1);
            }

            return;
        }

        if ($plan['needs_currency_group']) {
            $bucketCurr = $rawCurr !== '' ? $rawCurr : 'UNKNOWN';
            $this->accumulateRawBucket($cellMap, $rPath, $cPath, $mKey, $bucketCurr, $agg, $num);

            return;
        }

        if ($agg === Aggregate::Avg) {
            $this->accumulateScalarAvg($cellMap, $rPath, $cPath, $mKey, $num, 1);
        } else {
            $this->accumulateScalar($cellMap, $rPath, $cPath, $mKey, $agg, $num, 1);
        }
    }

    /**
     * @param  array<string, array<string, array<string, array<string, mixed>>>>  $cellMap
     */
    private function accumulateRawBucket(array &$cellMap, string $rPath, string $cPath, string $mKey, string $curr, Aggregate $agg, float $num): void
    {
        $cellMap[$rPath][$cPath][$mKey] ??= ['type' => 'currency_map', 'buckets' => []];
        $cellMap[$rPath][$cPath][$mKey]['buckets'][$curr] ??= ['sum' => 0.0, 'count' => 0, 'min' => null, 'max' => null];
        $b = &$cellMap[$rPath][$cPath][$mKey]['buckets'][$curr];

        $b['sum'] += $num;
        $b['count']++;

        if ($b['min'] === null || $num < $b['min']) {
            $b['min'] = $num;
        }

        if ($b['max'] === null || $num > $b['max']) {
            $b['max'] = $num;
        }
    }

    /**
     * @param  array<string, mixed>|null  $acc
     * @param  array<string, mixed>  $incoming
     * @return array<string, mixed>
     */
    private function mergeAccumulators(?array $acc, array $incoming, Aggregate $agg): array
    {
        if ($acc === null) {
            return $incoming;
        }

        $type = $incoming['type'];

        if ($type === 'currency_map') {
            foreach ($incoming['buckets'] as $curr => $b) {
                if (! isset($acc['buckets'][$curr])) {
                    $acc['buckets'][$curr] = $b;

                    continue;
                }

                $acc['buckets'][$curr]['sum'] += $b['sum'];
                $acc['buckets'][$curr]['count'] += $b['count'];

                if ($b['min'] !== null && ($acc['buckets'][$curr]['min'] === null || $b['min'] < $acc['buckets'][$curr]['min'])) {
                    $acc['buckets'][$curr]['min'] = $b['min'];
                }

                if ($b['max'] !== null && ($acc['buckets'][$curr]['max'] === null || $b['max'] > $acc['buckets'][$curr]['max'])) {
                    $acc['buckets'][$curr]['max'] = $b['max'];
                }
            }

            return $acc;
        }

        if ($type === 'avg') {
            $acc['sum'] += $incoming['sum'];
            $acc['count'] += $incoming['count'];

            return $acc;
        }

        if ($type === 'count' || $type === 'sum') {
            $acc['value'] += $incoming['value'];

            return $acc;
        }

        if ($type === 'min' && $incoming['value'] < $acc['value']) {
            $acc['value'] = $incoming['value'];
        } elseif ($type === 'max' && $incoming['value'] > $acc['value']) {
            $acc['value'] = $incoming['value'];
        }

        return $acc;
    }

    /**
     * @param  array<string, mixed>|null  $acc
     * @param  array<string, mixed>  $plan
     * @return int|float|array<string, int|float>|null
     */
    private function finalizeAccumulator(?array $acc, PivotMeasure $measure, array $plan, ?FxExecutionContext $fxContext): int|float|array|null
    {
        $agg = $measure->getAggregate();

        if ($acc === null) {
            return $agg === Aggregate::Count ? 0 : null;
        }

        $type = $acc['type'];
        $sqlFn = $agg->sqlFunction();
        $isFx = $plan['is_money'] && $fxContext !== null && $fxContext->active && $fxContext->reportingCurrency !== null;

        if ($type === 'currency_map') {
            $out = [];

            foreach ($acc['buckets'] as $curr => $b) {
                if ($b['count'] <= 0) {
                    continue;
                }

                $raw = match ($agg) {
                    Aggregate::Avg => $b['sum'] / $b['count'],
                    Aggregate::Min => $b['min'],
                    Aggregate::Max => $b['max'],
                    default => $b['sum'],
                };

                if ($raw === null) {
                    continue;
                }

                $out[$curr] = $isFx
                    ? SqlSummaryCompiler::normalizeFxAggregate($raw, $measure->isInCents(), $measure->getDecimals(), $sqlFn, $curr)
                    : SqlSummaryCompiler::normalizeNumeric(fmod((float) $raw, 1.0) === 0.0 ? (int) $raw : round((float) $raw, 6));
            }

            $out = array_filter($out, static fn (mixed $v): bool => $v !== null);
            ksort($out);

            return $out;
        }

        if ($type === 'avg') {
            $raw = $acc['count'] > 0 ? ($acc['sum'] / $acc['count']) : null;
        } elseif ($type === 'count') {
            return (int) $acc['value'];
        } else {
            $raw = $acc['value'];
        }

        if ($raw === null) {
            return null;
        }

        if ($isFx) {
            return SqlSummaryCompiler::normalizeFxAggregate($raw, $measure->isInCents(), $measure->getDecimals(), $sqlFn, $fxContext->reportingCurrency);
        }

        return is_float($raw)
            ? (fmod($raw, 1.0) === 0.0 ? (int) $raw : round($raw, 6))
            : $raw;
    }

    /**
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     */
    private function resolveDimensionExpression(EloquentBuilder|QueryBuilder $query, string $driver, PivotDimension $dim): string
    {
        $bucket = $dim->getDateBucket();
        $cast = ($bucket !== null && $driver === 'pgsql') ? 'timestamp' : null;
        $baseExpr = $dim->getJsonPath() !== null
            ? JsonPathSql::extract($query, (string) $dim->getJsonPath(), $cast)
            : SqlSummaryCompiler::wrapColumn($query, $dim->getColumn());

        return $bucket !== null
            ? $bucket->sqlExpression($driver, $baseExpr)
            : $baseExpr;
    }

    /**
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     */
    private function resolveMeasureTargetSql(EloquentBuilder|QueryBuilder $query, PivotMeasure $measure, bool $isCount): CompiledSqlFormula
    {
        if ($isCount && $measure->getColumn() === null) {
            return new CompiledSqlFormula('*');
        }

        $jsonPath = $measure->getJsonPath();

        if ($jsonPath !== null) {
            return new CompiledSqlFormula(JsonPathSql::extract($query, $jsonPath, 'numeric'));
        }

        $column = $measure->getColumn();

        if ($column === null || $column === '*') {
            return new CompiledSqlFormula('*');
        }

        return new CompiledSqlFormula(SqlSummaryCompiler::wrapColumn($query, $column));
    }

    /**
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     * @param  list<string>  $exprs
     * @param  list<list<string>>  $tuples
     * @param  list<list<'null'|'empty'|'value'>>  $rawKinds
     */
    private function applyRetainedDimensionFilters(
        EloquentBuilder|QueryBuilder $query,
        array $exprs,
        array $tuples,
        array $rawKinds = [],
    ): bool {
        if ($exprs === [] || $tuples === []) {
            return true;
        }

        $maxFilterValues = ContainerConfig::int('tabula.pivot.hard_max_rows', 500, 1);
        $allFiltered = true;

        foreach ($exprs as $idx => $expr) {
            $hasNull = false;
            $hasEmptyString = false;
            $values = [];

            foreach ($tuples as $tIdx => $tuple) {
                $val = $tuple[$idx] ?? '';
                $kind = $rawKinds[$tIdx][$idx] ?? null;

                if ($val === '') {
                    if ($kind === 'empty') {
                        $hasEmptyString = true;
                    } else {
                        $hasNull = true;
                    }
                } else {
                    $values[$val] = $val;
                }
            }

            if (count($values) > $maxFilterValues) {
                $allFiltered = false;

                continue;
            }

            $conditions = [];
            $bindings = [];

            if ($hasNull) {
                $conditions[] = "({$expr}) IS NULL";
            }

            if ($hasEmptyString) {
                $conditions[] = "({$expr}) = ''";
            }

            $nonEmpty = array_values($values);

            if ($nonEmpty !== []) {
                foreach (array_chunk($nonEmpty, 250) as $chunk) {
                    $placeholders = implode(', ', array_fill(0, count($chunk), '?'));
                    $conditions[] = "({$expr}) IN ({$placeholders})";
                    array_push($bindings, ...$chunk);
                }
            }

            if ($conditions !== []) {
                $query->whereRaw('('.implode(' OR ', $conditions).')', $bindings);
            }
        }

        return $allFiltered;
    }

    /**
     * @param  list<list<string>>  $rowTuples
     * @param  list<list<string>>  $colTuples
     */
    private function enforceMaxCells(array &$rowTuples, array &$colTuples, int $maxCells, bool &$truncatedCells): void
    {
        $rowCount = max(1, count($rowTuples));
        $colCount = max(1, count($colTuples));

        if ($rowCount * $colCount <= $maxCells) {
            return;
        }

        $truncatedCells = true;

        if ($colCount > $maxCells) {
            $colTuples = array_slice($colTuples, 0, $maxCells);
            $rowTuples = $rowTuples !== [] ? array_slice($rowTuples, 0, 1) : [];

            return;
        }

        $allowedRows = max(1, intdiv($maxCells, $colCount));

        if (count($rowTuples) > $allowedRows) {
            $rowTuples = array_slice($rowTuples, 0, $allowedRows);
        }
    }

    private function extractDimensionKeyFromRow(mixed $row, PivotDimension $dim, string $tz): string
    {
        $path = $dim->getJsonPath() ?? $dim->getColumn();
        $dotPath = str_replace('->', '.', $path);
        $raw = ScalarNormalizer::enumValue($this->readDotValueWithJsonFallback($row, $dotPath, $dim->getJsonPath() !== null));

        if ($dim->getDateBucket() !== null) {
            return GroupSummaryResolver::formatRawDateBucketKey($raw, $dim->getDateBucket(), $tz);
        }

        return $raw === null ? '' : (string) $raw;
    }

    private function readDotValueWithJsonFallback(mixed $row, string $dotCol, bool $hasJsonPath): mixed
    {
        $segments = SearchQueryApplier::splitDotSegments($dotCol);
        $value = SearchQueryApplier::readDotValue($row, $dotCol, $segments);

        if ($value !== null || ! $hasJsonPath || count($segments) < 2) {
            return $value;
        }

        $baseValue = SearchQueryApplier::readDotValue($row, $segments[0], [$segments[0]]);

        if (! is_string($baseValue) || trim($baseValue) === '') {
            return null;
        }

        $decoded = json_decode($baseValue, true);

        if (! is_array($decoded)) {
            return null;
        }

        $nested = array_slice($segments, 1);

        return SearchQueryApplier::readDotValue($decoded, implode('.', $nested), $nested);
    }

    /**
     * @param  list<list<string>>  $tuples
     * @param  list<PivotDimension>  $dims
     */
    private function sortTuplesByDimensions(array &$tuples, array $dims): void
    {
        if ($dims === [] || count($tuples) <= 1) {
            return;
        }

        usort($tuples, static function (array $a, array $b) use ($dims): int {
            foreach ($dims as $idx => $dim) {
                $va = $a[$idx] ?? '';
                $vb = $b[$idx] ?? '';
                $cmp = strnatcasecmp($va, $vb);

                if ($cmp !== 0) {
                    return $dim->getDirection() === 'desc' ? -$cmp : $cmp;
                }
            }

            return 0;
        });
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function emptyPayload(
        array $config,
        int $matchedRows = 0,
        bool $truncatedRows = false,
        bool $truncatedColumns = false,
        bool $truncatedCells = false,
        ?string $unsupportedReason = null,
    ): array {
        $payload = [
            'active_rows' => $config['active_rows'],
            'active_cols' => $config['active_cols'],
            'active_measures' => $config['active_measures'],
            'calculation' => $config['calculation']->value,
            'sort_by' => $config['sort_by'],
            'sort_dir' => $config['sort_dir'],
            'measures' => $config['measure_schemas'],
            'column_headers' => [],
            'leaf_columns' => [],
            'rows' => [],
            'matched_rows' => $matchedRows,
            'truncated_rows' => $truncatedRows,
            'truncated_columns' => $truncatedColumns,
            'truncated_cells' => $truncatedCells,
        ];

        if ($unsupportedReason !== null) {
            $payload['unsupported_reason'] = $unsupportedReason;
        }

        return $payload;
    }
}
