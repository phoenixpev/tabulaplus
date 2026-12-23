<?php

declare(strict_types=1);

namespace Tabula\Comparison;

use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use ReflectionFunction;
use ReflectionNamedType;
use Tabula\Columns\Column;
use Tabula\Columns\FormulaColumn;
use Tabula\Components\Cells\MoneyCell;
use Tabula\Contracts\DataSource;
use Tabula\DataSources\CollectionDataSource;
use Tabula\DataSources\QueryBuilderDataSource;
use Tabula\Enums\ComparisonFormat;
use Tabula\Enums\ComparisonMode;
use Tabula\Enums\ComparisonPolarity;
use Tabula\Enums\SummaryScope;
use Tabula\Enums\ZeroBaselineBehavior;
use Tabula\Filters\DateRangeFilter;
use Tabula\Fx\FxExecutionContext;
use Tabula\Fx\FxManager;
use Tabula\Fx\FxRateKey;
use Tabula\Fx\FxSqlCompiler;
use Tabula\Grouping\GroupSummaryResolver;
use Tabula\Grouping\RowGroup;
use Tabula\Query\DateWindowResolver;
use Tabula\Query\SqlQueryHelpers;
use Tabula\Query\SqlSummaryCompiler;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Summaries\Average;
use Tabula\Summaries\Count;
use Tabula\Summaries\Max;
use Tabula\Summaries\Min;
use Tabula\Summaries\Summarizer;
use Tabula\Support\ContainerConfig;
use Tabula\Support\JsonPathSql;
use Tabula\Support\ScalarNormalizer;
use Tabula\Views\Modes\GanttView;
use Tabula\Views\Modes\TableViewMode;
use Throwable;

/**
 * Orchestrates server-authoritative Period-over-Period comparison queries across summaries, groups, and entity rows.
 */
final class PeriodComparisonResolver
{
    /**
     * Resolve active comparison metadata, summary comparisons, group comparisons, and per-page entity row comparisons.
     *
     * @param  array<string, list<array<string, mixed>>>  $summaries
     * @param  list<array<string, mixed>>  $groups
     * @param  Collection<int, mixed>  $pageModels
     * @param  list<RowGroup>  $activeGroups
     * @return array{
     *     meta: array<string, mixed>|null,
     *     summaries: array<string, list<array<string, mixed>>>,
     *     groups: list<array<string, mixed>>,
     *     row_comparisons: array<string, array<string, array<string, mixed>>>,
     * }
     */
    public function resolve(
        TableQueryEngine $engine,
        TableQueryContext $context,
        array $summaries,
        array $groups,
        Collection $pageModels,
        ?RowGroup $activeGroup = null,
        ?DataSource $customDataSource = null,
        ?FxExecutionContext $fxContext = null,
        array $activeGroups = [],
    ): array {
        $resolved = $this->resolveWindowOrInactive($context, $customDataSource);

        if (! $resolved['active']) {
            return [
                'meta' => $resolved['meta'],
                'summaries' => $summaries,
                'groups' => $groups,
                'row_comparisons' => [],
            ];
        }

        /** @var PeriodComparisonConfig $comparisonConfig */
        $comparisonConfig = $resolved['config'];
        /** @var array<string, mixed> $window */
        $window = $resolved['window'];
        /** @var DateRangeFilter|null $dateFilter */
        $dateFilter = $resolved['filter'];
        $activeDateFilterKey = $resolved['filter_key'];
        $useWhereDate = $resolved['use_where_date'];
        /** @var TableViewMode|null $activeViewMode */
        $activeViewMode = $resolved['view_mode'];

        $priorCollection = null;
        $currentCollection = null;
        $priorQuery = null;

        if ($customDataSource instanceof CollectionDataSource) {
            $tz = $context->state->timezone !== '' ? $context->state->timezone : 'UTC';
            $scopedExcl = $customDataSource->resolveScopedCollectionExcludingFilter($context, $activeDateFilterKey);
            $priorCollection = $customDataSource->filterCollectionByDateWindow(
                rows: $scopedExcl,
                dateColumn: $window['date_column'],
                utcStart: $window['compare_utc_start'],
                utcEnd: $window['compare_utc_end'],
                useWhereDate: $useWhereDate,
                timezone: $tz,
                localStart: $window['compare_start'],
                localEnd: $window['compare_end'],
            );
            $currentCollection = $customDataSource->filterCollectionByDateWindow(
                rows: $scopedExcl,
                dateColumn: $window['date_column'],
                utcStart: $window['current_utc_start'],
                utcEnd: $window['current_utc_end'],
                useWhereDate: $useWhereDate,
                timezone: $tz,
                localStart: $window['current_start'],
                localEnd: $window['current_end'],
            );
        } else {
            $priorQuery = $this->buildPriorQuery(
                engine: $engine,
                context: $context,
                window: $window,
                dateFilter: $dateFilter,
                activeDateFilterKey: $activeDateFilterKey,
                useWhereDate: $useWhereDate,
                activeViewMode: $activeViewMode,
                customDataSource: $customDataSource,
            );
        }

        $priorFxContext = ($fxContext !== null && $fxContext->active)
            ? $this->resolvePriorFxContext($engine, $context, $fxContext, $priorQuery, $priorCollection)
            : null;

        if ($comparisonConfig->shouldCompareSummaries() && $summaries !== []) {
            $summaries = $this->resolveFooterComparisons(
                engine: $engine,
                context: $context,
                config: $comparisonConfig,
                window: $window,
                summaries: $summaries,
                priorQuery: $priorQuery,
                priorCollection: $priorCollection,
                currentCollection: $currentCollection,
                dateFilter: $dateFilter,
                activeDateFilterKey: $activeDateFilterKey,
                useWhereDate: $useWhereDate,
                activeViewMode: $activeViewMode,
                customDataSource: $customDataSource,
                fxContext: $fxContext,
                priorFxContext: $priorFxContext,
            );
        }

        $effectiveGroups = $activeGroups !== []
            ? array_values($activeGroups)
            : ($activeGroup !== null ? [$activeGroup] : []);

        if ($comparisonConfig->shouldCompareGroups() && $groups !== [] && $effectiveGroups !== []) {
            $groups = $this->resolveGroupComparisons(
                engine: $engine,
                context: $context,
                config: $comparisonConfig,
                window: $window,
                groups: $groups,
                activeGroups: $effectiveGroups,
                priorQuery: $priorQuery,
                priorCollection: $priorCollection,
                currentCollection: $currentCollection,
                dateFilter: $dateFilter,
                activeDateFilterKey: $activeDateFilterKey,
                useWhereDate: $useWhereDate,
                activeViewMode: $activeViewMode,
                customDataSource: $customDataSource,
                fxContext: $fxContext,
                priorFxContext: $priorFxContext,
            );
        }

        $rowComparisons = [];

        if ($comparisonConfig->hasRowKeyMatcher() && $pageModels->isNotEmpty()) {
            $rowComparisons = $this->resolveRowComparisonsForModels(
                engine: $engine,
                context: $context,
                config: $comparisonConfig,
                window: $window,
                models: $pageModels->all(),
                columns: $context->visibleColumns,
                priorQuery: $priorQuery,
                priorCollection: $priorCollection,
                currentCollection: $currentCollection,
                dateFilter: $dateFilter,
                activeDateFilterKey: $activeDateFilterKey,
                useWhereDate: $useWhereDate,
                activeViewMode: $activeViewMode,
                customDataSource: $customDataSource,
                includeSparklines: true,
                fxContext: $fxContext,
                priorFxContext: $priorFxContext,
            );
        }

        return [
            'meta' => $resolved['meta'],
            'summaries' => $summaries,
            'groups' => $groups,
            'row_comparisons' => $rowComparisons,
        ];
    }

    /**
     * Resolve active comparison metadata and window without running queries (also used by ExportRunner).
     *
     * @param  DataSource<mixed>|null  $customDataSource
     * @return array{
     *     active: bool,
     *     meta: array<string, mixed>|null,
     *     config?: PeriodComparisonConfig,
     *     window?: array<string, mixed>,
     *     filter?: DateRangeFilter|null,
     *     filter_key?: string|null,
     *     use_where_date?: bool,
     *     view_mode?: TableViewMode|null,
     * }
     */
    public function resolveWindowOrInactive(TableQueryContext $context, ?DataSource $customDataSource = null): array
    {
        $comparisonConfig = $context->config->getPeriodComparisonConfig();

        if ($comparisonConfig === null || ! $comparisonConfig->isAuthorized($context->request)) {
            return ['active' => false, 'meta' => null];
        }

        $modeValue = $context->state->compare;
        $mode = $modeValue !== null ? ComparisonMode::tryFrom($modeValue) : ComparisonMode::Off;

        if ($mode === null || $mode === ComparisonMode::Off) {
            return ['active' => false, 'meta' => null];
        }

        if (! $comparisonConfig->allowsMode($mode)) {
            return ['active' => false, 'meta' => null];
        }

        if (
            $customDataSource !== null
            && ! $customDataSource instanceof QueryBuilderDataSource
            && ! $customDataSource instanceof CollectionDataSource
        ) {
            return [
                'active' => false,
                'meta' => [
                    'active' => false,
                    'mode' => $mode->value,
                    'inactive_reason' => 'unsupported_datasource',
                    'source' => null,
                ],
            ];
        }

        $tz = $context->state->timezone !== '' ? $context->state->timezone : 'UTC';
        $source = $this->resolveActiveDateSource($context, $comparisonConfig, $tz);

        if ($source['inactive_reason'] !== null) {
            return [
                'active' => false,
                'meta' => [
                    'active' => false,
                    'mode' => $mode->value,
                    'inactive_reason' => $source['inactive_reason'],
                    'source' => null,
                ],
            ];
        }

        /** @var CarbonImmutable $startLocal */
        $startLocal = $source['start_local'];
        /** @var CarbonImmutable $endLocal */
        $endLocal = $source['end_local'];

        $window = DateWindowResolver::resolveComparisonWindow(
            currentStartLocal: $startLocal,
            currentEndLocal: $endLocal,
            mode: $mode,
            dateColumn: $source['date_column'],
            source: $source['source'],
            customStartRaw: $context->state->compareStart,
            customEndRaw: $context->state->compareEnd,
            customOffsetDays: $comparisonConfig->getCustomOffsetDays(),
        );

        return [
            'active' => true,
            'meta' => [
                'active' => true,
                'mode' => $mode->value,
                'inactive_reason' => null,
                'source' => $window['source'],
                'current_start' => $window['current_start'],
                'current_end' => $window['current_end'],
                'current_label' => $window['current_label'],
                'compare_start' => $window['compare_start'],
                'compare_end' => $window['compare_end'],
                'compare_label' => $window['compare_label'],
                'span_days' => $window['span_days'],
            ],
            'config' => $comparisonConfig,
            'window' => $window,
            'filter' => $source['filter'],
            'filter_key' => $source['filter_key'],
            'use_where_date' => $source['use_where_date'],
            'view_mode' => $source['view_mode'],
        ];
    }

    /**
     * Resolve batched prior/delta/delta% metrics for an export chunk of rows (O(1) query per chunk).
     *
     * @param  list<mixed>  $chunkRows
     * @param  list<Column<mixed>>  $exportColumns
     * @param  DataSource<mixed>|null  $customDataSource
     * @return array<string, array<string, array<string, mixed>>>
     */
    public function resolveForRowChunk(
        TableQueryEngine $engine,
        TableQueryContext $context,
        array $chunkRows,
        array $exportColumns,
        ?DataSource $customDataSource = null,
        ?FxExecutionContext $fxContext = null,
    ): array {
        if ($chunkRows === []) {
            return [];
        }

        $resolved = $this->resolveWindowOrInactive($context, $customDataSource);

        if (! $resolved['active']) {
            return [];
        }

        /** @var PeriodComparisonConfig $comparisonConfig */
        $comparisonConfig = $resolved['config'];

        if (! $comparisonConfig->hasRowKeyMatcher()) {
            return [];
        }

        /** @var array<string, mixed> $window */
        $window = $resolved['window'];
        /** @var DateRangeFilter|null $dateFilter */
        $dateFilter = $resolved['filter'];
        $activeDateFilterKey = $resolved['filter_key'];
        $useWhereDate = $resolved['use_where_date'];
        /** @var TableViewMode|null $activeViewMode */
        $activeViewMode = $resolved['view_mode'];

        $priorCollection = null;
        $priorQuery = null;

        if ($customDataSource instanceof CollectionDataSource) {
            $tz = $context->state->timezone !== '' ? $context->state->timezone : 'UTC';
            $scopedExcl = $customDataSource->resolveScopedCollectionExcludingFilter($context, $activeDateFilterKey);
            $priorCollection = $customDataSource->filterCollectionByDateWindow(
                rows: $scopedExcl,
                dateColumn: $window['date_column'],
                utcStart: $window['compare_utc_start'],
                utcEnd: $window['compare_utc_end'],
                useWhereDate: $useWhereDate,
                timezone: $tz,
                localStart: $window['compare_start'],
                localEnd: $window['compare_end'],
            );
        } else {
            $priorQuery = $this->buildPriorQuery(
                engine: $engine,
                context: $context,
                window: $window,
                dateFilter: $dateFilter,
                activeDateFilterKey: $activeDateFilterKey,
                useWhereDate: $useWhereDate,
                activeViewMode: $activeViewMode,
                customDataSource: $customDataSource,
            );
        }

        $priorFxContext = ($fxContext !== null && $fxContext->active)
            ? $this->resolvePriorFxContext($engine, $context, $fxContext, $priorQuery, $priorCollection)
            : null;

        $maxBatch = ContainerConfig::int('tabula.period_comparison.max_row_matcher_keys', 250, 1);
        $merged = [];

        foreach (array_chunk($chunkRows, max(1, $maxBatch)) as $batch) {
            $batchResult = $this->resolveRowComparisonsForModels(
                engine: $engine,
                context: $context,
                config: $comparisonConfig,
                window: $window,
                models: $batch,
                columns: $exportColumns,
                priorQuery: $priorQuery,
                priorCollection: $priorCollection,
                currentCollection: null,
                dateFilter: $dateFilter,
                activeDateFilterKey: $activeDateFilterKey,
                useWhereDate: $useWhereDate,
                activeViewMode: $activeViewMode,
                customDataSource: $customDataSource,
                includeSparklines: false,
                fxContext: $fxContext,
                priorFxContext: $priorFxContext,
            );

            foreach ($batchResult as $rowKeyStr => $cols) {
                $merged[$rowKeyStr] = $cols;
            }
        }

        return $merged;
    }

