<?php

declare(strict_types=1);

namespace Tabula\DataSources;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Container\Container;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use ReflectionFunction;
use ReflectionNamedType;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tabula\Ai\DTO\AiColumnProfileSpec;
use Tabula\Ai\DTO\AiDistributionProfile;
use Tabula\Charts\ChartDataResolver;
use Tabula\Charts\ChartSeries;
use Tabula\Columns\Column;
use Tabula\Columns\FormulaColumn;
use Tabula\Contracts\DataSource;
use Tabula\Contracts\DataSourceCapabilities;
use Tabula\Contracts\DataSourceResult;
use Tabula\Contracts\SupportsOutlierProfiling;
use Tabula\Enums\CountStrategy;
use Tabula\Enums\DatePreset;
use Tabula\Enums\PaginationMode;
use Tabula\Filters\BooleanFilter;
use Tabula\Filters\CallbackFilter;
use Tabula\Filters\DateRangeFilter;
use Tabula\Filters\Filter;
use Tabula\Filters\NumberRangeFilter;
use Tabula\Filters\QueryBuilderFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Fx\FxExecutionContext;
use Tabula\Grouping\GroupSummaryResolver;
use Tabula\Grouping\RowGroup;
use Tabula\Portals\PartnerPortalContext;
use Tabula\Portals\PartnerPortalScopeEnforcer;
use Tabula\Query\QueryCacheBuffer;
use Tabula\Query\SqlOutlierProfileCompiler;
use Tabula\Query\SqlQueryHelpers;
use Tabula\Query\SqlSummaryCompiler;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Search\SearchQueryApplier;
use Tabula\Support\JsonPathSql;
use Tabula\Support\ScalarNormalizer;
use Tabula\TableBuilder;
use Tabula\Tabs\TableTab;

/**
 * Query-builder DataSource wrapping Illuminate\Database\Query\Builder with SQL search, filters, grouping, and charts.
 *
 * @template TRow of object = object
 *
 * @implements DataSource<TRow>
 */
class QueryBuilderDataSource implements DataSource, SupportsOutlierProfiling
{
    private const string NULL_SENTINEL = '__TABULA_NULL__';

    public function __construct(
        protected readonly Builder|Closure $builder,
        protected readonly string $keyColumn = 'id',
    ) {}

    public static function make(Builder|Closure $builder, string $keyColumn = 'id'): static
    {
        return new static($builder, $keyColumn);
    }

    public function connectionDriverName(): string
    {
        if ($this->builder instanceof Builder) {
            return $this->builder->getConnection()->getDriverName();
        }

        return Container::getInstance()->make('db')->connection()->getDriverName();
    }

    public function capabilities(): DataSourceCapabilities
    {
        return new DataSourceCapabilities(
            offsetPagination: true,
            simplePagination: true,
            cursorPagination: true,
            grouping: true,
            summaries: true,
            tabCounts: true,
            charts: true,
            distinctOptions: true,
            jsonPaths: true,
            fullTextSearch: true,
            mutations: false,
            relations: false,
        );
    }

    /**
     * @return DataSourceResult<TRow>
     */
    public function execute(object $context): DataSourceResult
    {
        $queryContext = $this->assertQueryContext($context);
        $query = $this->buildScopedQuery($queryContext, forListing: true);

        $mode = $queryContext->config->getPaginationMode();

        if ($mode === PaginationMode::None) {
            if ($queryContext->config->isVirtualized()) {
                return $this->paginateVirtualized($query, $queryContext);
            }

            /** @var Collection<int, TRow> $rows */
            $rows = $query->get()->values();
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
            );
        }

        $perPage = max(1, $queryContext->state->perPage);
        $page = max(1, $queryContext->state->page);

        if ($mode === PaginationMode::Simple) {
            $paginator = $query->simplePaginate(perPage: $perPage, page: $page);
            /** @var Collection<int, TRow> $rows */
            $rows = collect($paginator->items());
            $count = $rows->count();
            $from = $count > 0 ? (($paginator->currentPage() - 1) * $perPage) + 1 : null;
            $to = $count > 0 ? ($from + $count - 1) : null;

            return new DataSourceResult(
                rows: $rows,
                mode: $mode,
                currentPage: $paginator->currentPage(),
                perPage: $perPage,
                from: $from,
                to: $to,
                hasMore: $paginator->hasMorePages(),
                hasPrevious: $paginator->currentPage() > 1,
            );
        }

