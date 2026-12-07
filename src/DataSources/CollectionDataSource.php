<?php

declare(strict_types=1);

namespace Tabula\DataSources;

use BackedEnum;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use ReflectionFunction;
use ReflectionNamedType;
use Tabula\Charts\ChartDataResolver;
use Tabula\Charts\ChartSeries;
use Tabula\Columns\Column;
use Tabula\Contracts\DataSource;
use Tabula\Contracts\DataSourceCapabilities;
use Tabula\Contracts\DataSourceResult;
use Tabula\Enums\Aggregate;
use Tabula\Enums\DateBucket;
use Tabula\Enums\DatePreset;
use Tabula\Enums\NullsPosition;
use Tabula\Enums\PaginationMode;
use Tabula\Filters\BooleanFilter;
use Tabula\Filters\DateRangeFilter;
use Tabula\Filters\Filter;
use Tabula\Filters\MultiSelectFilter;
use Tabula\Filters\NumberRangeFilter;
use Tabula\Filters\QueryBuilderFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Grouping\RowGroup;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Search\SearchQueryApplier;
use Tabula\TableBuilder;
use Tabula\Tabs\TableTab;
use Throwable;
use UnitEnum;

/**
 * In-memory DataSource wrapping an Illuminate Collection, array, or lazy Closure(): iterable.
 *
 * @template TRow of mixed = array<string, mixed>
 *
 * @implements DataSource<TRow>
 */
class CollectionDataSource implements DataSource
{
    /**
     * @param  iterable<int|string, TRow>|Closure(TableQueryContext): iterable<int|string, TRow>  $items
     */
    public function __construct(
        protected readonly iterable|Closure $items,
        protected readonly string $keyColumn = 'id',
    ) {}

    /**
     * @param  iterable<int|string, TRow>|Closure(TableQueryContext): iterable<int|string, TRow>  $items
     */
    public static function make(iterable|Closure $items, string $keyColumn = 'id'): static
    {
        return new static($items, $keyColumn);
    }

    public function capabilities(): DataSourceCapabilities
    {
        return new DataSourceCapabilities(
            offsetPagination: true,
            simplePagination: true,
            cursorPagination: false,
            grouping: true,
            summaries: true,
            tabCounts: true,
            charts: true,
            distinctOptions: true,
            jsonPaths: true,
            fullTextSearch: true,
            mutations: false,
            relations: true,
        );
    }