    /**
     * @return array{
     *     inactive_reason: string|null,
     *     source: 'date_filter'|'date_window',
     *     date_column: string,
     *     start_local: CarbonImmutable|null,
     *     end_local: CarbonImmutable|null,
     *     filter: DateRangeFilter|null,
     *     filter_key: string|null,
     *     use_where_date: bool,
     *     view_mode: TableViewMode|null,
     * }
     */
    private function resolveActiveDateSource(
        TableQueryContext $context,
        PeriodComparisonConfig $config,
        string $timezone,
    ): array {
        $activeMode = TableQueryEngine::resolveActiveViewMode($context);

        if ($activeMode !== null && $activeMode->isDatePaginated()) {
            $resolved = DateWindowResolver::resolve($context, $activeMode);
            $dateCol = $config->getDateColumn() ?? $resolved['date_column'];
            $parsedStart = DateWindowResolver::parseStrictIsoDate($resolved['start'], $timezone);
            $parsedEnd = DateWindowResolver::parseStrictIsoDate($resolved['end'], $timezone);

            if ($parsedStart === null || $parsedEnd === null || $dateCol === '') {
                return [
                    'inactive_reason' => 'no_active_date_range',
                    'source' => 'date_window',
                    'date_column' => '',
                    'start_local' => null,
                    'end_local' => null,
                    'filter' => null,
                    'filter_key' => null,
                    'use_where_date' => false,
                    'view_mode' => $activeMode,
                ];
            }

            return [
                'inactive_reason' => null,
                'source' => 'date_window',
                'date_column' => $dateCol,
                'start_local' => $parsedStart->startOfDay(),
                'end_local' => $parsedEnd->endOfDay(),
                'filter' => null,
                'filter_key' => null,
                'use_where_date' => false,
                'view_mode' => $activeMode,
            ];
        }

        $dateFilter = $this->findLinkedDateRangeFilter($context, $config->getDateFilterKey());

        if ($dateFilter !== null) {
            $filterKey = $dateFilter->getKey();
            $filterValue = $context->state->filters[$filterKey] ?? null;

            if (! is_array($filterValue) || $filterValue === []) {
                return [
                    'inactive_reason' => 'no_active_date_range',
                    'source' => 'date_filter',
                    'date_column' => '',
                    'start_local' => null,
                    'end_local' => null,
                    'filter' => $dateFilter,
                    'filter_key' => $filterKey,
                    'use_where_date' => $dateFilter->usesWhereDate(),
                    'view_mode' => null,
                ];
            }

            [$startLocal, $endLocal] = $dateFilter->resolveLocalBounds($filterValue, $context->state->now, $timezone);

            if ($startLocal === null && $endLocal === null) {
                return [
                    'inactive_reason' => 'no_active_date_range',
                    'source' => 'date_filter',
                    'date_column' => '',
                    'start_local' => null,
                    'end_local' => null,
                    'filter' => $dateFilter,
                    'filter_key' => $filterKey,
                    'use_where_date' => $dateFilter->usesWhereDate(),
                    'view_mode' => null,
                ];
            }

            if ($startLocal === null || $endLocal === null) {
                return [
                    'inactive_reason' => 'open_ended_date_range',
                    'source' => 'date_filter',
                    'date_column' => '',
                    'start_local' => null,
                    'end_local' => null,
                    'filter' => $dateFilter,
                    'filter_key' => $filterKey,
                    'use_where_date' => $dateFilter->usesWhereDate(),
                    'view_mode' => null,
                ];
            }

            if ($endLocal->lt($startLocal)) {
                $endLocal = $startLocal->endOfDay();
            }

            $dateCol = $config->getDateColumn() ?? $dateFilter->getJsonPath() ?? $dateFilter->getColumn();

            if ($dateCol === '') {
                return [
                    'inactive_reason' => 'no_active_date_range',
                    'source' => 'date_filter',
                    'date_column' => '',
                    'start_local' => null,
                    'end_local' => null,
                    'filter' => $dateFilter,
                    'filter_key' => $filterKey,
                    'use_where_date' => $dateFilter->usesWhereDate(),
                    'view_mode' => null,
                ];
            }

            return [
                'inactive_reason' => null,
                'source' => 'date_filter',
                'date_column' => $dateCol,
                'start_local' => $startLocal->startOfDay(),
                'end_local' => $endLocal->endOfDay(),
                'filter' => $dateFilter,
                'filter_key' => $filterKey,
                'use_where_date' => $dateFilter->usesWhereDate(),
                'view_mode' => null,
            ];
        }

        return [
            'inactive_reason' => 'no_active_date_range',
            'source' => 'date_filter',
            'date_column' => '',
            'start_local' => null,
            'end_local' => null,
            'filter' => null,
            'filter_key' => null,
            'use_where_date' => false,
            'view_mode' => null,
        ];
    }

    private function findLinkedDateRangeFilter(TableQueryContext $context, ?string $preferredKey): ?DateRangeFilter
    {
        $candidates = [];

        foreach ($context->visibleFilters as $filter) {
            if (! $filter instanceof DateRangeFilter) {
                continue;
            }

            if ($preferredKey !== null && $filter->getKey() === $preferredKey) {
                return $filter;
            }

            $candidates[] = $filter;
        }

        if ($preferredKey !== null) {
            return null;
        }

        return count($candidates) === 1 ? $candidates[0] : null;
    }

    /**
     * @param  array<string, mixed>  $window
     * @param  DataSource<mixed>|null  $customDataSource
     * @return EloquentBuilder<Model>|QueryBuilder
     */
    private function buildPriorQuery(
        TableQueryEngine $engine,
        TableQueryContext $context,
        array $window,
        ?DateRangeFilter $dateFilter,
        ?string $activeDateFilterKey,
        bool $useWhereDate,
        ?TableViewMode $activeViewMode,
        ?DataSource $customDataSource,
    ): EloquentBuilder|QueryBuilder {
        $query = $customDataSource instanceof QueryBuilderDataSource
            ? $customDataSource->buildScopedQueryForComparison($context, $activeDateFilterKey)
            : $engine->buildScopedQuery(
                context: $context,
                forListing: false,
                applyTab: true,
                applySearchAndFilters: true,
                excludeFilterKey: $activeDateFilterKey,
            );

        $this->applyWindowBounds(
            query: $query,
            window: $window,
            dateFilter: $dateFilter,
            useWhereDate: $useWhereDate,
            viewMode: $activeViewMode,
            context: $context,
            isCurrentPeriod: false,
        );

        return $query;
    }

    /**
     * @param  array<string, mixed>  $window
     * @param  DataSource<mixed>|null  $customDataSource
     * @return EloquentBuilder<Model>|QueryBuilder
     */
    private function buildCurrentWindowQuery(
        TableQueryEngine $engine,
        TableQueryContext $context,
        array $window,
        ?DateRangeFilter $dateFilter,
        bool $useWhereDate,
        ?TableViewMode $activeViewMode,
        ?DataSource $customDataSource,
    ): EloquentBuilder|QueryBuilder {
        $query = $customDataSource instanceof QueryBuilderDataSource
            ? $customDataSource->buildScopedQueryForComparison($context)
            : $engine->buildScopedQuery(
                context: $context,
                forListing: false,
                applyTab: true,
                applySearchAndFilters: true,
            );

        if ($activeViewMode !== null && $activeViewMode->isDatePaginated()) {
            $this->applyWindowBounds(
                query: $query,
                window: $window,
                dateFilter: $dateFilter,
                useWhereDate: $useWhereDate,
                viewMode: $activeViewMode,
                context: $context,
                isCurrentPeriod: true,
            );
        }

        return $query;
    }

    /**
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     * @param  array<string, mixed>  $window
     */
    private function applyWindowBounds(
        EloquentBuilder|QueryBuilder $query,
        array $window,
        ?DateRangeFilter $dateFilter,
        bool $useWhereDate,
        ?TableViewMode $viewMode,
        TableQueryContext $context,
        bool $isCurrentPeriod,
    ): void {
        $startStr = $isCurrentPeriod ? $window['current_start'] : $window['compare_start'];
        $endStr = $isCurrentPeriod ? $window['current_end'] : $window['compare_end'];
        $utcStart = $isCurrentPeriod ? $window['current_utc_start'] : $window['compare_utc_start'];
        $utcEnd = $isCurrentPeriod ? $window['current_utc_end'] : $window['compare_utc_end'];

        $callback = $dateFilter?->getQueryCallback();

        if ($callback !== null && $this->callbackAcceptsBuilder($callback, $query)) {
            $callback($query, ['from' => $startStr, 'to' => $endStr], $context);

            return;
        }

        if ($viewMode instanceof GanttView && $viewMode->getEndDateColumn() !== null) {
            if ($isCurrentPeriod) {
                DateWindowResolver::applyOverlapRangeToQuery($query, $context, $viewMode, $viewMode->getStartDateColumn(), $viewMode->getEndDateColumn());

                return;
            }

            $this->applyExplicitOverlapBounds(
                query: $query,
                startColumn: $viewMode->getStartDateColumn(),
                endColumn: $viewMode->getEndDateColumn(),
                utcStart: $utcStart,
                utcEnd: $utcEnd,
            );

            return;
        }

        DateWindowResolver::applyExplicitBoundsToQuery(
            query: $query,
            dateColumn: $window['date_column'],
            utcStart: $utcStart,
            utcEnd: $utcEnd,
            useWhereDate: $useWhereDate,
            localStart: $startStr,
            localEnd: $endStr,
        );
    }

    private function callbackAcceptsBuilder(Closure $callback, EloquentBuilder|QueryBuilder $query): bool
    {
        if ($query instanceof EloquentBuilder) {
            return true;
        }

        $params = (new ReflectionFunction($callback))->getParameters();

        if ($params === []) {
            return true;
        }

        $type = $params[0]->getType();

        return ! ($type instanceof ReflectionNamedType && $type->getName() === EloquentBuilder::class);
    }

    private function applyExplicitOverlapBounds(
        EloquentBuilder|QueryBuilder $query,
        string $startColumn,
        string $endColumn,
        CarbonImmutable $utcStart,
        CarbonImmutable $utcEnd,
    ): void {
        $utcStartStr = $utcStart->setMicrosecond(0)->utc()->toDateTimeString();
        $utcEndStr = $utcEnd->setMicrosecond(0)->utc()->toDateTimeString();
        $startIsJson = JsonPathSql::isJsonPath($startColumn);
        $endIsJson = JsonPathSql::isJsonPath($endColumn);

        $qualify = static fn (string $col): string => $query instanceof EloquentBuilder
            ? $query->getModel()->qualifyColumn($col)
            : $col;

        if ($startIsJson) {
            $startExpr = JsonPathSql::extract($query, $startColumn);
            $query->whereRaw("{$startExpr} <= ?", [$utcEndStr]);
        } else {
            $query->where($qualify($startColumn), '<=', $utcEndStr);
        }

        $query->where(static function (EloquentBuilder|QueryBuilder $nested) use (
            $query,
            $startColumn,
            $endColumn,
            $startIsJson,
            $endIsJson,
            $qualify,
            $utcStartStr,
        ): void {
            if ($endIsJson) {
                $endExpr = JsonPathSql::extract($query, $endColumn);
                $nested->whereRaw("{$endExpr} >= ?", [$utcStartStr])
                    ->orWhere(static function (EloquentBuilder|QueryBuilder $open) use ($query, $endExpr, $startColumn, $startIsJson, $qualify, $utcStartStr): void {
                        $open->whereRaw("{$endExpr} IS NULL");

                        if ($startIsJson) {
                            $startExpr = JsonPathSql::extract($query, $startColumn);
                            $open->whereRaw("{$startExpr} >= ?", [$utcStartStr]);
                        } else {
                            $open->where($qualify($startColumn), '>=', $utcStartStr);
                        }
                    });

                return;
            }

            $qualifiedEnd = $qualify($endColumn);
            $nested->where($qualifiedEnd, '>=', $utcStartStr)
                ->orWhere(static function (EloquentBuilder|QueryBuilder $open) use ($query, $qualifiedEnd, $startColumn, $startIsJson, $qualify, $utcStartStr): void {
                    $open->whereNull($qualifiedEnd);

                    if ($startIsJson) {
                        $startExpr = JsonPathSql::extract($query, $startColumn);
                        $open->whereRaw("{$startExpr} >= ?", [$utcStartStr]);
                    } else {
                        $open->where($qualify($startColumn), '>=', $utcStartStr);
                    }
                });
        });
    }

