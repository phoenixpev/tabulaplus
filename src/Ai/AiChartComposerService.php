<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Ai\DTO\AiChartPreviewResult;
use Tabula\Ai\DTO\AiChartProposal;
use Tabula\Ai\DTO\AiCurrencyWarning;
use Tabula\Ai\DTO\AiTableSchema;
use Tabula\Charts\ChartDataResolver;
use Tabula\Charts\ChartSeries;
use Tabula\Columns\Column;
use Tabula\Columns\MoneyColumn;
use Tabula\Components\Cells\EnumCell;
use Tabula\Components\Cells\MoneyCell;
use Tabula\DataSources\CollectionDataSource;
use Tabula\DataSources\EloquentDataSource;
use Tabula\DataSources\QueryBuilderDataSource;
use Tabula\Enums\Aggregate;
use Tabula\Enums\ChartType;
use Tabula\Filters\Filter;
use Tabula\Grouping\RowGroup;
use Tabula\Query\SqlQueryHelpers;
use Tabula\Query\SqlSummaryCompiler;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Support\JsonPathSql;
use Tabula\Support\ScalarNormalizer;
use Tabula\TableBuilder;
use Tabula\TableConfig;

/**
 * Compiles validated AI chart proposals into transient ChartSeries and executes authoritative
 * server-side aggregation with multi-currency financial safety and timeout guardrails.
 */