        if ($mode === PaginationMode::Cursor || $mode === PaginationMode::LoadMore) {
            $cursor = null;

            if ($queryContext->state->cursor !== null) {
                $cursor = Cursor::fromEncoded($queryContext->state->cursor);

                if ($cursor === null || ! is_bool($cursor->pointsToNextItems())) {
                    throw ValidationException::withMessages([
                        'cursor' => ['Invalid cursor token.'],
                    ]);
                }
            }

            try {
                $paginator = $query->cursorPaginate(perPage: $perPage, cursor: $cursor ?? '');
            } catch (\UnexpectedValueException) {
                if (TableQueryEngine::shouldFallbackInvalidCursor($queryContext->endpoint)) {
                    $paginator = $query->cursorPaginate(perPage: $perPage, cursor: '');
                } else {
                    throw ValidationException::withMessages([
                        'cursor' => ['Invalid cursor token.'],
                    ]);
                }
            }
            /** @var Collection<int, TRow> $rows */
            $rows = collect($paginator->items());
            $nextCursor = $paginator->nextCursor()?->encode();
            $prevCursor = $paginator->previousCursor()?->encode();

            return new DataSourceResult(
                rows: $rows,
                mode: $mode,
                perPage: $perPage,
                nextCursor: $nextCursor,
                prevCursor: $prevCursor,
                hasMore: $nextCursor !== null,
                hasPrevious: $prevCursor !== null,
            );
        }

        $total = (int) (clone $query)
            ->cloneWithout(['columns', 'orders', 'limit', 'offset'])
            ->cloneWithoutBindings(['select', 'order'])
            ->count();

        $lastPage = max(1, (int) ceil($total / $perPage));
        $effectivePage = $queryContext->config->shouldClampOutOfRangePage() && $page > $lastPage
            ? $lastPage
            : $page;

        $items = (clone $query)
            ->forPage($effectivePage, $perPage)
            ->get();

        $count = $items->count();
        $from = $count > 0 ? (($effectivePage - 1) * $perPage) + 1 : null;
        $to = $count > 0 ? ($from + $count - 1) : null;