    /**
     * @param  array<string, mixed>  $window
     * @param  array<string, list<array<string, mixed>>>  $summaries
     * @param  EloquentBuilder<Model>|QueryBuilder|null  $priorQuery
     * @param  Collection<int, mixed>|null  $priorCollection
     * @param  Collection<int, mixed>|null  $currentCollection
     * @param  DataSource<mixed>|null  $customDataSource
     * @return array<string, list<array<string, mixed>>>
     */
    private function resolveFooterComparisons(
        TableQueryEngine $engine,
        TableQueryContext $context,
        PeriodComparisonConfig $config,
        array $window,
        array $summaries,
        EloquentBuilder|QueryBuilder|null $priorQuery,
        ?Collection $priorCollection,
        ?Collection $currentCollection,
        ?DateRangeFilter $dateFilter,
        ?string $activeDateFilterKey,
        bool $useWhereDate,
        ?TableViewMode $activeViewMode,
        ?DataSource $customDataSource,
        ?FxExecutionContext $fxContext = null,
        ?FxExecutionContext $priorFxContext = null,
    ): array {
        $columnsByKey = [];

        foreach ($context->visibleColumns as $column) {
            if ($column instanceof FormulaColumn) {
                $column->activateRequest($context->request);
            }

            $columnsByKey[$column->getKey()] = $column;
        }

        /** @var list<Column<mixed>> $comparableColumns */
        $comparableColumns = [];
        /** @var list<array{
         *     colKey: string,
         *     entryIndex: int,
         *     sumIndex: int,
         *     column: Column<mixed>,
         *     summarizer: Summarizer,
         *     polarity: ComparisonPolarity,
         *     format: ComparisonFormat,
         *     zeroBaseline: ZeroBaselineBehavior,
         *     coerceZero: bool,
         *     isMultiCurrency: bool,
         *     currencyColumn: string|null,
         *     sparklineRequested: bool,
         *     aggFn: string|null,
         * }> $targets */
        $targets = [];

        foreach ($summaries as $colKey => $entries) {
            $column = $columnsByKey[$colKey] ?? null;

            if ($column === null || $column->isSensitive() || $column->isComparisonExcluded()) {
                continue;
            }

            /** @var list<array{idx: int, summarizer: Summarizer}> $filteredSummarizers */
            $filteredSummarizers = [];

            foreach ($column->getSummarizers() as $idx => $summarizer) {
                if (in_array($summarizer->getScope(), [SummaryScope::Filtered, SummaryScope::Both], true)) {
                    $filteredSummarizers[] = ['idx' => $idx, 'summarizer' => $summarizer];
                }
            }

            $filteredCursor = 0;
            $columnAdded = false;

            foreach ($entries as $entryIndex => $entry) {
                if (($entry['scope'] ?? null) !== SummaryScope::Filtered->value) {
                    continue;
                }

                $sumMeta = $filteredSummarizers[$filteredCursor] ?? null;
                $filteredCursor++;

                if ($sumMeta === null) {
                    continue;
                }

                $summarizer = $sumMeta['summarizer'];
                $sumIdx = $sumMeta['idx'];

                if ($summarizer->isComparisonExcluded()) {
                    continue;
                }

                $sumRule = $summarizer->getComparisonRule();
                $colRule = $column->getComparisonRule();

                if ($sumRule !== null && ! $sumRule->isEnabled()) {
                    continue;
                }

                if ($colRule !== null && ! $colRule->isEnabled()) {
                    continue;
                }

                $polarity = $sumRule?->getRawPolarity() ?? $colRule?->getRawPolarity() ?? $config->getDefaultPolarity();
                $format = $sumRule?->getRawFormat() ?? $colRule?->getRawFormat() ?? $config->getDefaultFormat();
                $zeroBaseline = $sumRule?->getRawZeroBaseline() ?? $colRule?->getRawZeroBaseline() ?? $config->getZeroBaselineBehavior();
                $sparklineRequested = $config->getSparklineBuckets() >= 4
                    && ($sumRule?->getRawSparkline() ?? $colRule?->getRawSparkline() ?? true);

                $component = $column->getComponent();
                $currencyColumn = $component instanceof MoneyCell ? $component->getCurrencyColumn() : null;
                $fxConsolidated = $fxContext !== null
                    && $fxContext->active
                    && $component instanceof MoneyCell
                    && ($entry['fx_normalized'] ?? false) === true
                    && ! is_array($entry['value'] ?? null);
                $isMultiCurrency = $fxConsolidated
                    ? false
                    : ($summarizer->isGroupByCurrency()
                        || ($currencyColumn !== null)
                        || is_array($entry['value'] ?? null));

                $aggFn = SqlSummaryCompiler::resolveSqlFunction($summarizer);
                $coerceZero = ! ($summarizer instanceof Average || $summarizer instanceof Min || $summarizer instanceof Max);

                if (! $columnAdded) {
                    $comparableColumns[] = $column;
                    $columnAdded = true;
                }

                $targets[] = [
                    'colKey' => $colKey,
                    'entryIndex' => $entryIndex,
                    'sumIndex' => $sumIdx,
                    'column' => $column,
                    'summarizer' => $summarizer,
                    'polarity' => $polarity,
                    'format' => $format,
                    'zeroBaseline' => $zeroBaseline,
                    'coerceZero' => $coerceZero,
                    'isMultiCurrency' => $isMultiCurrency,
                    'currencyColumn' => $currencyColumn,
                    'sparklineRequested' => $sparklineRequested,
                    'aggFn' => $aggFn,
                ];
            }
        }

        if ($targets === []) {
            return $summaries;
        }

        $priorValues = $this->executePriorFooterSummaries(
            priorQuery: $priorQuery,
            priorCollection: $priorCollection,
            customDataSource: $customDataSource,
            context: $context,
            comparableColumns: $comparableColumns,
            targets: $targets,
            priorFxContext: $priorFxContext,
        );

        // If a currencyColumn MoneyCell forgot ->groupByCurrency(), backfill segregated current currencies cleanly.
        $currentCurrencyOverrides = [];
        $needsCurrentCurrencyFallback = [];

        foreach ($targets as $target) {
            $currEntryVal = $summaries[$target['colKey']][$target['entryIndex']]['value'] ?? null;

            if ($target['isMultiCurrency'] && ! is_array($currEntryVal) && $target['currencyColumn'] !== null && $target['aggFn'] !== null) {
                $needsCurrentCurrencyFallback[] = $target;
            }
        }

        if ($needsCurrentCurrencyFallback !== []) {
            $currentQuery = $priorQuery !== null
                ? $this->buildCurrentWindowQuery($engine, $context, $window, $dateFilter, $useWhereDate, $activeViewMode, $customDataSource)
                : null;
            $currentCurrencyOverrides = $this->executeCurrencyBreakdownSummaries(
                query: $currentQuery,
                collection: $currentCollection,
                customDataSource: $customDataSource,
                context: $context,
                targets: $needsCurrentCurrencyFallback,
            );
        }

        // Compute batched intra-window sparklines only for eligible single-currency / scalar summary metrics.
        $sparklineTargets = [];

        foreach ($targets as $targetIdx => $target) {
            if (! $target['sparklineRequested'] || $target['aggFn'] === null) {
                continue;
            }

            $key = "{$target['colKey']}:{$target['sumIndex']}";
            $currVal = $currentCurrencyOverrides[$key] ?? ($summaries[$target['colKey']][$target['entryIndex']]['value'] ?? null);
            $priorVal = $priorValues[$key] ?? null;

            if (is_array($currVal) || is_array($priorVal)) {
                $allCurrCount = count(array_unique([
                    ...(is_array($currVal) ? array_keys($currVal) : []),
                    ...(is_array($priorVal) ? array_keys($priorVal) : []),
                ]));

                if ($allCurrCount > 1) {
                    continue;
                }
            }

            $sparklineTargets[] = [
                'key' => $key,
                'targetIdx' => $targetIdx,
                'column' => $target['column'],
                'aggregate' => $target['summarizer']->aggregateName(),
                'aggFn' => $target['aggFn'],
            ];
        }

        $sparklinesByKey = $sparklineTargets !== []
            ? $this->computeFooterSparklines(
                engine: $engine,
                context: $context,
                config: $config,
                window: $window,
                sparklineTargets: $sparklineTargets,
                currentCollection: $currentCollection,
                dateFilter: $dateFilter,
                useWhereDate: $useWhereDate,
                activeViewMode: $activeViewMode,
                customDataSource: $customDataSource,
                fxContext: $fxContext,
            )
            : [];

        $infinityCap = $config->getInfinityCapPercent();

        foreach ($targets as $target) {
            $colKey = $target['colKey'];
            $entryIndex = $target['entryIndex'];
            $sumKey = "{$colKey}:{$target['sumIndex']}";

            $currentRaw = $currentCurrencyOverrides[$sumKey] ?? ($summaries[$colKey][$entryIndex]['value'] ?? null);
            $priorRaw = $priorValues[$sumKey] ?? null;
            $sparkline = $sparklinesByKey[$sumKey] ?? null;

            if ($target['isMultiCurrency'] && (is_array($currentRaw) || is_array($priorRaw))) {
                $currMap = is_array($currentRaw)
                    ? $this->normalizeCurrencyMap($currentRaw)
                    : $this->scalarToSingleCurrencyMap($currentRaw, $target['column']);
                $priorMap = is_array($priorRaw)
                    ? $this->normalizeCurrencyMap($priorRaw)
                    : $this->scalarToSingleCurrencyMap($priorRaw, $target['column']);

                $singleSparklines = (count(array_unique([...array_keys($currMap), ...array_keys($priorMap)])) === 1 && $sparkline !== null)
                    ? [array_key_first($currMap) ?? array_key_first($priorMap) => $sparkline]
                    : null;

                $summaries[$colKey][$entryIndex]['comparison'] = VarianceCalculator::computeMultiCurrency(
                    currentByCurrency: $currMap,
                    priorByCurrency: $priorMap,
                    polarity: $target['polarity'],
                    format: $target['format'],
                    zeroBaseline: $target['zeroBaseline'],
                    infinityCapPercent: $infinityCap,
                    coerceNullPriorToZero: $target['coerceZero'],
                    sparklineRequested: $target['sparklineRequested'],
                    sparklinesByCurrency: $singleSparklines,
                );

                continue;
            }

            $metric = VarianceCalculator::compute(
                current: $this->toNumericOrNull($currentRaw),
                prior: $this->toNumericOrNull($priorRaw),
                polarity: $target['polarity'],
                zeroBaseline: $target['zeroBaseline'],
                infinityCapPercent: $infinityCap,
                coerceNullPriorToZero: $target['coerceZero'],
            );
            $metric['polarity'] = $target['polarity']->value;
            $metric['format'] = $target['format']->value;

            if ($sparkline !== null) {
                $metric['sparkline'] = $sparkline;
            }

            $summaries[$colKey][$entryIndex]['comparison'] = $metric;
        }

        return $summaries;
    }

    /**
     * @param  list<Column<mixed>>  $comparableColumns
     * @param  list<array<string, mixed>>  $targets
     * @return array<string, mixed>
     */
    private function executePriorFooterSummaries(
        EloquentBuilder|QueryBuilder|null $priorQuery,
        ?Collection $priorCollection,
        ?DataSource $customDataSource,
        TableQueryContext $context,
        array $comparableColumns,
        array $targets,
        ?FxExecutionContext $priorFxContext = null,
    ): array {
        if ($customDataSource instanceof CollectionDataSource && $priorCollection !== null) {
            return $customDataSource->summarizeCollectionColumns($priorCollection, $comparableColumns, $context, $priorFxContext);
        }

        $out = [];

        if ($priorQuery instanceof EloquentBuilder) {
            $raw = SqlSummaryCompiler::executeBatchedColumnSummaries(clone $priorQuery, $comparableColumns, $priorFxContext);

            foreach ($raw as $colKey => $byIdx) {
                foreach ($byIdx as $idx => $val) {
                    $out["{$colKey}:{$idx}"] = $val;
                }
            }

            // If any column has currencyColumn without ->groupByCurrency(), fetch segregated map cleanly.
            $extraCurrencyTargets = [];

            foreach ($targets as $t) {
                $k = "{$t['colKey']}:{$t['sumIndex']}";

                if ($t['isMultiCurrency'] && ! is_array($out[$k] ?? null) && $t['currencyColumn'] !== null && $t['aggFn'] !== null) {
                    $extraCurrencyTargets[] = $t;
                }
            }

            if ($extraCurrencyTargets !== []) {
                $out = [...$out, ...$this->executeCurrencyBreakdownSummaries($priorQuery, null, null, $context, $extraCurrencyTargets)];
            }

            return $out;
        }

        if ($priorQuery instanceof QueryBuilder) {
            $scalarSpecs = [];
            $columnsByKey = [];
            $currencyTargets = [];

            foreach ($targets as $t) {
                $key = "{$t['colKey']}:{$t['sumIndex']}";
                $columnsByKey[$t['colKey']] = $t['column'];

                if ($t['isMultiCurrency'] && $t['currencyColumn'] !== null && $t['aggFn'] !== null) {
                    $currencyTargets[] = $t;
                } elseif ($t['aggFn'] !== null) {
                    $scalarSpecs[$key] = [
                        'column' => $t['colKey'],
                        'aggregate' => $t['summarizer']->aggregateName(),
                    ];
                }
            }

            if ($scalarSpecs !== []) {
                $out = SqlSummaryCompiler::executeDataSourceSummaries(clone $priorQuery, $scalarSpecs, 'tabula_qb_cmp_', $columnsByKey, $priorFxContext);
            }

            if ($currencyTargets !== []) {
                $out = [...$out, ...$this->executeCurrencyBreakdownSummaries($priorQuery, null, null, $context, $currencyTargets)];
            }

            return $out;
        }

        return [];
    }

