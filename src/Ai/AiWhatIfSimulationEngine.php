<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tabula\AbstractTable;
use Tabula\Ai\DTO\AiSimulatableColumn;
use Tabula\Ai\DTO\AiSimulationDimension;
use Tabula\Ai\DTO\AiTableSchema;
use Tabula\Ai\DTO\AiTokenUsage;
use Tabula\Ai\DTO\AiWhatIfCatalog;
use Tabula\Ai\DTO\AiWhatIfCurrencyResult;
use Tabula\Ai\DTO\AiWhatIfGroupBreakdown;
use Tabula\Ai\DTO\AiWhatIfMetricPair;
use Tabula\Ai\DTO\AiWhatIfSimulationResult;
use Tabula\Ai\DTO\AiWhatIfSpec;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\Column;
use Tabula\Components\Cells\BooleanCell;
use Tabula\Components\Cells\MoneyCell;
use Tabula\Contracts\DataSource;
use Tabula\Filters\Filter;
use Tabula\Filters\TrashedFilter;
use Tabula\Grouping\RowGroup;
use Tabula\Query\DateWindowResolver;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Search\SearchQueryApplier;
use Tabula\Support\Iso4217;
use Tabula\Support\ScalarNormalizer;
use Tabula\TableBuilder;
use Tabula\TableConfig;

/**
 * Executes 100% read-only server-side impact simulations using parameterized aggregate SQL
 * or bounded chunked PHP evaluation strictly inside $table->query() + active filters + actor scope.
 */
final class AiWhatIfSimulationEngine
{
    private const int DEFAULT_CURRENCY_EXPONENT = 2;

    private const int MAX_CURRENCY_IN_CODES = 20;

    private readonly AiWhatIfSqlCompiler $sqlCompiler;

    private readonly AiWhatIfHandoffResolver $handoffResolver;

    private readonly SearchQueryApplier $searchApplier;