    /**
     * @return DataSourceResult<TRow>
     */
    public function execute(object $context): DataSourceResult
    {
        $queryContext = $this->assertQueryContext($context);
        $filtered = $this->resolveScopedCollection($queryContext, applyTab: true);
        $sorted = $this->applySorting($filtered, $queryContext);

        $mode = $queryContext->config->getPaginationMode();

        if ($mode === PaginationMode::None) {
            if ($queryContext->config->isVirtualized()) {
                $offset = max(0, $queryContext->state->rangeOffset ?? 0);
                $limit = max(1, $queryContext->state->rangeLimit ?? $queryContext->config->getVirtualChunkSize());
                $total = $sorted->count();
                /** @var Collection<int, TRow> $rows */
                $rows = $offset < $total
                    ? $sorted->slice($offset, $limit)->values()
                    : new Collection;
                $count = $rows->count();

                return new DataSourceResult(
                    rows: $rows,
                    mode: PaginationMode::None,
                    currentPage: 1,
                    perPage: $limit,
                    total: $total,
                    totalIsEstimate: false,
                    totalCapped: false,
                    lastPage: 1,
                    from: $count > 0 ? $offset + 1 : null,
                    to: $count > 0 ? $offset + $count : null,
                    nextCursor: null,
                    prevCursor: null,
                    hasMore: ($offset + $count) < $total,
                    hasPrevious: $offset > 0 && $total > 0,
                    virtual: [
                        'offset' => $offset,
                        'limit' => $limit,
                        'total' => $total,
                    ],
                );
            }

            /** @var Collection<int, TRow> $rows */
            $rows = $sorted->values();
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
            $offset = ($page - 1) * $perPage;
            $slice = $sorted->slice($offset, $perPage + 1)->values();
            $hasMore = $slice->count() > $perPage;
            /** @var Collection<int, TRow> $rows */
            $rows = $slice->take($perPage)->values();
            $count = $rows->count();

            return new DataSourceResult(
                rows: $rows,
                mode: PaginationMode::Simple,
                currentPage: $page,
                perPage: $perPage,
                from: $count > 0 ? $offset + 1 : null,
                to: $count > 0 ? $offset + $count : null,
                hasMore: $hasMore,
                hasPrevious: $page > 1,
            );
        }

        $total = $sorted->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $effectivePage = $queryContext->config->shouldClampOutOfRangePage() && $page > $lastPage
            ? $lastPage
            : $page;

        $offset = ($effectivePage - 1) * $perPage;
        /** @var Collection<int, TRow> $rows */
        $rows = $sorted->slice($offset, $perPage)->values();
        $count = $rows->count();

        return new DataSourceResult(
            rows: $rows,
            mode: PaginationMode::Offset,
            currentPage: $effectivePage,
            perPage: $perPage,
            total: $total,
            lastPage: $lastPage,
            from: $count > 0 ? $offset + 1 : null,
            to: $count > 0 ? $offset + $count : null,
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
        $keyAttr = $this->keyColumn !== '' ? $this->keyColumn : $queryContext->config->getRowKey();

        foreach ($this->resolveRawCollection($queryContext) as $row) {
            if ((string) data_get($row, $keyAttr) === $rowKey) {
                return $row;
            }
        }

        return null;
    }

    /**
     * @return iterable<int, TRow>
     */
    public function cursor(object $context): iterable
    {
        $queryContext = $this->assertQueryContext($context);

        return $this->applySorting($this->resolveScopedCollection($queryContext, applyTab: true), $queryContext);
    }

    /**
     * @param  array<int|string, mixed>  $summaries
     * @return array<string, mixed>
     */
    public function summarize(object $context, array $summaries): array
    {
        $queryContext = $this->assertQueryContext($context);

        if ($summaries === []) {
            return [];
        }

        $rows = $this->resolveScopedCollection($queryContext, applyTab: true);
        $results = [];

        foreach ($summaries as $summaryKey => $definition) {
            $column = is_array($definition) && is_string($definition['column'] ?? null)
                ? $definition['column']
                : (string) $summaryKey;
            $aggregate = is_array($definition) && is_string($definition['aggregate'] ?? null)
                ? strtolower($definition['aggregate'])
                : (is_string($definition) ? strtolower($definition) : 'sum');

            $agg = Aggregate::tryFrom($aggregate === 'average' ? 'avg' : $aggregate)
                ?? throw new InvalidArgumentException("Unsupported summary aggregate [{$aggregate}].");

            $results[(string) $summaryKey] = $this->aggregateCollection($rows, $agg, $column === '*' ? null : $column);
        }

        return $results;
    }

    /**
     * @param  array<int|string, mixed>  $summaries
     * @return list<array<string, mixed>>
     */
    public function groupCounts(object $context, object $group, array $summaries): array
    {
        $queryContext = $this->assertQueryContext($context);

        if (! $group instanceof RowGroup) {
            return [];
        }

        $rows = $this->resolveScopedCollection($queryContext, applyTab: true);
        $summaryColumns = array_values(array_filter(
            $summaries !== [] ? $summaries : $queryContext->visibleColumns,
            static fn (mixed $col): bool => $col instanceof Column && $col->hasSummarizers(),
        ));

        $buckets = [];
        $tz = $queryContext->state->timezone !== '' ? $queryContext->state->timezone : 'UTC';
        $dotPath = $group->getJsonPath() !== null
            ? str_replace('->', '.', (string) $group->getJsonPath())
            : $group->getColumn();

        foreach ($rows as $row) {
            $raw = $this->normalizeScalarGroupValue(data_get($row, $dotPath));

            if ($group->getDateBucket() !== null) {
                $groupKey = $this->formatDateBucketKey($raw, $group->getDateBucket(), $tz);
            } else {
                $groupKey = $raw === null ? '' : (string) $raw;
            }

            $buckets[$groupKey][] = $row;
        }

        if ($group->getDirection() === 'desc') {
            krsort($buckets, SORT_NATURAL);
        } else {
            ksort($buckets, SORT_NATURAL);
        }

        $output = [];

        foreach ($buckets as $groupKey => $groupRows) {
            $groupCollection = collect($groupRows);
            $colSummaries = [];
            $subtotals = [];

            foreach ($summaryColumns as $col) {
                $colKey = $col->getKey();
                $entries = [];

                foreach ($col->getSummarizers() as $summarizer) {
                    $aggName = $summarizer->aggregateName();
                    $agg = Aggregate::tryFrom($aggName === 'average' ? 'avg' : $aggName);
                    $val = $agg !== null
                        ? $this->aggregateCollection($groupCollection, $agg, $agg === Aggregate::Count ? null : str_replace('->', '.', $col->getAttribute()))
                        : null;

                    $entries[] = [
                        'key' => $summarizer->getKey(),
                        'label' => $summarizer->getLabel(),
                        'value' => $val,
                        'scope' => 'filtered',
                    ];
                }

                if ($entries !== []) {
                    $colSummaries[$colKey] = $entries;
                    $firstVal = $entries[0]['value'];

                    if (is_int($firstVal) || is_float($firstVal) || is_string($firstVal)) {
                        $subtotals[$colKey] = $firstVal;
                    }
                }
            }

            $output[] = [
                'key' => (string) $groupKey,
                'label' => $group->formatGroupLabel($groupKey === '' ? null : $groupKey),
                'count' => $groupCollection->count(),
                'summaries' => $colSummaries,
                'subtotals' => $subtotals,
            ];
        }

        return $output;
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

        $baseCollection = $this->resolveScopedCollection($queryContext, applyTab: false);
        $counts = [];

        foreach ($validTabs as $tab) {
            $counts[$tab->getKey()] = $baseCollection
                ->filter(fn (mixed $row): bool => $this->rowMatchesTab($row, $tab))
                ->count();
        }

        return $counts;
    }

    /**
     * @param  list<mixed>  $charts
     * @return array<string, mixed>
     */
    public function chartSeries(object $context, array $charts): array
    {
        $queryContext = $this->assertQueryContext($context);
        $validCharts = array_values(array_filter(
            $charts,
            static fn (mixed $c): bool => $c instanceof ChartSeries,
        ));

        if ($validCharts === []) {
            return [];
        }

        $rows = $this->resolveScopedCollection($queryContext, applyTab: true);
        $tz = $queryContext->state->timezone !== '' ? $queryContext->state->timezone : 'UTC';
        $defaultMax = (new ChartDataResolver)->resolveMaxBuckets();
        $output = [];

        foreach ($validCharts as $series) {
            $groupCol = $series->getGroupColumn();

            if ($groupCol === null || $groupCol === '') {
                continue;
            }

            $dotCol = str_replace('->', '.', $groupCol);
            $buckets = [];

            foreach ($rows as $row) {
                $raw = $this->normalizeScalarGroupValue(data_get($row, $dotCol));
                $bucketKey = $series->getDateBucket() !== null
                    ? $this->formatDateBucketKey($raw, $series->getDateBucket(), $tz)
                    : ($raw === null ? '' : (string) $raw);

                $buckets[$bucketKey][] = $row;
            }

            $agg = $series->getAggregate();
            $aggCol = $series->getAggregateColumn() !== null
                ? str_replace('->', '.', $series->getAggregateColumn())
                : null;

            $items = [];

            foreach ($buckets as $key => $bucketRows) {
                $value = $this->aggregateCollection(collect($bucketRows), $agg, $aggCol) ?? 0;
                $presentation = $series->resolveBucketPresentation($key === '' ? null : $key);
                $items[] = [
                    'key' => (string) $key,
                    'label' => $presentation['label'],
                    'value' => $value,
                    'tone' => $presentation['tone'],
                ];
            }

            if ($series->getDateBucket() !== null) {
                usort($items, static fn (array $a, array $b): int => $a['key'] <=> $b['key']);
            } else {
                usort($items, static function (array $a, array $b): int {
                    $cmp = $b['value'] <=> $a['value'];

                    return $cmp !== 0 ? $cmp : ($a['key'] <=> $b['key']);
                });
            }

            $limit = $series->getMaxBuckets() ?? $defaultMax;
            $items = array_slice($items, 0, $limit);

            $output[$series->getKey()] = [
                'key' => $series->getKey(),
                'label' => $series->getLabel(),
                'type' => $series->getType()->value,
                'labels' => array_column($items, 'label'),
                'values' => array_column($items, 'value'),
                'tones' => array_column($items, 'tone'),
                'points' => $items,
                'meta' => $series->buildMeta(),
            ];
        }

        return $output;
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public function distinctOptions(object $context, string $column, string $search, int $limit): array
    {
        $queryContext = $this->assertQueryContext($context);
        $dotCol = str_replace('->', '.', $column);
        $needle = mb_strtolower(trim($search), 'UTF-8');

        $seen = [];

        foreach ($this->resolveScopedCollection($queryContext, applyTab: true) as $row) {
            $raw = $this->normalizeScalarGroupValue(data_get($row, $dotCol));

            if ($raw === null || $raw === '') {
                continue;
            }

            $strVal = (string) $raw;

            if ($needle !== '' && mb_stripos($strVal, $needle, 0, 'UTF-8') === false) {
                continue;
            }

            $seen[$strVal] = ['value' => $strVal, 'label' => $strVal];
        }

        ksort($seen, SORT_NATURAL | SORT_FLAG_CASE);

        return array_slice(array_values($seen), 0, max(1, $limit));
    }

    /**
     * @return Collection<int, TRow>
     */
    protected function resolveRawCollection(TableQueryContext $context): Collection
    {
        $raw = $this->items instanceof Closure
            ? ($this->items)($context)
            : $this->items;

        if ($raw instanceof Collection) {
            /** @var Collection<int, TRow> $values */
            $values = $raw->values();

            return $values;
        }

        $items = [];

        foreach ($raw as $entry) {
            $items[] = $entry;
        }

        return new Collection($items);
    }

    /**
     * @return Collection<int, TRow>
     */
    protected function resolveScopedCollection(TableQueryContext $context, bool $applyTab = true): Collection
    {
        $collection = $this->resolveRawCollection($context);
        $builder = TableBuilder::resolve($context->table, $context->config, $context->request);

        $activeTab = null;

        if ($applyTab && $context->state->tab !== null && $context->state->tab !== '') {
            foreach ($builder->tabs() as $tab) {
                if ($tab->getKey() === $context->state->tab && $tab->isAuthorized($context->request)) {
                    $activeTab = $tab;

                    break;
                }
            }
        }

        $activePresets = [];

        if ($context->state->filterPresets !== []) {
            $byKey = [];

            foreach ($builder->filterPresets() as $preset) {
                if ($preset->isAuthorized($context->request)) {
                    $byKey[$preset->getKey()] = $preset;
                }
            }

            foreach ($context->state->filterPresets as $key) {
                if (isset($byKey[$key])) {
                    $activePresets[] = $byKey[$key];
                }
            }
        }

        $searchConfig = $context->table->search();
        $searchTerm = trim($context->state->search);
        $searchApplier = new SearchQueryApplier;
        $hiddenColumnKeys = TableQueryEngine::resolveHiddenSearchColumnKeys($builder, $context->config, $context->request, $context->endpoint);

        return $collection->filter(function (mixed $row) use ($context, $activeTab, $activePresets, $searchConfig, $searchTerm, $searchApplier, $hiddenColumnKeys): bool {
            if ($activeTab !== null && ! $this->rowMatchesTab($row, $activeTab)) {
                return false;
            }

            foreach ($activePresets as $preset) {
                if (! $preset->matchesRow($row, $context)) {
                    return false;
                }
            }

            if ($searchConfig !== null && $searchTerm !== '' && ! $searchApplier->matchesRow($row, $searchConfig, $searchTerm, $context->visibleColumns, $context, $hiddenColumnKeys)) {
                return false;
            }

            foreach ($context->visibleFilters as $filter) {
                $key = $filter->getKey();

                if (! array_key_exists($key, $context->state->filters)) {
                    continue;
                }

                $val = $context->state->filters[$key];

                if ($val === null || $val === '' || $val === []) {
                    continue;
                }

                if (! $this->rowMatchesFilter($row, $filter, $val, $context)) {
                    return false;
                }
            }

            return true;
        })->values();
    }

    /**
     * @param  Collection<int, TRow>  $rows
     * @return Collection<int, TRow>
     */
    protected function applySorting(Collection $rows, TableQueryContext $context): Collection
    {
        $activeGroup = TableQueryEngine::resolveActiveGroup($context);
        $sorts = $context->state->sort;

        if ($activeGroup === null && $sorts === []) {
            return $rows;
        }

        $sortableByKey = [];

        foreach ($context->visibleColumns as $col) {
            if ($col->isSortable()) {
                $sortableByKey[$col->getKey()] = $col;
            }
        }

        $tz = $context->state->timezone !== '' ? $context->state->timezone : 'UTC';
        $items = $rows->all();
        $rowKeyAttr = $this->keyColumn !== '' ? $this->keyColumn : $context->config->getRowKey();

        usort($items, function (mixed $a, mixed $b) use ($activeGroup, $sorts, $sortableByKey, $tz, $rowKeyAttr): int {
            if ($activeGroup !== null) {
                $dotCol = str_replace('->', '.', $activeGroup->getColumn());
                $va = $this->normalizeScalarGroupValue(data_get($a, $dotCol));
                $vb = $this->normalizeScalarGroupValue(data_get($b, $dotCol));

                if ($activeGroup->getDateBucket() !== null) {
                    $va = $this->formatDateBucketKey($va, $activeGroup->getDateBucket(), $tz);
                    $vb = $this->formatDateBucketKey($vb, $activeGroup->getDateBucket(), $tz);
                }

                $cmp = $this->compareValues($va, $vb, $activeGroup->getDirection(), NullsPosition::Last);

                if ($cmp !== 0) {
                    return $cmp;
                }
            }

            foreach ($sorts as $clause) {
                $column = $sortableByKey[$clause->column] ?? null;

                if ($column === null) {
                    continue;
                }

                $attr = $column->hasJsonPath()
                    ? str_replace('->', '.', (string) $column->getJsonPath())
                    : $column->getAttribute();

                $va = $this->normalizeScalarGroupValue(data_get($a, $attr));
                $vb = $this->normalizeScalarGroupValue(data_get($b, $attr));
                $cmp = $this->compareValues($va, $vb, $clause->direction, $column->getNullsPosition() ?? NullsPosition::Last);

                if ($cmp !== 0) {
                    return $cmp;
                }
            }

            return $this->compareValues(data_get($a, $rowKeyAttr), data_get($b, $rowKeyAttr), 'asc', NullsPosition::Last);
        });

        return new Collection($items);
    }

    private function rowMatchesTab(mixed $row, TableTab $tab): bool
    {
        if ($tab->hasMatchesValue() && $tab->getMatchColumn() !== null) {
            $dotCol = str_replace('->', '.', $tab->getMatchColumn());
            $actual = $this->normalizeScalarGroupValue(data_get($row, $dotCol));

            return $actual === $tab->getMatchValue();
        }

        $cb = $tab->getQueryCallback();

        if ($cb !== null) {
            $params = (new ReflectionFunction($cb))->getParameters();

            if ($params !== [] && ! ($params[0]->getType() instanceof ReflectionNamedType && str_contains($params[0]->getType()->getName(), 'Builder'))) {
                return (bool) $cb($row);
            }
        }

        return true;
    }

    /**
     * @param  Filter<mixed>  $filter
     */
    private function rowMatchesFilter(mixed $row, Filter $filter, mixed $value, TableQueryContext $context): bool
    {
        if ($filter instanceof QueryBuilderFilter) {
            return $filter->matchesRow($row, $value, $context);
        }

        $dotCol = $filter->hasJsonPath()
            ? str_replace('->', '.', (string) $filter->getJsonPath())
            : $filter->getColumn();

        $actual = $this->normalizeScalarGroupValue(data_get($row, $dotCol));

        if ($filter instanceof SelectFilter) {
            return $actual !== null && (string) $actual === (string) $value;
        }

        if ($filter instanceof MultiSelectFilter && is_array($value)) {
            $expected = array_map('strval', $value);

            return $actual !== null && in_array((string) $actual, $expected, true);
        }

        if ($filter instanceof BooleanFilter) {
            return (bool) $actual === (bool) $value;
        }

        if ($filter instanceof NumberRangeFilter && is_array($value)) {
            if (! is_numeric($actual)) {
                return false;
            }

            $factor = (float) $filter->getMultiplier();
            $actualNum = (float) $actual;

            if (is_numeric($value['min'] ?? null) && $actualNum < ((float) $value['min'] * $factor)) {
                return false;
            }

            if (is_numeric($value['max'] ?? null) && $actualNum > ((float) $value['max'] * $factor)) {
                return false;
            }

            return true;
        }

        if ($filter instanceof DateRangeFilter && is_array($value)) {
            if ($actual === null || $actual === '') {
                return false;
            }

            $tz = $context->state->timezone !== '' ? $context->state->timezone : 'UTC';
            $presetRaw = $value['preset'] ?? null;

            if (is_string($presetRaw) && $presetRaw !== '') {
                $preset = DatePreset::tryFrom($presetRaw);

                if ($preset === null) {
                    return true;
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

            $actualDt = $actual instanceof DateTimeInterface
                ? CarbonImmutable::instance($actual)->utc()
                : CarbonImmutable::parse((string) $actual, 'UTC')->utc();

            if ($startLocal !== null && $actualDt->lt($startLocal->utc())) {
                return false;
            }

            if ($endLocal !== null && $actualDt->gt($endLocal->utc())) {
                return false;
            }

            return true;
        }

        return true;
    }

    private function compareValues(mixed $a, mixed $b, string $direction, NullsPosition $nulls): int
    {
        $aNull = $a === null || $a === '';
        $bNull = $b === null || $b === '';

        if ($aNull && $bNull) {
            return 0;
        }

        if ($aNull || $bNull) {
            if ($nulls === NullsPosition::First) {
                return $aNull ? -1 : 1;
            }

            return $aNull ? 1 : -1;
        }

        if ($a instanceof DateTimeInterface) {
            $a = $a->getTimestamp();
        }

        if ($b instanceof DateTimeInterface) {
            $b = $b->getTimestamp();
        }

        $cmp = (is_numeric($a) && is_numeric($b))
            ? ((float) $a <=> (float) $b)
            : strnatcasecmp((string) $a, (string) $b);

        return $direction === 'desc' ? -$cmp : $cmp;
    }

    /**
     * @param  Collection<int, mixed>  $rows
     */
    private function aggregateCollection(Collection $rows, Aggregate $aggregate, ?string $dotCol): int|float|null
    {
        if ($aggregate === Aggregate::Count) {
            return $rows->count();
        }

        $nums = [];

        foreach ($rows as $row) {
            $val = $dotCol !== null ? data_get($row, $dotCol) : null;

            if (is_numeric($val)) {
                $nums[] = (float) $val;
            }
        }

        if ($nums === []) {
            return null;
        }

        $res = match ($aggregate) {
            Aggregate::Sum => array_sum($nums),
            Aggregate::Avg => array_sum($nums) / count($nums),
            Aggregate::Min => min($nums),
            Aggregate::Max => max($nums),
        };

        return fmod((float) $res, 1.0) === 0.0 ? (int) $res : round((float) $res, 6);
    }

    private function normalizeScalarGroupValue(mixed $value): mixed
    {
        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        if ($value instanceof UnitEnum) {
            return $value->name;
        }

        return $value;
    }

    private function formatDateBucketKey(mixed $raw, DateBucket $bucket, string $tz): string
    {
        if ($raw === null || $raw === '') {
            return '';
        }

        try {
            $dt = $raw instanceof DateTimeInterface
                ? CarbonImmutable::instance($raw)->setTimezone($tz)
                : CarbonImmutable::parse((string) $raw, 'UTC')->setTimezone($tz);

            return $bucket->formatKey($dt);
        } catch (Throwable) {
            return (string) $raw;
        }
    }

    private function assertQueryContext(object $context): TableQueryContext
    {
        if (! $context instanceof TableQueryContext) {
            throw new InvalidArgumentException(sprintf(
                'CollectionDataSource expects a %s context, %s given.',
                TableQueryContext::class,
                $context::class,
            ));
        }

        return $context;
    }
}
