<?php

declare(strict_types=1);

namespace Tabula\Query;

use DateTimeInterface;
use Illuminate\Container\Container;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tabula\AbstractTable;
use Tabula\Charts\ChartDataResolver;
use Tabula\Charts\ChartSeries;
use Tabula\Columns\Column;
use Tabula\Columns\ComputedColumn;
use Tabula\Columns\FormulaColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Comments\CommentService;
use Tabula\Comparison\PeriodComparisonResolver;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\Cells\MoneyCell;
use Tabula\Contracts\DataSource;
use Tabula\Contracts\DataSourceResult;
use Tabula\Contracts\FxRateProvider;
use Tabula\DataSources\CollectionDataSource;
use Tabula\DataSources\EloquentDataSource;
use Tabula\DataSources\QueryBuilderDataSource;
use Tabula\Enums\ComparisonMode;
use Tabula\Enums\CountStrategy;
use Tabula\Enums\FxFallbackBehavior;
use Tabula\Enums\FxRateMode;
use Tabula\Enums\PaginationMode;
use Tabula\Enums\SummaryScope;
use Tabula\Enums\TreeLoadStrategy;
use Tabula\Enums\TreeStorage;
use Tabula\Events\TableQueryExecuted;
use Tabula\Exceptions\FormulaSyntaxException;
use Tabula\Exceptions\FxRateUnavailableException;
use Tabula\Exceptions\UnsupportedCursorSortException;
use Tabula\Exports\ExportValueExtractor;
use Tabula\Filters\CommentsFilter;
use Tabula\Filters\Filter;
use Tabula\Filters\QueryBuilderFilter;
use Tabula\Formulas\CompiledSqlFormula;
use Tabula\Fx\FxConfig;
use Tabula\Fx\FxExecutionContext;
use Tabula\Fx\FxManager;
use Tabula\Fx\FxRateKey;
use Tabula\Fx\FxSqlCompiler;
use Tabula\Grouping\GroupSummaryResolver;
use Tabula\Grouping\RowGroup;
use Tabula\Pivot\PivotQueryResolver;
use Tabula\Portals\PartnerPortalContext;
use Tabula\Portals\PartnerPortalScopeEnforcer;
use Tabula\Search\SearchQueryApplier;
use Tabula\Summaries\Average;
use Tabula\Summaries\Count;
use Tabula\Summaries\CustomSummary;
use Tabula\Summaries\Max;
use Tabula\Summaries\Min;
use Tabula\Summaries\Sum;
use Tabula\Summaries\Summarizer;
use Tabula\Support\ContainerConfig;
use Tabula\Support\JsonPathSql;
use Tabula\Support\ScalarNormalizer;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\Tabs\TabCountResolver;
use Tabula\Tree\TreeAssembler;
use Tabula\Tree\TreeCollectionResolver;
use Tabula\Tree\TreeExecutionState;
use Tabula\Tree\TreeQueryCompiler;
use Tabula\Tree\TreeRollupResolver;
use Tabula\Views\Modes\CalendarView;
use Tabula\Views\Modes\GanttView;
use Tabula\Views\Modes\GridView;
use Tabula\Views\Modes\PivotView;
use Tabula\Views\Modes\TableViewMode;
use Tabula\Views\Modes\TimelineView;
use Tabula\Views\Modes\TreeGridView;
use Throwable;

/**
 * Executes scoped table queries across Eloquent or custom DataSource adapters with telemetry and pagination strategies.
 */
final class TableQueryEngine
{
    /** @var array<string, array<string, array<string, bool>>> */
    private static array $nullableColumnCache = [];

    public function __construct(
        private readonly SearchQueryApplier $searchApplier = new SearchQueryApplier,
    ) {}

    public static function clearNullableColumnCache(): void
    {
        self::$nullableColumnCache = [];
    }

    /**
     * @param  array{endpoint?: string, include_counts?: bool, include_summaries?: bool, include_groups?: bool, include_charts?: bool, include_pivot?: bool}  $options
     */
    public function execute(
        AbstractTable $table,
        TableConfig $config,
        TableQueryState $state,
        Request $request,
        array $options = [],
    ): TableExecutionResult {
        $builder = TableBuilder::resolve($table, $config, $request);

        $endpoint = $options['endpoint'] ?? 'get';
        $portalContext = PartnerPortalContext::fromRequest($request);
        $stripSensitiveForEmbed = $endpoint === 'embed' && $config->shouldEmbedStripSensitiveColumns();
        $restrictSensitive = $stripSensitiveForEmbed || $portalContext !== null;
        $sensitiveTargets = $restrictSensitive
            ? self::resolveSensitiveColumnTargets($builder, true)
            : ['keys' => [], 'attributes' => []];
        $sensitiveAttributes = $sensitiveTargets['attributes'];

        $visibleColumns = [];

        foreach ($builder->columns() as $column) {
            if ($restrictSensitive && ($column->isSensitive() || isset($sensitiveTargets['keys'][$column->getKey()]))) {
                continue;
            }

            if ($portalContext !== null && ! $portalContext->allowsColumn($column->getKey())) {
                continue;
            }

            if ($column->isVisible($request)) {
                $visibleColumns[] = $column;
            }
        }

        $hiddenColumnKeys = self::resolveHiddenSearchColumnKeys($builder, $config, $request, $endpoint);
        $commentsActive = null;

        $visibleFilters = array_values(array_filter(
            $builder->filters(),
            static function (Filter $filter) use ($table, $config, $request, $endpoint, $restrictSensitive, $portalContext, $sensitiveAttributes, &$commentsActive): bool {
                if (! $filter->isVisible($request)) {
                    return false;
                }

                if ($filter instanceof CommentsFilter) {
                    $commentsActive ??= CommentService::resolveInstance()->isActiveForTable($table, $config, $request, $endpoint);

                    if (! $commentsActive) {
                        return false;
                    }
                }

                if ($filter instanceof QueryBuilderFilter) {
                    return true;
                }

                if ($portalContext !== null && ! $portalContext->allowsColumn($filter->getKey())) {
                    return false;
                }

                if (! $restrictSensitive || $sensitiveAttributes === []) {
                    return true;
                }

                return ! self::matchesSensitiveTarget($filter->getKey(), $sensitiveAttributes)
                    && ! self::matchesSensitiveTarget($filter->getColumn(), $sensitiveAttributes)
                    && ! self::matchesSensitiveTarget($filter->getJsonPath(), $sensitiveAttributes);
            },
        ));
        $isInitialHydration = $endpoint === 'inertia';
        $includeCounts = $options['include_counts']
            ?? ($isInitialHydration ? true : self::shouldIncludeSection($request, 'counts', default: true));
        $includeSummaries = $options['include_summaries']
            ?? ($isInitialHydration ? true : self::shouldIncludeSection($request, 'summaries', default: true));
        $includeGroups = $options['include_groups']
            ?? ($isInitialHydration ? true : self::shouldIncludeSection($request, 'groups', default: true));
        $includeCharts = $options['include_charts']
            ?? self::shouldIncludeCharts($request);
        $includePivot = $options['include_pivot']
            ?? ($isInitialHydration ? true : self::shouldIncludeSection($request, 'pivot', default: true));

        $context = new TableQueryContext(
            table: $table,
            config: $config,
            state: $state,
            request: $request,
            visibleColumns: $visibleColumns,
            visibleFilters: $visibleFilters,
            endpoint: $endpoint,
        );

        $prefill = $table->resolvePrefill($request);
        $usingPrefilledRows = $prefill !== null && $prefill->rows !== null;

        $customDataSource = $table->dataSource();
        $dataSource = $customDataSource ?? new EloquentDataSource($table, $this);

        if (! $usingPrefilledRows && $customDataSource !== null) {
            $capabilities = $customDataSource->capabilities();
            $mode = $config->getPaginationMode();

            if (in_array($mode, [PaginationMode::Cursor, PaginationMode::LoadMore], true) && ! $capabilities->cursorPagination) {
                throw new InvalidArgumentException(sprintf(
                    'DataSource [%s] on table [%s] does not support cursor pagination.',
                    $customDataSource::class,
                    $table::class,
                ));
            }
        }

        $tabs = $builder->tabs();
        $summaryColumns = array_values(array_filter(
            $visibleColumns,
            static fn (Column $column): bool => $column->hasSummarizers(),
        ));
        $activeViewModePre = self::resolveActiveViewMode($context);
        $isPivotRequest = $activeViewModePre instanceof PivotView;
        $isPivotAllowed = $isPivotRequest && ($endpoint !== 'embed' || $activeViewModePre->allowsInEmbeds());
        $activeGroups = self::resolveActiveGroups($context);
        $activeGroup = $activeGroups[0] ?? null;
        $authorizedCharts = array_values(array_filter(
            $builder->charts(),
            static function (ChartSeries $chart) use ($request, $stripSensitiveForEmbed, $sensitiveAttributes): bool {
                if (! $chart->isAuthorized($request)) {
                    return false;
                }

                if (! $stripSensitiveForEmbed || $sensitiveAttributes === []) {
                    return true;
                }

                return ! self::matchesSensitiveTarget($chart->getGroupColumn(), $sensitiveAttributes)
                    && ! self::matchesSensitiveTarget($chart->getAggregateColumn(), $sensitiveAttributes)
                    && ! self::matchesSensitiveTarget($chart->getJsonPath(), $sensitiveAttributes);
            },
        ));

        $collector = DebugTelemetryCollector::start();
        $summaries = [];
        $groups = [];
        $groupsTruncated = false;
        $charts = [];
        $pivot = null;
        $fxContext = null;
        $fxMeta = null;
        $tabCounts = [];
        $comparisonMeta = null;
        $rowComparisons = [];
        $cacheBuffer = new QueryCacheBuffer($table->name(), $config->getCacheStore());
        $tabCountResolver = new TabCountResolver;
        $bypassCacheReads = self::shouldBypassReadConnection($request, $table, $config);

        if (
            ! $bypassCacheReads
            && ! $usingPrefilledRows
            && $customDataSource === null
            && ($config->getPaginationMode() === PaginationMode::Offset || $config->isVirtualized())
            && $config->getCountStrategy() === CountStrategy::Cached
        ) {
            $cacheBuffer->preload(QueryCacheBuffer::buildScopedKey($context, 'tabula:count:', self::resolveCountCacheSegment($context), includeTab: true));
        }

        if (! $bypassCacheReads && ! $usingPrefilledRows && $includeCounts && $tabs !== []) {
            $tabCountResolver->preloadCache($context, $tabs, $cacheBuffer, $dataSource);
        }

        $hasFilteredSummaries = false;

        if (! $usingPrefilledRows && $includeSummaries && $summaryColumns !== []) {
            foreach ($summaryColumns as $column) {
                foreach ($column->getSummarizers() as $summarizer) {
                    if (in_array($summarizer->getScope(), [SummaryScope::Filtered, SummaryScope::Both], true)) {
                        $hasFilteredSummaries = true;

                        break 2;
                    }
                }
            }
        }

        $listingQuery = null;

        try {
            $run = function () use (
                $table,
                $config,
                $state,
                $request,
                $prefill,
                $usingPrefilledRows,
                $dataSource,
                $customDataSource,
                &$context,
                $hiddenColumnKeys,
                &$listingQuery,
                $collector,
                $cacheBuffer,
                $tabCountResolver,
                $includeCounts,
                $includeSummaries,
                $hasFilteredSummaries,
                $includeGroups,
                $includeCharts,
                $includePivot,
                $isPivotRequest,
                $isPivotAllowed,
                $activeViewModePre,
                $tabs,
                $summaryColumns,
                $activeGroups,
                $activeGroup,
                $authorizedCharts,
                &$summaries,
                &$groups,
                &$groupsTruncated,
                &$charts,
                &$pivot,
                &$fxContext,
                &$tabCounts,
                &$comparisonMeta,
                &$rowComparisons,
            ): DataSourceResult {
                /** @var DataSourceResult<mixed> $result */
                if ($isPivotRequest) {
                    $result = new DataSourceResult(
                        rows: new Collection,
                        mode: PaginationMode::None,
                        currentPage: 1,
                        perPage: 0,
                        total: 0,
                        totalIsEstimate: false,
                        totalCapped: false,
                        lastPage: 1,
                        from: null,
                        to: null,
                        nextCursor: null,
                        prevCursor: null,
                        hasMore: false,
                        hasPrevious: false,
                    );
                } else {
                    $result = $collector->measureStage('rows_ms', function () use ($prefill, $usingPrefilledRows, $config, $state, $dataSource, $customDataSource, $context, $hiddenColumnKeys, &$listingQuery, $collector, $cacheBuffer): DataSourceResult {
                        if ($usingPrefilledRows) {
                            return $this->buildPrefilledDataSourceResult($prefill, $config, $state);
                        }

                        if ($customDataSource === null && $dataSource instanceof EloquentDataSource) {
                            return $dataSource->executeWithCollector($context, $hiddenColumnKeys, $collector, $cacheBuffer, $listingQuery);
                        }

                        $activeMode = TableQueryEngine::resolveActiveViewMode($context);
                        $activeMode?->modifyQuery($context);

                        return $dataSource->execute($context);
                    });

                    $pageData = $table->afterPaginate($result->rows, $context);
                    $context = $context->withPageData($pageData);
                    $table->authorizeMany($result->rows, $request);
                }

                if (! $usingPrefilledRows && $includeCounts && $tabs !== []) {
                    $tabCounts = $collector->measureStage(
                        'tabs_ms',
                        fn (): array => $tabCountResolver->resolve($this, $context, $tabs, $cacheBuffer, $dataSource),
                    );
                }

                $activeViewMode = $activeViewModePre ?? self::resolveActiveViewMode($context);
                $sharedAggregateQuery = null;
                $getAggregateQuery = function () use (&$sharedAggregateQuery, &$context, $hiddenColumnKeys, $activeViewMode): Builder {
                    if ($sharedAggregateQuery !== null) {
                        return $sharedAggregateQuery;
                    }

                    $query = $this->buildScopedQuery(
                        $context,
                        forListing: false,
                        applyTab: true,
                        hiddenColumnKeys: $hiddenColumnKeys,
                    );

                    if ($activeViewMode !== null && $activeViewMode->isDatePaginated()) {
                        if ($activeViewMode instanceof GanttView) {
                            DateWindowResolver::applyOverlapRangeToQuery(
                                $query,
                                $context,
                                $activeViewMode,
                                $activeViewMode->getStartDateColumn(),
                                $activeViewMode->getEndDateColumn(),
                            );
                        } else {
                            DateWindowResolver::applyRangeToQuery($query, $context, $activeViewMode);
                        }
                    }

                    return $sharedAggregateQuery = $query;
                };

                $prefillCollection = ($usingPrefilledRows && $prefill !== null)
                    ? $this->extractPrefillCollection($prefill)
                    : null;

                $fxContext = $this->resolveExecutionFxContext(
                    context: $context,
                    customDataSource: $customDataSource,
                    getAggregateQuery: $getAggregateQuery,
                    prefillCollection: $prefillCollection,
                    authorizedCharts: $authorizedCharts,
                    activePivotView: ($isPivotAllowed && $includePivot && $activeViewMode instanceof PivotView) ? $activeViewMode : null,
                );

                if ($isPivotRequest && ! $isPivotAllowed) {
                    $pivot = ['unsupported_reason' => 'embed_not_allowed'];
                } elseif ($isPivotAllowed && $activeViewMode instanceof PivotView && $includePivot) {
                    $pivot = $collector->measureStage(
                        'pivot_ms',
                        function () use ($usingPrefilledRows, $prefillCollection, $context, $activeViewMode, $customDataSource, $getAggregateQuery, $fxContext): array {
                            $resolver = new PivotQueryResolver;

                            if ($usingPrefilledRows && $prefillCollection !== null) {
                                return $resolver->resolveFromCollection($prefillCollection, $context, $activeViewMode, $fxContext);
                            }

                            return $resolver->resolve(
                                engine: $this,
                                context: $context,
                                view: $activeViewMode,
                                customDataSource: $customDataSource,
                                scopedQuery: $customDataSource === null ? clone $getAggregateQuery() : null,
                                fxContext: $fxContext,
                            );
                        },
                    );
                    $result = new DataSourceResult(
                        rows: new Collection,
                        mode: PaginationMode::None,
                        currentPage: 1,
                        perPage: 0,
                        total: (int) ($pivot['matched_rows'] ?? 0),
                        totalIsEstimate: false,
                        totalCapped: false,
                        lastPage: 1,
                        from: null,
                        to: null,
                        nextCursor: null,
                        prevCursor: null,
                        hasMore: false,
                        hasPrevious: false,
                    );
                }

                if ($includeSummaries && $summaryColumns !== []) {
                    $summaries = $collector->measureStage(
                        'summaries_ms',
                        fn (): array => $this->computeColumnSummaries(
                            $context,
                            $summaryColumns,
                            $result->rows,
                            $customDataSource,
                            skipFiltered: $usingPrefilledRows,
                            scopedQuery: ($customDataSource === null && $hasFilteredSummaries) ? clone $getAggregateQuery() : null,
                            fxContext: $fxContext,
                        ),
                    );
                }

                if (! $usingPrefilledRows && ! $isPivotRequest && $includeGroups && $activeGroups !== []) {
                    $groupsOutput = $collector->measureStage(
                        'groups_ms',
                        fn (): array => $this->computeGroupsMulti(
                            $context,
                            $activeGroups,
                            $summaryColumns,
                            $customDataSource,
                            scopedQuery: $customDataSource === null ? clone $getAggregateQuery() : null,
                            fxContext: $fxContext,
                        ),
                    );
                    $groups = $groupsOutput['groups'];
                    $groupsTruncated = $groupsOutput['truncated'];
                }

                if (! $usingPrefilledRows && $includeCharts && $authorizedCharts !== []) {
                    $charts = $collector->measureStage(
                        'charts_ms',
                        fn (): array => $this->computeCharts(
                            $context,
                            $authorizedCharts,
                            $customDataSource,
                            scopedQuery: $customDataSource === null ? clone $getAggregateQuery() : null,
                            fxContext: $fxContext,
                        ),
                    );
                }

                if (
                    ! $usingPrefilledRows
                    && $config->allowsPeriodComparison()
                    && $context->state->compare !== null
                    && $context->state->compare !== ComparisonMode::Off->value
                ) {
                    $comparisonOutput = $collector->measureStage(
                        'comparison_ms',
                        fn (): array => (new PeriodComparisonResolver)->resolve(
                            engine: $this,
                            context: $context,
                            summaries: $summaries,
                            groups: $groups,
                            pageModels: $result->rows,
                            activeGroup: $activeGroup,
                            customDataSource: $customDataSource,
                            fxContext: $fxContext,
                            activeGroups: $activeGroups,
                        ),
                    );
                    $comparisonMeta = $comparisonOutput['meta'];
                    $summaries = $comparisonOutput['summaries'];
                    $groups = $comparisonOutput['groups'];
                    $rowComparisons = $comparisonOutput['row_comparisons'];
                }

                return $result;
            };

            $guardrails = $config->resolveGuardrails();

            if (! $usingPrefilledRows && $customDataSource === null && $guardrails->getMaxExecutionMs() !== null) {
                $listingQuery = $this->buildScopedQuery($context, forListing: true, hiddenColumnKeys: $hiddenColumnKeys);
                $result = $guardrails->runWithTimeout(
                    $listingQuery->getConnection(),
                    $run,
                    $table::class,
                );
            } else {
                $result = $run();
            }

            $cacheBuffer->flushWrites();
        } finally {
            $collector->stop();
        }

        $this->dispatchExecutedEvent($table, $config, $request, $endpoint, $collector, $result->rows->count());

        $debug = $this->shouldEmitDebug($config)
            ? $collector->toDebugArray()
            : null;
        $fxMeta = ($fxContext !== null && $fxContext->active)
            ? $fxContext->toMetaArray()
            : null;

        return new TableExecutionResult(
            result: $result,
            context: $context,
            summaries: $summaries,
            groups: $groups,
            charts: $charts,
            debug: $debug,
            tabCounts: $tabCounts,
            treeState: $result->treeState,
            comparisonMeta: $comparisonMeta,
            rowComparisons: $rowComparisons,
            pivot: $pivot,
            fxMeta: $fxMeta,
            groupsTruncated: $groupsTruncated,
            fxContext: $fxContext,
        );
    }