        /** @var Collection<int, TRow> $items */
        return new DataSourceResult(
            rows: $items,
            mode: PaginationMode::Offset,
            currentPage: $effectivePage,
            perPage: $perPage,
            total: $total,
            lastPage: $lastPage,
            from: $from,
            to: $to,
            hasMore: $effectivePage < $lastPage,
            hasPrevious: $effectivePage > 1,
        );
    }

    /**
     * @return TRow|null
     */
    public function findRow(string $rowKey, object $context): mixed
    {
        $queryContext = $this->assertQueryContext($context);
        $query = $this->buildScopedQuery($queryContext, forListing: false, applyTab: false);

        /** @var TRow|null $row */
        $row = $query->where($this->qualifyKeyColumn($query, $queryContext), $rowKey)->first();

        return $row;
    }

    /**
     * @return LazyCollection<int, TRow>
     */
    public function cursor(object $context): iterable
    {
        $queryContext = $this->assertQueryContext($context);

        /** @var LazyCollection<int, TRow> $cursor */
        $cursor = $this->buildScopedQuery($queryContext, forListing: true)->cursor();

        return $cursor;
    }

    /**
     * @param  array<int|string, mixed>  $summaries
     * @return array<string, mixed>
     */
    public function summarize(object $context, array $summaries, ?FxExecutionContext $fxContext = null): array
    {
        $queryContext = $this->assertQueryContext($context);

        if ($summaries === []) {
            return [];
        }

        $query = $this->buildScopedQuery($queryContext, forListing: false);
        $columnsByKey = [];

        foreach ($queryContext->visibleColumns as $col) {
            if ($col instanceof FormulaColumn) {
                $col->activateRequest($queryContext->request);
            }

            $columnsByKey[$col->getKey()] = $col;
        }

        return SqlSummaryCompiler::executeDataSourceSummaries($query, $summaries, 'tabula_qb_sum_', $columnsByKey, $fxContext);
    }

    /**
     * @param  array<int|string, mixed>  $summaries
     * @return list<array<string, mixed>>
     */
    public function groupCounts(object $context, object $group, array $summaries, ?FxExecutionContext $fxContext = null): array
    {
        $queryContext = $this->assertQueryContext($context);

        if (! $group instanceof RowGroup) {
            return [];
        }

        $query = $this->buildScopedQuery($queryContext, forListing: false);
        $summaryColumns = array_values(array_filter(
            $summaries !== [] ? $summaries : $queryContext->visibleColumns,
            static fn (mixed $col): bool => $col instanceof Column && $col->hasSummarizers(),
        ));

        return (new GroupSummaryResolver)->resolveFromQueryBuilder($query, $group, $summaryColumns, $fxContext);
    }

    /**
     * @param  list<RowGroup>  $groups
     * @param  list<Column<mixed>>  $summaryColumns
     * @return array{groups: list<array<string, mixed>>, truncated: bool}
     */
    public function groupCountsMulti(
        TableQueryContext $context,
        array $groups,
        array $summaryColumns,
        ?FxExecutionContext $fxContext = null,
    ): array {
        if ($groups === []) {
            return ['groups' => [], 'truncated' => false];
        }

        $query = $this->buildScopedQuery($context, forListing: false);

        return (new GroupSummaryResolver)->resolveMultiFromBuilder($query, $groups, $summaryColumns, $fxContext);
    }

    /**
     * @param  list<mixed>  $tabs
     * @return array<string, int>
     */
    public function tabCounts(object $context, array $tabs): array
    {
        $queryContext = $this->assertQueryContext($context);
        $validTabs = array_values(array_filter(
            $tabs,
            static fn (mixed $tab): bool => $tab instanceof TableTab,
        ));

        if ($validTabs === []) {
            return [];
        }

        $unconstrainedTabs = [];
        /** @var array<string, list<TableTab>> $groupedByColumn */
        $groupedByColumn = [];
        $closureTabs = [];

        foreach ($validTabs as $tab) {
            if ($tab->getQueryCallback() !== null) {
                $closureTabs[] = $tab;

                continue;
            }

            if ($tab->hasMatchesValue() && $tab->getMatchColumn() !== null) {
                $groupedByColumn[$tab->getMatchColumn()][] = $tab;

                continue;
            }

            $unconstrainedTabs[] = $tab;
        }

        $baseQuery = $this->buildScopedQuery($queryContext, forListing: false, applyTab: false);
        $cleanBase = (clone $baseQuery)
            ->cloneWithout(['columns', 'orders', 'limit', 'offset'])
            ->cloneWithoutBindings(['select', 'order']);

        $canGroupBy = ($cleanBase->groups === null || $cleanBase->groups === [])
            && ($cleanBase->havings === null || $cleanBase->havings === [])
            && ! (bool) $cleanBase->distinct;

        $countsByKey = [];
        $totalFromGroupBy = null;

        if ($groupedByColumn !== []) {
            if ($canGroupBy) {
                foreach ($groupedByColumn as $column => $columnTabs) {
                    $groupedQuery = clone $cleanBase;

                    if (JsonPathSql::isJsonPath($column)) {
                        $expr = JsonPathSql::extract($groupedQuery, $column);
                        $rows = $groupedQuery
                            ->selectRaw("{$expr} AS __tabula_tab_val, COUNT(*) AS __tabula_tab_count")
                            ->groupByRaw($expr)
                            ->get();
                    } else {
                        $wrapped = $groupedQuery->getGrammar()->wrap($column);
                        $rows = $groupedQuery
                            ->selectRaw("{$wrapped} AS __tabula_tab_val, COUNT(*) AS __tabula_tab_count")
                            ->groupBy($column)
                            ->get();
                    }

                    $groupedMap = [];

                    foreach ($rows as $row) {
                        $key = $this->normalizeTabGroupKey($row->__tabula_tab_val ?? null);
                        $groupedMap[$key] = ($groupedMap[$key] ?? 0) + (int) ($row->__tabula_tab_count ?? 0);
                    }

                    $totalFromGroupBy ??= array_sum($groupedMap);

                    foreach ($columnTabs as $tab) {
                        $valKey = $this->normalizeTabGroupKey($tab->getMatchValue());
                        $countsByKey[$tab->getKey()] = $groupedMap[$valKey] ?? 0;
                    }
                }
            } else {
                foreach ($groupedByColumn as $columnTabs) {
                    foreach ($columnTabs as $tab) {
                        $tabQuery = clone $baseQuery;
                        $this->applyTabCondition($tabQuery, $tab, $queryContext);
                        $countsByKey[$tab->getKey()] = (int) $tabQuery
                            ->cloneWithout(['columns', 'orders', 'limit', 'offset'])
                            ->cloneWithoutBindings(['select', 'order'])
                            ->count();
                    }
                }
            }
        }

        if ($unconstrainedTabs !== []) {
            $total = $totalFromGroupBy ?? (int) (clone $cleanBase)->count();

            foreach ($unconstrainedTabs as $tab) {
                $countsByKey[$tab->getKey()] = $total;
            }
        }

        foreach ($closureTabs as $tab) {
            $tabQuery = clone $baseQuery;
            $this->applyTabCondition($tabQuery, $tab, $queryContext);
            $countsByKey[$tab->getKey()] = (int) $tabQuery
                ->cloneWithout(['columns', 'orders', 'limit', 'offset'])
                ->cloneWithoutBindings(['select', 'order'])
                ->count();
        }

        $counts = [];

        foreach ($validTabs as $tab) {
            $key = $tab->getKey();
            $counts[$key] = $countsByKey[$key] ?? 0;
        }

        return $counts;
    }

    /**
     * @param  list<mixed>  $charts
     * @return array<string, mixed>
     */
    public function chartSeries(object $context, array $charts, ?FxExecutionContext $fxContext = null): array
    {
        $queryContext = $this->assertQueryContext($context);
        $validCharts = array_values(array_filter(
            $charts,
            static fn (mixed $c): bool => $c instanceof ChartSeries,
        ));

        if ($validCharts === []) {
            return [];
        }

        $query = $this->buildScopedQuery($queryContext, forListing: false);
        $stripSensitiveForEmbed = $queryContext->endpoint === 'embed'
            && $queryContext->config->shouldEmbedStripSensitiveColumns();
        $sensitiveAttributes = [];

        if ($stripSensitiveForEmbed) {
            $builder = TableBuilder::resolve($queryContext->table, $queryContext->config, $queryContext->request);
            $sensitiveAttributes = TableQueryEngine::resolveSensitiveColumnTargets($builder)['attributes'];
        }

        return (new ChartDataResolver)->resolveFromQueryBuilder(
            query: $query,
            charts: $validCharts,
            fxContext: $fxContext,
            visibleColumns: $queryContext->visibleColumns,
            visibleFilters: $queryContext->visibleFilters,
            stripSensitiveForEmbed: $stripSensitiveForEmbed,
            sensitiveAttributes: $sensitiveAttributes,
            request: $queryContext->request,
        );
    }

    public function buildScopedQueryForCharts(TableQueryContext $context): Builder
    {
        return $this->buildScopedQuery($context, forListing: false, applyTab: true);
    }

    public function buildScopedQueryForComparison(
        TableQueryContext $context,
        ?string $excludeFilterKey = null,
    ): Builder {
        $query = $this->buildScopedQuery(
            context: $context,
            forListing: false,
            applyTab: true,
            excludeFilterKey: $excludeFilterKey,
        );
        $this->applyReadConnection($query, $context);

        return $query;
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public function distinctOptions(object $context, string $column, string $search, int $limit): array
    {
        $queryContext = $this->assertQueryContext($context);
        $query = $this->buildScopedQuery($queryContext, forListing: false);
        $base = (clone $query)
            ->cloneWithout(['columns', 'orders', 'limit', 'offset'])
            ->cloneWithoutBindings(['select', 'order'])
            ->select($column)
            ->distinct()
            ->whereNotNull($column);

        $trimmed = trim($search);

        if ($trimmed !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $trimmed);
            $wrapped = $base->getGrammar()->wrap($column);
            $driver = $base->getConnection()->getDriverName();

            if ($driver === 'pgsql') {
                $base->whereRaw("{$wrapped} ILIKE ? ESCAPE '\\'", ["%{$escaped}%"]);
            } else {
                $base->whereRaw("LOWER({$wrapped}) LIKE ? ESCAPE '\\'", ['%'.mb_strtolower($escaped, 'UTF-8').'%']);
            }
        }

        $rows = $base->orderBy($column)->limit(max(1, $limit))->pluck($column);
        $options = [];

        foreach ($rows as $val) {
            $strVal = (string) $val;
            $options[] = ['value' => $strVal, 'label' => $strVal];
        }

        return $options;
    }

    protected function buildScopedQuery(
        TableQueryContext $context,
        bool $forListing = true,
        bool $applyTab = true,
        ?string $excludeFilterKey = null,
    ): Builder {
        $raw = $this->builder instanceof Closure
            ? ($this->builder)($context)
            : (clone $this->builder);

        if (! $raw instanceof Builder) {
            throw new InvalidArgumentException('QueryBuilderDataSource builder must resolve to an Illuminate\Database\Query\Builder instance.');
        }

        $table = $context->table;
        $config = $context->config;
        $state = $context->state;
        $builder = TableBuilder::resolve($table, $config, $context->request);

        $portalContext = PartnerPortalContext::fromRequest($context->request);

        if ($portalContext !== null) {
            $portalConfig = $portalContext->config ?? $config->getPartnerPortalConfig();

            if ($portalConfig === null) {
                throw new HttpException(403, 'Partner portal is not configured on this table.');
            }

            $scopeEnforcer = new PartnerPortalScopeEnforcer;
            $scopeEnforcer->assertScopeFiltersUnmodified($state->filters, $portalContext->grant, $portalConfig);
            $scopeEnforcer->applyToQuery($raw, $portalContext->grant, $portalConfig, $context->request);
        }

        if ($applyTab && $state->tab !== null && $state->tab !== '') {
            foreach ($builder->tabs() as $tab) {
                if ($tab->getKey() === $state->tab && $tab->isAuthorized($context->request)) {
                    $this->applyTabCondition($raw, $tab, $context);

                    break;
                }
            }
        }

        $searchConfig = $table->search();

        if ($searchConfig !== null && trim($state->search) !== '') {
            $hiddenColumnKeys = TableQueryEngine::resolveHiddenSearchColumnKeys($builder, $config, $context->request, $context->endpoint);
            (new SearchQueryApplier)->applyToQueryBuilder(
                $raw,
                $searchConfig,
                $state->search,
                $context->visibleColumns,
                $context,
                $hiddenColumnKeys,
                $builder->extraSearchColumns(),
            );
        }

        foreach ($context->visibleFilters as $filter) {
            $key = $filter->getKey();

            if ($excludeFilterKey !== null && $key === $excludeFilterKey) {
                continue;
            }

            if (! array_key_exists($key, $state->filters)) {
                continue;
            }

            $value = $state->filters[$key];

            if ($value === null || $value === '' || $value === []) {
                continue;
            }

            $this->applyFilter($raw, $filter, $value, $context);
        }

        if ($portalContext === null && $state->filterPresets !== []) {
            $presetMap = [];

            foreach ($builder->filterPresets() as $preset) {
                if ($preset->isAuthorized($context->request)) {
                    $presetMap[$preset->getKey()] = $preset;
                }
            }

            foreach ($state->filterPresets as $presetKey) {
                $preset = $presetMap[$presetKey] ?? null;

                if ($preset !== null && $preset->getQueryCallback() !== null && $this->closureAcceptsBaseQuery($preset->getQueryCallback())) {
                    $preset->apply($raw, $context);
                }
            }
        }

        if ($forListing) {
            foreach ($context->visibleColumns as $column) {
                if ($column instanceof FormulaColumn) {
                    $column->applyFormulaSelect($raw, $context->request);
                }
            }

            $this->applySorting($raw, $context);
        }

        return $raw;
    }

    /**
     * @param  Filter<mixed>  $filter
     */
    private function applyFilter(Builder $query, Filter $filter, mixed $value, TableQueryContext $context): void
    {
        if ($filter instanceof QueryBuilderFilter) {
            $filter->applyToQueryBuilder($query, $value, $context);

            return;
        }

        if ($filter instanceof CallbackFilter) {
            $cb = $filter->getQueryCallback();

            if ($cb !== null && $this->closureAcceptsBaseQuery($cb)) {
                $cb($query, $value, $context);

                return;
            }

            if ($filter->hasJsonPath() && $filter->getInputType() === 'text' && is_scalar($value) && trim((string) $value) !== '') {
                JsonPathSql::applyTextLike($query, (string) $filter->getJsonPath(), trim((string) $value));
            }

            return;
        }

        $col = $filter->getColumn();

        if ($col === '' || str_contains($col, '.')) {
            return;
        }

        $cast = match (true) {
            $filter instanceof NumberRangeFilter => 'numeric',
            $filter instanceof BooleanFilter => 'boolean',
            default => null,
        };
        $wrapped = $filter->hasJsonPath()
            ? JsonPathSql::extract($query, (string) $filter->getJsonPath(), $cast)
            : $query->getGrammar()->wrap($col);

        if ($filter instanceof SelectFilter) {
            if ($filter->isMultiple()) {
                if (! is_array($value) || $value === []) {
                    return;
                }

                $items = array_values(array_filter(
                    array_map(static fn (mixed $item): ?string => ScalarNormalizer::toNullableString($item), $value),
                    static fn (?string $item): bool => $item !== null && $item !== '',
                ));

                if ($items === []) {
                    return;
                }

                $cb = $filter->getQueryCallback();

                if ($cb !== null && $this->closureAcceptsBaseQuery($cb)) {
                    $cb($query, $items, $context);

                    return;
                }

                if ($filter->hasJsonPath() && $filter->isJsonArray()) {
                    JsonPathSql::applyArrayContainment($query, (string) $filter->getJsonPath(), $items);

                    return;
                }

                $placeholders = implode(', ', array_fill(0, count($items), '?'));
                $query->whereRaw("{$wrapped} IN ({$placeholders})", $items);

                return;
            }

            $cb = $filter->getQueryCallback();

            if ($cb !== null && $this->closureAcceptsBaseQuery($cb)) {
                $cb($query, $value, $context);

                return;
            }

            $query->whereRaw("{$wrapped} = ?", [(string) $value]);

            return;
        }

        if ($filter instanceof BooleanFilter) {
            $query->whereRaw("{$wrapped} = ?", [(bool) $value]);

            return;
        }

        if ($filter instanceof NumberRangeFilter && is_array($value)) {
            $factor = (float) $filter->getMultiplier();
            $rawMin = $value['min'] ?? null;
            $rawMax = $value['max'] ?? null;

            if (is_numeric($rawMin)) {
                $query->whereRaw("{$wrapped} >= ?", [(float) $rawMin * $factor]);
            }

            if (is_numeric($rawMax)) {
                $query->whereRaw("{$wrapped} <= ?", [(float) $rawMax * $factor]);
            }

            return;
        }

        if ($filter instanceof DateRangeFilter && is_array($value)) {
            $tz = $context->state->timezone !== '' ? $context->state->timezone : 'UTC';
            $presetRaw = $value['preset'] ?? null;

            if (is_string($presetRaw) && $presetRaw !== '') {
                $preset = DatePreset::tryFrom($presetRaw);

                if ($preset === null) {
                    return;
                }

                $now = CarbonImmutable::parse($context->state->now !== '' ? $context->state->now : 'now', 'UTC')->setTimezone($tz);
                [$startLocal, $endLocal] = match ($preset) {
                    DatePreset::Today => [$now->startOfDay(), $now->endOfDay()],
                    DatePreset::Yesterday => [$now->subDay()->startOfDay(), $now->subDay()->endOfDay()],
                    DatePreset::Last7Days => [$now->subDays(6)->startOfDay(), $now->endOfDay()],
                    DatePreset::Last30Days => [$now->subDays(29)->startOfDay(), $now->endOfDay()],
                    DatePreset::ThisMonth => [$now->startOfMonth()->startOfDay(), $now->endOfMonth()->endOfDay()],
                    DatePreset::LastMonth => [$now->subMonthNoOverflow()->startOfMonth()->startOfDay(), $now->subMonthNoOverflow()->endOfMonth()->endOfDay()],
                    DatePreset::ThisQuarter => [$now->firstOfQuarter()->startOfDay(), $now->lastOfQuarter()->endOfDay()],
                    DatePreset::YearToDate => [$now->startOfYear()->startOfDay(), $now->endOfDay()],
                };
            } else {
                $from = $value['from'] ?? null;
                $to = $value['to'] ?? null;
                $startLocal = is_string($from) && $from !== '' ? CarbonImmutable::parse($from, $tz)->startOfDay() : null;
                $endLocal = is_string($to) && $to !== '' ? CarbonImmutable::parse($to, $tz)->endOfDay() : null;
            }

            if ($startLocal !== null) {
                $query->whereRaw("{$wrapped} >= ?", [$startLocal->utc()->toDateTimeString()]);
            }

            if ($endLocal !== null) {
                $query->whereRaw("{$wrapped} <= ?", [$endLocal->utc()->toDateTimeString()]);
            }
        }
    }

    private function applyTabCondition(Builder $query, TableTab $tab, TableQueryContext $context): void
    {
        if ($tab->hasMatchesValue() && $tab->getMatchColumn() !== null) {
            $col = $tab->getMatchColumn();
            $val = $tab->getMatchValue();

            if (JsonPathSql::isJsonPath($col)) {
                $expr = JsonPathSql::extract($query, $col);

                if ($val === null) {
                    $query->whereRaw("{$expr} IS NULL");
                } else {
                    $query->whereRaw("{$expr} = ?", [$val]);
                }
            } else {
                $query->where($col, $val);
            }

            return;
        }

        $cb = $tab->getQueryCallback();

        if ($cb !== null && $this->closureAcceptsBaseQuery($cb)) {
            $cb($query, $context);
        }
    }

    private function applySorting(Builder $query, TableQueryContext $context): void
    {
        $activeGroups = TableQueryEngine::resolveActiveGroups($context);
        $groupCount = count($activeGroups);
        $isCursorMode = in_array($context->config->getPaginationMode(), [PaginationMode::Cursor, PaginationMode::LoadMore], true);

        foreach ($activeGroups as $gIdx => $activeGroup) {
            $dir = strtoupper($activeGroup->getDirection());

            if ($activeGroup->getDateBucket() !== null || $activeGroup->getJsonPath() !== null) {
                $groupSql = (new GroupSummaryResolver)->resolveGroupExpression(
                    $query,
                    $query->getConnection()->getDriverName(),
                    $activeGroup,
                );

                if ($isCursorMode) {
                    $alias = $groupCount === 1 ? '__tabula_group' : "__tabula_group_{$gIdx}";
                    SqlQueryHelpers::ensureBaseStarSelect($query);
                    $query->selectRaw("({$groupSql}) AS ".$query->getGrammar()->wrap($alias));
                    $query->orderBy($alias, $activeGroup->getDirection());
                } else {
                    $query->orderByRaw("({$groupSql}) {$dir}");
                }
            } else {
                $query->orderBy($activeGroup->getColumn(), $activeGroup->getDirection());
            }
        }

        $sortableByKey = [];

        foreach ($context->visibleColumns as $column) {
            if ($column->isSortable()) {
                $sortableByKey[$column->getKey()] = $column;
            }
        }

        $lastDirection = null;
        $lastCol = null;

        foreach ($context->state->sort as $clause) {
            $column = $sortableByKey[$clause->column] ?? null;

            if ($column === null || $column->usesDotRelation()) {
                continue;
            }

            $direction = $clause->direction;
            $lastDirection = $direction;
            $lastCol = $column;
            $nulls = $column->getNullsPosition();

            if ($column instanceof FormulaColumn) {
                $compiled = $column->compileForQuery($query, $context->request);

                if ($compiled !== null) {
                    SqlQueryHelpers::applyPortableRawNullsSort($query, "({$compiled->sql})", $direction, $nulls, $compiled->bindings);
                }

                continue;
            }

            if ($column->hasJsonPath()) {
                $expr = JsonPathSql::extract($query, (string) $column->getJsonPath());

                if ($isCursorMode && $column->hasCoalesce()) {
                    $coalesceExpr = SqlQueryHelpers::buildCoalesceSql($query, $expr, $column->getCoalesceValue());
                    $alias = '__tabula_sort_'.$column->getKey();
                    SqlQueryHelpers::ensureBaseStarSelect($query);
                    $query->selectRaw($coalesceExpr.' AS '.$query->getGrammar()->wrap($alias));
                    $query->orderBy($alias, $direction);

                    continue;
                }

                if ($nulls !== null && ! $isCursorMode) {
                    SqlQueryHelpers::applyPortableRawNullsSort($query, $expr, $direction, $nulls);

                    continue;
                }

                $query->orderByRaw("{$expr} ".strtoupper($direction));

                continue;
            }

            if ($isCursorMode && $column->hasCoalesce()) {
                $wrapped = $query->getGrammar()->wrap($column->getAttribute());
                $coalesceExpr = SqlQueryHelpers::buildCoalesceSql($query, $wrapped, $column->getCoalesceValue());
                $alias = '__tabula_sort_'.$column->getKey();
                SqlQueryHelpers::ensureBaseStarSelect($query);
                $query->selectRaw($coalesceExpr.' AS '.$query->getGrammar()->wrap($alias));
                $query->orderBy($alias, $direction);

                continue;
            }

            if ($nulls !== null && ! $isCursorMode) {
                $wrapped = $query->getGrammar()->wrap($column->getAttribute());
                SqlQueryHelpers::applyPortableRawNullsSort($query, $wrapped, $direction, $nulls);

                continue;
            }

            $query->orderBy($column->getAttribute(), $direction);
        }

        $rowKey = $this->qualifyKeyColumn($query, $context);

        if ($lastCol === null || ($lastCol->getAttribute() !== $rowKey && $lastCol->getKey() !== $rowKey)) {
            $query->orderBy($this->qualifyTiebreakerKey($query, $context, $rowKey), $lastDirection ?? 'asc');
        }
    }

    /**
     * Qualify the deterministic row-key tiebreaker on joined queries, leaving subquery aliases
     * and JSON-path columns untouched (they are not real table columns).
     */
    private function qualifyTiebreakerKey(Builder $query, TableQueryContext $context, string $rowKey): string
    {
        foreach ($context->visibleColumns as $column) {
            if (($column->getKey() === $rowKey || $column->getAttribute() === $rowKey)
                && ($column->isSubqueryAlias() || $column->hasJsonPath() || $column instanceof FormulaColumn)) {
                return $rowKey;
            }
        }

        return $this->resolveQualifiedKeyForSql($query, $rowKey);
    }

    private function qualifyKeyColumn(Builder $query, TableQueryContext $context): string
    {
        return $this->keyColumn !== '' ? $this->keyColumn : $context->config->getRowKey();
    }

    private function closureAcceptsBaseQuery(Closure $callback): bool
    {
        $params = (new ReflectionFunction($callback))->getParameters();

        if ($params === []) {
            return true;
        }

        $type = $params[0]->getType();

        return ! ($type instanceof ReflectionNamedType && $type->getName() === \Illuminate\Database\Eloquent\Builder::class);
    }

    /**
     * Execute virtualized range loading via a two-step deferred join (PK inner slice + outer WHERE IN).
     *
     * @return DataSourceResult<TRow>
     */
    private function paginateVirtualized(Builder $query, TableQueryContext $context): DataSourceResult
    {
        $rowKey = $this->qualifyKeyColumn($query, $context);
        $plainKey = str_contains($rowKey, '.') ? substr($rowKey, strrpos($rowKey, '.') + 1) : $rowKey;
        $qualifiedKey = $this->resolveQualifiedKeyForSql($query, $rowKey);

        /** @var DataSourceResult<TRow> $result */
        $result = SqlQueryHelpers::paginateVirtualized(
            query: $query,
            context: $context,
            plainKey: $plainKey,
            qualifiedKey: $qualifiedKey,
            resolveTotal: fn (): int => $this->resolveVirtualizedTotal($query, $context),
        );

        return $result;
    }

    private function resolveVirtualizedTotal(Builder $query, TableQueryContext $context): int
    {
        $config = $context->config;
        $countExact = static fn (): int => (int) (clone $query)->getCountForPagination();

        if ($config->getCountStrategy() !== CountStrategy::Cached) {
            return $countExact();
        }

        $container = Container::getInstance();

        if (! $container->bound('cache')) {
            return $countExact();
        }

        $cacheKey = QueryCacheBuffer::buildScopedKey($context, 'tabula:count:', 'rows', includeTab: true);
        $ttl = max(1, $config->getCountCacheTtl());
        $buffer = new QueryCacheBuffer($context->table->name(), $config->getCacheStore());

        if (! TableQueryEngine::shouldBypassReadConnection($context->request, $context->table, $config)) {
            $buffer->preload($cacheKey);
        }

        $total = (int) $buffer->resolveOrDefer($cacheKey, $ttl, $countExact);
        $buffer->flushWrites();

        return $total;
    }

    private function resolveQualifiedKeyForSql(Builder $query, string $rowKey): string
    {
        if (str_contains($rowKey, '.') || $query->joins === null || $query->joins === []) {
            return $rowKey;
        }

        $qualifier = SqlQueryHelpers::resolveFromQualifier($query);

        return $qualifier !== null ? "{$qualifier}.{$rowKey}" : $rowKey;
    }

    private function normalizeTabGroupKey(mixed $value): string
    {
        $value = ScalarNormalizer::enumValue($value);

        if ($value === null) {
            return self::NULL_SENTINEL;
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return (string) $value;
    }

    private function assertQueryContext(object $context): TableQueryContext
    {
        if (! $context instanceof TableQueryContext) {
            throw new InvalidArgumentException(sprintf(
                'QueryBuilderDataSource expects a %s context, %s given.',
                TableQueryContext::class,
                $context::class,
            ));
        }

        return $context;
    }

    /**
     * @param  list<AiColumnProfileSpec>  $columnSpecs
     * @param  list<array{enum_key: string, enum_attribute: string, enum_values: list<string>, target_key: string, target_attribute: string}>  $crossNullPairs
     */
    public function profileOutlierDistributions(
        TableQueryContext $context,
        array $columnSpecs,
        array $crossNullPairs,
        int $rowScanCap,
        float $sigmaThreshold,
        ?int $maxExecutionMs = null,
    ): AiDistributionProfile {
        $query = $this->buildScopedQuery($context, forListing: false);
        $this->applyReadConnection($query, $context);

        return SqlOutlierProfileCompiler::compileAndExecute(
            query: $query,
            context: $context,
            columnSpecs: $columnSpecs,
            crossNullPairs: $crossNullPairs,
            rowScanCap: $rowScanCap,
            sigmaThreshold: $sigmaThreshold,
            maxExecutionMs: $maxExecutionMs,
        );
    }

    public function countScoped(TableQueryContext $context, ?int $maxExecutionMs = null): int
    {
        $query = $this->buildScopedQuery($context, forListing: false);
        $this->applyReadConnection($query, $context);
        $connection = $query->getConnection();
        $effectiveGuardrails = (clone $context->config->resolveGuardrails())->maxExecutionMs($maxExecutionMs);

        return (int) $effectiveGuardrails->runWithTimeout(
            $connection,
            static fn (): int => SqlOutlierProfileCompiler::countQueryRows($query),
            $context->table::class,
        );
    }

    private function applyReadConnection(Builder $query, TableQueryContext $context): void
    {
        $readConnection = $context->config->getReadConnection();

        if ($readConnection === null || TableQueryEngine::shouldBypassReadConnection($context->request, $context->table, $context->config)) {
            return;
        }

        $container = Container::getInstance();

        if (! $container->bound('db')) {
            return;
        }

        $connection = $container->make('db')->connection($readConnection);

        if ($connection instanceof ConnectionInterface) {
            $query->connection = $connection;
            $query->grammar = $connection->getQueryGrammar();
            $query->processor = $connection->getPostProcessor();
        }
    }
}