    /**
     * @param  list<array<string, mixed>>  $targets
     * @return array<string, array<string, int|float>>
     */
    private function executeCurrencyBreakdownSummaries(
        EloquentBuilder|QueryBuilder|null $query,
        ?Collection $collection,
        ?DataSource $customDataSource,
        TableQueryContext $context,
        array $targets,
    ): array {
        if ($customDataSource instanceof CollectionDataSource && $collection !== null) {
            $cols = [];

            foreach ($targets as $t) {
                $cols[$t['colKey']] = $t['column'];
            }

            $byCol = $customDataSource->summarizeCollectionColumns($collection, array_values($cols), $context);
            $out = [];

            foreach ($targets as $t) {
                $key = "{$t['colKey']}:{$t['sumIndex']}";
                $val = $byCol[$key] ?? null;

                if (is_array($val)) {
                    $out[$key] = $this->normalizeCurrencyMap($val);
                }
            }

            return $out;
        }

        if ($query === null) {
            return [];
        }

        $grouped = [];

        foreach ($targets as $t) {
            $currCol = $t['currencyColumn'];

            if ($currCol === null || $t['aggFn'] === null) {
                continue;
            }

            $grouped[$currCol][] = $t;
        }

        $base = SqlQueryHelpers::stripOrderingAndSelects($query);
        $grammar = $base->getGrammar();
        $out = [];

        foreach ($grouped as $currCol => $items) {
            $wrappedCurr = SqlSummaryCompiler::wrapColumn($query, $currCol);
            $selects = ["{$wrappedCurr} AS tabula_cmp_currency"];
            $bindings = [];

            foreach ($items as $idx => $item) {
                $col = $item['column'];
                $sqlFn = (string) $item['aggFn'];
                $isCount = $item['summarizer'] instanceof Count;
                $compiled = SqlSummaryCompiler::resolveTargetSqlCompiled($query, $col, null, $isCount);
                $alias = "tabula_cmp_c{$idx}";
                $selects[] = "{$sqlFn}({$compiled->sql}) AS {$grammar->wrap($alias)}";
                array_push($bindings, ...$compiled->bindings);
                $out["{$item['colKey']}:{$item['sumIndex']}"] = [];
            }

            $qualifiedCurr = $query instanceof EloquentBuilder ? $query->getModel()->qualifyColumn($currCol) : $currCol;
            $rows = (clone $base)
                ->selectRaw(implode(', ', $selects), $bindings)
                ->groupBy($qualifiedCurr)
                ->get();

            foreach ($rows as $row) {
                $rawCurr = $row->tabula_cmp_currency ?? null;
                $currKey = $rawCurr !== null && $rawCurr !== '' ? (string) $rawCurr : 'UNKNOWN';

                foreach ($items as $idx => $item) {
                    $val = SqlSummaryCompiler::normalizeNumeric($row->{"tabula_cmp_c{$idx}"} ?? null);

                    if ($val !== null) {
                        $out["{$item['colKey']}:{$item['sumIndex']}"][$currKey] = $val;
                    }
                }
            }
        }

        return $out;
    }