    private static function shouldIncludeCharts(Request $request): bool
    {
        $legacy = $request->query('include_charts');

        if ($legacy === '0' || $legacy === 'false' || $legacy === false) {
            return false;
        }

        if ($request->query->has('include')) {
            return self::shouldIncludeSection($request, 'charts', default: false);
        }

        return $legacy === '1' || $legacy === 'true' || $legacy === true;
    }

    public static function resolveActiveGroup(TableQueryContext $context): ?RowGroup
    {
        return self::resolveActiveGroups($context)[0] ?? null;
    }

    /**
     * Resolve ordered authorized RowGroup instances for single- or multi-level grouping.
     *
     * @return list<RowGroup>
     */
    public static function resolveActiveGroups(TableQueryContext $context): array
    {
        $activeMode = self::resolveActiveViewMode($context);

        if ($activeMode instanceof TreeGridView || $activeMode instanceof PivotView) {
            return [];
        }

        $levels = $context->state->groupByLevels();

        if ($levels === []) {
            return [];
        }

        $maxLevels = $context->config->getMaxGroupLevels();
        $levels = array_slice($levels, 0, max(1, $maxLevels));

        $builder = TableBuilder::resolve($context->table, $context->config, $context->request);
        $stripSensitiveForEmbed = $context->endpoint === 'embed' && $context->config->shouldEmbedStripSensitiveColumns();
        $sensitiveAttributes = $stripSensitiveForEmbed
            ? self::resolveSensitiveColumnTargets($builder)['attributes']
            : [];

        $byKey = [];

        foreach ($builder->groupByOptions() as $group) {
            if (! $group->isAuthorized($context->request)) {
                continue;
            }

            if ($sensitiveAttributes !== [] && (
                self::matchesSensitiveTarget($group->getKey(), $sensitiveAttributes)
                || self::matchesSensitiveTarget($group->getColumn(), $sensitiveAttributes)
                || self::matchesSensitiveTarget($group->getJsonPath(), $sensitiveAttributes)
            )) {
                continue;
            }

            $byKey[$group->getKey()] = $group;
        }

        $resolved = [];
        $seen = [];

        foreach ($levels as $key) {
            if (isset($seen[$key]) || ! isset($byKey[$key])) {
                continue;
            }

            $seen[$key] = true;
            $resolved[] = $byKey[$key];
        }

        return $resolved;
    }

    /**
     * Compute the canonical encoded `_group_path` metadata value for a row without mutating the row object.
     *
     * @param  list<RowGroup>  $activeGroups
     */
    public static function computeRowGroupPath(mixed $row, array $activeGroups, string $timezone = 'UTC'): string
    {
        if ($activeGroups === []) {
            return '';
        }

        $tz = $timezone !== '' ? $timezone : 'UTC';
        $segments = [];

        foreach ($activeGroups as $group) {
            $jsonPath = $group->getJsonPath();

            if ($jsonPath !== null && $jsonPath !== '') {
                $parts = explode('->', $jsonPath);
                $root = $parts[0];
                $raw = data_get($row, $root);

                if (is_string($raw)) {
                    $decoded = json_decode($raw, true);

                    if (json_last_error() === JSON_ERROR_NONE) {
                        $raw = $decoded;
                    }
                }

                for ($i = 1, $len = count($parts); $i < $len; $i++) {
                    $raw = is_array($raw) || is_object($raw) ? data_get($raw, $parts[$i]) : null;
                }
            } else {
                $raw = data_get($row, $group->getColumn());
            }

            $raw = ScalarNormalizer::enumValue($raw);

            if ($group->getDateBucket() !== null) {
                $segments[] = GroupSummaryResolver::formatRawDateBucketKey($raw, $group->getDateBucket(), $tz);
            } else {
                $segments[] = $raw === null ? '' : (string) $raw;
            }
        }

        return GroupSummaryResolver::encodePath($segments);
    }

    public static function shouldIncludeSection(Request $request, string $section, bool $default = true): bool
    {
        if (! $request->query->has('include')) {
            return $default;
        }

        $raw = $request->query('include');

        if (is_array($raw)) {
            $items = array_values(array_filter(
                array_map(
                    static fn (mixed $v): string => (string) $v,
                    array_filter($raw, static fn (mixed $v): bool => is_scalar($v)),
                ),
                static fn (string $v): bool => $v !== '',
            ));

            return in_array($section, $items, true);
        }

        if (is_string($raw)) {
            $items = array_values(array_filter(
                array_map('trim', explode(',', $raw)),
                static fn (string $v): bool => $v !== '',
            ));

            return in_array($section, $items, true);
        }

        return false;
    }

    public static function markFreshWriteSession(Request $request, AbstractTable $table, TableConfig $config): void
    {
        if ($config->usesResponseCache()) {
            TableResponseCache::flushIfConfigured($table, $config);
        }

        QueryCacheBuffer::flushTable($table->name(), $config->getCacheStore());

        if ($config->getReadConnection() === null || ! $config->shouldForceWriteAfterMutation()) {
            return;
        }

        if (! $request->hasSession()) {
            return;
        }

        $request->session()->put('tabula.fresh.'.$table->name(), time() + 5);
    }