    public function __construct(
        private readonly TableQueryEngine $queryEngine,
        ?AiWhatIfSqlCompiler $sqlCompiler = null,
        ?AiWhatIfHandoffResolver $handoffResolver = null,
        ?SearchQueryApplier $searchApplier = null,
    ) {
        $this->sqlCompiler = $sqlCompiler ?? new AiWhatIfSqlCompiler;
        $this->handoffResolver = $handoffResolver ?? new AiWhatIfHandoffResolver;
        $this->searchApplier = $searchApplier ?? new SearchQueryApplier;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function compute(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        AiTableSchema $schema,
        AiWhatIfCatalog $catalog,
        AiWhatIfSpec $spec,
        Request $request,
        bool $cached = false,
        ?AiTokenUsage $usage = null,
    ): AiWhatIfSimulationResult {
        $builder = TableBuilder::resolve($table, $config, $request);

        $targetMeta = $catalog->findColumn($spec->targetColumn);
        assert($targetMeta instanceof AiSimulatableColumn);

        $targetColumn = $this->findBuilderColumn($builder, $targetMeta->key);
        assert($targetColumn instanceof Column);

        $dimensionMeta = $spec->groupBy !== null ? $catalog->findDimension($spec->groupBy) : null;
        $rowGroup = ($dimensionMeta !== null && $dimensionMeta->source === 'row_group')
            ? $this->findBuilderRowGroup($builder, $dimensionMeta->key)
            : null;
        $dimColumn = ($dimensionMeta !== null && $dimensionMeta->source === 'column')
            ? $this->findBuilderColumn($builder, $dimensionMeta->key)
            : null;

        $visibleColumns = array_values(array_filter(
            $builder->columns(),
            static fn (Column $col): bool => $col->isVisible($request),
        ));
        $visibleFilters = array_values(array_filter(
            $builder->filters(),
            static fn (Filter $filter): bool => $filter->isVisible($request),
        ));
        $hiddenColumnKeys = TableQueryEngine::resolveHiddenSearchColumnKeys($builder, $config, $request, 'ai_what_if');

        $baseContext = new TableQueryContext(
            table: $table,
            config: $config,
            state: $spec->baseState,
            request: $request,
            visibleColumns: $visibleColumns,
            visibleFilters: $visibleFilters,
            endpoint: 'ai_what_if',
        );

        $affectedContext = new TableQueryContext(
            table: $table,
            config: $config,
            state: $spec->affectedState,
            request: $request,
            visibleColumns: $visibleColumns,
            visibleFilters: $visibleFilters,
            endpoint: 'ai_what_if',
        );

        $customDataSource = $table->dataSource();
        $useSql = $customDataSource === null
            && $targetMeta->executionStrategy === 'sql'
            && ($dimensionMeta === null || $dimensionMeta->isSqlGroupable());

        if ($useSql) {
            $executionMode = 'sql';
            $guardrails = $config->resolveGuardrails();
            $baseQuery = $this->queryEngine->buildScopedQuery(
                $baseContext,
                forListing: false,
                hiddenColumnKeys: $hiddenColumnKeys,
                applyTab: true,
            );

            $runSql = fn (): array => $this->computeViaSql(
                table: $table,
                builder: $builder,
                baseQuery: $baseQuery,
                baseContext: $baseContext,
                affectedContext: $affectedContext,
                visibleColumns: $visibleColumns,
                visibleFilters: $visibleFilters,
                hiddenColumnKeys: $hiddenColumnKeys,
                targetMeta: $targetMeta,
                targetColumn: $targetColumn,
                dimensionMeta: $dimensionMeta,
                rowGroup: $rowGroup,
                dimColumn: $dimColumn,
                spec: $spec,
            );

            $computed = $guardrails->getMaxExecutionMs() !== null
                ? $guardrails->runWithTimeout($baseQuery->getConnection(), $runSql, $table::class)
                : $runSql();

            $truncated = false;
            $truncationCap = null;
        } else {
            $executionMode = 'chunked_php';
            $computed = $this->computeViaChunkedPhp(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                builder: $builder,
                customDataSource: $customDataSource,
                baseContext: $baseContext,
                affectedContext: $affectedContext,
                visibleColumns: $visibleColumns,
                visibleFilters: $visibleFilters,
                hiddenColumnKeys: $hiddenColumnKeys,
                targetMeta: $targetMeta,
                targetColumn: $targetColumn,
                dimensionMeta: $dimensionMeta,
                rowGroup: $rowGroup,
                dimColumn: $dimColumn,
                spec: $spec,
            );

            $truncated = $computed['truncated'];
            $truncationCap = $computed['truncation_cap'];
        }

        $currencyResults = $this->finalizeCurrencyResults(
            buckets: $computed['buckets'],
            targetMeta: $targetMeta,
            targetColumn: $targetColumn,
            dimensionMeta: $dimensionMeta,
            rowGroup: $rowGroup,
            dimColumn: $dimColumn,
            maxGroups: $aiConfig->getWhatIfSimulationMaxGroups(),
        );

        $multiCurrency = count($currencyResults) > 1;
        $summary = $multiCurrency ? null : ($currencyResults[0] ?? null);
        $combinedTotalOmittedReason = $multiCurrency ? 'heterogeneous_currencies' : null;

        $totalAffectedRows = array_sum(array_map(
            static fn (AiWhatIfCurrencyResult $c): int => $c->affectedRows,
            $currencyResults,
        ));

        $handoffs = $this->handoffResolver->resolve(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            builder: $builder,
            targetColumn: $targetMeta,
            spec: $spec,
            totalAffectedRows: $totalAffectedRows,
            request: $request,
        );

        $specPayload = [
            ...$spec->toArray(),
            'available_dimensions' => $catalog->dimensionSummaries(),
        ];

        return new AiWhatIfSimulationResult(
            simulationId: 'sim_'.(string) Str::ulid(),
            readOnly: true,
            targetColumn: $targetMeta->key,
            targetColumnLabel: $targetMeta->label,
            targetKind: $targetMeta->kind,
            targetFormat: $targetMeta->toTargetFormatArray(),
            spec: $specPayload,
            multiCurrency: $multiCurrency,
            combinedTotalOmittedReason: $combinedTotalOmittedReason,
            summary: $summary,
            currencies: $currencyResults,
            groupBy: $dimensionMeta !== null ? ['key' => $dimensionMeta->key, 'label' => $dimensionMeta->label] : null,
            truncated: $truncated,
            evaluatedRows: $computed['evaluated_rows'],
            truncationCap: $truncationCap,
            executionMode: $executionMode,
            scenarioLabel: $spec->scenarioLabel,
            explanation: $spec->explanation,
            confidence: $spec->confidence,
            ambiguities: $spec->ambiguities,
            droppedFields: $spec->droppedFields,
            handoffs: $handoffs,
            cached: $cached,
            computedAt: CarbonImmutable::now('UTC')->toIso8601ZuluString(),
            usage: $usage,
        );
    }

    /**
     * @param  EloquentBuilder<Model>  $baseQuery
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  list<Filter<Model>>  $visibleFilters
     * @param  list<string>  $hiddenColumnKeys
     * @param  Column<mixed>  $targetColumn
     * @param  Column<mixed>|null  $dimColumn
     * @return array{buckets: array<string, array<string, mixed>>, evaluated_rows: int}
     */
    private function computeViaSql(
        AbstractTable $table,
        TableBuilder $builder,
        EloquentBuilder $baseQuery,
        TableQueryContext $baseContext,
        TableQueryContext $affectedContext,
        array $visibleColumns,
        array $visibleFilters,
        array $hiddenColumnKeys,
        AiSimulatableColumn $targetMeta,
        Column $targetColumn,
        ?AiSimulationDimension $dimensionMeta,
        ?RowGroup $rowGroup,
        ?Column $dimColumn,
        AiWhatIfSpec $spec,
    ): array {
        $this->applyBaseDateWindow($baseQuery, $baseContext, $spec->baseState);

        $targetSql = $this->sqlCompiler->resolveTargetSql($baseQuery, $targetColumn);
        $currencySql = $this->sqlCompiler->resolveCurrencySql($baseQuery, $targetMeta->currencyColumn);
        $dimensionSql = $dimensionMeta !== null
            ? $this->sqlCompiler->resolveDimensionSql($baseQuery, $dimensionMeta, $rowGroup, $dimColumn)
            : null;

        $fallbackCurrency = $this->resolveFallbackCurrency($targetMeta, $targetColumn);
        $hasScopePatch = $spec->scopePatch !== [];
        $hasNonZeroClamp = ($spec->clampMinDecimal !== null && AiDecimalMath::compare($spec->clampMinDecimal, '0') !== 0)
            || ($spec->clampMaxDecimal !== null && AiDecimalMath::compare($spec->clampMaxDecimal, '0') !== 0);
        $needsPerExponentAfter = $targetMeta->currencyColumn !== null
            && $targetMeta->inCents
            && ($spec->operation->usesDisplayUnitConversion() || $hasNonZeroClamp);

        $affectedQuery = $hasScopePatch
            ? $this->buildAffectedQuery(
                table: $table,
                builder: $builder,
                baseQuery: $baseQuery,
                baseContext: $baseContext,
                affectedContext: $affectedContext,
                visibleColumns: $visibleColumns,
                visibleFilters: $visibleFilters,
                hiddenColumnKeys: $hiddenColumnKeys,
                scopePatch: $spec->scopePatch,
            )
            : null;

        // Fast 1-query path when all rows in scope are affected and exponent is invariant.
        if (! $hasScopePatch && ! $needsPerExponentAfter) {
            $fixedExponent = $targetMeta->kind === 'money'
                ? Iso4217::exponent($targetMeta->currency ?? $fallbackCurrency)
                : $targetMeta->decimals;

            $rows = $this->sqlCompiler->executeTransformedBuckets(
                query: $baseQuery,
                targetMeta: $targetMeta,
                targetSql: $targetSql,
                currencySql: $currencySql,
                dimensionSql: $dimensionSql,
                operation: $spec->operation,
                valueDecimal: $spec->valueDecimal,
                clampMinDecimal: $spec->clampMinDecimal,
                clampMaxDecimal: $spec->clampMaxDecimal,
                exponent: $fixedExponent,
            );

            return $this->assembleBucketsFromSingleSqlPass(
                rows: $rows,
                targetMeta: $targetMeta,
                fallbackCurrency: $fallbackCurrency,
                dimensionMeta: $dimensionMeta,
                dimColumn: $dimColumn,
            );
        }

        // Otherwise run Query 1 (baseline) and Query 2 (affected / transformed, grouped by currency exponent when needed).
        $baseRows = $this->sqlCompiler->executeBaselineBuckets(
            query: $baseQuery,
            targetSql: $targetSql,
            currencySql: $currencySql,
            dimensionSql: $dimensionSql,
        );

        $transformedTargetQuery = $affectedQuery ?? $baseQuery;

        if (! $needsPerExponentAfter) {
            $fixedExponent = $targetMeta->kind === 'money'
                ? Iso4217::exponent($targetMeta->currency ?? $fallbackCurrency)
                : $targetMeta->decimals;

            $affectedRows = $this->sqlCompiler->executeTransformedBuckets(
                query: $transformedTargetQuery,
                targetMeta: $targetMeta,
                targetSql: $targetSql,
                currencySql: $currencySql,
                dimensionSql: $dimensionSql,
                operation: $spec->operation,
                valueDecimal: $spec->valueDecimal,
                clampMinDecimal: $spec->clampMinDecimal,
                clampMaxDecimal: $spec->clampMaxDecimal,
                exponent: $fixedExponent,
            );
        } else {
            [$exponentCodes, $hasEmptyCurrency] = $this->groupDiscoveredCurrenciesByExponent($baseRows, $fallbackCurrency);
            $fallbackExp = Iso4217::exponent($fallbackCurrency);
            $affectedRows = [];

            if (count($exponentCodes) <= 1) {
                $exp = $exponentCodes !== [] ? (int) array_key_first($exponentCodes) : $fallbackExp;
                $affectedRows = $this->sqlCompiler->executeTransformedBuckets(
                    query: $transformedTargetQuery,
                    targetMeta: $targetMeta,
                    targetSql: $targetSql,
                    currencySql: $currencySql,
                    dimensionSql: $dimensionSql,
                    operation: $spec->operation,
                    valueDecimal: $spec->valueDecimal,
                    clampMinDecimal: $spec->clampMinDecimal,
                    clampMaxDecimal: $spec->clampMaxDecimal,
                    exponent: $exp,
                );
            } else {
                foreach ($exponentCodes as $exp => $codes) {
                    $expInt = (int) $exp;
                    $includeEmpty = $hasEmptyCurrency && $expInt === $fallbackExp;
                    $useExcludeFilter = $expInt === self::DEFAULT_CURRENCY_EXPONENT
                        && count($codes) > self::MAX_CURRENCY_IN_CODES;

                    $batch = $this->sqlCompiler->executeTransformedBuckets(
                        query: $transformedTargetQuery,
                        targetMeta: $targetMeta,
                        targetSql: $targetSql,
                        currencySql: $currencySql,
                        dimensionSql: $dimensionSql,
                        operation: $spec->operation,
                        valueDecimal: $spec->valueDecimal,
                        clampMinDecimal: $spec->clampMinDecimal,
                        clampMaxDecimal: $spec->clampMaxDecimal,
                        exponent: $expInt,
                        filterCurrencyCodes: $useExcludeFilter ? null : $codes,
                        includeNullOrEmptyCurrency: $includeEmpty,
                        excludeCurrencyCodes: $useExcludeFilter ? $this->collectNonDefaultCurrencyCodes($exponentCodes) : null,
                    );

                    foreach ($batch as $row) {
                        $affectedRows[] = $row;
                    }
                }
            }
        }

        return $this->assembleBucketsFromBaselineAndAffectedSql(
            baseRows: $baseRows,
            affectedRows: $affectedRows,
            targetMeta: $targetMeta,
            fallbackCurrency: $fallbackCurrency,
            dimensionMeta: $dimensionMeta,
            dimColumn: $dimColumn,
            allRowsAffected: ! $hasScopePatch,
        );
    }

    /**
     * @param  EloquentBuilder<Model>  $baseQuery
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  list<Filter<Model>>  $visibleFilters
     * @param  list<string>  $hiddenColumnKeys
     * @param  array<string, mixed>  $scopePatch
     * @return EloquentBuilder<Model>
     */
    private function buildAffectedQuery(
        AbstractTable $table,
        TableBuilder $builder,
        EloquentBuilder $baseQuery,
        TableQueryContext $baseContext,
        TableQueryContext $affectedContext,
        array $visibleColumns,
        array $visibleFilters,
        array $hiddenColumnKeys,
        array $scopePatch,
    ): EloquentBuilder {
        $affectedQuery = clone $baseQuery;

        if (is_string($scopePatch['tab'] ?? null) && $scopePatch['tab'] !== '') {
            foreach ($builder->tabs() as $tab) {
                if ($tab->getKey() === $scopePatch['tab'] && $tab->isAuthorized($affectedContext->request)) {
                    $tab->apply($affectedQuery, $affectedContext);

                    break;
                }
            }
        }

        $searchConfig = $table->search();
        if ($searchConfig !== null && is_string($scopePatch['search'] ?? null) && trim($scopePatch['search']) !== '') {
            $this->searchApplier->apply(
                $affectedQuery,
                $searchConfig,
                $scopePatch['search'],
                $visibleColumns,
                $affectedContext,
                $hiddenColumnKeys,
            );
        }

        if (is_array($scopePatch['filters'] ?? null)) {
            foreach ($visibleFilters as $filter) {
                $fKey = $filter->getKey();

                if (! array_key_exists($fKey, $scopePatch['filters'])) {
                    continue;
                }

                $val = $scopePatch['filters'][$fKey];

                if ($val === null || $val === '' || $val === []) {
                    continue;
                }

                if (($filter instanceof TrashedFilter || $filter->type() === 'trashed')
                    && ! AiStatePatchHelper::isNonWideningTrashedTransition($baseContext->state->filters[$fKey] ?? null, $val)) {
                    continue;
                }

                $filter->apply($affectedQuery, $val, $affectedContext);
            }
        }

        if (is_array($scopePatch['filter_presets'] ?? null) && $scopePatch['filter_presets'] !== []) {
            $presetsByKey = [];

            foreach ($builder->filterPresets() as $preset) {
                if ($preset->isAuthorized($affectedContext->request)) {
                    $presetsByKey[$preset->getKey()] = $preset;
                }
            }

            foreach ($scopePatch['filter_presets'] as $presetKey) {
                if (is_string($presetKey) && isset($presetsByKey[$presetKey])) {
                    $presetsByKey[$presetKey]->apply($affectedQuery, $affectedContext);
                }
            }
        }

        if (isset($scopePatch['date_start']) || isset($scopePatch['date_end']) || isset($scopePatch['date_period'])) {
            $activeMode = TableQueryEngine::resolveActiveViewMode($affectedContext);

            if ($activeMode !== null && $activeMode->isDatePaginated()) {
                DateWindowResolver::applyRangeToQuery($affectedQuery, $affectedContext, $activeMode);
            }
        }

        return $affectedQuery;
    }

    /**
     * @param  EloquentBuilder<Model>  $query
     */
    private function applyBaseDateWindow(EloquentBuilder $query, TableQueryContext $context, TableQueryState $state): void
    {
        if ($state->dateStart === null && $state->dateEnd === null && $state->datePeriod === null) {
            return;
        }

        $activeMode = TableQueryEngine::resolveActiveViewMode($context);

        if ($activeMode !== null && $activeMode->isDatePaginated()) {
            DateWindowResolver::applyRangeToQuery($query, $context, $activeMode);
        }
    }

    /**
     * @param  list<object>  $rows
     * @param  Column<mixed>|null  $dimColumn
     * @return array{buckets: array<string, array<string, mixed>>, evaluated_rows: int}
     */
    private function assembleBucketsFromSingleSqlPass(
        array $rows,
        AiSimulatableColumn $targetMeta,
        string $fallbackCurrency,
        ?AiSimulationDimension $dimensionMeta,
        ?Column $dimColumn,
    ): array {
        $buckets = [];
        $evaluatedRows = 0;

        foreach ($rows as $row) {
            $total = (int) ($row->tabula_total_rows ?? 0);
            $nonNull = (int) ($row->tabula_non_null_rows ?? 0);
            $evaluatedRows += $total;

            $currency = $this->normalizeRowCurrency($row->tabula_currency ?? null, $targetMeta, $fallbackCurrency);
            $before = $this->normalizeSqlSum($row->tabula_before_sum ?? null, $targetMeta->inCents);
            $after = $this->normalizeSqlSum($row->tabula_after_sum ?? null, $targetMeta->inCents);
            $groupKey = $dimensionMeta !== null
                ? $this->normalizeDimensionKey($row->tabula_group_key ?? null, $dimColumn)
                : null;

            $this->accumulateBucket(
                buckets: $buckets,
                currency: $currency,
                targetMeta: $targetMeta,
                groupKey: $groupKey,
                totalRows: $total,
                affectedRows: $total,
                nonNullRows: $nonNull,
                overallBefore: $before,
                affectedBefore: $before,
                affectedAfter: $after,
            );
        }

        return [
            'buckets' => $buckets,
            'evaluated_rows' => $evaluatedRows,
        ];
    }

    /**
     * @param  list<object>  $baseRows
     * @param  list<object>  $affectedRows
     * @param  Column<mixed>|null  $dimColumn
     * @return array{buckets: array<string, array<string, mixed>>, evaluated_rows: int}
     */
    private function assembleBucketsFromBaselineAndAffectedSql(
        array $baseRows,
        array $affectedRows,
        AiSimulatableColumn $targetMeta,
        string $fallbackCurrency,
        ?AiSimulationDimension $dimensionMeta,
        ?Column $dimColumn,
        bool $allRowsAffected,
    ): array {
        $affectedMap = [];

        foreach ($affectedRows as $row) {
            $currency = $this->normalizeRowCurrency($row->tabula_currency ?? null, $targetMeta, $fallbackCurrency);
            $groupKey = $dimensionMeta !== null
                ? $this->normalizeDimensionKey($row->tabula_group_key ?? null, $dimColumn)
                : '';
            $compoundKey = ($currency ?? '__num__')."\0".$groupKey;

            $cnt = (int) ($row->tabula_total_rows ?? 0);
            $bSum = $this->normalizeSqlSum($row->tabula_before_sum ?? null, $targetMeta->inCents);
            $aSum = $this->normalizeSqlSum($row->tabula_after_sum ?? null, $targetMeta->inCents);

            if (! isset($affectedMap[$compoundKey])) {
                $affectedMap[$compoundKey] = [
                    'count' => $cnt,
                    'before' => $bSum,
                    'after' => $aSum,
                ];
            } else {
                $affectedMap[$compoundKey]['count'] += $cnt;
                $affectedMap[$compoundKey]['before'] = AiDecimalMath::add($affectedMap[$compoundKey]['before'], $bSum);
                $affectedMap[$compoundKey]['after'] = AiDecimalMath::add($affectedMap[$compoundKey]['after'], $aSum);
            }
        }

        $baseMap = [];
        $evaluatedRows = 0;

        foreach ($baseRows as $row) {
            $total = (int) ($row->tabula_total_rows ?? 0);
            $nonNull = (int) ($row->tabula_non_null_rows ?? 0);
            $evaluatedRows += $total;

            $currency = $this->normalizeRowCurrency($row->tabula_currency ?? null, $targetMeta, $fallbackCurrency);
            $groupKey = $dimensionMeta !== null
                ? $this->normalizeDimensionKey($row->tabula_group_key ?? null, $dimColumn)
                : null;
            $compoundKey = ($currency ?? '__num__')."\0".($groupKey ?? '');
            $before = $this->normalizeSqlSum($row->tabula_before_sum ?? null, $targetMeta->inCents);

            if (! isset($baseMap[$compoundKey])) {
                $baseMap[$compoundKey] = [
                    'currency' => $currency,
                    'group_key' => $groupKey,
                    'total_rows' => $total,
                    'non_null_rows' => $nonNull,
                    'before' => $before,
                ];
            } else {
                $baseMap[$compoundKey]['total_rows'] += $total;
                $baseMap[$compoundKey]['non_null_rows'] += $nonNull;
                $baseMap[$compoundKey]['before'] = AiDecimalMath::add($baseMap[$compoundKey]['before'], $before);
            }
        }

        $buckets = [];

        foreach ($baseMap as $compoundKey => $baseEntry) {
            $total = $baseEntry['total_rows'];
            $aff = $affectedMap[$compoundKey] ?? null;

            $affectedCount = $allRowsAffected ? $total : ($aff !== null ? min($total, $aff['count']) : 0);
            $affectedBefore = $aff !== null ? $aff['before'] : '0';
            $affectedAfter = $aff !== null ? $aff['after'] : '0';

            $this->accumulateBucket(
                buckets: $buckets,
                currency: $baseEntry['currency'],
                targetMeta: $targetMeta,
                groupKey: $baseEntry['group_key'],
                totalRows: $total,
                affectedRows: $affectedCount,
                nonNullRows: $baseEntry['non_null_rows'],
                overallBefore: $baseEntry['before'],
                affectedBefore: $affectedBefore,
                affectedAfter: $affectedAfter,
            );
        }

        return [
            'buckets' => $buckets,
            'evaluated_rows' => $evaluatedRows,
        ];
    }

    /**
     * @param  DataSource<mixed>|null  $customDataSource
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  list<Filter<Model>>  $visibleFilters
     * @param  list<string>  $hiddenColumnKeys
     * @param  Column<mixed>  $targetColumn
     * @param  Column<mixed>|null  $dimColumn
     * @return array{buckets: array<string, array<string, mixed>>, evaluated_rows: int, truncated: bool, truncation_cap: int|null}
     */
    private function computeViaChunkedPhp(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        TableBuilder $builder,
        ?DataSource $customDataSource,
        TableQueryContext $baseContext,
        TableQueryContext $affectedContext,
        array $visibleColumns,
        array $visibleFilters,
        array $hiddenColumnKeys,
        AiSimulatableColumn $targetMeta,
        Column $targetColumn,
        ?AiSimulationDimension $dimensionMeta,
        ?RowGroup $rowGroup,
        ?Column $dimColumn,
        AiWhatIfSpec $spec,
    ): array {
        $maxRows = $aiConfig->getWhatIfSimulationMaxRows();
        $hasScopePatch = $spec->scopePatch !== [];
        $fallbackCurrency = $this->resolveFallbackCurrency($targetMeta, $targetColumn);
        $timezone = $spec->baseState->timezone !== '' ? $spec->baseState->timezone : 'UTC';
        $rowKeyAttr = $config->getRowKey();

        $rows = [];
        $evaluatedRows = 0;
        $truncated = false;

        if ($customDataSource !== null) {
            $cursor = $customDataSource->cursor($baseContext);
            $affectedKeySet = null;

            foreach ($cursor as $item) {
                if ($evaluatedRows >= $maxRows) {
                    $truncated = true;

                    break;
                }

                $rows[] = $item;
                $evaluatedRows++;
            }

            if ($hasScopePatch && $rows !== []) {
                $affectedKeySet = $this->resolveCustomDataSourceAffectedKeys(
                    dataSource: $customDataSource,
                    baseContext: $baseContext,
                    affectedContext: $affectedContext,
                    baseRows: $rows,
                    rowKeyAttr: $rowKeyAttr,
                    scopePatch: $spec->scopePatch,
                );
            }
        } else {
            $baseQuery = $this->queryEngine->buildScopedQuery(
                $baseContext,
                forListing: true,
                hiddenColumnKeys: $hiddenColumnKeys,
                applyTab: true,
            );
            $this->applyBaseDateWindow($baseQuery, $baseContext, $spec->baseState);

            $chunkSize = min(500, $maxRows + 1);

            foreach ($baseQuery->lazy($chunkSize) as $model) {
                if ($evaluatedRows >= $maxRows) {
                    $truncated = true;

                    break;
                }

                $rows[] = $model;
                $evaluatedRows++;
            }

            $affectedKeySet = null;

            if ($hasScopePatch && $rows !== []) {
                $affectedBaseQuery = $this->queryEngine->buildScopedQuery($baseContext, forListing: false, hiddenColumnKeys: $hiddenColumnKeys, applyTab: true);
                $this->applyBaseDateWindow($affectedBaseQuery, $baseContext, $spec->baseState);

                $affectedQuery = $this->buildAffectedQuery(
                    table: $table,
                    builder: $builder,
                    baseQuery: $affectedBaseQuery,
                    baseContext: $baseContext,
                    affectedContext: $affectedContext,
                    visibleColumns: $visibleColumns,
                    visibleFilters: $visibleFilters,
                    hiddenColumnKeys: $hiddenColumnKeys,
                    scopePatch: $spec->scopePatch,
                );

                $affectedKeySet = $this->resolveEloquentAffectedKeys($affectedQuery, $rows, $rowKeyAttr);
            }
        }

        $buckets = [];
        $groupLabels = [];

        foreach ($rows as $row) {
            $currency = $this->extractPhpCurrency($row, $targetMeta, $fallbackCurrency);
            $exponent = $targetMeta->kind === 'money'
                ? Iso4217::exponent($currency ?? $fallbackCurrency)
                : $targetMeta->decimals;

            $groupKey = null;

            if ($dimensionMeta !== null) {
                [$groupKey, $groupLabel] = $this->extractPhpDimension($row, $dimensionMeta, $rowGroup, $dimColumn, $timezone);
                $groupLabels[$currency ?? '__num__'][$groupKey] ??= $groupLabel;
            }

            $isAffected = true;

            if ($hasScopePatch) {
                $rk = $this->extractRowKeyString($row, $rowKeyAttr);
                $isAffected = $rk !== null && isset($affectedKeySet[$rk]);
            }

            $rawTarget = $targetColumn->extractValue($row);
            $isNull = $rawTarget === null || $rawTarget === '';

            if ($isNull) {
                $this->accumulateBucket(
                    buckets: $buckets,
                    currency: $currency,
                    targetMeta: $targetMeta,
                    groupKey: $groupKey,
                    totalRows: 1,
                    affectedRows: $isAffected ? 1 : 0,
                    nonNullRows: 0,
                    overallBefore: '0',
                    affectedBefore: '0',
                    affectedAfter: '0',
                );

                continue;
            }

            $valStr = AiDecimalMath::normalizeDecimal($rawTarget);

            if ($targetMeta->inCents) {
                $valStr = AiDecimalMath::roundHalfUpInteger($valStr);
            }

            $before = $valStr;
            $affectedBefore = $isAffected ? $valStr : '0';

            if ($isAffected) {
                $operand = ($targetMeta->inCents && $spec->operation->usesDisplayUnitConversion())
                    ? AiDecimalMath::toMinorUnits($spec->valueDecimal, $exponent)
                    : $spec->valueDecimal;
                $clampMin = ($targetMeta->inCents && $spec->clampMinDecimal !== null)
                    ? AiDecimalMath::toMinorUnits($spec->clampMinDecimal, $exponent)
                    : $spec->clampMinDecimal;
                $clampMax = ($targetMeta->inCents && $spec->clampMaxDecimal !== null)
                    ? AiDecimalMath::toMinorUnits($spec->clampMaxDecimal, $exponent)
                    : $spec->clampMaxDecimal;

                $affectedAfter = AiDecimalMath::applyOperation(
                    currentValue: $valStr,
                    operation: $spec->operation,
                    operand: $operand,
                    clampMin: $clampMin,
                    clampMax: $clampMax,
                    roundToInteger: $targetMeta->inCents,
                );
            } else {
                $affectedAfter = '0';
            }

            $this->accumulateBucket(
                buckets: $buckets,
                currency: $currency,
                targetMeta: $targetMeta,
                groupKey: $groupKey,
                totalRows: 1,
                affectedRows: $isAffected ? 1 : 0,
                nonNullRows: 1,
                overallBefore: $before,
                affectedBefore: $affectedBefore,
                affectedAfter: $affectedAfter,
            );
        }

        foreach ($groupLabels as $currKey => $labelsByGroup) {
            foreach ($labelsByGroup as $gKey => $gLabel) {
                if (isset($buckets[$currKey]['groups'][$gKey])) {
                    $buckets[$currKey]['groups'][$gKey]['label'] = $gLabel;
                }
            }
        }

        return [
            'buckets' => $buckets,
            'evaluated_rows' => $evaluatedRows,
            'truncated' => $truncated,
            'truncation_cap' => $truncated ? $maxRows : null,
        ];
    }

    /**
     * @param  EloquentBuilder<Model>  $affectedQuery
     * @param  list<mixed>  $rows
     * @return array<string, true>
     */
    private function resolveEloquentAffectedKeys(EloquentBuilder $affectedQuery, array $rows, string $rowKeyAttr): array
    {
        $pks = [];
        $keyName = $affectedQuery->getModel()->getKeyName();
        $qualifiedKey = $affectedQuery->getModel()->qualifyColumn($keyName);

        foreach ($rows as $row) {
            if ($row instanceof Model && $row->getKey() !== null) {
                $pks[] = $row->getKey();
            }
        }

        if ($pks === []) {
            $fallbackKeys = [];

            foreach ($affectedQuery->lazy(500) as $row) {
                $rk = $this->extractRowKeyString($row, $rowKeyAttr);

                if ($rk !== null) {
                    $fallbackKeys[$rk] = true;
                }
            }

            return $fallbackKeys;
        }

        $matched = [];
        $pkBase = (clone $affectedQuery)
            ->setEagerLoads([])
            ->toBase()
            ->cloneWithout(['columns', 'orders', 'limit', 'offset'])
            ->cloneWithoutBindings(['select', 'order']);

        foreach (array_chunk($pks, 500) as $chunk) {
            $found = (clone $pkBase)
                ->whereIn($qualifiedKey, $chunk)
                ->select([$qualifiedKey])
                ->pluck($keyName)
                ->all();

            foreach ($found as $pk) {
                $matched[(string) $pk] = true;
            }
        }

        return $matched;
    }

    /**
     * @param  DataSource<mixed>  $dataSource
     * @param  list<mixed>  $baseRows
     * @param  array<string, mixed>  $scopePatch
     * @return array<string, true>
     */
    private function resolveCustomDataSourceAffectedKeys(
        DataSource $dataSource,
        TableQueryContext $baseContext,
        TableQueryContext $affectedContext,
        array $baseRows,
        string $rowKeyAttr,
        array $scopePatch,
    ): array {
        $baseKeySet = [];

        foreach ($baseRows as $row) {
            $rk = $this->extractRowKeyString($row, $rowKeyAttr);

            if ($rk !== null) {
                $baseKeySet[$rk] = true;
            }
        }

        if ($baseKeySet === []) {
            return [];
        }

        $hasConflict = $this->hasConflictingScopeKeys($baseContext->state, $scopePatch);

        if (! $hasConflict) {
            $matched = [];

            foreach ($dataSource->cursor($affectedContext) as $row) {
                $rk = $this->extractRowKeyString($row, $rowKeyAttr);

                if ($rk !== null && isset($baseKeySet[$rk])) {
                    $matched[$rk] = true;
                }
            }

            return $matched;
        }

        $patchState = new TableQueryState(
            search: is_string($scopePatch['search'] ?? null) ? $scopePatch['search'] : '',
            filters: is_array($scopePatch['filters'] ?? null) ? $scopePatch['filters'] : [],
            tab: is_string($scopePatch['tab'] ?? null) ? $scopePatch['tab'] : null,
            filterPresets: is_array($scopePatch['filter_presets'] ?? null) ? $scopePatch['filter_presets'] : [],
            now: $baseContext->state->now,
            timezone: $baseContext->state->timezone,
            dateStart: is_string($scopePatch['date_start'] ?? null) ? $scopePatch['date_start'] : null,
            dateEnd: is_string($scopePatch['date_end'] ?? null) ? $scopePatch['date_end'] : null,
            datePeriod: is_string($scopePatch['date_period'] ?? null) ? $scopePatch['date_period'] : null,
        );

        $patchContext = new TableQueryContext(
            table: $baseContext->table,
            config: $baseContext->config,
            state: $patchState,
            request: $baseContext->request,
            visibleColumns: $baseContext->visibleColumns,
            visibleFilters: $baseContext->visibleFilters,
            endpoint: $baseContext->endpoint,
        );

        $matched = [];

        foreach ($dataSource->cursor($patchContext) as $row) {
            $rk = $this->extractRowKeyString($row, $rowKeyAttr);

            if ($rk !== null && isset($baseKeySet[$rk])) {
                $matched[$rk] = true;
            }
        }

        return $matched;
    }

    /**
     * @param  array<string, mixed>  $scopePatch
     */
    private function hasConflictingScopeKeys(TableQueryState $baseState, array $scopePatch): bool
    {
        if (isset($scopePatch['search']) && $baseState->search !== '' && $scopePatch['search'] !== $baseState->search) {
            return true;
        }

        if (isset($scopePatch['tab']) && $baseState->tab !== null && $baseState->tab !== '' && $scopePatch['tab'] !== $baseState->tab) {
            return true;
        }

        if (is_array($scopePatch['filters'] ?? null)) {
            foreach ($scopePatch['filters'] as $k => $v) {
                if (array_key_exists($k, $baseState->filters)
                    && $baseState->filters[$k] !== null
                    && $baseState->filters[$k] !== ''
                    && $baseState->filters[$k] !== []
                    && $baseState->filters[$k] !== $v) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<string, array<string, mixed>>  $buckets
     */
    private function accumulateBucket(
        array &$buckets,
        ?string $currency,
        AiSimulatableColumn $targetMeta,
        ?string $groupKey,
        int $totalRows,
        int $affectedRows,
        int $nonNullRows,
        string $overallBefore,
        string $affectedBefore,
        string $affectedAfter,
    ): void {
        $currKey = $currency ?? '__num__';

        if (! isset($buckets[$currKey])) {
            $exponent = $targetMeta->kind === 'money'
                ? Iso4217::exponent($currency ?? 'USD')
                : $targetMeta->decimals;

            $buckets[$currKey] = [
                'currency' => $currency,
                'exponent' => $exponent,
                'total_rows' => 0,
                'affected_rows' => 0,
                'non_null_rows' => 0,
                'overall_before' => '0',
                'affected_before' => '0',
                'affected_after' => '0',
                'groups' => [],
            ];
        }

        $buckets[$currKey]['total_rows'] += $totalRows;
        $buckets[$currKey]['affected_rows'] += $affectedRows;
        $buckets[$currKey]['non_null_rows'] += $nonNullRows;
        $buckets[$currKey]['overall_before'] = AiDecimalMath::add($buckets[$currKey]['overall_before'], $overallBefore);
        $buckets[$currKey]['affected_before'] = AiDecimalMath::add($buckets[$currKey]['affected_before'], $affectedBefore);
        $buckets[$currKey]['affected_after'] = AiDecimalMath::add($buckets[$currKey]['affected_after'], $affectedAfter);

        if ($groupKey !== null) {
            if (! isset($buckets[$currKey]['groups'][$groupKey])) {
                $buckets[$currKey]['groups'][$groupKey] = [
                    'key' => $groupKey,
                    'label' => null,
                    'total_rows' => 0,
                    'affected_rows' => 0,
                    'overall_before' => '0',
                    'affected_before' => '0',
                    'affected_after' => '0',
                ];
            }

            $buckets[$currKey]['groups'][$groupKey]['total_rows'] += $totalRows;
            $buckets[$currKey]['groups'][$groupKey]['affected_rows'] += $affectedRows;
            $buckets[$currKey]['groups'][$groupKey]['overall_before'] = AiDecimalMath::add($buckets[$currKey]['groups'][$groupKey]['overall_before'], $overallBefore);
            $buckets[$currKey]['groups'][$groupKey]['affected_before'] = AiDecimalMath::add($buckets[$currKey]['groups'][$groupKey]['affected_before'], $affectedBefore);
            $buckets[$currKey]['groups'][$groupKey]['affected_after'] = AiDecimalMath::add($buckets[$currKey]['groups'][$groupKey]['affected_after'], $affectedAfter);
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $buckets
     * @param  Column<mixed>  $targetColumn
     * @param  Column<mixed>|null  $dimColumn
     * @return list<AiWhatIfCurrencyResult>
     */
    private function finalizeCurrencyResults(
        array $buckets,
        AiSimulatableColumn $targetMeta,
        Column $targetColumn,
        ?AiSimulationDimension $dimensionMeta,
        ?RowGroup $rowGroup,
        ?Column $dimColumn,
        int $maxGroups,
    ): array {
        if ($buckets === []) {
            $fallbackCurrency = $targetMeta->kind === 'money'
                ? $this->resolveFallbackCurrency($targetMeta, $targetColumn)
                : null;
            $exponent = $targetMeta->kind === 'money'
                ? Iso4217::exponent($fallbackCurrency ?? 'USD')
                : $targetMeta->decimals;

            $zeroPair = $this->buildMetricPair('0', '0', $targetMeta->inCents, $exponent);

            return [
                new AiWhatIfCurrencyResult(
                    currency: $fallbackCurrency,
                    exponent: $exponent,
                    inCents: $targetMeta->inCents,
                    totalRows: 0,
                    affectedRows: 0,
                    unaffectedRows: 0,
                    nullTargetRows: 0,
                    overall: $zeroPair,
                    affectedSubset: $zeroPair,
                    groups: [],
                ),
            ];
        }

        $results = [];

        foreach ($buckets as $bucket) {
            $exponent = (int) $bucket['exponent'];
            $totalRows = (int) $bucket['total_rows'];
            $affectedRows = min($totalRows, max(0, (int) $bucket['affected_rows']));
            $unaffectedRows = max(0, $totalRows - $affectedRows);
            $nullTargetRows = max(0, $totalRows - (int) $bucket['non_null_rows']);

            $affectedBefore = (string) $bucket['affected_before'];
            $affectedAfter = (string) $bucket['affected_after'];
            $delta = AiDecimalMath::sub($affectedAfter, $affectedBefore);
            $overallBefore = (string) $bucket['overall_before'];
            $overallAfter = AiDecimalMath::add($overallBefore, $delta);

            $overallPair = $this->buildMetricPair($overallBefore, $overallAfter, $targetMeta->inCents, $exponent);
            $affectedPair = $this->buildMetricPair($affectedBefore, $affectedAfter, $targetMeta->inCents, $exponent);

            $groups = [];

            if ($dimensionMeta !== null && is_array($bucket['groups'])) {
                $groups = $this->finalizeDimensionGroups(
                    rawGroups: $bucket['groups'],
                    inCents: $targetMeta->inCents,
                    exponent: $exponent,
                    dimensionMeta: $dimensionMeta,
                    rowGroup: $rowGroup,
                    dimColumn: $dimColumn,
                    maxGroups: $maxGroups,
                );
            }

            $results[] = new AiWhatIfCurrencyResult(
                currency: is_string($bucket['currency']) ? $bucket['currency'] : null,
                exponent: $exponent,
                inCents: $targetMeta->inCents,
                totalRows: $totalRows,
                affectedRows: $affectedRows,
                unaffectedRows: $unaffectedRows,
                nullTargetRows: $nullTargetRows,
                overall: $overallPair,
                affectedSubset: $affectedPair,
                groups: $groups,
            );
        }

        usort($results, static function (AiWhatIfCurrencyResult $a, AiWhatIfCurrencyResult $b): int {
            $rowCmp = $b->totalRows <=> $a->totalRows;

            if ($rowCmp !== 0) {
                return $rowCmp;
            }

            return strcmp((string) ($a->currency ?? ''), (string) ($b->currency ?? ''));
        });

        return $results;
    }

    /**
     * @param  array<string, array<string, mixed>>  $rawGroups
     * @param  Column<mixed>|null  $dimColumn
     * @return list<AiWhatIfGroupBreakdown>
     */
    private function finalizeDimensionGroups(
        array $rawGroups,
        bool $inCents,
        int $exponent,
        AiSimulationDimension $dimensionMeta,
        ?RowGroup $rowGroup,
        ?Column $dimColumn,
        int $maxGroups,
    ): array {
        $sortable = [];

        foreach ($rawGroups as $groupKey => $g) {
            $groupKeyStr = (string) $groupKey;
            $gTotal = (int) $g['total_rows'];
            $gAffected = min($gTotal, max(0, (int) $g['affected_rows']));
            $gUnaffected = max(0, $gTotal - $gAffected);

            $gAffBefore = (string) $g['affected_before'];
            $gAffAfter = (string) $g['affected_after'];
            $gDelta = AiDecimalMath::sub($gAffAfter, $gAffBefore);
            $gOverallBefore = (string) $g['overall_before'];
            $gOverallAfter = AiDecimalMath::add($gOverallBefore, $gDelta);

            $label = is_string($g['label'] ?? null)
                ? $g['label']
                : $this->resolveDimensionLabel($groupKeyStr, $dimensionMeta, $rowGroup, $dimColumn);

            $sortable[] = [
                'key' => $groupKeyStr,
                'label' => $label,
                'total_rows' => $gTotal,
                'affected_rows' => $gAffected,
                'unaffected_rows' => $gUnaffected,
                'overall_before' => $gOverallBefore,
                'overall_after' => $gOverallAfter,
                'affected_before' => $gAffBefore,
                'affected_after' => $gAffAfter,
                'abs_delta' => str_starts_with($gDelta, '-') ? substr($gDelta, 1) : $gDelta,
                'abs_before' => str_starts_with($gOverallBefore, '-') ? substr($gOverallBefore, 1) : $gOverallBefore,
            ];
        }

        usort($sortable, static function (array $a, array $b): int {
            $deltaCmp = AiDecimalMath::compare($b['abs_delta'], $a['abs_delta']);

            if ($deltaCmp !== 0) {
                return $deltaCmp;
            }

            $beforeCmp = AiDecimalMath::compare($b['abs_before'], $a['abs_before']);

            if ($beforeCmp !== 0) {
                return $beforeCmp;
            }

            return strcmp($a['key'], $b['key']);
        });

        $buildGroupDto = fn (array $entry, bool $isOther): AiWhatIfGroupBreakdown => new AiWhatIfGroupBreakdown(
            key: $entry['key'],
            label: $entry['label'],
            isOther: $isOther,
            totalRows: $entry['total_rows'],
            affectedRows: $entry['affected_rows'],
            unaffectedRows: $entry['unaffected_rows'],
            overall: $this->buildMetricPair($entry['overall_before'], $entry['overall_after'], $inCents, $exponent),
            affectedSubset: $this->buildMetricPair($entry['affected_before'], $entry['affected_after'], $inCents, $exponent),
        );

        if (count($sortable) <= $maxGroups) {
            return array_values(array_map(
                static fn (array $entry): AiWhatIfGroupBreakdown => $buildGroupDto($entry, false),
                $sortable,
            ));
        }

        $keepCount = max(1, $maxGroups - 1);
        $kept = array_slice($sortable, 0, $keepCount);
        $tail = array_slice($sortable, $keepCount);

        $other = [
            'key' => '__tabula_other__',
            'label' => (string) trans('tabula::tabula.ai.what_if_other_group'),
            'total_rows' => 0,
            'affected_rows' => 0,
            'unaffected_rows' => 0,
            'overall_before' => '0',
            'overall_after' => '0',
            'affected_before' => '0',
            'affected_after' => '0',
        ];

        foreach ($tail as $entry) {
            $other['total_rows'] += $entry['total_rows'];
            $other['affected_rows'] += $entry['affected_rows'];
            $other['unaffected_rows'] += $entry['unaffected_rows'];
            $other['overall_before'] = AiDecimalMath::add($other['overall_before'], $entry['overall_before']);
            $other['overall_after'] = AiDecimalMath::add($other['overall_after'], $entry['overall_after']);
            $other['affected_before'] = AiDecimalMath::add($other['affected_before'], $entry['affected_before']);
            $other['affected_after'] = AiDecimalMath::add($other['affected_after'], $entry['affected_after']);
        }

        $final = array_map(
            static fn (array $entry): AiWhatIfGroupBreakdown => $buildGroupDto($entry, false),
            $kept,
        );
        $final[] = $buildGroupDto($other, true);

        return array_values($final);
    }

    private function buildMetricPair(string $beforeRawStr, string $afterRawStr, bool $inCents, int $exponent): AiWhatIfMetricPair
    {
        $deltaRawStr = AiDecimalMath::sub($afterRawStr, $beforeRawStr);

        if ($inCents) {
            $beforeDisplay = AiDecimalMath::fromMinorUnits($beforeRawStr, $exponent);
            $afterDisplay = AiDecimalMath::fromMinorUnits($afterRawStr, $exponent);
            $deltaDisplay = AiDecimalMath::fromMinorUnits($deltaRawStr, $exponent);
        } else {
            $beforeDisplay = AiDecimalMath::formatDisplayDecimal($beforeRawStr, $exponent);
            $afterDisplay = AiDecimalMath::formatDisplayDecimal($afterRawStr, $exponent);
            $deltaDisplay = AiDecimalMath::formatDisplayDecimal($deltaRawStr, $exponent);
        }

        return new AiWhatIfMetricPair(
            before: $beforeDisplay,
            after: $afterDisplay,
            delta: $deltaDisplay,
            deltaPercent: AiDecimalMath::deltaPercent($beforeRawStr, $deltaRawStr),
            beforeRaw: AiDecimalMath::toJsonNumber($beforeRawStr),
            afterRaw: AiDecimalMath::toJsonNumber($afterRawStr),
            deltaRaw: AiDecimalMath::toJsonNumber($deltaRawStr),
        );
    }

    /**
     * @param  list<object>  $baseRows
     * @return array{0: array<int, list<string>>, 1: bool}
     */
    private function groupDiscoveredCurrenciesByExponent(array $baseRows, string $fallbackCurrency): array
    {
        $byExponent = [];
        $seen = [];
        $hasEmpty = false;

        foreach ($baseRows as $row) {
            $raw = $row->tabula_currency ?? null;
            $str = is_string($raw) ? strtoupper(trim($raw)) : (is_scalar($raw) ? strtoupper(trim((string) $raw)) : '');

            if ($str === '') {
                $hasEmpty = true;

                continue;
            }

            if (isset($seen[$str])) {
                continue;
            }

            $seen[$str] = true;
            $exp = Iso4217::exponent($str);
            $byExponent[$exp][] = $str;
        }

        if ($hasEmpty) {
            $fallbackExp = Iso4217::exponent($fallbackCurrency);
            $byExponent[$fallbackExp] ??= [];
        }

        return [$byExponent, $hasEmpty];
    }

    /**
     * Collect all discovered currency codes whose minor-unit exponent differs from the default exponent (2).
     *
     * @param  array<int, list<string>>  $exponentCodes
     * @return list<string>
     */
    private function collectNonDefaultCurrencyCodes(array $exponentCodes): array
    {
        $codes = [];

        foreach ($exponentCodes as $exp => $expCodes) {
            if ((int) $exp === self::DEFAULT_CURRENCY_EXPONENT) {
                continue;
            }

            foreach ($expCodes as $code) {
                $codes[] = $code;
            }
        }

        return $codes;
    }

    private function normalizeRowCurrency(mixed $rawCurrency, AiSimulatableColumn $targetMeta, string $fallbackCurrency): ?string
    {
        if ($targetMeta->kind !== 'money') {
            return null;
        }

        if ($targetMeta->currencyColumn === null) {
            return $targetMeta->currency ?? $fallbackCurrency;
        }

        $str = ScalarNormalizer::toNullableString($rawCurrency);

        if ($str === null || trim($str) === '') {
            return $fallbackCurrency;
        }

        return strtoupper(trim($str));
    }

    private function extractPhpCurrency(mixed $row, AiSimulatableColumn $targetMeta, string $fallbackCurrency): ?string
    {
        if ($targetMeta->kind !== 'money') {
            return null;
        }

        if ($targetMeta->currencyColumn === null) {
            return $targetMeta->currency ?? $fallbackCurrency;
        }

        $path = str_replace('->', '.', $targetMeta->currencyColumn);
        $raw = data_get($row, $path);
        $str = ScalarNormalizer::toNullableString($raw);

        if ($str === null || trim($str) === '') {
            return $fallbackCurrency;
        }

        return strtoupper(trim($str));
    }

    private function normalizeSqlSum(mixed $rawSum, bool $inCents): string
    {
        if ($rawSum === null || $rawSum === '') {
            return '0';
        }

        $norm = AiDecimalMath::normalizeDecimal($rawSum);

        return $inCents ? AiDecimalMath::roundHalfUpInteger($norm) : $norm;
    }

    /**
     * @param  Column<mixed>|null  $dimColumn
     */
    private function normalizeDimensionKey(mixed $rawKey, ?Column $dimColumn): string
    {
        $unwrapped = ScalarNormalizer::enumValue($rawKey);

        if ($unwrapped === null || $unwrapped === '') {
            return '';
        }

        if ($this->isBooleanDimensionColumn($dimColumn)) {
            return $this->normalizeBooleanKey($unwrapped);
        }

        return (string) $unwrapped;
    }

    /**
     * @param  Column<mixed>|null  $dimColumn
     */
    private function resolveDimensionLabel(
        string $groupKey,
        AiSimulationDimension $dimensionMeta,
        ?RowGroup $rowGroup,
        ?Column $dimColumn,
    ): string {
        if ($dimensionMeta->source === 'row_group' && $rowGroup !== null) {
            return $rowGroup->formatGroupLabel($groupKey);
        }

        if ($groupKey === '') {
            return 'Unassigned';
        }

        if (isset($dimensionMeta->optionLabels[$groupKey])) {
            return $dimensionMeta->optionLabels[$groupKey];
        }

        if ($this->isBooleanDimensionColumn($dimColumn)) {
            $normalized = $this->normalizeBooleanKey($groupKey);

            if (isset($dimensionMeta->optionLabels[$normalized])) {
                return $dimensionMeta->optionLabels[$normalized];
            }

            return $normalized === '1' ? 'Yes' : 'No';
        }

        return Str::headline($groupKey);
    }

    /**
     * @param  Column<mixed>|null  $dimColumn
     * @return array{0: string, 1: string}
     */
    private function extractPhpDimension(
        mixed $row,
        AiSimulationDimension $dimensionMeta,
        ?RowGroup $rowGroup,
        ?Column $dimColumn,
        string $timezone,
    ): array {
        if ($dimensionMeta->source === 'row_group' && $rowGroup !== null) {
            $dotPath = $rowGroup->getJsonPath() !== null
                ? str_replace('->', '.', (string) $rowGroup->getJsonPath())
                : $rowGroup->getColumn();
            $raw = ScalarNormalizer::enumValue(data_get($row, $dotPath));

            if ($rowGroup->getDateBucket() !== null) {
                if ($raw === null || $raw === '') {
                    return ['', 'Unassigned'];
                }

                try {
                    $date = $raw instanceof \DateTimeInterface
                        ? CarbonImmutable::instance($raw)->setTimezone($timezone)
                        : CarbonImmutable::parse((string) $raw, $timezone)->setTimezone($timezone);
                    $key = $rowGroup->getDateBucket()->formatKey($date);

                    return [$key, $rowGroup->formatGroupLabel($key)];
                } catch (\Throwable) {
                    $key = (string) $raw;

                    return [$key, $rowGroup->formatGroupLabel($key)];
                }
            }

            $key = $raw === null || $raw === '' ? '' : (string) $raw;

            return [$key, $rowGroup->formatGroupLabel($raw)];
        }

        $raw = $dimColumn !== null ? ScalarNormalizer::enumValue($dimColumn->extractValue($row)) : null;
        $key = $this->normalizeDimensionKey($raw, $dimColumn);

        return [$key, $this->resolveDimensionLabel($key, $dimensionMeta, $rowGroup, $dimColumn)];
    }

    /**
     * @param  Column<mixed>|null  $dimColumn
     */
    private function isBooleanDimensionColumn(?Column $dimColumn): bool
    {
        if ($dimColumn === null) {
            return false;
        }

        return $dimColumn instanceof BooleanColumn || $dimColumn->getComponent() instanceof BooleanCell;
    }

    private function normalizeBooleanKey(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        $lower = strtolower(trim((string) $value));

        return in_array($lower, ['1', 'true', 't', 'yes'], true) ? '1' : '0';
    }

    /**
     * @param  Column<mixed>  $targetColumn
     */
    private function resolveFallbackCurrency(AiSimulatableColumn $targetMeta, Column $targetColumn): string
    {
        if ($targetMeta->currency !== null && $targetMeta->currency !== '') {
            return $targetMeta->currency;
        }

        $component = $targetColumn->getComponent();

        if ($component instanceof MoneyCell) {
            $currency = strtoupper(trim($component->getCurrency()));

            if ($currency !== '') {
                return $currency;
            }
        }

        return 'USD';
    }

    private function extractRowKeyString(mixed $row, string $rowKeyAttr): ?string
    {
        if ($row instanceof Model) {
            $pk = $row->getKey();

            if ($pk !== null) {
                return (string) $pk;
            }
        }

        $val = data_get($row, $rowKeyAttr);
        $str = ScalarNormalizer::toNullableString($val);

        return $str !== null && $str !== '' ? $str : null;
    }

    /**
     * @return Column<mixed>|null
     */
    private function findBuilderColumn(TableBuilder $builder, string $key): ?Column
    {
        foreach ($builder->columns() as $col) {
            if ($col->getKey() === $key) {
                return $col;
            }
        }

        return null;
    }

    private function findBuilderRowGroup(TableBuilder $builder, string $key): ?RowGroup
    {
        foreach ($builder->groupByOptions() as $group) {
            if ($group->getKey() === $key) {
                return $group;
            }
        }

        return null;
    }
}