    /**
     * Execute 1 batched sparkline bucket query over the current active window for eligible footer summaries.
     *
     * @param  array<string, mixed>  $window
     * @param  list<array{key: string, targetIdx: int, column: Column<mixed>, aggregate: string, aggFn: string}>  $sparklineTargets
     * @param  DataSource<mixed>|null  $customDataSource
     * @return array<string, array<string, mixed>>
     */
    private function computeFooterSparklines(
        TableQueryEngine $engine,
        TableQueryContext $context,
        PeriodComparisonConfig $config,
        array $window,
        array $sparklineTargets,
        ?Collection $currentCollection,
        ?DateRangeFilter $dateFilter,
        bool $useWhereDate,
        ?TableViewMode $activeViewMode,
        ?DataSource $customDataSource,
        ?FxExecutionContext $fxContext = null,
    ): array {
        $buckets = $config->getSparklineBuckets();

        if ($buckets < 4 || $sparklineTargets === []) {
            return [];
        }

        $tz = $context->state->timezone !== '' ? $context->state->timezone : 'UTC';
        $labels = $this->buildSparklineLabels(
            $window['current_utc_start'],
            $window['current_utc_end'],
            $buckets,
            $tz,
        );

        if ($customDataSource instanceof CollectionDataSource && $currentCollection !== null) {
            $metrics = array_map(
                static fn (array $item): array => [
                    'key' => $item['key'],
                    'column' => $item['column'],
                    'aggregate' => $item['aggregate'],
                ],
                $sparklineTargets,
            );

            $rawSeries = $customDataSource->bucketCollectionSparklines(
                rows: $currentCollection,
                dateColumn: $window['date_column'],
                utcStart: $window['current_utc_start'],
                utcEnd: $window['current_utc_end'],
                buckets: $buckets,
                metrics: $metrics,
            );

            $out = [];

            foreach ($sparklineTargets as $item) {
                $vals = $rawSeries[$item['key']] ?? array_fill(0, $buckets, in_array($item['aggFn'], ['SUM', 'COUNT'], true) ? 0 : null);
                $out[$item['key']] = $this->finalizeSparklinePayload($buckets, $vals, $labels);
            }

            return $out;
        }

        $query = $this->buildCurrentWindowQuery(
            engine: $engine,
            context: $context,
            window: $window,
            dateFilter: $dateFilter,
            useWhereDate: $useWhereDate,
            activeViewMode: $activeViewMode,
            customDataSource: $customDataSource,
        );

        $base = SqlQueryHelpers::stripOrderingAndSelects($query);
        $grammar = $base->getGrammar();
        $driver = $base->getConnection()->getDriverName();

        [$bucketSql, $bucketBindings] = $this->compileSparklineBucketSql(
            query: $query,
            driver: $driver,
            dateColumn: $window['date_column'],
            utcStart: $window['current_utc_start'],
            utcEnd: $window['current_utc_end'],
            buckets: $buckets,
        );

        $selects = ["{$bucketSql} AS {$grammar->wrap('tabula_spark_bucket')}"];
        $bindings = $bucketBindings;
        $fxMetaByPos = [];
        $chunkedSparkTargets = [];

        foreach ($sparklineTargets as $pos => $item) {
            $col = $item['column'];
            $isCount = $item['aggFn'] === 'COUNT';
            $compiled = SqlSummaryCompiler::resolveTargetSqlCompiled($query, $col, null, $isCount);
            $fxMeta = ! $isCount ? SqlSummaryCompiler::resolveMoneyColumnMeta($col, $fxContext) : null;

            if ($fxMeta !== null && $fxContext !== null) {
                $currCol = $fxMeta['currency_column'];
                $inCents = $fxMeta['in_cents'];

                if ($currCol !== null && SqlSummaryCompiler::needsChunkedFxFallback($fxContext, $currCol, $inCents)) {
                    $chunkedSparkTargets[$pos] = [
                        'item' => $item,
                        'compiled' => $compiled,
                        'fxMeta' => $fxMeta,
                    ];

                    continue;
                }

                $compiled = FxSqlCompiler::compileConvertedExpression(
                    $query,
                    $compiled,
                    $currCol,
                    $fxContext,
                    $inCents,
                    $fxContext->dateColumn,
                    $fxMeta['fixed_currency'],
                );
                $fxMetaByPos[$pos] = $fxMeta;
            }

            $alias = "tabula_sp_{$pos}";
            $selects[] = "{$item['aggFn']}({$compiled->sql}) AS {$grammar->wrap($alias)}";
            array_push($bindings, ...$compiled->bindings);
        }

        $byBucket = [];

        if (count($selects) > 1) {
            $rows = (clone $base)
                ->selectRaw(implode(', ', $selects), $bindings)
                ->groupByRaw($grammar->wrap('tabula_spark_bucket'))
                ->get();

            foreach ($rows as $row) {
                $bIdx = (int) ($row->tabula_spark_bucket ?? -1);

                if ($bIdx >= 0 && $bIdx < $buckets) {
                    $byBucket[$bIdx] = $row;
                }
            }
        }

        $out = [];

        foreach ($sparklineTargets as $pos => $item) {
            $zeroFill = in_array($item['aggFn'], ['SUM', 'COUNT'], true);

            if (isset($chunkedSparkTargets[$pos]) && $fxContext !== null) {
                $chunkMeta = $chunkedSparkTargets[$pos]['fxMeta'];
                $amountTarget = $chunkedSparkTargets[$pos]['compiled'];
                $currExpr = FxSqlCompiler::wrapCurrencyColumn($query, (string) $chunkMeta['currency_column']);
                $dayExpr = ($fxContext->dateColumn !== null && trim($fxContext->dateColumn) !== '')
                    ? FxSqlCompiler::dateDayExpression($query, $fxContext->dateColumn)
                    : 'NULL';
                $spSelects = [
                    "{$bucketSql} AS {$grammar->wrap('tabula_spark_bucket')}",
                    "({$amountTarget->sql}) AS {$grammar->wrap('tabula_fx_amount')}",
                    "{$currExpr} AS {$grammar->wrap('tabula_fx_currency')}",
                    "{$dayExpr} AS {$grammar->wrap('tabula_fx_date')}",
                ];
                $spBindings = [...$bucketBindings, ...$amountTarget->bindings];
                $bucketAcc = [];
                $processed = 0;

                foreach ((clone $base)->selectRaw(implode(', ', $spSelects), $spBindings)->cursor() as $row) {
                    $processed++;
                    FxSqlCompiler::assertRowLimit($processed, $fxContext);
                    $bIdx = (int) ($row->tabula_spark_bucket ?? -1);
                    $rawAmt = $row->tabula_fx_amount ?? null;

                    if ($bIdx < 0 || $bIdx >= $buckets || $rawAmt === null || ! is_numeric($rawAmt)) {
                        continue;
                    }

                    $curr = is_string($row->tabula_fx_currency ?? null) ? FxRateKey::normalizeCurrency($row->tabula_fx_currency) : '';
                    $date = is_string($row->tabula_fx_date ?? null) && trim($row->tabula_fx_date) !== '' ? trim($row->tabula_fx_date) : null;
                    $quote = $curr !== '' ? $fxContext->quoteForDate($curr, $date) : null;

                    if ($quote === null || $fxContext->reportingCurrency === null) {
                        continue;
                    }

                    $conv = $fxContext->converter->convertDecimal((string) $rawAmt, $curr, $fxContext->reportingCurrency, $quote->rate, $chunkMeta['in_cents'], $chunkMeta['decimals']);

                    if ($conv === null) {
                        continue;
                    }

                    $num = (float) $conv;
                    $bucketAcc[$bIdx] ??= ['sum' => 0.0, 'count' => 0, 'min' => null, 'max' => null];
                    $bucketAcc[$bIdx]['sum'] += $num;
                    $bucketAcc[$bIdx]['count']++;
                    $bucketAcc[$bIdx]['min'] = $bucketAcc[$bIdx]['min'] === null ? $num : min($bucketAcc[$bIdx]['min'], $num);
                    $bucketAcc[$bIdx]['max'] = $bucketAcc[$bIdx]['max'] === null ? $num : max($bucketAcc[$bIdx]['max'], $num);
                }

                $values = [];

                for ($b = 0; $b < $buckets; $b++) {
                    $acc = $bucketAcc[$b] ?? null;
                    $raw = $acc === null ? null : match ($item['aggFn']) {
                        'AVG' => $acc['count'] > 0 ? $acc['sum'] / $acc['count'] : null,
                        'MIN' => $acc['min'],
                        'MAX' => $acc['max'],
                        default => $acc['sum'],
                    };
                    $val = $raw !== null ? SqlSummaryCompiler::normalizeFxAggregate($raw, $chunkMeta['in_cents'], $chunkMeta['decimals'], $item['aggFn'], $fxContext->reportingCurrency) : null;
                    $values[] = $val ?? ($zeroFill ? 0 : null);
                }

                $out[$item['key']] = $this->finalizeSparklinePayload($buckets, $values, $labels);

                continue;
            }

            $alias = "tabula_sp_{$pos}";
            $values = [];

            for ($b = 0; $b < $buckets; $b++) {
                $rawVal = isset($byBucket[$b]) ? ($byBucket[$b]->{$alias} ?? null) : null;
                $val = (isset($fxMetaByPos[$pos]) && $fxContext !== null)
                    ? SqlSummaryCompiler::normalizeFxAggregate($rawVal, $fxMetaByPos[$pos]['in_cents'], $fxMetaByPos[$pos]['decimals'], $item['aggFn'], $fxContext->reportingCurrency)
                    : SqlSummaryCompiler::normalizeNumeric($rawVal);
                $values[] = $val ?? ($zeroFill ? 0 : null);
            }

            $out[$item['key']] = $this->finalizeSparklinePayload($buckets, $values, $labels);
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $window
     * @param  list<array<string, mixed>>  $groups
     * @param  list<RowGroup>  $activeGroups
     * @param  EloquentBuilder<Model>|QueryBuilder|null  $priorQuery
     * @param  Collection<int, mixed>|null  $priorCollection
     * @param  Collection<int, mixed>|null  $currentCollection
     * @param  DataSource<mixed>|null  $customDataSource
     * @return list<array<string, mixed>>
     */
    private function resolveGroupComparisons(
        TableQueryEngine $engine,
        TableQueryContext $context,
        PeriodComparisonConfig $config,
        array $window,
        array $groups,
        array $activeGroups,
        EloquentBuilder|QueryBuilder|null $priorQuery,
        ?Collection $priorCollection,
        ?Collection $currentCollection,
        ?DateRangeFilter $dateFilter,
        ?string $activeDateFilterKey,
        bool $useWhereDate,
        ?TableViewMode $activeViewMode,
        ?DataSource $customDataSource,
        ?FxExecutionContext $fxContext = null,
        ?FxExecutionContext $priorFxContext = null,
    ): array {
        $activeGroups = array_values($activeGroups);

        if ($activeGroups === []) {
            return $groups;
        }

        foreach ($activeGroups as $grp) {
            if ($grp->getDateBucket() !== null) {
                $groupField = $grp->getJsonPath() ?? $grp->getColumn();

                if ($this->columnsReferToSameField($groupField, $window['date_column'])) {
                    return $groups;
                }
            }
        }

        $maxGroups = ContainerConfig::int('tabula.period_comparison.max_group_comparison_groups', 100, 1);

        $columnsByKey = [];
        /** @var list<Column<mixed>> $comparableSummaryCols */
        $comparableSummaryCols = [];

        foreach ($context->visibleColumns as $col) {
            if ($col instanceof FormulaColumn) {
                $col->activateRequest($context->request);
            }

            $columnsByKey[$col->getKey()] = $col;

            if ($col->hasSummarizers() && ! $col->isSensitive() && ! $col->isComparisonExcluded()) {
                $comparableSummaryCols[] = $col;
            }
        }

        $isMultiLevel = count($activeGroups) > 1;
        $priorGroupsRaw = [];

        if ($isMultiLevel) {
            if ($customDataSource instanceof CollectionDataSource && $priorCollection !== null) {
                $priorGroupsRaw = $customDataSource->groupCollectionColumnsMulti($priorCollection, $context, $activeGroups, $comparableSummaryCols, $priorFxContext)['groups'];
            } elseif ($priorQuery !== null) {
                $priorGroupsRaw = (new GroupSummaryResolver)->resolveMultiFromBuilder($priorQuery, $activeGroups, $comparableSummaryCols, $priorFxContext)['groups'];
            }

            $priorByPath = [];
            $this->indexGroupsByPath($priorGroupsRaw, $priorByPath);

            $processedCount = 0;

            return $this->applyGroupComparisonsRecursive(
                groups: $groups,
                priorByPath: $priorByPath,
                columnsByKey: $columnsByKey,
                config: $config,
                processedCount: $processedCount,
                maxGroups: $maxGroups,
            );
        }

        $activeGroup = $activeGroups[0];

        if ($customDataSource instanceof CollectionDataSource && $priorCollection !== null) {
            $priorGroupsRaw = $customDataSource->groupCollectionColumns($priorCollection, $context, $activeGroup, $comparableSummaryCols, $priorFxContext);
        } elseif ($priorQuery !== null) {
            $priorGroupsRaw = (new GroupSummaryResolver)->resolveFromBuilder($priorQuery, $activeGroup, $comparableSummaryCols, $priorFxContext);
        }

        $priorByKey = [];

        foreach ($priorGroupsRaw as $pGroup) {
            $priorByKey[(string) ($pGroup['key'] ?? '')] = $pGroup;
        }

        $multiCurrencyCols = [];

        if ($fxContext === null || ! $fxContext->active) {
            foreach ($comparableSummaryCols as $col) {
                $comp = $col->getComponent();

                if ($comp instanceof MoneyCell && $comp->getCurrencyColumn() !== null) {
                    $multiCurrencyCols[] = $col;
                }
            }
        }

        $currentGroupByCurrency = [];
        $priorGroupByCurrency = [];

        if ($multiCurrencyCols !== [] && $priorQuery !== null) {
            $currQuery = $this->buildCurrentWindowQuery($engine, $context, $window, $dateFilter, $useWhereDate, $activeViewMode, $customDataSource);
            $currentGroupByCurrency = $this->resolveGroupMultiCurrencyMaps($currQuery, $activeGroup, $multiCurrencyCols);
            $priorGroupByCurrency = $this->resolveGroupMultiCurrencyMaps($priorQuery, $activeGroup, $multiCurrencyCols);
        } elseif ($multiCurrencyCols !== [] && $customDataSource instanceof CollectionDataSource) {
            $currentGroupByCurrency = $this->resolveCollectionGroupMultiCurrencyMaps($currentCollection ?? new Collection, $context, $activeGroup, $multiCurrencyCols, $customDataSource);
            $priorGroupByCurrency = $this->resolveCollectionGroupMultiCurrencyMaps($priorCollection ?? new Collection, $context, $activeGroup, $multiCurrencyCols, $customDataSource);
        }

        $defaultPolarity = $config->getDefaultPolarity();
        $defaultFormat = $config->getDefaultFormat();
        $defaultZeroBaseline = $config->getZeroBaselineBehavior();
        $infinityCap = $config->getInfinityCapPercent();

        $processedCount = 0;

        foreach ($groups as $gIdx => $group) {
            if ($processedCount >= $maxGroups) {
                break;
            }

            $processedCount++;
            $gKey = (string) ($group['key'] ?? '');
            $priorGroup = $priorByKey[$gKey] ?? null;

            $groups[$gIdx]['comparison'] = [
                'count' => VarianceCalculator::compute(
                    current: (int) ($group['count'] ?? 0),
                    prior: $priorGroup !== null ? (int) ($priorGroup['count'] ?? 0) : 0,
                    polarity: $defaultPolarity,
                    zeroBaseline: $defaultZeroBaseline,
                    infinityCapPercent: $infinityCap,
                    coerceNullPriorToZero: true,
                ),
            ];

            if (! is_array($group['summaries'] ?? null)) {
                continue;
            }

            foreach ($group['summaries'] as $colKey => $entries) {
                $col = $columnsByKey[$colKey] ?? null;

                if ($col === null || $col->isSensitive() || $col->isComparisonExcluded()) {
                    continue;
                }

                $filteredSummarizers = [];

                foreach ($col->getSummarizers() as $summarizer) {
                    if (in_array($summarizer->getScope(), [SummaryScope::Filtered, SummaryScope::Both], true)) {
                        $filteredSummarizers[] = $summarizer;
                    }
                }

                foreach ($entries as $sPos => $entry) {
                    /** @var Summarizer|null $summarizer */
                    $summarizer = $filteredSummarizers[$sPos] ?? null;

                    if ($summarizer !== null && $summarizer->isComparisonExcluded()) {
                        continue;
                    }

                    $sumRule = $summarizer?->getComparisonRule();
                    $colRule = $col->getComparisonRule();

                    if (($sumRule !== null && ! $sumRule->isEnabled()) || ($colRule !== null && ! $colRule->isEnabled())) {
                        continue;
                    }

                    $polarity = $sumRule?->getRawPolarity() ?? $colRule?->getRawPolarity() ?? $defaultPolarity;
                    $format = $sumRule?->getRawFormat() ?? $colRule?->getRawFormat() ?? $defaultFormat;
                    $zeroBaseline = $sumRule?->getRawZeroBaseline() ?? $colRule?->getRawZeroBaseline() ?? $defaultZeroBaseline;
                    $coerceZero = ! ($summarizer instanceof Average || $summarizer instanceof Min || $summarizer instanceof Max);

                    $currMulti = $currentGroupByCurrency[$colKey][$sPos][$gKey] ?? null;
                    $priorMulti = $priorGroupByCurrency[$colKey][$sPos][$gKey] ?? null;

                    if (is_array($currMulti) || is_array($priorMulti)) {
                        $currMap = is_array($currMulti) ? $currMulti : [];
                        $priorMap = is_array($priorMulti) ? $priorMulti : [];
                        $allCurrs = array_unique([...array_keys($currMap), ...array_keys($priorMap)]);

                        if (count($allCurrs) > 1 || ($summarizer !== null && $summarizer->isGroupByCurrency())) {
                            $groups[$gIdx]['summaries'][$colKey][$sPos]['comparison'] = VarianceCalculator::computeMultiCurrency(
                                currentByCurrency: $currMap,
                                priorByCurrency: $priorMap,
                                polarity: $polarity,
                                format: $format,
                                zeroBaseline: $zeroBaseline,
                                infinityCapPercent: $infinityCap,
                                coerceNullPriorToZero: $coerceZero,
                                sparklineRequested: false,
                            );

                            continue;
                        }
                    }

                    $currVal = $this->toNumericOrNull($entry['value'] ?? null);
                    $priorVal = $this->toNumericOrNull($priorGroup['summaries'][$colKey][$sPos]['value'] ?? null);

                    $metric = VarianceCalculator::compute(
                        current: $currVal,
                        prior: $priorVal,
                        polarity: $polarity,
                        zeroBaseline: $zeroBaseline,
                        infinityCapPercent: $infinityCap,
                        coerceNullPriorToZero: $coerceZero,
                    );
                    $metric['polarity'] = $polarity->value;
                    $metric['format'] = $format->value;

                    $groups[$gIdx]['summaries'][$colKey][$sPos]['comparison'] = $metric;
                }
            }
        }

        return $groups;
    }

    /**
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     * @param  list<Column<mixed>>  $multiCurrencyCols
     * @return array<string, array<int, array<string, array<string, int|float>>>>
     */
    private function resolveGroupMultiCurrencyMaps(
        EloquentBuilder|QueryBuilder $query,
        RowGroup $group,
        array $multiCurrencyCols,
    ): array {
        $base = SqlQueryHelpers::stripOrderingAndSelects($query);
        $grammar = $base->getGrammar();
        $driver = $base->getConnection()->getDriverName();
        $groupExpr = (new GroupSummaryResolver)->resolveGroupExpression($query, $driver, $group);

        $byCurrencyCol = [];

        foreach ($multiCurrencyCols as $col) {
            $comp = $col->getComponent();
            $currencyCol = $comp instanceof MoneyCell ? $comp->getCurrencyColumn() : null;

            if ($currencyCol === null) {
                continue;
            }

            $filteredPos = 0;

            foreach ($col->getSummarizers() as $summarizer) {
                if (! in_array($summarizer->getScope(), [SummaryScope::Filtered, SummaryScope::Both], true)) {
                    continue;
                }

                $sqlFn = SqlSummaryCompiler::resolveSqlFunction($summarizer);

                if ($sqlFn !== null) {
                    $byCurrencyCol[$currencyCol][] = [
                        'colKey' => $col->getKey(),
                        'pos' => $filteredPos,
                        'column' => $col,
                        'sqlFn' => $sqlFn,
                        'isCount' => $summarizer instanceof Count,
                    ];
                }

                $filteredPos++;
            }
        }

        $out = [];

        foreach ($byCurrencyCol as $currencyCol => $items) {
            $wrappedCurr = SqlSummaryCompiler::wrapColumn($query, $currencyCol);
            $qualifiedCurr = $query instanceof EloquentBuilder ? $query->getModel()->qualifyColumn($currencyCol) : $currencyCol;
            $selects = [
                "({$groupExpr}) AS {$grammar->wrap('tabula_gc_group')}",
                "{$wrappedCurr} AS {$grammar->wrap('tabula_gc_curr')}",
            ];
            $bindings = [];

            foreach ($items as $idx => $item) {
                $compiled = SqlSummaryCompiler::resolveTargetSqlCompiled($query, $item['column'], null, $item['isCount']);
                $alias = "tabula_gc_{$idx}";
                $selects[] = "{$item['sqlFn']}({$compiled->sql}) AS {$grammar->wrap($alias)}";
                array_push($bindings, ...$compiled->bindings);
            }

            $rows = (clone $base)
                ->selectRaw(implode(', ', $selects), $bindings)
                ->groupByRaw("({$groupExpr})")
                ->groupBy($qualifiedCurr)
                ->get();

            foreach ($rows as $row) {
                $gKey = $row->tabula_gc_group === null ? '' : (string) $row->tabula_gc_group;
                $cKey = $row->tabula_gc_curr !== null && $row->tabula_gc_curr !== '' ? (string) $row->tabula_gc_curr : 'UNKNOWN';

                foreach ($items as $idx => $item) {
                    $val = SqlSummaryCompiler::normalizeNumeric($row->{"tabula_gc_{$idx}"} ?? null);

                    if ($val !== null) {
                        $out[$item['colKey']][$item['pos']][$gKey][$cKey] = $val;
                    }
                }
            }
        }

        return $out;
    }

    /**
     * @param  Collection<int, mixed>  $rows
     * @param  list<Column<mixed>>  $multiCurrencyCols
     * @param  CollectionDataSource<mixed>  $cds
     * @return array<string, array<int, array<string, array<string, int|float>>>>
     */
    private function resolveCollectionGroupMultiCurrencyMaps(
        Collection $rows,
        TableQueryContext $context,
        RowGroup $group,
        array $multiCurrencyCols,
        CollectionDataSource $cds,
    ): array {
        $tz = $context->state->timezone !== '' ? $context->state->timezone : 'UTC';
        $dotPath = $group->getJsonPath() !== null
            ? str_replace('->', '.', (string) $group->getJsonPath())
            : $group->getColumn();
        $segments = explode('.', $dotPath);
        $dateBucket = $group->getDateBucket();

        $buckets = [];

        foreach ($rows as $row) {
            $raw = ScalarNormalizer::enumValue(data_get($row, $segments));

            if ($dateBucket !== null && $raw !== null && $raw !== '') {
                try {
                    $dt = $raw instanceof DateTimeInterface
                        ? CarbonImmutable::instance($raw)->setTimezone($tz)
                        : CarbonImmutable::parse((string) $raw, 'UTC')->setTimezone($tz);
                    $gKey = $dateBucket->formatKey($dt);
                } catch (Throwable) {
                    $gKey = (string) $raw;
                }
            } else {
                $gKey = $raw === null ? '' : (string) $raw;
            }

            $buckets[$gKey][] = $row;
        }

        $out = [];

        foreach ($buckets as $gKey => $gRows) {
            $gCollection = new Collection($gRows);

            foreach ($multiCurrencyCols as $col) {
                $comp = $col->getComponent();
                $currCol = $comp instanceof MoneyCell ? $comp->getCurrencyColumn() : null;

                if ($currCol === null) {
                    continue;
                }

                $normalizedCurrCol = str_replace('->', '.', $currCol);
                $currSegments = explode('.', $normalizedCurrCol);
                $currBuckets = [];

                foreach ($gCollection as $row) {
                    $c = ScalarNormalizer::toNullableString(ScalarNormalizer::enumValue(data_get($row, $currSegments)));
                    $cKey = ($c !== null && $c !== '') ? $c : $comp->getCurrency();
                    $currBuckets[$cKey][] = $row;
                }

                foreach ($currBuckets as $cKey => $cRows) {
                    $res = $cds->summarizeCollectionColumns(new Collection($cRows), [$col], $context);
                    $filteredPos = 0;

                    foreach ($col->getSummarizers() as $idx => $summarizer) {
                        if (! in_array($summarizer->getScope(), [SummaryScope::Filtered, SummaryScope::Both], true)) {
                            continue;
                        }

                        $val = $res["{$col->getKey()}:{$idx}"] ?? null;

                        if (is_array($val)) {
                            foreach ($val as $innerCurr => $innerVal) {
                                if ($innerVal !== null) {
                                    $out[$col->getKey()][$filteredPos][$gKey][(string) $innerCurr] = $innerVal;
                                }
                            }
                        } elseif (is_int($val) || is_float($val)) {
                            $out[$col->getKey()][$filteredPos][$gKey][$cKey] = $val;
                        }

                        $filteredPos++;
                    }
                }
            }
        }

        return $out;
    }

    /**
     * Resolve per-entity prior comparisons and optional row sparklines in O(1) batched queries.
     *
     * @param  list<mixed>  $models
     * @param  list<Column<mixed>>  $columns
     * @param  array<string, mixed>  $window
     * @param  EloquentBuilder<Model>|QueryBuilder|null  $priorQuery
     * @param  Collection<int, mixed>|null  $priorCollection
     * @param  Collection<int, mixed>|null  $currentCollection
     * @param  DataSource<mixed>|null  $customDataSource
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function resolveRowComparisonsForModels(
        TableQueryEngine $engine,
        TableQueryContext $context,
        PeriodComparisonConfig $config,
        array $window,
        array $models,
        array $columns,
        EloquentBuilder|QueryBuilder|null $priorQuery,
        ?Collection $priorCollection,
        ?Collection $currentCollection,
        ?DateRangeFilter $dateFilter,
        ?string $activeDateFilterKey,
        bool $useWhereDate,
        ?TableViewMode $activeViewMode,
        ?DataSource $customDataSource,
        bool $includeSparklines,
        ?FxExecutionContext $fxContext = null,
        ?FxExecutionContext $priorFxContext = null,
    ): array {
        $entityColumn = $config->getRowKeyColumn();

        if ($entityColumn === null || $entityColumn === '') {
            return [];
        }

        /** @var list<array{colKey: string, column: Column<mixed>, rule: ColumnComparisonRule, aggregate: string, sqlFn: string, currencyColumn: string|null, polarity: ComparisonPolarity, format: ComparisonFormat, zeroBaseline: ZeroBaselineBehavior, sparklineRequested: bool, coerceZero: bool}> $rowTargets */
        $rowTargets = [];

        foreach ($columns as $col) {
            if ($col->isSensitive() || $col->isComparisonExcluded()) {
                continue;
            }

            $rule = $col->getComparisonRule();

            if ($rule === null || ! $rule->isEnabled()) {
                continue;
            }

            if ($col instanceof FormulaColumn) {
                $col->activateRequest($context->request);
            }

            $agg = $rule->getAggregate() ?? 'sum';
            $sqlFn = SqlSummaryCompiler::resolveAggregateNameSqlFunction($agg);
            $component = $col->getComponent();
            $currencyCol = $component instanceof MoneyCell ? $component->getCurrencyColumn() : null;

            $rowTargets[] = [
                'colKey' => $col->getKey(),
                'column' => $col,
                'rule' => $rule,
                'aggregate' => $agg,
                'sqlFn' => $sqlFn,
                'currencyColumn' => $currencyCol,
                'polarity' => $rule->getPolarity($config),
                'format' => $rule->getFormat($config),
                'zeroBaseline' => $rule->getZeroBaseline($config),
                'sparklineRequested' => $includeSparklines && $config->getSparklineBuckets() >= 4 && $rule->usesSparkline($config),
                'coerceZero' => in_array($agg, ['sum', 'count'], true),
            ];
        }

        if ($rowTargets === []) {
            return [];
        }

        $maxKeys = ContainerConfig::int('tabula.period_comparison.max_row_matcher_keys', 250, 1);
        $tableRowKeyCol = $context->config->getRowKey();
        $resolver = $config->getRowKeyResolver();
        $plainEntityAttr = str_contains($entityColumn, '.')
            ? substr($entityColumn, strrpos($entityColumn, '.') + 1)
            : $entityColumn;

        /** @var list<int|string> $entityKeys */
        $entityKeys = [];
        $seenEntityKeys = [];
        /** @var list<array{row: mixed, row_key_str: string, entity_key_str: string}> $mappedRows */
        $mappedRows = [];

        foreach ($models as $row) {
            $rawRowKey = data_get($row, $tableRowKeyCol);

            if (! is_int($rawRowKey) && ! is_string($rawRowKey)) {
                continue;
            }

            $entityKey = $resolver !== null
                ? $resolver($row)
                : (data_get($row, $plainEntityAttr) ?? $rawRowKey);

            if (! is_int($entityKey) && ! is_string($entityKey)) {
                continue;
            }

            $entityKeyStr = (string) $entityKey;

            if ($entityKeyStr === '') {
                continue;
            }

            if (! isset($seenEntityKeys[$entityKeyStr])) {
                if (count($entityKeys) >= $maxKeys) {
                    continue;
                }

                $seenEntityKeys[$entityKeyStr] = true;
                $entityKeys[] = $entityKey;
            }

            $mappedRows[] = [
                'row' => $row,
                'row_key_str' => (string) $rawRowKey,
                'entity_key_str' => $entityKeyStr,
            ];
        }

        if ($entityKeys === [] || $mappedRows === []) {
            return [];
        }

        $priorByEntityScalar = [];
        /** @var array<string, array<string, array<string, array<string, int|float|null>>>> $priorByEntityCurrency */
        $priorByEntityCurrency = [];
        $customAggregate = $config->getRowAggregateQuery();

        if ($customAggregate !== null) {
            $customTarget = $priorQuery ?? ($priorCollection ?? new Collection);
            $customResult = $customAggregate($customTarget, $entityKeys, $context);

            if (is_array($customResult)) {
                foreach ($customResult as $eKey => $metrics) {
                    if (! is_array($metrics)) {
                        continue;
                    }

                    foreach ($metrics as $cKey => $val) {
                        $priorByEntityScalar[(string) $eKey][(string) $cKey] = $this->toNumericOrNull($val);
                    }
                }
            }
        } elseif ($customDataSource instanceof CollectionDataSource && $priorCollection !== null) {
            $specs = array_map(
                static fn (array $t): array => [
                    'col_key' => $t['colKey'],
                    'column' => $t['column'],
                    'aggregate' => $t['aggregate'],
                    'currency_column' => $t['currencyColumn'],
                ],
                $rowTargets,
            );
            $collResult = $customDataSource->summarizeCollectionEntities($priorCollection, $plainEntityAttr, $entityKeys, $specs);
            $priorByEntityScalar = $collResult['values'];

            foreach ($rowTargets as $t) {
                if ($t['currencyColumn'] === null) {
                    continue;
                }

                $cCol = $t['currencyColumn'];

                foreach ($collResult['currencies'] as $eStr => $currList) {
                    foreach ($currList as $cCode) {
                        $priorByEntityCurrency[$cCol][$eStr][$cCode][$t['colKey']] = $priorByEntityScalar[$eStr][$t['colKey']] ?? null;
                    }
                }
            }
        } elseif ($priorQuery !== null) {
            $qualifiedEntityCol = str_contains($entityColumn, '.')
                ? $entityColumn
                : ($priorQuery instanceof EloquentBuilder
                    ? $priorQuery->getModel()->qualifyColumn($entityColumn)
                    : $entityColumn);

            /** @var array<string, list<array{colKey: string, column: Column<mixed>, rule: ColumnComparisonRule, aggregate: string, sqlFn: string, currencyColumn: string|null, polarity: ComparisonPolarity, format: ComparisonFormat, zeroBaseline: ZeroBaselineBehavior, sparklineRequested: bool, coerceZero: bool}>> $targetsByCurrencyCol */
            $targetsByCurrencyCol = [];

            foreach ($rowTargets as $t) {
                $fxMeta = $priorFxContext !== null ? SqlSummaryCompiler::resolveMoneyColumnMeta($t['column'], $priorFxContext) : null;
                $bucketKey = $fxMeta !== null ? '' : ($t['currencyColumn'] ?? '');
                $targetsByCurrencyCol[$bucketKey][] = $t;
            }

            foreach ($targetsByCurrencyCol as $groupCurrCol => $groupTargets) {
                $base = SqlQueryHelpers::stripOrderingAndSelects(clone $priorQuery);
                $grammar = $base->getGrammar();
                $wrappedEntity = $grammar->wrap($qualifiedEntityCol);

                $base->whereIn($qualifiedEntityCol, $entityKeys);

                $selects = ["{$wrappedEntity} AS {$grammar->wrap('tabula_rk_entity')}"];
                $bindings = [];

                if ($groupCurrCol !== '') {
                    $qualifiedCurr = $priorQuery instanceof EloquentBuilder
                        ? $priorQuery->getModel()->qualifyColumn($groupCurrCol)
                        : $groupCurrCol;
                    $wrappedCurr = $grammar->wrap($qualifiedCurr);
                    $selects[] = "{$wrappedCurr} AS {$grammar->wrap('tabula_rk_curr')}";
                    $base->groupBy($qualifiedEntityCol, $qualifiedCurr);
                } else {
                    $base->groupBy($qualifiedEntityCol);
                }

                $fxMetaByPos = [];
                $chunkedTargets = [];
                $chunkedPositions = [];

                foreach ($groupTargets as $pos => $t) {
                    $isCount = $t['sqlFn'] === 'COUNT';
                    $compiled = SqlSummaryCompiler::resolveTargetSqlCompiled($priorQuery, $t['column'], null, $isCount);
                    $fxMeta = (! $isCount && $priorFxContext !== null) ? SqlSummaryCompiler::resolveMoneyColumnMeta($t['column'], $priorFxContext) : null;

                    if ($fxMeta !== null && $priorFxContext !== null) {
                        $currCol = $fxMeta['currency_column'];
                        $inCents = $fxMeta['in_cents'];

                        if ($currCol !== null && SqlSummaryCompiler::needsChunkedFxFallback($priorFxContext, $currCol, $inCents)) {
                            $chunkedTargets[] = ['t' => $t, 'compiled' => $compiled, 'fxMeta' => $fxMeta];
                            $chunkedPositions[$pos] = true;

                            continue;
                        }

                        $compiled = FxSqlCompiler::compileConvertedExpression(
                            $priorQuery,
                            $compiled,
                            $currCol,
                            $priorFxContext,
                            $inCents,
                            $priorFxContext->dateColumn,
                            $fxMeta['fixed_currency'],
                        );
                        $fxMetaByPos[$pos] = $fxMeta;
                    }

                    $alias = "tabula_rk_{$pos}";
                    $selects[] = "{$t['sqlFn']}({$compiled->sql}) AS {$grammar->wrap($alias)}";
                    array_push($bindings, ...$compiled->bindings);
                }

                if (count($selects) > ($groupCurrCol !== '' ? 2 : 1)) {
                    $rows = $base->selectRaw(implode(', ', $selects), $bindings)->get();

                    foreach ($rows as $dbRow) {
                        $eStr = (string) ($dbRow->tabula_rk_entity ?? '');

                        if ($eStr === '') {
                            continue;
                        }

                        $currCode = $groupCurrCol !== '' && ($dbRow->tabula_rk_curr ?? null) !== null && $dbRow->tabula_rk_curr !== ''
                            ? (string) $dbRow->tabula_rk_curr
                            : null;

                        foreach ($groupTargets as $pos => $t) {
                            if (isset($chunkedPositions[$pos])) {
                                continue;
                            }

                            $rawVal = $dbRow->{"tabula_rk_{$pos}"} ?? null;
                            $val = (isset($fxMetaByPos[$pos]) && $priorFxContext !== null)
                                ? SqlSummaryCompiler::normalizeFxAggregate($rawVal, $fxMetaByPos[$pos]['in_cents'], $fxMetaByPos[$pos]['decimals'], $t['sqlFn'], $priorFxContext->reportingCurrency)
                                : SqlSummaryCompiler::normalizeNumeric($rawVal);

                            if ($groupCurrCol !== '' && $currCode !== null) {
                                $priorByEntityCurrency[$groupCurrCol][$eStr][$currCode][$t['colKey']] = $val;
                            } elseif ($groupCurrCol === '') {
                                $priorByEntityScalar[$eStr][$t['colKey']] = $val;
                            }
                        }
                    }
                }

                foreach ($chunkedTargets as $ct) {
                    $t = $ct['t'];
                    $fxMeta = $ct['fxMeta'];
                    $compiled = $ct['compiled'];
                    $currExpr = FxSqlCompiler::wrapCurrencyColumn($priorQuery, (string) $fxMeta['currency_column']);
                    $dayExpr = ($priorFxContext !== null && $priorFxContext->dateColumn !== null && trim($priorFxContext->dateColumn) !== '')
                        ? FxSqlCompiler::dateDayExpression($priorQuery, $priorFxContext->dateColumn)
                        : 'NULL';
                    $cBase = SqlQueryHelpers::stripOrderingAndSelects(clone $priorQuery)->whereIn($qualifiedEntityCol, $entityKeys);
                    $cAcc = [];
                    $processed = 0;

                    foreach ($cBase->selectRaw("{$wrappedEntity} AS {$grammar->wrap('tabula_rk_entity')}, ({$compiled->sql}) AS {$grammar->wrap('tabula_fx_amount')}, {$currExpr} AS {$grammar->wrap('tabula_fx_currency')}, {$dayExpr} AS {$grammar->wrap('tabula_fx_date')}", $compiled->bindings)->cursor() as $cRow) {
                        $processed++;
                        FxSqlCompiler::assertRowLimit($processed, $priorFxContext);
                        $eStr = (string) ($cRow->tabula_rk_entity ?? '');
                        $rawAmt = $cRow->tabula_fx_amount ?? null;

                        if ($eStr === '' || $rawAmt === null || ! is_numeric($rawAmt)) {
                            continue;
                        }

                        $curr = is_string($cRow->tabula_fx_currency ?? null) ? FxRateKey::normalizeCurrency($cRow->tabula_fx_currency) : '';
                        $date = is_string($cRow->tabula_fx_date ?? null) && trim($cRow->tabula_fx_date) !== '' ? trim($cRow->tabula_fx_date) : null;
                        $quote = $curr !== '' ? $priorFxContext->quoteForDate($curr, $date) : null;

                        if ($quote === null || $priorFxContext->reportingCurrency === null) {
                            continue;
                        }

                        $conv = $priorFxContext->converter->convertDecimal((string) $rawAmt, $curr, $priorFxContext->reportingCurrency, $quote->rate, $fxMeta['in_cents'], $fxMeta['decimals']);

                        if ($conv === null) {
                            continue;
                        }

                        $num = (float) $conv;
                        $cAcc[$eStr] ??= ['sum' => 0.0, 'count' => 0, 'min' => null, 'max' => null];
                        $cAcc[$eStr]['sum'] += $num;
                        $cAcc[$eStr]['count']++;
                        $cAcc[$eStr]['min'] = $cAcc[$eStr]['min'] === null ? $num : min($cAcc[$eStr]['min'], $num);
                        $cAcc[$eStr]['max'] = $cAcc[$eStr]['max'] === null ? $num : max($cAcc[$eStr]['max'], $num);
                    }

                    foreach ($cAcc as $eStr => $acc) {
                        $raw = match ($t['sqlFn']) {
                            'AVG' => $acc['count'] > 0 ? $acc['sum'] / $acc['count'] : null,
                            'MIN' => $acc['min'],
                            'MAX' => $acc['max'],
                            default => $acc['sum'],
                        };
                        $priorByEntityScalar[$eStr][$t['colKey']] = SqlSummaryCompiler::normalizeFxAggregate($raw, $fxMeta['in_cents'], $fxMeta['decimals'], $t['sqlFn'], $priorFxContext->reportingCurrency);
                    }
                }
            }
        }

        // Optional batched row sparklines (max 1 query across page entity keys for non-multi-currency columns).
        $rowSparklineTargets = [];

        if ($includeSparklines && $customAggregate === null) {
            foreach ($rowTargets as $t) {
                if ($t['sparklineRequested'] && $t['currencyColumn'] === null) {
                    $rowSparklineTargets[] = $t;
                }
            }
        }

        $rowSparklines = $rowSparklineTargets !== []
            ? $this->computeRowEntitySparklines(
                engine: $engine,
                context: $context,
                config: $config,
                window: $window,
                entityColumn: $entityColumn,
                entityKeys: $entityKeys,
                targets: $rowSparklineTargets,
                currentCollection: $currentCollection,
                dateFilter: $dateFilter,
                useWhereDate: $useWhereDate,
                activeViewMode: $activeViewMode,
                customDataSource: $customDataSource,
            )
            : [];

        $infinityCap = $config->getInfinityCapPercent();
        $out = [];

        foreach ($mappedRows as $mapped) {
            $row = $mapped['row'];
            $rowKeyStr = $mapped['row_key_str'];
            $entityKeyStr = $mapped['entity_key_str'];

            foreach ($rowTargets as $t) {
                $col = $t['column'];
                $colKey = $t['colKey'];
                $rawCurrentVal = $this->toNumericOrNull($col->extractValue($row));
                $fxMeta = ($fxContext !== null && $fxContext->active) ? SqlSummaryCompiler::resolveMoneyColumnMeta($col, $fxContext) : null;

                if ($fxMeta !== null && $fxContext !== null) {
                    $rawRowCurr = $fxMeta['currency_column'] !== null
                        ? ScalarNormalizer::toNullableString(ScalarNormalizer::enumValue(data_get($row, str_replace('->', '.', $fxMeta['currency_column']))))
                        : $fxMeta['fixed_currency'];
                    $rowCurr = ($rawRowCurr !== null && $rawRowCurr !== '') ? FxRateKey::normalizeCurrency($rawRowCurr) : '';
                    $rawDate = ($fxContext->dateColumn !== null && trim($fxContext->dateColumn) !== '')
                        ? ScalarNormalizer::enumValue(data_get($row, str_replace('->', '.', $fxContext->dateColumn)))
                        : null;
                    $dateStr = $rawDate instanceof DateTimeInterface
                        ? $rawDate->format('Y-m-d')
                        : (is_string($rawDate) && trim($rawDate) !== '' ? substr(trim($rawDate), 0, 10) : null);
                    $asOf = null;

                    if ($dateStr !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateStr) === 1) {
                        $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $dateStr, 'UTC');
                        $asOf = $parsed instanceof CarbonImmutable ? $parsed : null;
                    }

                    $cellMeta = $fxContext->convertCell($rawCurrentVal, $rowCurr, $fxMeta['in_cents'], $fxMeta['decimals'], $asOf);
                    $currentVal = ($cellMeta !== null && ! $cellMeta['unconvertible']) ? $this->toNumericOrNull($cellMeta['converted']) : null;
                    $priorVal = $priorByEntityScalar[$entityKeyStr][$colKey] ?? null;
                } elseif ($customAggregate === null && $t['currencyColumn'] !== null) {
                    $currentVal = $rawCurrentVal;
                    $rawRowCurr = ScalarNormalizer::toNullableString(ScalarNormalizer::enumValue(data_get($row, $t['currencyColumn'])));
                    $component = $col->getComponent();
                    $rowCurr = ($rawRowCurr !== null && $rawRowCurr !== '')
                        ? $rawRowCurr
                        : ($component instanceof MoneyCell ? $component->getCurrency() : 'USD');

                    $priorBuckets = $priorByEntityCurrency[$t['currencyColumn']][$entityKeyStr] ?? [];

                    if ($priorBuckets !== [] && (count($priorBuckets) > 1 || ! array_key_exists($rowCurr, $priorBuckets))) {
                        $out[$rowKeyStr][$colKey] = [
                            'current' => $currentVal,
                            'prior' => null,
                            'delta' => null,
                            'delta_percent' => null,
                            'direction' => 'none',
                            'sentiment' => 'neutral',
                            'status' => 'currency_mismatch',
                            'polarity' => $t['polarity']->value,
                            'format' => $t['format']->value,
                        ];

                        continue;
                    }

                    $priorVal = $priorBuckets[$rowCurr][$colKey] ?? null;
                } else {
                    $currentVal = $rawCurrentVal;
                    $priorVal = $priorByEntityScalar[$entityKeyStr][$colKey] ?? null;
                }

                $metric = VarianceCalculator::compute(
                    current: $currentVal,
                    prior: $priorVal,
                    polarity: $t['polarity'],
                    zeroBaseline: $t['zeroBaseline'],
                    infinityCapPercent: $infinityCap,
                    coerceNullPriorToZero: $t['coerceZero'],
                );
                $metric['polarity'] = $t['polarity']->value;
                $metric['format'] = $t['format']->value;

                if (isset($rowSparklines[$entityKeyStr][$colKey])) {
                    $metric['sparkline'] = $rowSparklines[$entityKeyStr][$colKey];
                }

                $out[$rowKeyStr][$colKey] = $metric;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $window
     * @param  list<int|string>  $entityKeys
     * @param  list<array<string, mixed>>  $targets
     * @param  DataSource<mixed>|null  $customDataSource
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function computeRowEntitySparklines(
        TableQueryEngine $engine,
        TableQueryContext $context,
        PeriodComparisonConfig $config,
        array $window,
        string $entityColumn,
        array $entityKeys,
        array $targets,
        ?Collection $currentCollection,
        ?DateRangeFilter $dateFilter,
        bool $useWhereDate,
        ?TableViewMode $activeViewMode,
        ?DataSource $customDataSource,
    ): array {
        $buckets = $config->getSparklineBuckets();

        if ($buckets < 4 || $targets === [] || $entityKeys === []) {
            return [];
        }

        $tz = $context->state->timezone !== '' ? $context->state->timezone : 'UTC';
        $labels = $this->buildSparklineLabels($window['current_utc_start'], $window['current_utc_end'], $buckets, $tz);

        if ($customDataSource instanceof CollectionDataSource && $currentCollection !== null) {
            $plainEntityAttr = str_contains($entityColumn, '.')
                ? substr($entityColumn, strrpos($entityColumn, '.') + 1)
                : $entityColumn;
            $dotEntity = str_replace('->', '.', $plainEntityAttr);
            $entitySegs = explode('.', $dotEntity);
            $resolver = $config->getRowKeyResolver();

            $byEntityRows = [];

            foreach ($currentCollection as $cRow) {
                $eVal = $resolver !== null ? $resolver($cRow) : data_get($cRow, $entitySegs);
                $eStr = ScalarNormalizer::toNullableString(ScalarNormalizer::enumValue($eVal));

                if ($eStr !== null && $eStr !== '') {
                    $byEntityRows[$eStr][] = $cRow;
                }
            }

            $metrics = array_map(
                static fn (array $t): array => [
                    'key' => $t['colKey'],
                    'column' => $t['column'],
                    'aggregate' => $t['aggregate'],
                ],
                $targets,
            );

            $out = [];

            foreach ($entityKeys as $entityKey) {
                $eStr = (string) $entityKey;
                $slice = new Collection($byEntityRows[$eStr] ?? []);
                $rawSeries = $customDataSource->bucketCollectionSparklines(
                    rows: $slice,
                    dateColumn: $window['date_column'],
                    utcStart: $window['current_utc_start'],
                    utcEnd: $window['current_utc_end'],
                    buckets: $buckets,
                    metrics: $metrics,
                );

                foreach ($targets as $t) {
                    $zeroFill = in_array($t['sqlFn'], ['SUM', 'COUNT'], true);
                    $vals = $rawSeries[$t['colKey']] ?? array_fill(0, $buckets, $zeroFill ? 0 : null);
                    $out[$eStr][$t['colKey']] = $this->finalizeSparklinePayload($buckets, $vals, $labels);
                }
            }

            return $out;
        }

        $query = $this->buildCurrentWindowQuery(
            engine: $engine,
            context: $context,
            window: $window,
            dateFilter: $dateFilter,
            useWhereDate: $useWhereDate,
            activeViewMode: $activeViewMode,
            customDataSource: $customDataSource,
        );

        $base = SqlQueryHelpers::stripOrderingAndSelects($query);
        $grammar = $base->getGrammar();
        $driver = $base->getConnection()->getDriverName();

        $qualifiedEntityCol = str_contains($entityColumn, '.')
            ? $entityColumn
            : ($query instanceof EloquentBuilder
                ? $query->getModel()->qualifyColumn($entityColumn)
                : $entityColumn);
        $wrappedEntity = $grammar->wrap($qualifiedEntityCol);

        $base->whereIn($qualifiedEntityCol, $entityKeys);

        [$bucketSql, $bucketBindings] = $this->compileSparklineBucketSql(
            query: $query,
            driver: $driver,
            dateColumn: $window['date_column'],
            utcStart: $window['current_utc_start'],
            utcEnd: $window['current_utc_end'],
            buckets: $buckets,
        );

        $selects = [
            "{$wrappedEntity} AS {$grammar->wrap('tabula_sp_entity')}",
            "{$bucketSql} AS {$grammar->wrap('tabula_sp_bucket')}",
        ];
        $bindings = $bucketBindings;

        foreach ($targets as $pos => $t) {
            $isCount = $t['sqlFn'] === 'COUNT';
            $compiled = SqlSummaryCompiler::resolveTargetSqlCompiled($query, $t['column'], null, $isCount);
            $alias = "tabula_rsp_{$pos}";
            $selects[] = "{$t['sqlFn']}({$compiled->sql}) AS {$grammar->wrap($alias)}";
            array_push($bindings, ...$compiled->bindings);
        }

        $rows = $base
            ->selectRaw(implode(', ', $selects), $bindings)
            ->groupByRaw("{$wrappedEntity}, {$grammar->wrap('tabula_sp_bucket')}")
            ->get();

        $bucketed = [];

        foreach ($rows as $row) {
            $eStr = (string) ($row->tabula_sp_entity ?? '');
            $bIdx = (int) ($row->tabula_sp_bucket ?? -1);

            if ($eStr !== '' && $bIdx >= 0 && $bIdx < $buckets) {
                $bucketed[$eStr][$bIdx] = $row;
            }
        }

        $out = [];

        foreach ($entityKeys as $entityKey) {
            $eStr = (string) $entityKey;

            foreach ($targets as $pos => $t) {
                $alias = "tabula_rsp_{$pos}";
                $zeroFill = in_array($t['sqlFn'], ['SUM', 'COUNT'], true);
                $vals = [];

                for ($b = 0; $b < $buckets; $b++) {
                    $val = isset($bucketed[$eStr][$b])
                        ? SqlSummaryCompiler::normalizeNumeric($bucketed[$eStr][$b]->{$alias} ?? null)
                        : null;
                    $vals[] = $val ?? ($zeroFill ? 0 : null);
                }

                $out[$eStr][$t['colKey']] = $this->finalizeSparklinePayload($buckets, $vals, $labels);
            }
        }

        return $out;
    }

    /**
     * Compile a driver-portable 0..(B-1) integer bucket expression over [utcStart, utcEnd].
     *
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     * @return array{0: string, 1: list<int|float>}
     */
    private function compileSparklineBucketSql(
        EloquentBuilder|QueryBuilder $query,
        string $driver,
        string $dateColumn,
        CarbonImmutable $utcStart,
        CarbonImmutable $utcEnd,
        int $buckets,
    ): array {
        $startUnix = $utcStart->setMicrosecond(0)->utc()->getTimestamp();
        $endUnix = $utcEnd->setMicrosecond(0)->utc()->getTimestamp();
        $totalSeconds = max(1, ($endUnix - $startUnix) + 1);
        $bucketSeconds = max(1.0, $totalSeconds / $buckets);
        $maxIdx = max(0, $buckets - 1);

        $wrapped = JsonPathSql::isJsonPath($dateColumn)
            ? JsonPathSql::extract($query, $dateColumn, $driver === 'pgsql' ? 'timestamp' : null)
            : SqlSummaryCompiler::wrapColumn($query, $dateColumn);

        if ($driver === 'pgsql') {
            $sql = "LEAST(?, GREATEST(0, CAST(FLOOR((EXTRACT(EPOCH FROM {$wrapped})::double precision - ?) / ?::double precision) AS INTEGER)))";

            return [$sql, [$maxIdx, $startUnix, $bucketSeconds]];
        }

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $sql = "LEAST(?, GREATEST(0, CAST(FLOOR((UNIX_TIMESTAMP({$wrapped}) - ?) / ?) AS SIGNED)))";

            return [$sql, [$maxIdx, $startUnix, $bucketSeconds]];
        }

        $sql = "MIN(?, MAX(0, CAST((CAST(strftime('%s', {$wrapped}) AS REAL) - ?) / CAST(? AS REAL) AS INTEGER)))";

        return [$sql, [$maxIdx, $startUnix, $bucketSeconds]];
    }

    /**
     * @return list<string>
     */
    private function buildSparklineLabels(
        CarbonImmutable $utcStart,
        CarbonImmutable $utcEnd,
        int $buckets,
        string $timezone,
    ): array {
        $startUnix = $utcStart->setMicrosecond(0)->utc()->getTimestamp();
        $endUnix = $utcEnd->setMicrosecond(0)->utc()->getTimestamp();
        $totalSeconds = max(1, ($endUnix - $startUnix) + 1);
        $stepSeconds = $totalSeconds / $buckets;
        $labels = [];

        for ($i = 0; $i < $buckets; $i++) {
            $bucketTs = (int) floor($startUnix + ($i * $stepSeconds));
            $labels[] = CarbonImmutable::createFromTimestampUTC($bucketTs)
                ->setTimezone($timezone)
                ->toDateString();
        }

        return $labels;
    }

    /**
     * @param  list<int|float|null>  $values
     * @param  list<string>  $labels
     * @return array{
     *     buckets: int,
     *     values: list<int|float|null>,
     *     labels: list<string>,
     *     min: int|float|null,
     *     max: int|float|null,
     *     trend: 'up'|'down'|'flat'|'none',
     * }
     */
    private function finalizeSparklinePayload(int $buckets, array $values, array $labels): array
    {
        $nonNull = array_values(array_filter(
            $values,
            static fn (int|float|null $v): bool => $v !== null,
        ));

        if ($nonNull === []) {
            return [
                'buckets' => $buckets,
                'values' => $values,
                'labels' => $labels,
                'min' => null,
                'max' => null,
                'trend' => 'none',
            ];
        }

        $min = min($nonNull);
        $max = max($nonNull);
        $first = $nonNull[0];
        $last = $nonNull[count($nonNull) - 1];

        if (count($nonNull) < 2 || (float) $first === (float) $last) {
            $trend = 'flat';
        } elseif ($last > $first) {
            $trend = 'up';
        } else {
            $trend = 'down';
        }

        return [
            'buckets' => $buckets,
            'values' => $values,
            'labels' => $labels,
            'min' => $min,
            'max' => $max,
            'trend' => $trend,
        ];
    }

    /**
     * Resolve an FX execution context covering the prior comparison period's currencies/dated pairs.
     *
     * @param  EloquentBuilder<Model>|QueryBuilder|null  $priorQuery
     * @param  Collection<int, mixed>|null  $priorCollection
     */
    private function resolvePriorFxContext(
        TableQueryEngine $engine,
        TableQueryContext $context,
        FxExecutionContext $currentFx,
        EloquentBuilder|QueryBuilder|null $priorQuery,
        ?Collection $priorCollection,
    ): ?FxExecutionContext {
        if (! $currentFx->active || $currentFx->reportingCurrency === null) {
            return null;
        }

        $fxConfig = $context->config->getFxConfig();

        if ($fxConfig === null) {
            return $currentFx;
        }

        $currencyColumns = [];
        $fixedCurrencies = [];

        if ($fxConfig->getFxColumn() !== null) {
            $currencyColumns[] = $fxConfig->getFxColumn();
        }

        foreach ($context->visibleColumns as $col) {
            $comp = $col->getComponent();

            if (! $comp instanceof MoneyCell) {
                continue;
            }

            if ($comp->getCurrencyColumn() !== null) {
                $currencyColumns[] = $comp->getCurrencyColumn();
            } else {
                $fixedCurrencies[] = $comp->getCurrency();
            }
        }

        $currencyColumns = array_values(array_unique($currencyColumns));
        $fixedCurrencies = array_values(array_unique($fixedCurrencies));

        $container = Container::getInstance();
        $fxManager = $container->bound(FxManager::class) ? $container->make(FxManager::class) : new FxManager;
        $provider = $fxManager->resolveForTable($context->config, $context->request);

        if ($priorCollection !== null) {
            return $engine->resolveFxContextFromCollection(
                $priorCollection,
                $fxConfig,
                $provider,
                $currentFx->reportingCurrency,
                $currencyColumns,
                $fixedCurrencies,
                $context,
            );
        }

        if ($priorQuery !== null) {
            return $engine->resolveFxContextFromBuilder(
                $priorQuery,
                $fxConfig,
                $provider,
                $currentFx->reportingCurrency,
                $currencyColumns,
                $fixedCurrencies,
            );
        }

        return $currentFx;
    }

    /**
     * @param  list<array<string, mixed>>  $nodes
     * @param  array<string, array<string, mixed>>  $index
     */
    private function indexGroupsByPath(array $nodes, array &$index): void
    {
        foreach ($nodes as $node) {
            $path = (string) ($node['path'] ?? $node['key'] ?? '');

            if ($path !== '') {
                $index[$path] = $node;
            }

            if (is_array($node['children'] ?? null) && $node['children'] !== []) {
                $this->indexGroupsByPath($node['children'], $index);
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $groups
     * @param  array<string, array<string, mixed>>  $priorByPath
     * @param  array<string, Column<mixed>>  $columnsByKey
     * @return list<array<string, mixed>>
     */
    private function applyGroupComparisonsRecursive(
        array $groups,
        array $priorByPath,
        array $columnsByKey,
        PeriodComparisonConfig $config,
        int &$processedCount,
        int $maxGroups,
    ): array {
        $defaultPolarity = $config->getDefaultPolarity();
        $defaultFormat = $config->getDefaultFormat();
        $defaultZeroBaseline = $config->getZeroBaselineBehavior();
        $infinityCap = $config->getInfinityCapPercent();

        foreach ($groups as $gIdx => $group) {
            if ($processedCount >= $maxGroups) {
                break;
            }

            $processedCount++;
            $path = (string) ($group['path'] ?? $group['key'] ?? '');
            $priorGroup = $priorByPath[$path] ?? null;

            $groups[$gIdx]['comparison'] = [
                'count' => VarianceCalculator::compute(
                    current: (int) ($group['count'] ?? 0),
                    prior: $priorGroup !== null ? (int) ($priorGroup['count'] ?? 0) : 0,
                    polarity: $defaultPolarity,
                    zeroBaseline: $defaultZeroBaseline,
                    infinityCapPercent: $infinityCap,
                    coerceNullPriorToZero: true,
                ),
            ];

            if (is_array($group['summaries'] ?? null)) {
                foreach ($group['summaries'] as $colKey => $entries) {
                    $col = $columnsByKey[$colKey] ?? null;

                    if ($col === null || $col->isSensitive() || $col->isComparisonExcluded()) {
                        continue;
                    }

                    $filteredSummarizers = [];

                    foreach ($col->getSummarizers() as $summarizer) {
                        if (in_array($summarizer->getScope(), [SummaryScope::Filtered, SummaryScope::Both], true)) {
                            $filteredSummarizers[] = $summarizer;
                        }
                    }

                    foreach ($entries as $sPos => $entry) {
                        /** @var Summarizer|null $summarizer */
                        $summarizer = $filteredSummarizers[$sPos] ?? null;

                        if ($summarizer !== null && $summarizer->isComparisonExcluded()) {
                            continue;
                        }

                        $sumRule = $summarizer?->getComparisonRule();
                        $colRule = $col->getComparisonRule();

                        if (($sumRule !== null && ! $sumRule->isEnabled()) || ($colRule !== null && ! $colRule->isEnabled())) {
                            continue;
                        }

                        $polarity = $sumRule?->getRawPolarity() ?? $colRule?->getRawPolarity() ?? $defaultPolarity;
                        $format = $sumRule?->getRawFormat() ?? $colRule?->getRawFormat() ?? $defaultFormat;
                        $zeroBaseline = $sumRule?->getRawZeroBaseline() ?? $colRule?->getRawZeroBaseline() ?? $defaultZeroBaseline;
                        $coerceZero = ! ($summarizer instanceof Average || $summarizer instanceof Min || $summarizer instanceof Max);

                        $currRaw = $entry['value'] ?? null;
                        $priorRaw = $priorGroup['summaries'][$colKey][$sPos]['value'] ?? null;

                        if (is_array($currRaw) || is_array($priorRaw)) {
                            $currMap = is_array($currRaw) ? $this->normalizeCurrencyMap($currRaw) : [];
                            $priorMap = is_array($priorRaw) ? $this->normalizeCurrencyMap($priorRaw) : [];
                            $groups[$gIdx]['summaries'][$colKey][$sPos]['comparison'] = VarianceCalculator::computeMultiCurrency(
                                currentByCurrency: $currMap,
                                priorByCurrency: $priorMap,
                                polarity: $polarity,
                                format: $format,
                                zeroBaseline: $zeroBaseline,
                                infinityCapPercent: $infinityCap,
                                coerceNullPriorToZero: $coerceZero,
                                sparklineRequested: false,
                            );

                            continue;
                        }

                        $metric = VarianceCalculator::compute(
                            current: $this->toNumericOrNull($currRaw),
                            prior: $this->toNumericOrNull($priorRaw),
                            polarity: $polarity,
                            zeroBaseline: $zeroBaseline,
                            infinityCapPercent: $infinityCap,
                            coerceNullPriorToZero: $coerceZero,
                        );
                        $metric['polarity'] = $polarity->value;
                        $metric['format'] = $format->value;

                        $groups[$gIdx]['summaries'][$colKey][$sPos]['comparison'] = $metric;
                    }
                }
            }

            if (is_array($group['children'] ?? null) && $group['children'] !== []) {
                $groups[$gIdx]['children'] = $this->applyGroupComparisonsRecursive(
                    groups: $group['children'],
                    priorByPath: $priorByPath,
                    columnsByKey: $columnsByKey,
                    config: $config,
                    processedCount: $processedCount,
                    maxGroups: $maxGroups,
                );
            }
        }

        return $groups;
    }

    private function columnsReferToSameField(string $left, string $right): bool
    {
        $norm = static function (string $col): string {
            $trimmed = trim($col);

            if (str_contains($trimmed, '->')) {
                return $trimmed;
            }

            return str_contains($trimmed, '.')
                ? substr($trimmed, strrpos($trimmed, '.') + 1)
                : $trimmed;
        };

        return $norm($left) === $norm($right);
    }

    /**
     * @param  array<mixed>  $map
     * @return array<string, int|float>
     */
    private function normalizeCurrencyMap(array $map): array
    {
        $out = [];

        foreach ($map as $currency => $val) {
            $num = $this->toNumericOrNull($val);

            if ($num !== null) {
                $out[(string) $currency] = $num;
            }
        }

        return $out;
    }

    /**
     * @param  Column<mixed>  $column
     * @return array<string, int|float>
     */
    private function scalarToSingleCurrencyMap(mixed $value, Column $column): array
    {
        $num = $this->toNumericOrNull($value);

        if ($num === null) {
            return [];
        }

        $component = $column->getComponent();
        $currency = $component instanceof MoneyCell ? $component->getCurrency() : 'USD';

        return [$currency => $num];
    }

    private function toNumericOrNull(mixed $value): int|float|null
    {
        if (is_int($value) || is_float($value)) {
            return $value;
        }

        if (is_string($value) && is_numeric($value)) {
            return str_contains($value, '.') ? (float) $value : (int) $value;
        }

        return null;
    }
}