    public static function shouldBypassReadConnection(Request $request, AbstractTable $table, TableConfig $config): bool
    {
        if ($request->header('X-Tabula-Fresh') === '1') {
            return true;
        }

        if ($config->shouldForceWriteAfterMutation() && $request->hasSession()) {
            $expiresAt = $request->session()->get('tabula.fresh.'.$table->name());

            if (is_numeric($expiresAt) && (int) $expiresAt >= time()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  Builder<Model>  $query
     */
    public static function applyReadConnectionToBuilder(
        Builder $query,
        TableConfig $config,
        Request $request,
        ?AbstractTable $table = null,
    ): void {
        $readConnection = $config->getReadConnection();

        if ($readConnection === null) {
            return;
        }

        $bypass = $table !== null
            ? self::shouldBypassReadConnection($request, $table, $config)
            : $request->header('X-Tabula-Fresh') === '1';

        if ($bypass) {
            return;
        }

        $container = Container::getInstance();

        if (! $container->bound('db')) {
            return;
        }

        $connection = $container->make('db')->connection($readConnection);

        if ($connection instanceof ConnectionInterface) {
            $query->getModel()->setConnection($readConnection);
            $base = $query->getQuery();
            $base->connection = $connection;
            $base->grammar = $connection->getQueryGrammar();
            $base->processor = $connection->getPostProcessor();
        }
    }

    /**
     * Execute the full Eloquent query pipeline (invoked by EloquentDataSource::execute()).
     *
     * @param  list<string>  $hiddenColumnKeys
     * @param  Builder<Model>|null  $listingQuery
     * @return DataSourceResult<Model>
     */
    public function executeEloquent(
        TableQueryContext $context,
        ?DebugTelemetryCollector $collector = null,
        array $hiddenColumnKeys = [],
        ?QueryCacheBuffer $cacheBuffer = null,
        ?Builder $listingQuery = null,
    ): DataSourceResult {
        $activeMode = self::resolveActiveViewMode($context);
        $isDatePaginated = $activeMode !== null && $activeMode->isDatePaginated();
        $isEagerTree = $activeMode instanceof TreeGridView && $activeMode->getStrategy() === TreeLoadStrategy::Eager;

        if (! $isDatePaginated && ! $isEagerTree) {
            $this->assertCursorSortSafety($context, $listingQuery);
        }

        if ($activeMode instanceof TreeGridView) {
            return $this->executeEloquentTree($context, $activeMode, $collector, $hiddenColumnKeys, $cacheBuffer, $listingQuery);
        }

        if ($listingQuery !== null) {
            $query = $listingQuery;
        } else {
            if ($hiddenColumnKeys === []) {
                $builder = TableBuilder::resolve($context->table, $context->config, $context->request);
                $hiddenColumnKeys = self::resolveHiddenSearchColumnKeys($builder, $context->config, $context->request, $context->endpoint);
            }

            $query = $this->buildScopedQuery($context, forListing: true, hiddenColumnKeys: $hiddenColumnKeys);
        }

        // ai_row_drill_down already applies DateWindowResolver in buildScopedQuery() and needs bounded Simple LIMIT + accurate hasMore.
        if ($isDatePaginated && $context->endpoint !== 'ai_row_drill_down') {
            return $this->paginateDateWindow($query, $context, $activeMode);
        }

        return $this->paginateStandardEloquent($query, $context, $collector, $cacheBuffer);
    }

    /**
     * @param  Builder<Model>  $query
     * @return DataSourceResult<Model>
     */
    private function paginateStandardEloquent(
        Builder $query,
        TableQueryContext $context,
        ?DebugTelemetryCollector $collector,
        ?QueryCacheBuffer $cacheBuffer,
    ): DataSourceResult {
        $mode = $context->config->getPaginationMode();

        return match ($mode) {
            PaginationMode::Offset => $this->paginateOffset($query, $context, $collector, $cacheBuffer),
            PaginationMode::Simple => $this->paginateSimple($query, $context),
            PaginationMode::Cursor, PaginationMode::LoadMore => $this->paginateCursor($query, $context, $mode),
            PaginationMode::None => $context->config->isVirtualized()
                ? $this->paginateVirtualized($query, $context, $collector, $cacheBuffer)
                : $this->paginateNone($query),
        };
    }

    /**
     * Execute Lazy or Eager TreeGridView Eloquent pipelines without altering flat-table execution.
     *
     * @param  list<string>  $hiddenColumnKeys
     * @param  Builder<Model>|null  $listingQuery
     * @return DataSourceResult<Model>
     */
    private function executeEloquentTree(
        TableQueryContext $context,
        TreeGridView $view,
        ?DebugTelemetryCollector $collector,
        array $hiddenColumnKeys,
        ?QueryCacheBuffer $cacheBuffer,
        ?Builder $listingQuery,
    ): DataSourceResult {
        if ($hiddenColumnKeys === []) {
            $builder = TableBuilder::resolve($context->table, $context->config, $context->request);
            $hiddenColumnKeys = self::resolveHiddenSearchColumnKeys($builder, $context->config, $context->request, $context->endpoint);
        }

        $rowKey = $context->config->getRowKey();
        $effectiveMaxDepth = $view->getEffectiveMaxDepth();
        $compiler = new TreeQueryCompiler;
        $assembler = new TreeAssembler($compiler);
        $rollupResolver = new TreeRollupResolver($compiler);
        $isFiltered = TreeCollectionResolver::hasActiveSearchOrFilters($context);
        $strategy = $view->getStrategy();

        $baseUnfiltered = null;
        $getBaseUnfiltered = function () use (&$baseUnfiltered, $context, $hiddenColumnKeys): Builder {
            return $baseUnfiltered ??= $this->buildScopedQuery(
                $context,
                forListing: false,
                hiddenColumnKeys: $hiddenColumnKeys,
                applyTab: true,
                applySearchAndFilters: false,
            );
        };

        if ($strategy === TreeLoadStrategy::Eager) {
            $maxEagerNodes = $view->getEffectiveMaxEagerNodes();

            if ($isFiltered) {
                $filteredQuery = $listingQuery !== null
                    ? clone $listingQuery
                    : $this->buildScopedQuery($context, forListing: true, hiddenColumnKeys: $hiddenColumnKeys, applyTab: true, applySearchAndFilters: true);

                $fetched = (clone $filteredQuery)->limit($maxEagerNodes + 1)->get();
                $truncated = $fetched->count() > $maxEagerNodes;
                /** @var Collection<int, Model> $matchedModels */
                $matchedModels = ($truncated ? $fetched->take($maxEagerNodes) : $fetched)->values();

                if (! $view->shouldIncludeAncestorsOnMatch()) {
                    $rollupsById = $view->getRollupUsing() !== null
                        ? $rollupResolver->evaluateCustomRollups($view->getRollupUsing(), $matchedModels, $context, $view->getRollups(), $view)
                        : [];

                    $treeState = $assembler->buildUniformLevelState(
                        rows: $matchedModels,
                        view: $view,
                        rowKey: $rowKey,
                        strategy: TreeLoadStrategy::Eager,
                        fixedDepth: 0,
                        fixedParentId: null,
                        childCountsById: [],
                        rollupsById: $rollupsById,
                        matched: true,
                        forceFlat: true,
                        totalNodes: $matchedModels->count(),
                        matchedCount: $matchedModels->count(),
                        isFilteredView: true,
                    );

                    $treeState = new TreeExecutionState(
                        view: $treeState->view,
                        strategy: $treeState->strategy,
                        maxDepth: $treeState->maxDepth,
                        nodesById: $treeState->nodesById,
                        truncated: $truncated,
                        totalNodes: $matchedModels->count(),
                        matchedCount: $matchedModels->count(),
                        isFilteredView: true,
                    );

                    return $this->buildUnpaginatedTreeResult($matchedModels, $treeState);
                }

                $matchedIds = [];
                $matchedSet = [];

                foreach ($matchedModels as $model) {
                    $id = $model->getAttribute($rowKey);

                    if (is_int($id) || is_string($id)) {
                        $matchedIds[] = $id;
                        $matchedSet[(string) $id] = true;
                    }
                }

                $ancestorIds = $matchedIds !== []
                    ? $compiler->resolveAncestorsForMatchedIds($getBaseUnfiltered(), $view, $matchedModels, $matchedIds, $rowKey, $effectiveMaxDepth)
                    : [];

                if ($ancestorIds === []) {
                    $allModels = $matchedModels;
                } else {
                    $unionIds = array_values(array_unique(array_merge($matchedIds, $ancestorIds), SORT_REGULAR));

                    if (count($unionIds) > $maxEagerNodes) {
                        $truncated = true;
                        $unionIds = array_slice($unionIds, 0, $maxEagerNodes);
                    }

                    $allModels = $this->hydrateTreeModelsByIds($context, $hiddenColumnKeys, $unionIds);
                }

                $assembled = $assembler->assembleForest(
                    models: $allModels,
                    view: $view,
                    context: $context,
                    rowKey: $rowKey,
                    strategy: TreeLoadStrategy::Eager,
                    matchedIds: $matchedSet,
                    truncated: $truncated,
                    totalNodes: $allModels->count(),
                    matchedCount: count($matchedIds),
                    isFilteredView: true,
                );

                /** @var Collection<int, Model> $rows */
                $rows = $assembled['rows'];

                return $this->buildUnpaginatedTreeResult($rows, $assembled['state']);
            }

            $storage = $view->getStorage();

            if ($storage === TreeStorage::MaterializedPath || $storage === TreeStorage::NestedSet) {
                $eagerQuery = $this->buildScopedQuery($context, forListing: true, hiddenColumnKeys: $hiddenColumnKeys, applyTab: true, applySearchAndFilters: false);
                $fetched = $eagerQuery->limit($maxEagerNodes + 1)->get();
                $truncated = $fetched->count() > $maxEagerNodes;
                /** @var Collection<int, Model> $rawModels */
                $rawModels = ($truncated ? $fetched->take($maxEagerNodes) : $fetched)->values();

                $assembled = $assembler->assembleForest(
                    models: $rawModels,
                    view: $view,
                    context: $context,
                    rowKey: $rowKey,
                    strategy: TreeLoadStrategy::Eager,
                    matchedIds: null,
                    truncated: $truncated,
                    totalNodes: $rawModels->count(),
                    matchedCount: null,
                    isFilteredView: false,
                );

                /** @var Collection<int, Model> $rows */
                $rows = $assembled['rows'];

                return $this->buildUnpaginatedTreeResult($rows, $assembled['state']);
            }

            $cte = $compiler->resolveEagerAdjacencySubtree($getBaseUnfiltered(), $view, $context, $rowKey, $effectiveMaxDepth, $maxEagerNodes);
            $models = $cte['ids'] !== []
                ? $this->hydrateTreeModelsByIds($context, $hiddenColumnKeys, $cte['ids'])
                : $context->table->query()->getModel()->newCollection();

            $assembled = $assembler->assembleForest(
                models: $models,
                view: $view,
                context: $context,
                rowKey: $rowKey,
                strategy: TreeLoadStrategy::Eager,
                matchedIds: null,
                truncated: $cte['truncated'],
                totalNodes: $models->count(),
                matchedCount: null,
                isFilteredView: false,
            );

            /** @var Collection<int, Model> $rows */
            $rows = $assembled['rows'];

            return $this->buildUnpaginatedTreeResult($rows, $assembled['state']);
        }

        // Lazy strategy
        if ($isFiltered) {
            $filteredQuery = $listingQuery !== null
                ? clone $listingQuery
                : $this->buildScopedQuery($context, forListing: true, hiddenColumnKeys: $hiddenColumnKeys, applyTab: true, applySearchAndFilters: true);

            $paginated = $this->paginateStandardEloquent($filteredQuery, $context, $collector, $cacheBuffer);
            $matchedModels = $paginated->rows;

            if (! $view->shouldIncludeAncestorsOnMatch()) {
                $rollupsById = ($view->getRollupUsing() !== null && $matchedModels->isNotEmpty())
                    ? $rollupResolver->evaluateCustomRollups($view->getRollupUsing(), $matchedModels, $context, $view->getRollups(), $view)
                    : [];

                $treeState = $assembler->buildUniformLevelState(
                    rows: $matchedModels,
                    view: $view,
                    rowKey: $rowKey,
                    strategy: TreeLoadStrategy::Lazy,
                    fixedDepth: 0,
                    fixedParentId: null,
                    childCountsById: [],
                    rollupsById: $rollupsById,
                    matched: true,
                    forceFlat: true,
                    totalNodes: $paginated->total,
                    matchedCount: $matchedModels->count(),
                    isFilteredView: true,
                );

                return $this->attachTreeStateToDataSourceResult($paginated, $matchedModels, $treeState);
            }

            $matchedIds = [];
            $matchedSet = [];

            foreach ($matchedModels as $model) {
                $id = $model->getAttribute($rowKey);

                if (is_int($id) || is_string($id)) {
                    $matchedIds[] = $id;
                    $matchedSet[(string) $id] = true;
                }
            }

            $ancestorIds = $matchedIds !== []
                ? $compiler->resolveAncestorsForMatchedIds($getBaseUnfiltered(), $view, $matchedModels, $matchedIds, $rowKey, $effectiveMaxDepth)
                : [];

            $allModels = $ancestorIds !== []
                ? $this->hydrateTreeModelsByIds($context, $hiddenColumnKeys, array_values(array_unique(array_merge($matchedIds, $ancestorIds), SORT_REGULAR)))
                : $matchedModels;

            $assembled = $assembler->assembleForest(
                models: $allModels,
                view: $view,
                context: $context,
                rowKey: $rowKey,
                strategy: TreeLoadStrategy::Lazy,
                matchedIds: $matchedSet,
                truncated: false,
                totalNodes: $paginated->total ?? $allModels->count(),
                matchedCount: count($matchedIds),
                isFilteredView: true,
            );

            /** @var Collection<int, Model> $rows */
            $rows = $assembled['rows'];

            return $this->attachTreeStateToDataSourceResult($paginated, $rows, $assembled['state']);
        }

        // Lazy unfiltered roots
        $rootsQuery = $listingQuery !== null
            ? clone $listingQuery
            : $this->buildScopedQuery($context, forListing: true, hiddenColumnKeys: $hiddenColumnKeys, applyTab: true, applySearchAndFilters: false);

        $rootCallback = $view->getRootQuery();

        if ($rootCallback !== null) {
            $rootCallback($rootsQuery, $context);
        } elseif ($view->getStorage() === TreeStorage::NestedSet) {
            $compiler->applyNestedSetRootFilter($rootsQuery, $getBaseUnfiltered(), $view, $rowKey);
        } elseif ($view->getStorage() === TreeStorage::MaterializedPath) {
            $compiler->applyMaterializedPathRootFilter($rootsQuery, $getBaseUnfiltered(), $view, $rowKey);
        } else {
            $qualifiedParent = $rootsQuery->getModel()->qualifyColumn($view->getParentColumn());
            $rootValue = $view->getRootValue();

            if ($rootValue === null) {
                $rootsQuery->whereNull($qualifiedParent);
            } else {
                $rootsQuery->where($qualifiedParent, $rootValue);
            }
        }

        $childrenRelation = $view->getChildrenRelation();

        if ($childrenRelation !== null) {
            $compiler->applyChildrenRelationConstraint($rootsQuery, $getBaseUnfiltered(), $view, $childrenRelation, $rowKey);
        }

        $paginated = $this->paginateStandardEloquent($rootsQuery, $context, $collector, $cacheBuffer);
        $childCountsById = [];
        $hasChildrenMap = [];

        if ($paginated->rows->isNotEmpty()) {
            if ($childrenRelation !== null) {
                $countAttr = Str::snake($childrenRelation).'_count';
                $existsAttr = Str::snake($childrenRelation).'_exists';

                foreach ($paginated->rows as $model) {
                    $rawId = $model->getAttribute($rowKey);

                    if (! is_int($rawId) && ! is_string($rawId)) {
                        continue;
                    }

                    $idKey = (string) $rawId;

                    if ($view->showsChildCounts()) {
                        $cnt = (int) ($model->getAttribute($countAttr) ?? 0);
                        $childCountsById[$idKey] = $cnt;
                        $hasChildrenMap[$idKey] = $effectiveMaxDepth > 0 && $cnt > 0;
                    } else {
                        $exists = (bool) $model->getAttribute($existsAttr);
                        $childCountsById[$idKey] = $exists ? 1 : 0;
                        $hasChildrenMap[$idKey] = $effectiveMaxDepth > 0 && $exists;
                    }
                }
            } else {
                $rootIds = [];

                foreach ($paginated->rows as $model) {
                    $rawId = $model->getAttribute($rowKey);

                    if (is_int($rawId) || is_string($rawId)) {
                        $rootIds[] = $rawId;
                    }
                }

                $childCountsById = $compiler->fetchChildCounts($getBaseUnfiltered(), $view, $rootIds, $rowKey);

                foreach ($rootIds as $id) {
                    $idKey = (string) $id;
                    $hasChildrenMap[$idKey] = $effectiveMaxDepth > 0 && (($childCountsById[$idKey] ?? 0) > 0);
                }
            }
        }

        $rollupsById = ($view->hasRollups() && $paginated->rows->isNotEmpty())
            ? $rollupResolver->resolveForSqlModels($getBaseUnfiltered(), $view, $context, $paginated->rows, $hasChildrenMap, $rowKey, $effectiveMaxDepth)
            : [];

        $treeState = $assembler->buildUniformLevelState(
            rows: $paginated->rows,
            view: $view,
            rowKey: $rowKey,
            strategy: TreeLoadStrategy::Lazy,
            fixedDepth: 0,
            fixedParentId: null,
            childCountsById: $childCountsById,
            rollupsById: $rollupsById,
            sharedAncestorIds: [],
            matched: false,
            forceFlat: false,
            totalNodes: $paginated->total,
            isFilteredView: false,
        );

        return $this->attachTreeStateToDataSourceResult($paginated, $paginated->rows, $treeState);
    }

    /**
     * Hydrate full Eloquent models for an ID list using standard selects, eager loads, aggregates, and sorting.
     *
     * @param  list<string>  $hiddenColumnKeys
     * @param  list<string|int>  $ids
     * @return Collection<int, Model>
     */
    private function hydrateTreeModelsByIds(
        TableQueryContext $context,
        array $hiddenColumnKeys,
        array $ids,
    ): Collection {
        $base = $this->buildScopedQuery(
            $context,
            forListing: true,
            hiddenColumnKeys: $hiddenColumnKeys,
            applyTab: true,
            applySearchAndFilters: false,
        );

        if ($ids === []) {
            return $base->getModel()->newCollection();
        }

        $qualifiedKey = $base->getModel()->qualifyColumn($context->config->getRowKey());

        if (count($ids) <= 450) {
            return (clone $base)->whereIn($qualifiedKey, $ids)->get()->values();
        }

        $collected = [];

        foreach (array_chunk($ids, 450) as $chunk) {
            foreach ((clone $base)->whereIn($qualifiedKey, $chunk)->get() as $model) {
                $collected[] = $model;
            }
        }

        return $base->getModel()->newCollection($collected);
    }

    /**
     * @param  Collection<int, Model>  $rows
     * @return DataSourceResult<Model>
     */
    private function buildUnpaginatedTreeResult(Collection $rows, TreeExecutionState $treeState): DataSourceResult
    {
        $count = $rows->count();

        return new DataSourceResult(
            rows: $rows,
            mode: PaginationMode::None,
            currentPage: 1,
            perPage: $count,
            total: $count,
            totalIsEstimate: false,
            totalCapped: false,
            lastPage: 1,
            from: $count > 0 ? 1 : null,
            to: $count > 0 ? $count : null,
            nextCursor: null,
            prevCursor: null,
            hasMore: false,
            hasPrevious: false,
            treeState: $treeState,
        );
    }

    /**
     * @param  DataSourceResult<Model>  $paginated
     * @param  Collection<int, Model>  $rows
     * @return DataSourceResult<Model>
     */
    private function attachTreeStateToDataSourceResult(
        DataSourceResult $paginated,
        Collection $rows,
        TreeExecutionState $treeState,
    ): DataSourceResult {
        return new DataSourceResult(
            rows: $rows,
            mode: $paginated->mode,
            currentPage: $paginated->currentPage,
            perPage: $paginated->perPage,
            total: $paginated->total,
            totalIsEstimate: $paginated->totalIsEstimate,
            totalCapped: $paginated->totalCapped,
            lastPage: $paginated->lastPage,
            from: $paginated->from,
            to: $paginated->to,
            nextCursor: $paginated->nextCursor,
            prevCursor: $paginated->prevCursor,
            hasMore: $paginated->hasMore,
            hasPrevious: $paginated->hasPrevious,
            dateWindow: $paginated->dateWindow,
            gridPagination: $paginated->gridPagination,
            virtual: $paginated->virtual,
            treeState: $treeState,
        );
    }

    /**
     * Build a scoped Eloquent query applying read connection, selects, eager loads, aggregates, beforeQuery, active tab, search, filters, and sorting.
     *
     * @param  list<string>  $hiddenColumnKeys
     * @return Builder<Model>
     */
    public function buildScopedQuery(
        TableQueryContext $context,
        bool $forListing = true,
        array $hiddenColumnKeys = [],
        bool $applyTab = true,
        bool $applySearchAndFilters = true,
        bool $forceWriteConnection = false,
        ?string $excludeFilterKey = null,
    ): Builder {
        $table = $context->table;
        $config = $context->config;
        $state = $context->state;

        $query = $table->query();

        if (! $forceWriteConnection) {
            self::applyReadConnectionToBuilder($query, $config, $context->request, $table);
        }

        if ($forListing) {
            $this->applyColumnSelects($query, $context->visibleColumns, $context->request);
            $this->ensureTreeSelectColumns($query, $context);
            $this->applyColumnEagerLoads($query, $context->visibleColumns);
            $this->applyColumnAggregates($query, $context->visibleColumns);
        }

        $table->beforeQuery($query, $context);

        $portalContext = PartnerPortalContext::fromRequest($context->request);

        if ($portalContext !== null) {
            $portalConfig = $portalContext->config ?? $config->getPartnerPortalConfig();

            if ($portalConfig === null) {
                throw new HttpException(403, 'Partner portal configuration is missing.');
            }

            $enforcer = new PartnerPortalScopeEnforcer;
            $enforcer->assertScopeFiltersUnmodified($state->filters, $portalContext->grant, $portalConfig);
            $enforcer->applyToQuery($query, $portalContext->grant, $portalConfig, $context->request);
        }

        if ($applyTab && $state->tab !== null && $state->tab !== '') {
            $builder = TableBuilder::resolve($table, $config, $context->request);

            foreach ($builder->tabs() as $tab) {
                if ($tab->getKey() === $state->tab && $tab->isAuthorized($context->request)) {
                    $tab->apply($query, $context);

                    break;
                }
            }
        }

        if ($applySearchAndFilters) {
            $searchConfig = $table->search();
            $portalSensitiveAttrs = null;

            if ($searchConfig !== null && trim($state->search) !== '') {
                $searchBuilder = TableBuilder::resolve($table, $config, $context->request);

                if ($hiddenColumnKeys === []) {
                    $hiddenColumnKeys = self::resolveHiddenSearchColumnKeys(
                        $searchBuilder,
                        $config,
                        $context->request,
                        $context->endpoint,
                    );
                }

                $searchableVisibleColumns = $context->visibleColumns;
                $effectiveHiddenKeys = $hiddenColumnKeys;
                $extraSearchColumns = $searchBuilder->extraSearchColumns();
                $searchContext = $context;

                if ($portalContext !== null) {
                    $portalSensitive = self::resolveSensitiveColumnTargets($searchBuilder, true);
                    $portalSensitiveKeys = $portalSensitive['keys'];
                    $portalSensitiveAttrs = $portalSensitive['attributes'];
                    $searchableVisibleColumns = array_values(array_filter(
                        $searchableVisibleColumns,
                        static fn (Column $col): bool => ! $col->isSensitive()
                            && ! isset($portalSensitiveKeys[$col->getKey()])
                            && $portalContext->allowsColumn($col->getKey()),
                    ));
                    $extraSearchColumns = array_values(array_filter(
                        $extraSearchColumns,
                        static fn (string $extraCol): bool => $portalContext->allowsColumn($extraCol)
                            && ! self::matchesSensitiveTarget($extraCol, $portalSensitiveAttrs),
                    ));

                    foreach ($searchConfig->getColumns() as $configuredCol) {
                        if (
                            ! $portalContext->allowsColumn($configuredCol)
                            || self::matchesSensitiveTarget($configuredCol, $portalSensitiveAttrs)
                        ) {
                            $effectiveHiddenKeys[] = $configuredCol;
                        }
                    }

                    $effectiveHiddenKeys = array_values(array_unique($effectiveHiddenKeys));
                    $portalVisibleFilters = array_values(array_filter(
                        $context->visibleFilters,
                        static fn (Filter $filter): bool => $portalContext->allowsColumn($filter->getKey())
                            && ! self::matchesSensitiveTarget($filter->getKey(), $portalSensitiveAttrs)
                            && ! self::matchesSensitiveTarget($filter->getColumn(), $portalSensitiveAttrs)
                            && ! self::matchesSensitiveTarget($filter->getJsonPath(), $portalSensitiveAttrs),
                    ));
                    $searchContext = new TableQueryContext(
                        table: $context->table,
                        config: $context->config,
                        state: $context->state,
                        request: $context->request,
                        visibleColumns: $searchableVisibleColumns,
                        visibleFilters: $portalVisibleFilters,
                        pageData: $context->pageData,
                        endpoint: $context->endpoint,
                        query: $context->query,
                    );
                }

                $this->searchApplier->apply(
                    $query,
                    $searchConfig,
                    $state->search,
                    $searchableVisibleColumns,
                    $searchContext,
                    $effectiveHiddenKeys,
                    $extraSearchColumns,
                );
            }

            foreach ($context->visibleFilters as $filter) {
                $key = $filter->getKey();

                if ($excludeFilterKey !== null && $key === $excludeFilterKey) {
                    continue;
                }

                if ($portalContext !== null && ! ($filter instanceof QueryBuilderFilter)) {
                    $portalSensitiveAttrs ??= self::resolveSensitiveColumnTargets(
                        TableBuilder::resolve($table, $config, $context->request),
                        true,
                    )['attributes'];

                    if (
                        ! $portalContext->allowsColumn($key)
                        || self::matchesSensitiveTarget($key, $portalSensitiveAttrs)
                        || self::matchesSensitiveTarget($filter->getColumn(), $portalSensitiveAttrs)
                        || self::matchesSensitiveTarget($filter->getJsonPath(), $portalSensitiveAttrs)
                    ) {
                        continue;
                    }
                }

                if (! array_key_exists($key, $state->filters)) {
                    continue;
                }

                $value = $state->filters[$key];

                if ($value === null || $value === '' || $value === []) {
                    continue;
                }

                $filter->apply($query, $value, $context);
            }

            if ($portalContext === null && $state->filterPresets !== []) {
                $presetBuilder = TableBuilder::resolve($table, $config, $context->request);
                $presetsByKey = [];

                foreach ($presetBuilder->filterPresets() as $preset) {
                    if ($preset->isAuthorized($context->request)) {
                        $presetsByKey[$preset->getKey()] = $preset;
                    }
                }

                foreach ($state->filterPresets as $presetKey) {
                    if (isset($presetsByKey[$presetKey])) {
                        $presetsByKey[$presetKey]->apply($query, $context);
                    }
                }
            }
        }

        if ($forListing) {
            $activeMode = self::resolveActiveViewMode($context);
            $activeMode?->modifyQuery($context->withQuery($query));

            if ($activeMode !== null
                && $activeMode->isDatePaginated()
                && ! $activeMode instanceof CalendarView
                && ! $activeMode instanceof TimelineView
                && ! $activeMode instanceof GanttView) {
                DateWindowResolver::applyRangeToQuery($query, $context, $activeMode);
            }

            $this->applySorting($query, $context);
        }

        return $query;
    }

    public static function resolveActiveViewMode(TableQueryContext $context): ?TableViewMode
    {
        $builder = TableBuilder::resolve($context->table, $context->config, $context->request);

        foreach ($builder->viewModes() as $viewMode) {
            if ($viewMode->key() === $context->state->mode && $viewMode->isAuthorized($context->request)) {
                return $viewMode;
            }
        }

        return null;
    }

    /**
     * @return array{
     *     items_per_row: int,
     *     rows_per_page: int,
     *     rows_per_page_options: list<int>,
     *     items_per_page: int,
     * }|null
     */
    public static function resolveGridPaginationMeta(TableQueryContext $context, int $effectivePerPage): ?array
    {
        $activeMode = self::resolveActiveViewMode($context);

        if (! $activeMode instanceof GridView) {
            return null;
        }

        $itemsPerRow = $activeMode->getItemsPerRow();
        $effective = max(1, $effectivePerPage);

        return [
            'items_per_row' => $itemsPerRow,
            'rows_per_page' => max(1, (int) ceil($effective / $itemsPerRow)),
            'rows_per_page_options' => $activeMode->getRowsPerPageOptions($context->config),
            'items_per_page' => $effective,
        ];
    }

    /**
     * @param  Builder<Model>|null  $listingQuery
     */
    private function assertCursorSortSafety(TableQueryContext $context, ?Builder $listingQuery = null): void
    {
        $mode = $context->config->getPaginationMode();

        if (! in_array($mode, [PaginationMode::Cursor, PaginationMode::LoadMore], true)) {
            return;
        }

        $nullableColumns = $this->resolveNullableDbColumns($context, $listingQuery);
        $offending = [];

        foreach ($context->visibleColumns as $column) {
            if (! $column->isSortable()) {
                continue;
            }

            if ($column->isSubqueryAlias() || $column->getSortCallback() !== null || $column->usesDotRelation()) {
                $offending[] = $column->getKey();

                continue;
            }

            $hasSafety = $column->hasCoalesce();

            if ($column->hasJsonPath() && ! $hasSafety) {
                $offending[] = $column->getKey();

                continue;
            }

            $attr = $column->getAttribute();

            if (($nullableColumns[$attr] ?? false) === true && ! $hasSafety) {
                $offending[] = $column->getKey();
            }
        }

        if ($offending !== []) {
            throw UnsupportedCursorSortException::forColumns($context->table::class, $offending);
        }
    }

    /**
     * @param  Builder<Model>|null  $listingQuery
     * @return array<string, bool>
     */
    private function resolveNullableDbColumns(TableQueryContext $context, ?Builder $listingQuery = null): array
    {
        try {
            if ($listingQuery !== null) {
                $query = $listingQuery;
            } else {
                $query = $context->table->query();
                self::applyReadConnectionToBuilder($query, $context->config, $context->request, $context->table);
            }

            $connection = $query->getConnection();
            $connectionName = method_exists($connection, 'getName') ? ((string) ($connection->getName() ?? '')) : '';
            $tableName = $query->getModel()->getTable();

            if (isset(self::$nullableColumnCache[$connectionName][$tableName])) {
                return self::$nullableColumnCache[$connectionName][$tableName];
            }

            $schema = $connection->getSchemaBuilder();
            $columns = $schema->getColumns($tableName);
        } catch (Throwable) {
            return [];
        }

        $map = [];

        foreach ($columns as $colInfo) {
            if (is_array($colInfo) && isset($colInfo['name'])) {
                $map[(string) $colInfo['name']] = (bool) ($colInfo['nullable'] ?? false);
            }
        }

        if ($map !== []) {
            self::$nullableColumnCache[$connectionName][$tableName] = $map;
        }

        return $map;
    }

    /**
     * @param  Builder<Model>  $query
     */
    private function applyReadConnection(Builder $query, TableConfig $config, Request $request): void
    {
        self::applyReadConnectionToBuilder($query, $config, $request);
    }

    /**
     * @param  Builder<Model>  $query
     * @param  list<Column<mixed>>  $visibleColumns
     */
    private function applyColumnSelects(Builder $query, array $visibleColumns, ?Request $request = null): void
    {
        $selectColumns = [];

        foreach ($visibleColumns as $column) {
            foreach ($column->getSelectColumns() as $col) {
                $selectColumns[] = $col;
            }
        }

        if ($selectColumns !== [] && $query->getQuery()->columns !== null) {
            $query->addSelect(array_values(array_unique($selectColumns)));
        }

        foreach ($visibleColumns as $column) {
            if ($column instanceof FormulaColumn) {
                $column->applyFormulaSelect($query, $request);
            } elseif ($column instanceof ComputedColumn) {
                $column->applySelectRaw($query);
            }
        }
    }

    /**
     * Preserve structural TreeGridView columns when the host query defines an explicit select projection.
     *
     * @param  Builder<Model>  $query
     */
    private function ensureTreeSelectColumns(Builder $query, TableQueryContext $context): void
    {
        if ($query->getQuery()->columns === null) {
            return;
        }

        $activeMode = self::resolveActiveViewMode($context);

        if (! $activeMode instanceof TreeGridView) {
            return;
        }

        $model = $query->getModel();
        $required = [
            $context->config->getRowKey(),
        ];

        if ($activeMode->getOrderColumn() !== null) {
            $required[] = $activeMode->getOrderColumn();
        }

        if ($activeMode->getStorage() === TreeStorage::MaterializedPath) {
            $required[] = $activeMode->getPathColumn();
        } elseif ($activeMode->getStorage() === TreeStorage::NestedSet) {
            $required[] = $activeMode->getLeftColumn();
            $required[] = $activeMode->getRightColumn();
        } else {
            $required[] = $activeMode->getParentColumn();
        }

        $selects = array_map(
            static fn (string $col): string => $model->qualifyColumn($col),
            array_values(array_unique($required)),
        );

        $query->addSelect($selects);
    }

    /**
     * @param  Builder<Model>  $query
     * @param  list<Column<mixed>>  $visibleColumns
     */
    private function applyColumnEagerLoads(Builder $query, array $visibleColumns): void
    {
        ExportValueExtractor::applyColumnEagerLoads($query, $visibleColumns, autoLoadDotRelations: false);
    }

    /**
     * @param  Builder<Model>  $query
     * @param  list<Column<mixed>>  $visibleColumns
     */
    private function applyColumnAggregates(Builder $query, array $visibleColumns): void
    {
        foreach ($visibleColumns as $column) {
            if ($column->isRelationAggregate()) {
                $column->applyAggregate($query);
            }
        }
    }

    /**
     * @param  Builder<Model>  $query
     */
    private function applySorting(Builder $query, TableQueryContext $context): void
    {
        $sortableByKey = [];

        foreach ($context->visibleColumns as $column) {
            if ($column->isSortable()) {
                $sortableByKey[$column->getKey()] = $column;
            }
        }

        $isCursorMode = in_array(
            $context->config->getPaginationMode(),
            [PaginationMode::Cursor, PaginationMode::LoadMore],
            true,
        );

        $activeGroups = self::resolveActiveGroups($context);
        $isMultiGroup = count($activeGroups) > 1;

        foreach ($activeGroups as $gIdx => $activeGroup) {
            $groupDirection = $activeGroup->getDirection();

            if ($activeGroup->getDateBucket() !== null || $activeGroup->getJsonPath() !== null) {
                $groupSql = (new GroupSummaryResolver)->resolveGroupExpression(
                    $query,
                    $query->getConnection()->getDriverName(),
                    $activeGroup,
                );

                if ($isCursorMode) {
                    $alias = $isMultiGroup ? "__tabula_group_{$gIdx}" : '__tabula_group';
                    SqlQueryHelpers::ensureBaseStarSelect($query);
                    $query->selectRaw("({$groupSql}) AS ".$query->getQuery()->getGrammar()->wrap($alias));
                    $query->orderBy($alias, $groupDirection);
                } else {
                    $query->orderByRaw("({$groupSql}) ".strtoupper($groupDirection));
                }
            } else {
                $query->orderBy(
                    $query->getModel()->qualifyColumn($activeGroup->getColumn()),
                    $groupDirection,
                );
            }
        }

        $lastDirection = null;
        $lastColumn = null;

        if ($context->state->sort === []) {
            $activeMode = self::resolveActiveViewMode($context);

            if ($activeMode !== null && $activeMode->isDatePaginated() && $activeMode->defaultSortColumn() !== null) {
                $dateSortCol = (string) $activeMode->defaultSortColumn();
                $dateSortDir = strtolower($activeMode->defaultSortDirection()) === 'desc' ? 'desc' : 'asc';
                $lastDirection = $dateSortDir;

                if (JsonPathSql::isJsonPath($dateSortCol)) {
                    $query->orderByRaw(JsonPathSql::extract($query, $dateSortCol).' '.strtoupper($dateSortDir));
                } else {
                    $query->orderBy(
                        $query->getModel()->qualifyColumn($dateSortCol),
                        $dateSortDir,
                    );
                }
            } elseif ($activeMode instanceof TreeGridView) {
                $tieCol = $activeMode->getOrderColumn()
                    ?? ($activeMode->getStorage() === TreeStorage::NestedSet ? $activeMode->getLeftColumn() : null)
                    ?? ($activeMode->getStorage() === TreeStorage::MaterializedPath ? $activeMode->getPathColumn() : null);

                if ($tieCol !== null) {
                    $query->orderBy($query->getModel()->qualifyColumn($tieCol), 'asc');
                }
            }
        }

        foreach ($context->state->sort as $clause) {
            $column = $sortableByKey[$clause->column] ?? null;

            if ($column === null) {
                continue;
            }

            $direction = $clause->direction;
            $lastDirection = $direction;
            $lastColumn = $column;

            $callback = $column->getSortCallback();

            if ($callback !== null) {
                $callback($query, $direction, $context);

                continue;
            }

            $nulls = $column->getNullsPosition();

            if ($column instanceof FormulaColumn) {
                $column->activateRequest($context->request);
                $compiled = $column->compileForQuery($query, $context->request);

                if ($compiled !== null && ! $isCursorMode) {
                    SqlQueryHelpers::applyPortableRawNullsSort($query, "({$compiled->sql})", $direction, $nulls, $compiled->bindings);
                }

                continue;
            }

            if ($column->hasJsonPath()) {
                $cast = $column instanceof NumberColumn ? 'numeric' : null;
                $expr = JsonPathSql::extract($query, (string) $column->getJsonPath(), $cast);

                if ($isCursorMode) {
                    $sortExpr = $column->hasCoalesce()
                        ? SqlQueryHelpers::buildCoalesceSql($query, $expr, $column->getCoalesceValue())
                        : $expr;
                    $alias = '__tabula_sort_'.$column->getKey();
                    SqlQueryHelpers::ensureBaseStarSelect($query);
                    $query->selectRaw($sortExpr.' AS '.$query->getQuery()->getGrammar()->wrap($alias));
                    $query->orderBy($alias, $direction);

                    continue;
                }

                if ($nulls !== null) {
                    SqlQueryHelpers::applyPortableRawNullsSort($query, $expr, $direction, $nulls);

                    continue;
                }

                $query->orderByRaw("{$expr} ".strtoupper($direction));

                continue;
            }

            $sortTarget = $column->isSubqueryAlias()
                ? $column->getAttribute()
                : $query->getModel()->qualifyColumn($column->getAttribute());

            if ($isCursorMode && $column->hasCoalesce()) {
                $wrapped = $query->getQuery()->getGrammar()->wrap($sortTarget);
                $coalesceExpr = SqlQueryHelpers::buildCoalesceSql($query, $wrapped, $column->getCoalesceValue());
                $alias = '__tabula_sort_'.$column->getKey();
                SqlQueryHelpers::ensureBaseStarSelect($query);
                $query->selectRaw($coalesceExpr.' AS '.$query->getQuery()->getGrammar()->wrap($alias));
                $query->orderBy($alias, $direction);

                continue;
            }

            if ($nulls !== null && ! $isCursorMode) {
                $wrapped = $query->getQuery()->getGrammar()->wrap($sortTarget);
                SqlQueryHelpers::applyPortableRawNullsSort($query, $wrapped, $direction, $nulls);

                continue;
            }

            $query->orderBy($sortTarget, $direction);
        }

        $rowKey = $context->config->getRowKey();
        $isFinalColumnRowKey = $lastColumn !== null
            && ! ($lastColumn instanceof FormulaColumn)
            && ! $lastColumn->isSubqueryAlias()
            && ! $lastColumn->hasJsonPath()
            && $lastColumn->getSortCallback() === null
            && ($lastColumn->getKey() === $rowKey || $lastColumn->getAttribute() === $rowKey);

        if (! $isFinalColumnRowKey) {
            $query->orderBy(
                $query->getModel()->qualifyColumn($rowKey),
                $lastDirection ?? 'asc',
            );
        }
    }

    /**
     * @param  Builder<Model>  $query
     * @return DataSourceResult<Model>
     */
    private function paginateDateWindow(
        Builder $query,
        TableQueryContext $context,
        TableViewMode $viewMode,
    ): DataSourceResult {
        $cap = $this->resolveDateWindowMaxRows();
        $fetched = (clone $query)->limit($cap + 1)->get();
        $exceeded = $fetched->count() > $cap;
        $rows = ($exceeded ? $fetched->take($cap) : $fetched)->values();
        $count = $rows->count();

        return new DataSourceResult(
            rows: $rows,
            mode: $context->config->getPaginationMode(),
            currentPage: 1,
            perPage: $cap,
            total: $exceeded ? $cap : $count,
            totalIsEstimate: false,
            totalCapped: $exceeded,
            lastPage: 1,
            from: $count > 0 ? 1 : null,
            to: $count > 0 ? $count : null,
            nextCursor: null,
            prevCursor: null,
            hasMore: false,
            hasPrevious: false,
            dateWindow: DateWindowResolver::resolveMeta($context, $viewMode),
        );
    }

    private function resolveDateWindowMaxRows(): int
    {
        return ContainerConfig::int('tabula.defaults.date_window_max_rows', 500, 1);
    }

    /**
     * Execute virtualized range loading via a two-step deferred join (PK/covering-index inner slice + outer WHERE IN).
     *
     * @param  Builder<Model>  $query
     * @return DataSourceResult<Model>
     */
    private function paginateVirtualized(
        Builder $query,
        TableQueryContext $context,
        ?DebugTelemetryCollector $collector,
        ?QueryCacheBuffer $cacheBuffer = null,
    ): DataSourceResult {
        $config = $context->config;
        $rowKey = $config->getRowKey();
        $qualifiedKey = $query->getModel()->qualifyColumn($rowKey);

        /** @var DataSourceResult<Model> $result */
        $result = SqlQueryHelpers::paginateVirtualized(
            query: $query,
            context: $context,
            plainKey: $rowKey,
            qualifiedKey: $qualifiedKey,
            resolveTotal: fn (): int => $config->getCountStrategy() === CountStrategy::Cached
                ? $this->countCached($query, $context, $cacheBuffer)
                : $this->countExact($query),
            collector: $collector,
        );

        return $result;
    }

    /**
     * @param  Builder<Model>  $query
     * @return DataSourceResult<Model>
     */
    private function paginateNone(Builder $query): DataSourceResult
    {
        /** @var Collection<int, Model> $rows */
        $rows = (clone $query)->get()->values();

        return $this->buildUnpaginatedResult($rows);
    }

    /**
     * @template TRow of mixed
     *
     * @param  Collection<int, TRow>  $rows
     * @return DataSourceResult<TRow>
     */
    private function buildUnpaginatedResult(Collection $rows, ?int $rowsTotal = null): DataSourceResult
    {
        $count = $rows->count();

        return new DataSourceResult(
            rows: $rows,
            mode: PaginationMode::None,
            currentPage: 1,
            perPage: $count,
            total: $rowsTotal !== null ? max(0, $rowsTotal) : $count,
            totalIsEstimate: false,
            totalCapped: false,
            lastPage: 1,
            from: $count > 0 ? 1 : null,
            to: $count > 0 ? $count : null,
            nextCursor: null,
            prevCursor: null,
            hasMore: false,
            hasPrevious: false,
        );
    }

    /**
     * @param  Builder<Model>  $query
     * @return DataSourceResult<Model>
     */
    private function paginateOffset(
        Builder $query,
        TableQueryContext $context,
        ?DebugTelemetryCollector $collector,
        ?QueryCacheBuffer $cacheBuffer = null,
    ): DataSourceResult {
        $config = $context->config;
        $state = $context->state;

        $page = max(1, $state->page);
        $perPage = max(1, $state->perPage);
        $strategy = $config->getCountStrategy();

        $measureCount = static function (callable $fn) use ($collector): mixed {
            return $collector !== null ? $collector->measureStage('count_ms', $fn) : $fn();
        };

        $totalIsEstimate = false;
        $totalCapped = false;

        if ($strategy === CountStrategy::Exact) {
            /** @var int $total */
            $total = $measureCount(fn (): int => $this->countExact($query));
        } elseif ($strategy === CountStrategy::Cached) {
            /** @var int $total */
            $total = $measureCount(fn (): int => $this->countCached($query, $context, $cacheBuffer));
        } elseif ($strategy === CountStrategy::Estimated) {
            /** @var array{total: int, is_estimate: bool, capped: bool} $counted */
            $counted = $measureCount(fn (): array => $this->countEstimated($query, $context));
            $total = $counted['total'];
            $totalIsEstimate = $counted['is_estimate'];
            $totalCapped = $counted['capped'];
        } else {
            /** @var array{total: int, capped: bool} $counted */
            $counted = $measureCount(fn (): array => $this->countCapped($query, $config->getCountCap()));
            $total = $counted['total'];
            $totalCapped = $counted['capped'];
        }

        $lastPage = max(1, (int) ceil($total / $perPage));

        if ($config->shouldClampOutOfRangePage() && ! $totalCapped && $total > 0 && $page > $lastPage) {
            $page = $lastPage;
        }

        if ($totalCapped) {
            $fetched = (clone $query)
                ->offset(($page - 1) * $perPage)
                ->limit($perPage + 1)
                ->get();

            $hasMore = $fetched->count() > $perPage;
            $rows = $fetched->take($perPage)->values();
        } else {
            $rows = ($total > 0 && $page <= $lastPage)
                ? (clone $query)->forPage($page, $perPage)->get()->values()
                : $query->getModel()->newCollection();

            $hasMore = $page < $lastPage;
        }

        $count = $rows->count();
        $from = $count > 0 ? (($page - 1) * $perPage) + 1 : null;
        $to = $count > 0 && $from !== null ? $from + $count - 1 : null;

        return new DataSourceResult(
            rows: $rows,
            mode: PaginationMode::Offset,
            currentPage: $page,
            perPage: $perPage,
            total: $total,
            totalIsEstimate: $totalIsEstimate,
            totalCapped: $totalCapped,
            lastPage: $lastPage,
            from: $from,
            to: $to,
            nextCursor: null,
            prevCursor: null,
            hasMore: $hasMore,
            hasPrevious: $page > 1 && $total > 0,
            gridPagination: self::resolveGridPaginationMeta($context, $perPage),
        );
    }

    /**
     * @param  Builder<Model>  $query
     * @return DataSourceResult<Model>
     */
    private function paginateSimple(Builder $query, TableQueryContext $context): DataSourceResult
    {
        $page = max(1, $context->state->page);
        $perPage = max(1, $context->state->perPage);

        $paginator = (clone $query)->simplePaginate($perPage, ['*'], 'page', $page);

        /** @var Collection<int, Model> $rows */
        $rows = new Collection(array_values($paginator->items()));
        $count = $rows->count();
        $from = $count > 0 ? (($page - 1) * $perPage) + 1 : null;
        $to = $count > 0 && $from !== null ? $from + $count - 1 : null;

        return new DataSourceResult(
            rows: $rows,
            mode: PaginationMode::Simple,
            currentPage: $page,
            perPage: $perPage,
            total: null,
            totalIsEstimate: false,
            totalCapped: false,
            lastPage: null,
            from: $from,
            to: $to,
            nextCursor: null,
            prevCursor: null,
            hasMore: $paginator->hasMorePages(),
            hasPrevious: $page > 1,
            gridPagination: self::resolveGridPaginationMeta($context, $perPage),
        );
    }

    public static function shouldFallbackInvalidCursor(string $endpoint): bool
    {
        if ($endpoint !== 'inertia') {
            return false;
        }

        $behavior = ContainerConfig::get('tabula.defaults.invalid_web_query_behavior', 'fallback');

        return $behavior === 'fallback';
    }

    /**
     * @param  Builder<Model>  $query
     * @return DataSourceResult<Model>
     */
    private function paginateCursor(
        Builder $query,
        TableQueryContext $context,
        PaginationMode $mode,
    ): DataSourceResult {
        $perPage = max(1, $context->state->perPage);

        if ($context->state->cursor !== null) {
            $decoded = Cursor::fromEncoded($context->state->cursor);

            if ($decoded === null || ! is_bool($decoded->pointsToNextItems())) {
                throw ValidationException::withMessages([
                    'cursor' => ['Invalid cursor token.'],
                ]);
            }
        }

        try {
            $paginator = (clone $query)->cursorPaginate($perPage, ['*'], 'cursor', $context->state->cursor ?? '');
        } catch (\UnexpectedValueException) {
            if (self::shouldFallbackInvalidCursor($context->endpoint)) {
                $paginator = (clone $query)->cursorPaginate($perPage, ['*'], 'cursor', '');
            } else {
                throw ValidationException::withMessages([
                    'cursor' => ['Invalid cursor token.'],
                ]);
            }
        }

        /** @var Collection<int, Model> $rows */
        $rows = new Collection(array_values($paginator->items()));

        $total = $context->config->shouldIncludeCursorTotal()
            ? $this->countExact($query)
            : null;

        return new DataSourceResult(
            rows: $rows,
            mode: $mode,
            currentPage: null,
            perPage: $perPage,
            total: $total,
            totalIsEstimate: false,
            totalCapped: false,
            lastPage: null,
            from: null,
            to: null,
            nextCursor: $paginator->nextCursor()?->encode(),
            prevCursor: $paginator->previousCursor()?->encode(),
            hasMore: $paginator->hasMorePages(),
            hasPrevious: $paginator->previousCursor() !== null,
            gridPagination: self::resolveGridPaginationMeta($context, $perPage),
        );
    }

    /**
     * @param  Builder<Model>  $query
     */
    private function countExact(Builder $query): int
    {
        return (int) (clone $query)->toBase()->getCountForPagination();
    }

    /**
     * @param  Builder<Model>  $query
     * @return array{total: int, capped: bool}
     */
    private function countCapped(Builder $query, int $cap): array
    {
        $cap = max(1, $cap);
        $base = (clone $query)->toBase();

        if ($base->groups === null && $base->havings === null && ! $base->distinct) {
            $sub = $base
                ->cloneWithout(['columns', 'orders', 'limit', 'offset'])
                ->cloneWithoutBindings(['select', 'order'])
                ->selectRaw('1')
                ->limit($cap + 1);
        } else {
            $sub = $base
                ->cloneWithout(['orders', 'limit', 'offset'])
                ->cloneWithoutBindings(['order'])
                ->limit($cap + 1);
        }

        $probed = (int) $base->getConnection()->query()->fromSub($sub, 'tabula_count_cap')->count();

        if ($probed > $cap) {
            return [
                'total' => $cap,
                'capped' => true,
            ];
        }

        return [
            'total' => $probed,
            'capped' => false,
        ];
    }

    /**
     * @param  Builder<Model>  $query
     * @return array{total: int, is_estimate: bool, capped: bool}
     */
    private function countEstimated(Builder $query, TableQueryContext $context): array
    {
        $base = $query->getQuery();
        $state = $context->state;
        $driver = $query->getConnection()->getDriverName();

        $isUnfiltered = $state->search === ''
            && $state->filters === []
            && $state->tab === null
            && $state->filterPresets === []
            && empty($base->wheres)
            && empty($base->havings);

        if ($isUnfiltered && $driver === 'pgsql') {
            $tableName = $query->getConnection()->getTablePrefix().$query->getModel()->getTable();
            $row = $query->getConnection()->selectOne(
                'SELECT reltuples::bigint AS estimate FROM pg_class WHERE oid = ?::regclass',
                [$tableName],
            );

            if ($row !== null && isset($row->estimate) && (int) $row->estimate >= 0) {
                return [
                    'total' => (int) $row->estimate,
                    'is_estimate' => true,
                    'capped' => false,
                ];
            }
        }

        if ($isUnfiltered && in_array($driver, ['mysql', 'mariadb'], true)) {
            $connection = $query->getConnection();
            $tableName = $connection->getTablePrefix().$query->getModel()->getTable();
            $row = $connection->selectOne(
                'SELECT TABLE_ROWS AS estimate FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
                [$connection->getDatabaseName(), $tableName],
            );

            if ($row !== null && isset($row->estimate)) {
                return [
                    'total' => max(0, (int) $row->estimate),
                    'is_estimate' => true,
                    'capped' => false,
                ];
            }
        }

        $capped = $this->countCapped($query, $context->config->getCountCap());

        return [
            'total' => $capped['total'],
            'is_estimate' => true,
            'capped' => $capped['capped'],
        ];
    }

    private static function resolveCountCacheSegment(TableQueryContext $context): string
    {
        $activeMode = self::resolveActiveViewMode($context);

        if (
            $activeMode instanceof TreeGridView
            && $activeMode->getStrategy() === TreeLoadStrategy::Lazy
            && ! TreeCollectionResolver::hasActiveSearchOrFilters($context)
        ) {
            return 'tree_roots';
        }

        return 'rows';
    }

    /**
     * @param  Builder<Model>  $query
     */
    private function countCached(Builder $query, TableQueryContext $context, ?QueryCacheBuffer $cacheBuffer = null): int
    {
        $container = Container::getInstance();

        if (! $container->bound('cache')) {
            return $this->countExact($query);
        }

        $cacheKey = QueryCacheBuffer::buildScopedKey($context, 'tabula:count:', self::resolveCountCacheSegment($context), includeTab: true);
        $ttl = max(1, $context->config->getCountCacheTtl());

        if ($cacheBuffer === null) {
            $buffer = new QueryCacheBuffer($context->table->name(), $context->config->getCacheStore());

            if (! self::shouldBypassReadConnection($context->request, $context->table, $context->config)) {
                $buffer->preload($cacheKey);
            }

            $count = (int) $buffer->resolveOrDefer($cacheKey, $ttl, fn (): int => $this->countExact($query));
            $buffer->flushWrites();

            return $count;
        }

        return (int) $cacheBuffer->resolveOrDefer($cacheKey, $ttl, fn (): int => $this->countExact($query));
    }

    /**
     * Resolve request-scoped FX execution context from an Eloquent or QueryBuilder query.
     *
     * @param  Builder<Model>|QueryBuilder  $query
     * @param  list<string>  $currencyColumns
     * @param  list<string>  $fixedCurrencies
     * @param  list<array{amount: string|null, currency: string|null, column?: Column<mixed>|null}>  $moneyTargets
     */
    public function resolveFxContextFromBuilder(
        Builder|QueryBuilder $query,
        FxConfig $fxConfig,
        FxRateProvider $provider,
        ?string $activeCurrency,
        array $currencyColumns,
        array $fixedCurrencies,
        array $moneyTargets = [],
    ): FxExecutionContext {
        $trimmed = $activeCurrency !== null ? trim($activeCurrency) : '';

        if ($trimmed === '' || strtolower($trimmed) === 'native') {
            return FxExecutionContext::inactive($fxConfig->getRateMode(), $fxConfig->getFallbackBehavior());
        }

        $reportingCurrency = FxRateKey::assertValidCurrency($trimmed);
        $currencies = [];

        foreach ($fixedCurrencies as $fixed) {
            $norm = FxRateKey::normalizeCurrency($fixed);

            if ($norm !== '') {
                $currencies[$norm] = $norm;
            }
        }

        $datedPairs = [];
        $dateCol = $fxConfig->getDateColumn();
        $isDated = $fxConfig->getRateMode() === FxRateMode::TransactionDate && $dateCol !== null && trim($dateCol) !== '';
        $maxCurrencies = ContainerConfig::int('tabula.fx.max_distinct_currencies', 200, 1);
        $maxPairs = ContainerConfig::int('tabula.fx.max_distinct_rate_pairs', 500, 1);

        foreach (array_values(array_unique($currencyColumns)) as $currCol) {
            if (trim($currCol) === '') {
                continue;
            }

            if ($isDated) {
                $discovered = FxSqlCompiler::discoverDistinctCurrencyDatePairs($query, $currCol, (string) $dateCol, $maxPairs);

                if ($discovered['truncated'] && $fxConfig->getFallbackBehavior() === FxFallbackBehavior::Fail) {
                    throw FxRateUnavailableException::pairLimitExceeded($maxPairs + 1, $maxPairs, $reportingCurrency);
                }

                foreach ($discovered['pairs'] as $pair) {
                    $key = $pair['currency'].'|'.($pair['date'] ?? '');
                    $datedPairs[$key] = $pair;
                }
            } else {
                $discovered = FxSqlCompiler::discoverDistinctCurrencies($query, $currCol, $maxCurrencies);

                if ($discovered['truncated'] && $fxConfig->getFallbackBehavior() === FxFallbackBehavior::Fail) {
                    throw FxRateUnavailableException::pairLimitExceeded($maxCurrencies + 1, $maxCurrencies, $reportingCurrency);
                }

                foreach ($discovered['currencies'] as $curr) {
                    $currencies[$curr] = $curr;
                }
            }
        }

        $fxContext = FxExecutionContext::resolveBatch(
            provider: $provider,
            config: $fxConfig,
            activeCurrency: $reportingCurrency,
            currencies: array_values($currencies),
            datedPairs: array_values($datedPairs),
        );

        if ($fxContext->active && $moneyTargets !== []) {
            $seenPairs = [];

            foreach ($moneyTargets as $target) {
                $currCol = $target['currency'];
                $targetCol = $target['column'] ?? null;
                $amountAttr = $target['amount'] ?? '';

                if ($currCol === null || trim($currCol) === '' || ($targetCol === null && trim($amountAttr) === '')) {
                    continue;
                }

                $dedup = ($targetCol !== null ? 'col:'.$targetCol->getKey() : $amountAttr).'|'.$currCol;

                if (isset($seenPairs[$dedup])) {
                    continue;
                }

                $seenPairs[$dedup] = true;
                $base = SqlQueryHelpers::stripOrderingAndSelects($query);

                if ($targetCol instanceof FormulaColumn) {
                    $compiledFormula = $targetCol->compileForQuery($query);

                    if ($compiledFormula === null) {
                        continue;
                    }

                    $amtCompiled = new CompiledSqlFormula("({$compiledFormula->sql})", $compiledFormula->bindings);
                } elseif ($targetCol instanceof ComputedColumn) {
                    if ($targetCol->hasJsonPath()) {
                        $amtCompiled = new CompiledSqlFormula(JsonPathSql::extract($query, (string) $targetCol->getJsonPath(), 'numeric'));
                    } elseif ($query instanceof Builder && $targetCol->getSelectRaw() !== null) {
                        $amtCompiled = SqlSummaryCompiler::resolveTargetSqlCompiled($query, $targetCol);
                    } else {
                        continue;
                    }
                } elseif ($targetCol !== null) {
                    $amtCompiled = SqlSummaryCompiler::resolveTargetSqlCompiled($query, $targetCol);
                } else {
                    $amtCompiled = JsonPathSql::isJsonPath($amountAttr)
                        ? new CompiledSqlFormula(JsonPathSql::extract($query, $amountAttr, 'numeric'))
                        : new CompiledSqlFormula(SqlSummaryCompiler::wrapColumn($query, $amountAttr));
                }

                $currExpr = FxSqlCompiler::wrapCurrencyColumn($query, $currCol);

                $hasMissingNullCurr = (clone $base)
                    ->whereRaw("({$amtCompiled->sql}) IS NOT NULL AND ({$currExpr} IS NULL OR TRIM({$currExpr}) = '')", $amtCompiled->bindings)
                    ->exists();

                if ($hasMissingNullCurr) {
                    $fxContext->recordMissingPair('UNKNOWN', $reportingCurrency);
                    $fxContext->assertNoMissingRatesIfFailMode();
                }
            }
        }

        return $fxContext;
    }

    /**
     * Resolve request-scoped FX execution context from an in-memory row collection.
     *
     * @param  Collection<int, mixed>  $rows
     * @param  list<string>  $currencyColumns
     * @param  list<string>  $fixedCurrencies
     */
    public function resolveFxContextFromCollection(
        Collection $rows,
        FxConfig $fxConfig,
        FxRateProvider $provider,
        ?string $activeCurrency,
        array $currencyColumns,
        array $fixedCurrencies,
        TableQueryContext $context,
    ): FxExecutionContext {
        $trimmed = $activeCurrency !== null ? trim($activeCurrency) : '';

        if ($trimmed === '' || strtolower($trimmed) === 'native') {
            return FxExecutionContext::inactive($fxConfig->getRateMode(), $fxConfig->getFallbackBehavior());
        }

        $reportingCurrency = FxRateKey::assertValidCurrency($trimmed);
        $currencies = [];

        foreach ($fixedCurrencies as $fixed) {
            $norm = FxRateKey::normalizeCurrency($fixed);

            if ($norm !== '') {
                $currencies[$norm] = $norm;
            }
        }

        $datedPairs = [];
        $dateCol = $fxConfig->getDateColumn();
        $isDated = $fxConfig->getRateMode() === FxRateMode::TransactionDate && $dateCol !== null && trim($dateCol) !== '';
        $dateDot = $isDated ? str_replace('->', '.', (string) $dateCol) : null;
        $uniqueCurrCols = array_values(array_unique(array_filter($currencyColumns, static fn (string $c): bool => trim($c) !== '')));

        foreach ($rows as $row) {
            $dateStr = null;

            if ($dateDot !== null) {
                $rawDate = ScalarNormalizer::enumValue(self::readNestedRowValue($row, $dateDot, str_contains((string) $dateCol, '->')));

                if ($rawDate instanceof DateTimeInterface) {
                    $dateStr = $rawDate->format('Y-m-d');
                } elseif (is_string($rawDate) && trim($rawDate) !== '') {
                    $dateStr = substr(trim($rawDate), 0, 10);
                }
            }

            foreach ($uniqueCurrCols as $currCol) {
                $dot = str_replace('->', '.', $currCol);
                $rawCurr = ScalarNormalizer::toNullableString(ScalarNormalizer::enumValue(self::readNestedRowValue($row, $dot, str_contains($currCol, '->'))));
                $norm = $rawCurr !== null ? FxRateKey::normalizeCurrency($rawCurr) : '';

                if ($norm === '') {
                    continue;
                }

                if ($isDated) {
                    $datedPairs["{$norm}|".($dateStr ?? '')] = ['currency' => $norm, 'date' => $dateStr];
                } else {
                    $currencies[$norm] = $norm;
                }
            }
        }

        return FxExecutionContext::resolveBatch(
            provider: $provider,
            config: $fxConfig,
            activeCurrency: $reportingCurrency,
            currencies: array_values($currencies),
            datedPairs: array_values($datedPairs),
        );
    }

    /**
     * @param  DataSource<mixed>|null  $customDataSource
     * @param  callable(): Builder<Model>  $getAggregateQuery
     * @param  Collection<int, mixed>|null  $prefillCollection
     * @param  list<ChartSeries>  $authorizedCharts
     */
    private function resolveExecutionFxContext(
        TableQueryContext $context,
        ?DataSource $customDataSource,
        callable $getAggregateQuery,
        ?Collection $prefillCollection,
        array $authorizedCharts,
        ?PivotView $activePivotView,
    ): ?FxExecutionContext {
        $fxConfig = $context->config->getFxConfig();

        if ($fxConfig === null || ! $fxConfig->isAuthorized($context->request)) {
            return null;
        }

        if ($context->endpoint === 'embed' && ! $fxConfig->allowsInEmbeds()) {
            return null;
        }

        $activeCurrency = $context->state->currency ?? $fxConfig->getReportingCurrency();

        if ($activeCurrency === null || $activeCurrency === '' || strtolower($activeCurrency) === 'native') {
            return FxExecutionContext::inactive($fxConfig->getRateMode(), $fxConfig->getFallbackBehavior());
        }

        if (
            $customDataSource !== null
            && ! $customDataSource instanceof QueryBuilderDataSource
            && ! $customDataSource instanceof CollectionDataSource
            && $prefillCollection === null
        ) {
            return FxExecutionContext::inactive($fxConfig->getRateMode(), $fxConfig->getFallbackBehavior());
        }

        $currencyColumns = [];
        $fixedCurrencies = [];
        $moneyTargets = [];

        if ($fxConfig->getFxColumn() !== null) {
            $currencyColumns[] = $fxConfig->getFxColumn();
        }

        foreach ($context->visibleColumns as $col) {
            $comp = $col->getComponent();

            if (! $comp instanceof MoneyCell) {
                continue;
            }

            $amt = $col->hasJsonPath() ? (string) $col->getJsonPath() : $col->getAttribute();
            $currCol = $comp->getCurrencyColumn() ?? $fxConfig->getFxColumn();

            if ($currCol !== null) {
                $currencyColumns[] = $currCol;
                $moneyTargets[] = ['amount' => $amt, 'currency' => $currCol, 'column' => $col];
            } else {
                $fixedCurrencies[] = $comp->getCurrency();
            }
        }

        if ($activePivotView !== null) {
            $builder = TableBuilder::resolve($context->table, $context->config, $context->request);
            $stripSensitive = $context->endpoint === 'embed' && $context->config->shouldEmbedStripSensitiveColumns();

            foreach ($activePivotView->resolveAuthorizedMeasures($context->request, $builder, $stripSensitive) as $measure) {
                if ($measure->getFormat() !== 'money') {
                    continue;
                }

                $currCol = $measure->getCurrencyColumn() ?? $fxConfig->getFxColumn();

                if ($currCol !== null) {
                    $currencyColumns[] = $currCol;
                    $moneyTargets[] = ['amount' => $measure->getJsonPath() ?? $measure->getColumn(), 'currency' => $currCol];
                } elseif ($measure->getCurrency() !== null) {
                    $fixedCurrencies[] = $measure->getCurrency();
                }
            }
        }

        foreach ($authorizedCharts as $chart) {
            $aggCol = $chart->getAggregateColumn();

            if ($aggCol === null) {
                continue;
            }

            foreach ($context->visibleColumns as $col) {
                if ($col->getKey() !== $aggCol && $col->getAttribute() !== $aggCol) {
                    continue;
                }

                $comp = $col->getComponent();

                if ($comp instanceof MoneyCell && $comp->getCurrencyColumn() !== null) {
                    $currencyColumns[] = $comp->getCurrencyColumn();
                } elseif ($comp instanceof MoneyCell) {
                    $fixedCurrencies[] = $comp->getCurrency();
                }
            }
        }

        $currencyColumns = array_values(array_unique($currencyColumns));
        $fixedCurrencies = array_values(array_unique($fixedCurrencies));

        $container = Container::getInstance();
        $fxManager = $container->bound(FxManager::class) ? $container->make(FxManager::class) : new FxManager;
        $provider = $fxManager->resolveForTable($context->config, $context->request);

        if ($prefillCollection !== null) {
            return $this->resolveFxContextFromCollection($prefillCollection, $fxConfig, $provider, $activeCurrency, $currencyColumns, $fixedCurrencies, $context);
        }

        if ($customDataSource instanceof CollectionDataSource) {
            $rows = $customDataSource->resolveScopedCollectionExcludingFilter($context);

            return $this->resolveFxContextFromCollection($rows, $fxConfig, $provider, $activeCurrency, $currencyColumns, $fixedCurrencies, $context);
        }

        if ($customDataSource instanceof QueryBuilderDataSource) {
            $query = $customDataSource->buildScopedQueryForComparison($context);

            return $this->resolveFxContextFromBuilder($query, $fxConfig, $provider, $activeCurrency, $currencyColumns, $fixedCurrencies, $moneyTargets);
        }

        return $this->resolveFxContextFromBuilder(clone $getAggregateQuery(), $fxConfig, $provider, $activeCurrency, $currencyColumns, $fixedCurrencies, $moneyTargets);
    }

    /**
     * @return Collection<int, mixed>
     */
    private function extractPrefillCollection(TablePrefill $prefill): Collection
    {
        $rows = $prefill->rows;

        if ($rows instanceof Collection) {
            return $rows->values();
        }

        if ($rows instanceof LengthAwarePaginator || $rows instanceof Paginator || $rows instanceof CursorPaginator) {
            return new Collection(array_values($rows->items()));
        }

        if (is_array($rows)) {
            return new Collection(array_values($rows));
        }

        if (is_iterable($rows)) {
            $collected = [];

            foreach ($rows as $item) {
                $collected[] = $item;
            }

            return new Collection($collected);
        }

        return new Collection;
    }

    private static function readNestedRowValue(mixed $row, string $dotPath, bool $decodeJson): mixed
    {
        $parts = explode('.', $dotPath);
        $current = $row;

        foreach ($parts as $idx => $part) {
            if ($decodeJson && $idx > 0 && is_string($current)) {
                $decoded = json_decode($current, true);
                $current = json_last_error() === JSON_ERROR_NONE ? $decoded : null;
            }

            if (is_array($current) || is_object($current)) {
                $current = data_get($current, $part);
            } else {
                return null;
            }
        }

        return $current;
    }

    /**
     * @param  list<RowGroup>  $groups
     * @param  list<Column<mixed>>  $summaryColumns
     * @param  Builder<Model>|null  $scopedQuery
     * @return array{groups: list<array<string, mixed>>, truncated: bool}
     */
    private function computeGroupsMulti(
        TableQueryContext $context,
        array $groups,
        array $summaryColumns,
        ?DataSource $customDataSource,
        ?Builder $scopedQuery = null,
        ?FxExecutionContext $fxContext = null,
    ): array {
        if ($groups === []) {
            return ['groups' => [], 'truncated' => false];
        }

        if ($customDataSource !== null) {
            if (! $customDataSource->capabilities()->grouping) {
                return ['groups' => [], 'truncated' => false];
            }

            if ($customDataSource instanceof QueryBuilderDataSource || $customDataSource instanceof CollectionDataSource) {
                return $customDataSource->groupCountsMulti($context, $groups, $summaryColumns, $fxContext);
            }

            /** @var list<array<string, mixed>> $dsGroups */
            $dsGroups = $customDataSource->groupCounts($context, $groups[0], $summaryColumns);

            return ['groups' => $dsGroups, 'truncated' => false];
        }

        return (new GroupSummaryResolver)->resolveMulti($this, $context, $groups, $summaryColumns, $scopedQuery, $fxContext);
    }

    /**
     * @param  list<Column<mixed>>  $summaryColumns
     * @param  Builder<Model>|null  $scopedQuery
     * @return list<array<string, mixed>>
     */
    private function computeGroups(
        TableQueryContext $context,
        RowGroup $group,
        array $summaryColumns,
        ?DataSource $customDataSource,
        ?Builder $scopedQuery = null,
        ?FxExecutionContext $fxContext = null,
    ): array {
        return $this->computeGroupsMulti($context, [$group], $summaryColumns, $customDataSource, $scopedQuery, $fxContext)['groups'];
    }

    /**
     * @param  list<ChartSeries>  $charts
     * @param  Builder<Model>|null  $scopedQuery
     * @return array<string, mixed>
     */
    private function computeCharts(
        TableQueryContext $context,
        array $charts,
        ?DataSource $customDataSource,
        ?Builder $scopedQuery = null,
        ?FxExecutionContext $fxContext = null,
    ): array {
        if ($customDataSource !== null) {
            if (! $customDataSource->capabilities()->charts) {
                return [];
            }

            if ($customDataSource instanceof QueryBuilderDataSource || $customDataSource instanceof CollectionDataSource) {
                return $customDataSource->chartSeries($context, $charts, $fxContext);
            }

            return $customDataSource->chartSeries($context, $charts);
        }

        return (new ChartDataResolver)->resolve($this, $context, $charts, $scopedQuery, $fxContext);
    }

    /**
     * Build a DataSourceResult directly from pre-filled rows without executing SQL queries.
     *
     * @return DataSourceResult<mixed>
     */
    private function buildPrefilledDataSourceResult(
        TablePrefill $prefill,
        TableConfig $config,
        TableQueryState $state,
    ): DataSourceResult {
        $prefilledRows = $prefill->rows;
        $rowsTotal = $prefill->rowsTotal;

        if ($prefilledRows instanceof LengthAwarePaginator) {
            /** @var Collection<int, mixed> $rows */
            $rows = new Collection(array_values($prefilledRows->items()));
            $perPage = max(1, (int) $prefilledRows->perPage());
            $currentPage = max(1, (int) $prefilledRows->currentPage());
            $total = $rowsTotal !== null ? max(0, $rowsTotal) : max(0, (int) $prefilledRows->total());
            $lastPage = $rowsTotal !== null
                ? max(1, (int) ceil($total / $perPage))
                : max(1, (int) $prefilledRows->lastPage());
            $count = $rows->count();
            $from = $count > 0 ? ($prefilledRows->firstItem() ?? ((($currentPage - 1) * $perPage) + 1)) : null;
            $to = $count > 0 && $from !== null ? ($prefilledRows->lastItem() ?? ($from + $count - 1)) : null;
            $hasMore = $rowsTotal !== null ? $currentPage < $lastPage : $prefilledRows->hasMorePages();

            return new DataSourceResult(
                rows: $rows,
                mode: PaginationMode::Offset,
                currentPage: $currentPage,
                perPage: $perPage,
                total: $total,
                totalIsEstimate: false,
                totalCapped: false,
                lastPage: $lastPage,
                from: $from,
                to: $to,
                nextCursor: null,
                prevCursor: null,
                hasMore: $hasMore,
                hasPrevious: $currentPage > 1 && $total > 0,
            );
        }

        if ($prefilledRows instanceof Paginator) {
            /** @var Collection<int, mixed> $rows */
            $rows = new Collection(array_values($prefilledRows->items()));
            $perPage = max(1, (int) $prefilledRows->perPage());
            $currentPage = max(1, (int) $prefilledRows->currentPage());
            $count = $rows->count();
            $from = $count > 0 ? ($prefilledRows->firstItem() ?? ((($currentPage - 1) * $perPage) + 1)) : null;
            $to = $count > 0 && $from !== null ? ($prefilledRows->lastItem() ?? ($from + $count - 1)) : null;

            if ($rowsTotal !== null) {
                $total = max(0, $rowsTotal);
                $lastPage = max(1, (int) ceil($total / $perPage));

                return new DataSourceResult(
                    rows: $rows,
                    mode: PaginationMode::Offset,
                    currentPage: $currentPage,
                    perPage: $perPage,
                    total: $total,
                    totalIsEstimate: false,
                    totalCapped: false,
                    lastPage: $lastPage,
                    from: $from,
                    to: $to,
                    nextCursor: null,
                    prevCursor: null,
                    hasMore: $currentPage < $lastPage,
                    hasPrevious: $currentPage > 1 && $total > 0,
                );
            }

            return new DataSourceResult(
                rows: $rows,
                mode: PaginationMode::Simple,
                currentPage: $currentPage,
                perPage: $perPage,
                total: null,
                totalIsEstimate: false,
                totalCapped: false,
                lastPage: null,
                from: $from,
                to: $to,
                nextCursor: null,
                prevCursor: null,
                hasMore: $prefilledRows->hasMorePages(),
                hasPrevious: $currentPage > 1,
            );
        }

        if ($prefilledRows instanceof CursorPaginator) {
            /** @var Collection<int, mixed> $rows */
            $rows = new Collection(array_values($prefilledRows->items()));
            $perPage = max(1, (int) $prefilledRows->perPage());
            $mode = $config->getPaginationMode() === PaginationMode::LoadMore
                ? PaginationMode::LoadMore
                : PaginationMode::Cursor;

            return new DataSourceResult(
                rows: $rows,
                mode: $mode,
                currentPage: null,
                perPage: $perPage,
                total: $rowsTotal !== null ? max(0, $rowsTotal) : null,
                totalIsEstimate: false,
                totalCapped: false,
                lastPage: null,
                from: null,
                to: null,
                nextCursor: $prefilledRows->nextCursor()?->encode(),
                prevCursor: $prefilledRows->previousCursor()?->encode(),
                hasMore: $prefilledRows->hasMorePages(),
                hasPrevious: $prefilledRows->previousCursor() !== null,
            );
        }

        if ($prefilledRows instanceof Collection) {
            $all = $prefilledRows->values();
        } elseif (is_array($prefilledRows)) {
            $all = new Collection(array_values($prefilledRows));
        } else {
            $collected = [];

            if (is_iterable($prefilledRows)) {
                foreach ($prefilledRows as $item) {
                    $collected[] = $item;
                }
            }

            $all = new Collection($collected);
        }

        if ($config->getPaginationMode() === PaginationMode::None) {
            if ($config->isVirtualized()) {
                $offset = max(0, $state->rangeOffset ?? 0);
                $limit = max(1, $state->rangeLimit ?? $config->getVirtualChunkSize());
                $total = $rowsTotal !== null ? max(0, $rowsTotal) : $all->count();
                /** @var Collection<int, mixed> $rows */
                $rows = $offset < $total
                    ? $all->slice($offset, $limit)->values()
                    : new Collection;
                $count = $rows->count();

                return DataSourceResult::virtualRange($rows, $offset, $limit, $total);
            }

            return $this->buildUnpaginatedResult($all, $rowsTotal);
        }

        $page = max(1, $state->page);
        $perPage = max(1, $state->perPage);
        $total = $rowsTotal !== null ? max(0, $rowsTotal) : $all->count();
        $lastPage = max(1, (int) ceil($total / $perPage));

        if ($config->shouldClampOutOfRangePage() && $total > 0 && $page > $lastPage) {
            $page = $lastPage;
        }

        /** @var Collection<int, mixed> $rows */
        $rows = ($all->count() > $perPage || $rowsTotal === null)
            ? $all->forPage($page, $perPage)->values()
            : $all;

        $count = $rows->count();
        $from = $count > 0 ? (($page - 1) * $perPage) + 1 : null;
        $to = $count > 0 && $from !== null ? $from + $count - 1 : null;

        return new DataSourceResult(
            rows: $rows,
            mode: PaginationMode::Offset,
            currentPage: $page,
            perPage: $perPage,
            total: $total,
            totalIsEstimate: false,
            totalCapped: false,
            lastPage: $lastPage,
            from: $from,
            to: $to,
            nextCursor: null,
            prevCursor: null,
            hasMore: $page < $lastPage,
            hasPrevious: $page > 1 && $total > 0,
        );
    }

    /**
     * Compute batched footer summaries across columns (supporting Filtered, Page, Both, and groupByCurrency).
     *
     * @param  list<Column<mixed>>  $summaryColumns
     * @param  Collection<int, mixed>  $pageModels
     * @param  DataSource<mixed>|null  $customDataSource
     * @param  Builder<Model>|null  $scopedQuery
     * @return array<string, list<array<string, mixed>>>
     */
    public function computeColumnSummaries(
        TableQueryContext $context,
        array $summaryColumns,
        Collection $pageModels,
        ?DataSource $customDataSource = null,
        bool $skipFiltered = false,
        ?Builder $scopedQuery = null,
        ?FxExecutionContext $fxContext = null,
    ): array {
        if ($summaryColumns === []) {
            return [];
        }

        $needsFiltered = false;

        if (! $skipFiltered) {
            foreach ($summaryColumns as $column) {
                foreach ($column->getSummarizers() as $summarizer) {
                    if (in_array($summarizer->getScope(), [SummaryScope::Filtered, SummaryScope::Both], true)) {
                        $needsFiltered = true;

                        break 2;
                    }
                }
            }
        }

        $filteredResults = [];

        if ($needsFiltered) {
            if ($customDataSource !== null) {
                if ($customDataSource->capabilities()->summaries) {
                    $usesKeyLookup = $customDataSource instanceof QueryBuilderDataSource || $customDataSource instanceof CollectionDataSource;
                    $specs = [];

                    foreach ($summaryColumns as $col) {
                        foreach ($col->getSummarizers() as $idx => $sum) {
                            if (in_array($sum->getScope(), [SummaryScope::Filtered, SummaryScope::Both], true)) {
                                $specs["{$col->getKey()}:{$idx}"] = [
                                    'column' => $usesKeyLookup ? $col->getKey() : $col->getAttribute(),
                                    'aggregate' => $sum->aggregateName(),
                                ];
                            }
                        }
                    }

                    $dsValues = $usesKeyLookup
                        ? $customDataSource->summarize($context, $specs, $fxContext)
                        : $customDataSource->summarize($context, $specs);

                    foreach ($summaryColumns as $col) {
                        foreach ($col->getSummarizers() as $idx => $sum) {
                            if (in_array($sum->getScope(), [SummaryScope::Filtered, SummaryScope::Both], true)) {
                                $filteredResults[$col->getKey()][$idx] = $dsValues["{$col->getKey()}:{$idx}"] ?? null;
                            }
                        }
                    }
                }
            } else {
                $filteredQuery = $scopedQuery !== null
                    ? clone $scopedQuery
                    : $this->buildScopedQuery($context, forListing: false, applyTab: true);
                $filteredResults = SqlSummaryCompiler::executeBatchedColumnSummaries($filteredQuery, $summaryColumns, $fxContext);
            }
        }

        $output = [];

        foreach ($summaryColumns as $column) {
            if ($column instanceof FormulaColumn) {
                $column->activateRequest($context->request);
            }

            $colKey = $column->getKey();
            $isFxMoney = $fxContext !== null
                && $fxContext->active
                && SqlSummaryCompiler::resolveMoneyColumnMeta($column, $fxContext) !== null;
            $entries = [];

            foreach ($column->getSummarizers() as $idx => $summarizer) {
                $scope = $summarizer->getScope();
                $applyFxMeta = $isFxMoney && ! ($summarizer instanceof Count) && ! ($summarizer instanceof CustomSummary);

                if (! $skipFiltered && ($scope === SummaryScope::Filtered || $scope === SummaryScope::Both)) {
                    $val = $filteredResults[$colKey][$idx] ?? ($summarizer instanceof Count ? 0 : null);
                    $entry = [
                        'key' => $summarizer->getKey(),
                        'label' => $summarizer->getLabel(),
                        'value' => $val,
                        'scope' => SummaryScope::Filtered->value,
                    ];

                    if ($applyFxMeta) {
                        if (is_array($val)) {
                            $entry['fx_normalized'] = false;
                        } else {
                            $entry['currency'] = $fxContext->reportingCurrency;
                            $entry['fx_normalized'] = true;
                        }
                    }

                    $entries[] = $entry;
                }

                if ($scope === SummaryScope::Page || $scope === SummaryScope::Both) {
                    $pageVal = $this->computeInMemorySummary($column, $summarizer, $pageModels, $applyFxMeta ? $fxContext : null);
                    $pageEntry = [
                        'key' => $summarizer->getKey(),
                        'label' => $summarizer->getLabel(),
                        'value' => $pageVal,
                        'scope' => SummaryScope::Page->value,
                    ];

                    if ($applyFxMeta) {
                        if (is_array($pageVal)) {
                            $pageEntry['fx_normalized'] = false;
                        } else {
                            $pageEntry['currency'] = $fxContext->reportingCurrency;
                            $pageEntry['fx_normalized'] = true;
                        }
                    }

                    $entries[] = $pageEntry;
                }
            }

            if ($entries !== []) {
                $output[$colKey] = $entries;
            }
        }

        return $output;
    }

    /**
     * @param  Column<mixed>  $column
     * @param  Collection<int, mixed>  $pageModels
     */
    private function computeInMemorySummary(
        Column $column,
        Summarizer $summarizer,
        Collection $pageModels,
        ?FxExecutionContext $fxContext = null,
    ): mixed {
        if ($summarizer instanceof CustomSummary) {
            return ($summarizer->getResolver())($pageModels, $column->getKey());
        }

        if ($summarizer instanceof Count) {
            return $pageModels->count();
        }

        if ($fxContext !== null && $fxContext->active) {
            $fxMeta = SqlSummaryCompiler::resolveMoneyColumnMeta($column, $fxContext);

            if ($fxMeta !== null) {
                $reporting = (string) $fxContext->reportingCurrency;
                $currCol = $fxMeta['currency_column'];
                $currDot = $currCol !== null ? str_replace('->', '.', $currCol) : null;
                $dateDot = ($fxContext->dateColumn !== null && trim($fxContext->dateColumn) !== '') ? str_replace('->', '.', $fxContext->dateColumn) : null;
                $converted = [];
                $nativeBuckets = [];

                foreach ($pageModels as $row) {
                    $rawVal = $column->extractValue($row);

                    if ($rawVal === null || ! is_numeric($rawVal)) {
                        continue;
                    }

                    $rawCurr = $currDot !== null
                        ? ScalarNormalizer::toNullableString(ScalarNormalizer::enumValue(self::readNestedRowValue($row, $currDot, str_contains((string) $currCol, '->'))))
                        : $fxMeta['fixed_currency'];
                    $normCurr = $rawCurr !== null ? FxRateKey::normalizeCurrency($rawCurr) : '';
                    $dateStr = null;

                    if ($dateDot !== null) {
                        $rawDate = ScalarNormalizer::enumValue(self::readNestedRowValue($row, $dateDot, str_contains((string) $fxContext->dateColumn, '->')));
                        $dateStr = $rawDate instanceof DateTimeInterface
                            ? $rawDate->format('Y-m-d')
                            : (is_string($rawDate) && trim($rawDate) !== '' ? substr(trim($rawDate), 0, 10) : null);
                    }

                    $quote = $normCurr !== '' ? $fxContext->quoteForDate($normCurr, $dateStr) : null;

                    if ($quote === null) {
                        if ($fxContext->fallbackBehavior === FxFallbackBehavior::KeepNative) {
                            $nativeBuckets[$normCurr !== '' ? $normCurr : 'UNKNOWN'][] = (float) $rawVal;
                        }

                        continue;
                    }

                    $dec = $fxContext->converter->convertDecimal((string) $rawVal, $normCurr, $reporting, $quote->rate, $fxMeta['in_cents'], $fxMeta['decimals']);

                    if ($dec !== null) {
                        $val = (float) $dec;
                        $converted[] = $val;
                        $nativeBuckets[$reporting][] = $val;
                    }
                }

                if ($fxContext->fallbackBehavior === FxFallbackBehavior::KeepNative && $fxContext->hasMissingRates()) {
                    $out = [];

                    foreach ($nativeBuckets as $curr => $vals) {
                        $agg = $this->aggregateNumericList($summarizer, $vals);

                        if ($agg !== null) {
                            $out[$curr] = SqlSummaryCompiler::normalizeFxAggregate($agg, $fxMeta['in_cents'], $fxMeta['decimals'], SqlSummaryCompiler::resolveSqlFunction($summarizer) ?? 'SUM', $curr);
                        }
                    }

                    ksort($out);

                    return $out;
                }

                $rawAgg = $this->aggregateNumericList($summarizer, $converted);

                return SqlSummaryCompiler::normalizeFxAggregate($rawAgg, $fxMeta['in_cents'], $fxMeta['decimals'], SqlSummaryCompiler::resolveSqlFunction($summarizer) ?? 'SUM', $reporting);
            }
        }

        if ($summarizer->isGroupByCurrency()) {
            $component = $column->getComponent();
            $currencyCol = $component instanceof MoneyCell ? $component->getCurrencyColumn() : null;
            $fallbackCurrency = $component instanceof MoneyCell ? $component->getCurrency() : 'USD';

            $buckets = [];

            foreach ($pageModels as $row) {
                $rawVal = $column->extractValue($row);

                if (! is_numeric($rawVal)) {
                    continue;
                }

                $rawCurr = ScalarNormalizer::enumValue(
                    $currencyCol !== null ? data_get($row, $currencyCol) : $fallbackCurrency,
                );

                $currKey = is_string($rawCurr) && $rawCurr !== '' ? $rawCurr : $fallbackCurrency;
                $buckets[$currKey][] = (float) $rawVal;
            }

            $grouped = [];

            foreach ($buckets as $curr => $vals) {
                $grouped[$curr] = $this->aggregateNumericList($summarizer, $vals);
            }

            return $grouped;
        }

        $values = [];

        foreach ($pageModels as $row) {
            $raw = $column->extractValue($row);

            if (is_numeric($raw)) {
                $values[] = (float) $raw;
            }
        }

        return $this->aggregateNumericList($summarizer, $values);
    }

    /**
     * @param  list<float>  $values
     */
    private function aggregateNumericList(Summarizer $summarizer, array $values): int|float|null
    {
        if ($values === []) {
            return null;
        }

        $result = match (true) {
            $summarizer instanceof Sum => array_sum($values),
            $summarizer instanceof Average => array_sum($values) / count($values),
            $summarizer instanceof Min => min($values),
            $summarizer instanceof Max => max($values),
            default => null,
        };

        if ($result === null) {
            return null;
        }

        return fmod((float) $result, 1.0) === 0.0 ? (int) $result : round((float) $result, 6);
    }

    private function dispatchExecutedEvent(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        string $endpoint,
        DebugTelemetryCollector $collector,
        int $rowCount,
    ): void {
        $container = Container::getInstance();
        $configRepo = ContainerConfig::config();

        if ($configRepo === null || ! $container->bound('events')) {
            return;
        }

        if ($configRepo->get('tabula.observability.events', true) !== true) {
            return;
        }

        $container->make('events')->dispatch(new TableQueryExecuted(
            tableClass: $table::class,
            tableName: $table->name(),
            endpoint: $endpoint,
            durationMs: $collector->durationMs(),
            queryCount: $collector->queryCount(),
            rowCount: $rowCount,
            aggregateTimings: $collector->aggregateTimings(),
            paginationMode: $config->getPaginationMode(),
            user: $request->user(),
        ));
    }

    private function shouldEmitDebug(TableConfig $config): bool
    {
        return $config->isDebug() || ContainerConfig::get('tabula.debug', false) === true;
    }

    /**
     * Collect keys, attributes, and jsonPaths of sensitive (including MaskedTextCell) columns for stripping/hardening.
     *
     * @return array{keys: array<string, true>, attributes: array<string, true>}
     */
    public static function resolveSensitiveColumnTargets(TableBuilder $builder, bool $includeFlaggedSensitive = true): array
    {
        $keys = [];
        $attributes = [];

        foreach ($builder->columns() as $col) {
            $isSensitive = $includeFlaggedSensitive
                ? $col->isSensitive()
                : $col->getComponent() instanceof MaskedTextCell;

            if ($col instanceof Column && $isSensitive) {
                $keys[$col->getKey()] = true;
                $attributes[$col->getKey()] = true;
                $attributes[$col->getAttribute()] = true;

                if ($col->getJsonPath() !== null) {
                    $attributes[(string) $col->getJsonPath()] = true;
                }
            }
        }

        if ($includeFlaggedSensitive) {
            $formulaColumns = [];

            foreach ($builder->columns() as $col) {
                if ($col instanceof FormulaColumn) {
                    $formulaColumns[] = $col;
                }
            }

            if ($formulaColumns !== []) {
                $changed = true;

                while ($changed) {
                    $changed = false;

                    foreach ($formulaColumns as $col) {
                        $colKey = $col->getKey();

                        if (isset($keys[$colKey])) {
                            continue;
                        }

                        try {
                            $referenced = $col->parsedAst()->referencedColumns;
                        } catch (FormulaSyntaxException) {
                            // Fail closed: unparsable formulas cannot be verified free of sensitive references.
                            $keys[$colKey] = true;
                            $attributes[$colKey] = true;
                            $attributes[$col->getAttribute()] = true;
                            $changed = true;

                            continue;
                        }

                        foreach ($referenced as $refKey) {
                            if (isset($keys[$refKey]) || self::matchesSensitiveTarget($refKey, $attributes)) {
                                $keys[$colKey] = true;
                                $attributes[$colKey] = true;
                                $attributes[$col->getAttribute()] = true;
                                $changed = true;

                                break;
                            }
                        }
                    }
                }
            }
        }

        return [
            'keys' => $keys,
            'attributes' => $attributes,
        ];
    }

    /**
     * Check whether a column/filter/group/chart target matches any sensitive column identifier or jsonPath.
     *
     * @param  array<string, true>  $sensitiveAttributes
     */
    public static function matchesSensitiveTarget(?string $target, array $sensitiveAttributes): bool
    {
        if ($target === null || $target === '' || $sensitiveAttributes === []) {
            return false;
        }

        if (isset($sensitiveAttributes[$target])) {
            return true;
        }

        if (JsonPathSql::isJsonPath($target)) {
            try {
                if (isset($sensitiveAttributes[JsonPathSql::toEloquentAttribute($target)])) {
                    return true;
                }
            } catch (InvalidArgumentException) {
            }
        } elseif (str_contains($target, '.') && isset($sensitiveAttributes[str_replace('.', '->', $target)])) {
            return true;
        }

        return false;
    }

    /**
     * Resolve column keys (plus attributes and jsonPaths for stripped MaskedTextCell columns on embed) excluded from search.
     *
     * @return list<string>
     */
    public static function resolveHiddenSearchColumnKeys(
        TableBuilder $builder,
        TableConfig $config,
        Request $request,
        string $endpoint,
    ): array {
        $portalContext = PartnerPortalContext::fromRequest($request);
        $stripSensitiveForEmbed = $endpoint === 'embed' && $config->shouldEmbedStripSensitiveColumns();
        $restrictSensitive = $stripSensitiveForEmbed || $portalContext !== null;
        $sensitiveTargets = $restrictSensitive
            ? self::resolveSensitiveColumnTargets($builder, true)
            : ['keys' => [], 'attributes' => []];
        $sensitiveAttributes = $sensitiveTargets['attributes'];
        $hidden = [];

        foreach ($builder->columns() as $column) {
            $isSensitiveBlocked = $restrictSensitive && ($column->isSensitive() || isset($sensitiveTargets['keys'][$column->getKey()]));
            $isPortalDisallowed = $portalContext !== null && ! $portalContext->allowsColumn($column->getKey());

            if ($isSensitiveBlocked || $isPortalDisallowed) {
                $hidden[] = $column->getKey();
                $hidden[] = $column->getAttribute();

                if ($column->getJsonPath() !== null) {
                    $hidden[] = (string) $column->getJsonPath();
                }

                continue;
            }

            if (! $column->isVisible($request)) {
                $hidden[] = $column->getKey();
            }
        }

        if ($portalContext !== null) {
            foreach ($builder->extraSearchColumns() as $extraCol) {
                if (
                    ! $portalContext->allowsColumn($extraCol)
                    || self::matchesSensitiveTarget($extraCol, $sensitiveAttributes)
                ) {
                    $hidden[] = $extraCol;
                }
            }

            foreach ($builder->table()->search()?->getColumns() ?? [] as $configuredCol) {
                if (
                    ! $portalContext->allowsColumn($configuredCol)
                    || self::matchesSensitiveTarget($configuredCol, $sensitiveAttributes)
                ) {
                    $hidden[] = $configuredCol;
                }
            }
        }

        return array_values(array_unique($hidden));
    }
}