final readonly class AiChartComposerService
{
    private const int MAX_SERIES = 6;

    public function __construct(
        private ChartDataResolver $chartResolver = new ChartDataResolver,
        private TableQueryEngine $engine = new TableQueryEngine,
    ) {}

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function resolve(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        AiTableSchema $schema,
        AiChartProposal $proposal,
        TableQueryState $state,
        Request $request,
    ): AiChartPreviewResult {
        $builder = TableBuilder::resolve($table, $config, $request);
        $visibleColumns = array_values(array_filter(
            $builder->columns(),
            static fn (Column $col): bool => $col->isVisible($request),
        ));
        $visibleFilters = array_values(array_filter(
            $builder->filters(),
            static fn (Filter $filter): bool => $filter->isVisible($request),
        ));

        $context = new TableQueryContext(
            table: $table,
            config: $config,
            state: $state,
            request: $request,
            visibleColumns: $visibleColumns,
            visibleFilters: $visibleFilters,
            endpoint: 'ai_chart_resolve',
        );

        $columnsByKey = [];

        foreach ($visibleColumns as $col) {
            $columnsByKey[$col->getKey()] = $col;
        }

        $groupsByKey = [];

        foreach ($builder->groupByOptions() as $group) {
            if ($group instanceof RowGroup && $group->isAuthorized($request)) {
                $groupsByKey[$group->getKey()] = $group;
            }
        }

        $xColObj = $columnsByKey[$proposal->xColumn] ?? null;
        $xGroupObj = $groupsByKey[$proposal->xColumn]
            ?? ($proposal->matchedRowGroupKey !== null ? ($groupsByKey[$proposal->matchedRowGroupKey] ?? null) : null);
        $xAttr = $xColObj?->getAttribute() ?? $xGroupObj?->getColumn() ?? $proposal->xColumn;
        $xJsonPath = $xColObj?->getJsonPath() ?? $xGroupObj?->getJsonPath();
        $xEnumClass = null;

        if ($xColObj !== null && $xColObj->getComponent() instanceof EnumCell) {
            $xEnumClass = $xColObj->getComponent()->getEnumClass();
        } elseif ($xGroupObj !== null) {
            $xEnumClass = $xGroupObj->getEnumClass();

            if ($xEnumClass === null) {
                foreach ($visibleColumns as $candidateCol) {
                    if ($candidateCol->getAttribute() === $xGroupObj->getColumn() && $candidateCol->getComponent() instanceof EnumCell) {
                        $xEnumClass = $candidateCol->getComponent()->getEnumClass();

                        break;
                    }
                }
            }
        }

        $metricColObj = $proposal->metricColumn !== null ? ($columnsByKey[$proposal->metricColumn] ?? null) : null;
        $metricAttr = $metricColObj?->getAttribute() ?? $proposal->metricColumn;

        $isMoney = $metricColObj !== null
            && ($metricColObj instanceof MoneyColumn || $metricColObj->getComponent() instanceof MoneyCell);
        $moneyCell = $isMoney && $metricColObj->getComponent() instanceof MoneyCell
            ? $metricColObj->getComponent()
            : null;
        $currencyColumn = $moneyCell?->getCurrencyColumn();
        $inCents = $moneyCell?->isInCents();
        $currencyFilterKey = $this->resolveCurrencyFilterKey($schema, $proposal->metricColumn);

        $seriesColObj = $proposal->seriesColumn !== null ? ($columnsByKey[$proposal->seriesColumn] ?? null) : null;
        $seriesGroupObj = $proposal->seriesColumn !== null ? ($groupsByKey[$proposal->seriesColumn] ?? null) : null;
        $seriesAttr = $seriesColObj?->getAttribute() ?? $seriesGroupObj?->getColumn() ?? $proposal->seriesColumn;
        $seriesJsonPath = $seriesColObj?->getJsonPath() ?? $seriesGroupObj?->getJsonPath();
        $seriesEnumClass = ($seriesColObj !== null && $seriesColObj->getComponent() instanceof EnumCell)
            ? $seriesColObj->getComponent()->getEnumClass()
            : $seriesGroupObj?->getEnumClass();

        $maxBuckets = max(1, min(
            $proposal->limit,
            $aiConfig->getMaxChartBuckets(),
            $this->chartResolver->resolveMaxBuckets(),
        ));

        $chartSeries = ChartSeries::make($proposal->key, $proposal->title)
            ->type($proposal->chartType)
            ->maxBuckets($maxBuckets);

        if ($proposal->dateBucket !== null) {
            $chartSeries->groupByDate($xAttr, $proposal->dateBucket);

            if ($xJsonPath !== null) {
                $chartSeries->jsonPath($xJsonPath);
            }
        } elseif ($xEnumClass !== null) {
            $chartSeries->groupByEnum($xAttr, $xEnumClass);

            if ($xJsonPath !== null) {
                $chartSeries->jsonPath($xJsonPath);
            }
        } elseif ($xJsonPath !== null) {
            $chartSeries->jsonPath($xJsonPath);
        } else {
            $chartSeries->groupBy($xAttr);
        }

        $chartSeries->aggregate($proposal->aggregate, $metricAttr);

        $dataSource = $table->dataSource();

        if ($dataSource === null || $dataSource instanceof EloquentDataSource) {
            $hiddenColumnKeys = TableQueryEngine::resolveHiddenSearchColumnKeys(
                $builder,
                $config,
                $request,
                'ai_chart_resolve',
            );
            $scopedQuery = $this->engine->buildScopedQuery(
                $context,
                forListing: false,
                applyTab: true,
                hiddenColumnKeys: $hiddenColumnKeys,
            );

            return $config->resolveGuardrails()->runWithTimeout(
                $scopedQuery->getConnection(),
                fn (): AiChartPreviewResult => $this->resolveFromSqlBuilder(
                    scopedQuery: $scopedQuery,
                    aiConfig: $aiConfig,
                    proposal: $proposal,
                    chartSeries: $chartSeries,
                    xAttr: $xAttr,
                    metricColObj: $metricColObj,
                    moneyCell: $moneyCell,
                    currencyColumn: $currencyColumn,
                    currencyFilterKey: $currencyFilterKey,
                    inCents: $inCents,
                    seriesAttr: $seriesAttr,
                    seriesJsonPath: $seriesJsonPath,
                    seriesColObj: $seriesColObj,
                    seriesEnumClass: $seriesEnumClass,
                ),
                $table::class,
            );
        }

        if ($dataSource instanceof QueryBuilderDataSource) {
            $scopedQuery = $dataSource->buildScopedQueryForCharts($context);

            return $config->resolveGuardrails()->runWithTimeout(
                $scopedQuery->getConnection(),
                fn (): AiChartPreviewResult => $this->resolveFromSqlBuilder(
                    scopedQuery: $scopedQuery,
                    aiConfig: $aiConfig,
                    proposal: $proposal,
                    chartSeries: $chartSeries,
                    xAttr: $xAttr,
                    metricColObj: $metricColObj,
                    moneyCell: $moneyCell,
                    currencyColumn: $currencyColumn,
                    currencyFilterKey: $currencyFilterKey,
                    inCents: $inCents,
                    seriesAttr: $seriesAttr,
                    seriesJsonPath: $seriesJsonPath,
                    seriesColObj: $seriesColObj,
                    seriesEnumClass: $seriesEnumClass,
                ),
                $table::class,
            );
        }

        if ($dataSource instanceof CollectionDataSource) {
            return $this->resolveFromCollectionDataSource(
                dataSource: $dataSource,
                context: $context,
                aiConfig: $aiConfig,
                proposal: $proposal,
                chartSeries: $chartSeries,
                xAttr: $xAttr,
                moneyCell: $moneyCell,
                currencyColumn: $currencyColumn,
                currencyFilterKey: $currencyFilterKey,
                inCents: $inCents,
                seriesAttr: $seriesAttr,
                seriesJsonPath: $seriesJsonPath,
                seriesColObj: $seriesColObj,
                seriesEnumClass: $seriesEnumClass,
            );
        }

        $caps = $dataSource->capabilities();

        if (! $caps->charts) {
            return new AiChartPreviewResult(series: null);
        }

        if ($moneyCell !== null && $proposal->aggregate !== Aggregate::Count && $currencyColumn === null) {
            $chartSeries->formatAsMoney($moneyCell->getCurrency());
        }

        $rawCharts = $dataSource->chartSeries($context, [$chartSeries]);
        $seriesData = is_array($rawCharts[$proposal->key] ?? null) ? $rawCharts[$proposal->key] : null;

        if ($seriesData !== null) {
            $seriesData = $this->decorateSeriesMeta($seriesData, $proposal, $inCents);
        }

        return new AiChartPreviewResult(
            series: $seriesData,
            multiSeries: [],
            currencyStatus: $moneyCell !== null && $proposal->aggregate !== Aggregate::Count ? 'single' : 'not_applicable',
            currencyWarning: null,
            truncated: (bool) ($seriesData['meta']['truncated'] ?? false),
            bucketCount: is_array($seriesData['points'] ?? null) ? count($seriesData['points']) : 0,
            basedOnRowCount: null,
        );
    }

    /**
     * @param  EloquentBuilder<Model>|QueryBuilder  $scopedQuery
     * @param  Column<mixed>|null  $metricColObj
     * @param  MoneyCell<mixed>|null  $moneyCell
     * @param  Column<mixed>|null  $seriesColObj
     * @param  class-string<\UnitEnum>|null  $seriesEnumClass
     */
    private function resolveFromSqlBuilder(
        EloquentBuilder|QueryBuilder $scopedQuery,
        AiConfig $aiConfig,
        AiChartProposal $proposal,
        ChartSeries $chartSeries,
        string $xAttr,
        ?Column $metricColObj,
        ?MoneyCell $moneyCell,
        ?string $currencyColumn,
        ?string $currencyFilterKey,
        ?bool $inCents,
        ?string $seriesAttr,
        ?string $seriesJsonPath,
        ?Column $seriesColObj,
        ?string $seriesEnumClass = null,
    ): AiChartPreviewResult {
        $base = SqlQueryHelpers::stripOrderingAndSelects($scopedQuery);
        $basedOnRowCount = (int) (clone $base)->count();

        $distinctCurrencies = [];

        if ($moneyCell !== null && $proposal->aggregate !== Aggregate::Count && $currencyColumn !== null) {
            $wrappedCurrency = JsonPathSql::isJsonPath($currencyColumn)
                ? JsonPathSql::extract($scopedQuery, $currencyColumn)
                : SqlSummaryCompiler::wrapColumn($scopedQuery, $currencyColumn);

            $distinctCurrencies = (clone $base)
                ->selectRaw("DISTINCT ({$wrappedCurrency}) AS tabula_currency_code")
                ->whereRaw("({$wrappedCurrency}) IS NOT NULL")
                ->whereRaw("({$wrappedCurrency}) <> ''")
                ->limit(7)
                ->pluck('tabula_currency_code')
                ->map(static fn (mixed $v): string => strtoupper(trim((string) ScalarNormalizer::enumValue($v))))
                ->filter(static fn (string $v): bool => $v !== '')
                ->unique()
                ->sort()
                ->values()
                ->all();
        }

        return $this->executeWithSafetyPipeline(
            aiConfig: $aiConfig,
            proposal: $proposal,
            chartSeries: $chartSeries,
            xAttr: $xAttr,
            moneyCell: $moneyCell,
            currencyColumn: $currencyColumn,
            currencyFilterKey: $currencyFilterKey,
            inCents: $inCents,
            seriesAttr: $seriesAttr,
            seriesJsonPath: $seriesJsonPath,
            seriesColObj: $seriesColObj,
            seriesEnumClass: $seriesEnumClass,
            basedOnRowCount: $basedOnRowCount,
            distinctCurrencies: $distinctCurrencies,
            runMultiSeries: fn (string $sCol, ?string $sJson, bool $isCurrency, ?Column $sColDef, ?string $sEnumClass): array => $this->chartResolver->resolveMultiSeries(
                query: $scopedQuery,
                series: $chartSeries,
                seriesColumn: $sCol,
                seriesJsonPath: $sJson,
                maxSeries: self::MAX_SERIES,
                sortDirection: $proposal->sortDirection,
                seriesIsCurrency: $isCurrency,
                metricColumn: $metricColObj,
                seriesColumnDef: $sColDef,
                inCents: $inCents,
                seriesEnumClass: $sEnumClass,
            ),
            runRollup: fn (string $otherLabel, bool $includeOther): array => $this->chartResolver->resolveWithRollup(
                query: $scopedQuery,
                series: $chartSeries,
                includeOther: $includeOther,
                sortDirection: $proposal->sortDirection,
                otherLabel: $otherLabel,
                metricColumn: $metricColObj,
            ),
        );
    }

    /**
     * @param  MoneyCell<mixed>|null  $moneyCell
     * @param  Column<mixed>|null  $seriesColObj
     * @param  class-string<\UnitEnum>|null  $seriesEnumClass
     */
    private function resolveFromCollectionDataSource(
        CollectionDataSource $dataSource,
        TableQueryContext $context,
        AiConfig $aiConfig,
        AiChartProposal $proposal,
        ChartSeries $chartSeries,
        string $xAttr,
        ?MoneyCell $moneyCell,
        ?string $currencyColumn,
        ?string $currencyFilterKey,
        ?bool $inCents,
        ?string $seriesAttr,
        ?string $seriesJsonPath,
        ?Column $seriesColObj,
        ?string $seriesEnumClass = null,
    ): AiChartPreviewResult {
        $basedOnRowCount = $dataSource->countScopedRows($context);
        $distinctCurrencies = [];

        if ($moneyCell !== null && $proposal->aggregate !== Aggregate::Count && $currencyColumn !== null) {
            $currencyJsonPath = JsonPathSql::isJsonPath($currencyColumn) ? $currencyColumn : null;
            $distinctCurrencies = $dataSource->probeDistinctValues($context, $currencyColumn, $currencyJsonPath, limit: 7);
        }

        return $this->executeWithSafetyPipeline(
            aiConfig: $aiConfig,
            proposal: $proposal,
            chartSeries: $chartSeries,
            xAttr: $xAttr,
            moneyCell: $moneyCell,
            currencyColumn: $currencyColumn,
            currencyFilterKey: $currencyFilterKey,
            inCents: $inCents,
            seriesAttr: $seriesAttr,
            seriesJsonPath: $seriesJsonPath,
            seriesColObj: $seriesColObj,
            seriesEnumClass: $seriesEnumClass,
            basedOnRowCount: $basedOnRowCount,
            distinctCurrencies: $distinctCurrencies,
            runMultiSeries: fn (string $sCol, ?string $sJson, bool $isCurrency, ?Column $sColDef, ?string $sEnumClass): array => $dataSource->resolveChartMultiSeries(
                context: $context,
                series: $chartSeries,
                seriesColumn: $sCol,
                seriesJsonPath: $sJson,
                maxSeries: self::MAX_SERIES,
                sortDirection: $proposal->sortDirection,
                seriesIsCurrency: $isCurrency,
                seriesColumnDef: $sColDef,
                inCents: $inCents,
                seriesEnumClass: $sEnumClass,
            ),
            runRollup: fn (string $otherLabel, bool $includeOther): array => $dataSource->resolveChartWithRollup(
                context: $context,
                series: $chartSeries,
                includeOther: $includeOther,
                sortDirection: $proposal->sortDirection,
                otherLabel: $otherLabel,
            ),
        );
    }

    /**
     * @param  MoneyCell<mixed>|null  $moneyCell
     * @param  Column<mixed>|null  $seriesColObj
     * @param  class-string<\UnitEnum>|null  $seriesEnumClass
     * @param  list<string>  $distinctCurrencies
     * @param  callable(string, ?string, bool, ?Column<mixed>, ?string): array{multi_series: list<array<string, mixed>>, truncated: bool, bucket_count: int}  $runMultiSeries
     * @param  callable(string, bool): array<string, mixed>  $runRollup
     */
    private function executeWithSafetyPipeline(
        AiConfig $aiConfig,
        AiChartProposal $proposal,
        ChartSeries $chartSeries,
        string $xAttr,
        ?MoneyCell $moneyCell,
        ?string $currencyColumn,
        ?string $currencyFilterKey,
        ?bool $inCents,
        ?string $seriesAttr,
        ?string $seriesJsonPath,
        ?Column $seriesColObj,
        ?string $seriesEnumClass,
        int $basedOnRowCount,
        array $distinctCurrencies,
        callable $runMultiSeries,
        callable $runRollup,
    ): AiChartPreviewResult {
        $safety = $this->evaluateCurrencySafety(
            aiConfig: $aiConfig,
            proposal: $proposal,
            chartSeries: $chartSeries,
            xAttr: $xAttr,
            moneyCell: $moneyCell,
            currencyColumn: $currencyColumn,
            currencyFilterKey: $currencyFilterKey,
            distinctCurrencies: $distinctCurrencies,
            basedOnRowCount: $basedOnRowCount,
        );

        if ($safety['blocked_result'] !== null) {
            return $safety['blocked_result'];
        }

        $currencyStatus = $safety['currency_status'];
        $currencyWarning = $safety['currency_warning'];

        if ($safety['split_by_currency'] && $currencyColumn !== null) {
            $currencyJsonPath = JsonPathSql::isJsonPath($currencyColumn) ? $currencyColumn : null;
            $multi = $runMultiSeries($currencyColumn, $currencyJsonPath, true, null, null);
            $multiSeries = array_map(
                fn (array $entry): array => $this->decorateSeriesMeta($entry, $proposal, $inCents),
                $multi['multi_series'],
            );

            return new AiChartPreviewResult(
                series: null,
                multiSeries: $multiSeries,
                currencyStatus: $currencyStatus,
                currencyWarning: $currencyWarning,
                truncated: $multi['truncated'],
                bucketCount: $multi['bucket_count'],
                basedOnRowCount: $basedOnRowCount,
            );
        }

        if ($proposal->seriesColumn !== null && $seriesAttr !== null && $proposal->chartType !== ChartType::Donut) {
            $multi = $runMultiSeries($seriesAttr, $seriesJsonPath, false, $seriesColObj, $seriesEnumClass);
            $multiSeries = array_map(
                fn (array $entry): array => $this->decorateSeriesMeta($entry, $proposal, $inCents),
                $multi['multi_series'],
            );

            return new AiChartPreviewResult(
                series: null,
                multiSeries: $multiSeries,
                currencyStatus: $currencyStatus,
                currencyWarning: $currencyWarning,
                truncated: $multi['truncated'],
                bucketCount: $multi['bucket_count'],
                basedOnRowCount: $basedOnRowCount,
            );
        }

        $otherLabel = trans('tabula::tabula.ai.chart_other_bucket');
        $seriesData = $runRollup($otherLabel, $proposal->includeOther && ! $safety['per_bucket_currency']);

        if ($safety['per_bucket_currency']) {
            $seriesData = $this->applyPerBucketCurrencyMetadata($seriesData, $inCents);
        }

        $seriesData = $this->decorateSeriesMeta($seriesData, $proposal, $inCents);

        return new AiChartPreviewResult(
            series: $seriesData,
            multiSeries: [],
            currencyStatus: $currencyStatus,
            currencyWarning: $currencyWarning,
            truncated: (bool) ($seriesData['meta']['truncated'] ?? false),
            bucketCount: is_array($seriesData['points'] ?? null) ? count($seriesData['points']) : 0,
            basedOnRowCount: $basedOnRowCount,
        );
    }

    /**
     * @param  MoneyCell<mixed>|null  $moneyCell
     * @param  list<string>  $distinctCurrencies
     * @return array{
     *     blocked_result: AiChartPreviewResult|null,
     *     currency_status: 'not_applicable'|'single'|'split'|'blocked'|'per_bucket',
     *     currency_warning: AiCurrencyWarning|null,
     *     split_by_currency: bool,
     *     per_bucket_currency: bool,
     * }
     */
    private function evaluateCurrencySafety(
        AiConfig $aiConfig,
        AiChartProposal $proposal,
        ChartSeries $chartSeries,
        string $xAttr,
        ?MoneyCell $moneyCell,
        ?string $currencyColumn,
        ?string $currencyFilterKey,
        array $distinctCurrencies,
        int $basedOnRowCount,
    ): array {
        if ($moneyCell === null || $proposal->aggregate === Aggregate::Count) {
            return [
                'blocked_result' => null,
                'currency_status' => 'not_applicable',
                'currency_warning' => null,
                'split_by_currency' => false,
                'per_bucket_currency' => false,
            ];
        }

        if ($currencyColumn === null) {
            $chartSeries->formatAsMoney($moneyCell->getCurrency());

            return [
                'blocked_result' => null,
                'currency_status' => 'single',
                'currency_warning' => null,
                'split_by_currency' => false,
                'per_bucket_currency' => false,
            ];
        }

        if (count($distinctCurrencies) <= 1) {
            $detected = $distinctCurrencies[0] ?? strtoupper($moneyCell->getCurrency());
            $chartSeries->formatAsMoney($detected);

            return [
                'blocked_result' => null,
                'currency_status' => 'single',
                'currency_warning' => null,
                'split_by_currency' => false,
                'per_bucket_currency' => false,
            ];
        }

        $isPerBucketBar = ($xAttr === $currencyColumn || $proposal->xColumn === $currencyColumn)
            && $proposal->chartType === ChartType::Bar;

        if ($isPerBucketBar) {
            return [
                'blocked_result' => null,
                'currency_status' => 'per_bucket',
                'currency_warning' => new AiCurrencyWarning(
                    code: 'mixed_currencies_per_bucket',
                    message: trans('tabula::tabula.ai.chart_mixed_currencies_per_bucket'),
                    detectedCurrencies: $distinctCurrencies,
                    currencyColumn: $currencyColumn,
                    currencyFilterKey: $currencyFilterKey,
                ),
                'split_by_currency' => false,
                'per_bucket_currency' => true,
            ];
        }

        $policy = $aiConfig->getMultiCurrencyChartPolicy();

        if ($proposal->chartType === ChartType::Donut || $policy === 'require_filter') {
            $warning = new AiCurrencyWarning(
                code: 'mixed_currencies_blocked',
                message: trans('tabula::tabula.ai.chart_mixed_currencies_blocked', [
                    'currencies' => implode(', ', $distinctCurrencies),
                    'type' => $proposal->pieStyle ? 'pie' : $proposal->chartType->value,
                ]),
                detectedCurrencies: $distinctCurrencies,
                currencyColumn: $currencyColumn,
                currencyFilterKey: $currencyFilterKey,
            );

            return [
                'blocked_result' => new AiChartPreviewResult(
                    series: null,
                    multiSeries: [],
                    currencyStatus: 'blocked',
                    currencyWarning: $warning,
                    truncated: false,
                    bucketCount: 0,
                    basedOnRowCount: $basedOnRowCount,
                ),
                'currency_status' => 'blocked',
                'currency_warning' => $warning,
                'split_by_currency' => false,
                'per_bucket_currency' => false,
            ];
        }

        return [
            'blocked_result' => null,
            'currency_status' => 'split',
            'currency_warning' => new AiCurrencyWarning(
                code: 'mixed_currencies_split',
                message: trans('tabula::tabula.ai.chart_mixed_currencies_split', [
                    'currencies' => implode(', ', $distinctCurrencies),
                ]),
                detectedCurrencies: $distinctCurrencies,
                currencyColumn: $currencyColumn,
                currencyFilterKey: $currencyFilterKey,
            ),
            'split_by_currency' => true,
            'per_bucket_currency' => false,
        ];
    }

    /**
     * @param  array<string, mixed>  $seriesData
     * @return array<string, mixed>
     */
    private function applyPerBucketCurrencyMetadata(array $seriesData, ?bool $inCents): array
    {
        $points = is_array($seriesData['points'] ?? null) ? $seriesData['points'] : [];

        foreach ($points as &$point) {
            if (! is_array($point)) {
                continue;
            }

            $key = (string) ($point['key'] ?? '');

            if ($key !== '' && $key !== '__tabula_other__') {
                $point['currency'] = strtoupper($key);
            }
        }
        unset($point);

        $seriesData['points'] = $points;
        $meta = is_array($seriesData['meta'] ?? null) ? $seriesData['meta'] : [];
        $meta['format'] = 'money';

        if ($inCents !== null) {
            $meta['in_cents'] = $inCents;
        }

        $seriesData['meta'] = $meta;

        return $seriesData;
    }

    /**
     * @param  array<string, mixed>  $seriesData
     * @return array<string, mixed>
     */
    private function decorateSeriesMeta(array $seriesData, AiChartProposal $proposal, ?bool $inCents): array
    {
        $meta = is_array($seriesData['meta'] ?? null) ? $seriesData['meta'] : [];
        $meta['composed_by_ai'] = true;

        if ($proposal->pieStyle) {
            $meta['pie_style'] = true;
        }

        if ($inCents !== null && (($meta['format'] ?? null) === 'money')) {
            $meta['in_cents'] = $inCents;
        }

        $seriesData['meta'] = $meta;

        return $seriesData;
    }

    private function resolveCurrencyFilterKey(AiTableSchema $schema, ?string $metricColumn): ?string
    {
        if ($metricColumn === null) {
            return null;
        }

        foreach ($schema->chartMetrics as $metric) {
            if ($metric['key'] === $metricColumn) {
                return $metric['currency_filter_key'];
            }
        }

        return null;
    }
}
