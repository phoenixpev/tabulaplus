<?php

declare(strict_types=1);

namespace Tabula\DataSources;

use Carbon\CarbonImmutable;
use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use ReflectionFunction;
use ReflectionNamedType;
use Tabula\Charts\ChartDataResolver;
use Tabula\Charts\ChartSeries;
use Tabula\Columns\Column;
use Tabula\Components\Cells\EnumCell;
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
use Tabula\Filters\NumberRangeFilter;
use Tabula\Filters\QueryBuilderFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Grouping\RowGroup;
use Tabula\Query\SqlSummaryCompiler;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Search\SearchQueryApplier;
use Tabula\Support\Iso4217;
use Tabula\Support\ScalarNormalizer;
use Tabula\TableBuilder;
use Tabula\Tabs\TableTab;
use Throwable;
use WeakMap;

/**
 * In-memory DataSource wrapping an Illuminate Collection, array, or lazy Closure(): iterable.
 *
 * @template TRow of mixed = array<string, mixed>
 *
 * @implements DataSource<TRow>
 */
class CollectionDataSource implements DataSource
{
    /** @var WeakMap<Request, array<string, Collection<int, mixed>>> */
    private WeakMap $requestMemo;

    /**
     * @param  iterable<int|string, TRow>|Closure(TableQueryContext): iterable<int|string, TRow>  $items
     */
    public function __construct(
        protected readonly iterable|Closure $items,
        protected readonly string $keyColumn = 'id',
    ) {
        $this->requestMemo = new WeakMap;
    }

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

                return DataSourceResult::virtualRange($rows, $offset, $limit, $total);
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
        $segments = SearchQueryApplier::splitDotSegments($keyAttr);

        foreach ($this->resolveRawCollection($queryContext) as $row) {
            if ((string) SearchQueryApplier::readDotValue($row, $keyAttr, $segments) === $rowKey) {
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
        $dotSegments = SearchQueryApplier::splitDotSegments($dotPath);
        $dateBucket = $group->getDateBucket();

        foreach ($rows as $row) {
            $raw = ScalarNormalizer::enumValue(SearchQueryApplier::readDotValue($row, $dotPath, $dotSegments));

            if ($dateBucket !== null) {
                $groupKey = $this->formatDateBucketKey($raw, $dateBucket, $tz);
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
        $totalCount = $baseCollection->count();
        $counts = [];
        $compiledMatchers = [];

        foreach ($validTabs as $tab) {
            $key = $tab->getKey();
            $matcher = $this->compileTabMatcher($tab, $queryContext);

            if ($matcher === null) {
                $counts[$key] = $totalCount;
            } else {
                $counts[$key] = 0;
                $compiledMatchers[$key] = $matcher;
            }
        }

        if ($compiledMatchers !== []) {
            foreach ($baseCollection as $row) {
                foreach ($compiledMatchers as $key => $matcher) {
                    if ($matcher($row)) {
                        $counts[$key]++;
                    }
                }
            }
        }

        $ordered = [];

        foreach ($validTabs as $tab) {
            $key = $tab->getKey();
            $ordered[$key] = $counts[$key] ?? 0;
        }

        return $ordered;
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
            $dotSegments = SearchQueryApplier::splitDotSegments($dotCol);
            $dateBucket = $series->getDateBucket();
            $buckets = [];

            foreach ($rows as $row) {
                $raw = SearchQueryApplier::readDotValue($row, $dotCol, $dotSegments);
                $bucketKey = $dateBucket !== null
                    ? $this->formatDateBucketKey(ScalarNormalizer::enumValue($raw), $dateBucket, $tz)
                    : ChartSeries::normalizeBucketKey($raw);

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

    public function countScopedRows(TableQueryContext $context): int
    {
        return $this->resolveScopedCollection($context, applyTab: true)->count();
    }

    /**
     * @return list<string>
     */
    public function probeDistinctValues(
        TableQueryContext $context,
        string $column,
        ?string $jsonPath = null,
        int $limit = 7,
    ): array {
        $dotCol = str_replace('->', '.', $jsonPath ?? $column);
        $segments = SearchQueryApplier::splitDotSegments($dotCol);
        $seen = [];

        foreach ($this->resolveScopedCollection($context, applyTab: true) as $row) {
            $raw = ScalarNormalizer::enumValue(SearchQueryApplier::readDotValue($row, $dotCol, $segments));

            if ($raw === null || $raw === '') {
                continue;
            }

            $val = strtoupper(trim((string) $raw));

            if ($val === '' || isset($seen[$val])) {
                continue;
            }

            $seen[$val] = true;

            if (count($seen) >= $limit) {
                break;
            }
        }

        $values = array_keys($seen);
        sort($values, SORT_STRING);

        return $values;
    }

    /**
     * @return array<string, mixed>
     */
    public function resolveChartWithRollup(
        TableQueryContext $context,
        ChartSeries $series,
        bool $includeOther,
        string $sortDirection = 'desc',
        string $otherLabel = 'Other',
    ): array {
        $groupCol = $series->getGroupColumn();

        if ($groupCol === null || $groupCol === '') {
            return [
                'key' => $series->getKey(),
                'label' => $series->getLabel(),
                'type' => $series->getType()->value,
                'labels' => [],
                'values' => [],
                'tones' => [],
                'points' => [],
                'meta' => $series->buildMeta(),
            ];
        }

        $rows = $this->resolveScopedCollection($context, applyTab: true);
        $tz = $context->state->timezone !== '' ? $context->state->timezone : 'UTC';
        $defaultMax = (new ChartDataResolver)->resolveMaxBuckets();

        $dotCol = str_replace('->', '.', $groupCol);
        $dotSegments = SearchQueryApplier::splitDotSegments($dotCol);
        $dateBucket = $series->getDateBucket();
        $buckets = [];

        foreach ($rows as $row) {
            $raw = SearchQueryApplier::readDotValue($row, $dotCol, $dotSegments);
            $bucketKey = $dateBucket !== null
                ? $this->formatDateBucketKey(ScalarNormalizer::enumValue($raw), $dateBucket, $tz)
                : ChartSeries::normalizeBucketKey($raw);

            $buckets[$bucketKey][] = $row;
        }

        $agg = $series->getAggregate();
        $aggCol = $series->getAggregateColumn() !== null
            ? str_replace('->', '.', $series->getAggregateColumn())
            : null;

        $items = [];

        foreach ($buckets as $key => $bucketRows) {
            $value = SqlSummaryCompiler::normalizeChartNumber($this->aggregateCollection(collect($bucketRows), $agg, $aggCol) ?? 0);
            $presentation = $series->resolveBucketPresentation($key === '' ? null : $key);
            $items[] = [
                'key' => (string) $key,
                'label' => $presentation['label'],
                'value' => $value,
                'tone' => $presentation['tone'],
            ];
        }

        $isAsc = strtolower($sortDirection) === 'asc';

        if ($dateBucket !== null) {
            usort($items, static fn (array $a, array $b): int => $a['key'] <=> $b['key']);
        } else {
            usort($items, static function (array $a, array $b) use ($isAsc): int {
                $cmp = $isAsc ? ($a['value'] <=> $b['value']) : ($b['value'] <=> $a['value']);

                return $cmp !== 0 ? $cmp : ($a['key'] <=> $b['key']);
            });
        }

        $limit = $series->getMaxBuckets() ?? $defaultMax;
        $truncated = count($items) > $limit;
        $items = array_slice($items, 0, $limit);

        $effectiveIncludeOther = $truncated
            && $includeOther
            && $dateBucket === null
            && in_array($agg, [Aggregate::Sum, Aggregate::Count], true);

        if ($effectiveIncludeOther) {
            $totalValue = SqlSummaryCompiler::normalizeChartNumber($this->aggregateCollection($rows, $agg, $aggCol) ?? 0);
            $topSum = array_sum(array_column($items, 'value'));
            $remainder = $totalValue - $topSum;

            if ($remainder < 0 && $totalValue >= 0 && $topSum >= 0) {
                $remainder = 0;
            } elseif (is_float($remainder)) {
                $remainder = round($remainder, 6);
            }

            $items[] = [
                'key' => '__tabula_other__',
                'label' => $otherLabel,
                'value' => SqlSummaryCompiler::normalizeChartNumber($remainder),
                'tone' => 'muted',
            ];
        }

        $meta = $series->buildMeta();
        $meta['truncated'] = $truncated;

        if ($truncated && ! $effectiveIncludeOther) {
            $meta['truncated_notice'] = trans('tabula::tabula.ai.chart_truncated_notice', ['count' => $limit]);
        }

        return [
            'key' => $series->getKey(),
            'label' => $series->getLabel(),
            'type' => $series->getType()->value,
            'labels' => array_column($items, 'label'),
            'values' => array_column($items, 'value'),
            'tones' => array_column($items, 'tone'),
            'points' => $items,
            'meta' => $meta,
        ];
    }

    /**
     * @param  Column<mixed>|null  $seriesColumnDef
     * @param  class-string<\UnitEnum>|null  $seriesEnumClass
     * @return array{
     *     multi_series: list<array<string, mixed>>,
     *     truncated: bool,
     *     bucket_count: int,
     * }
     */
    public function resolveChartMultiSeries(
        TableQueryContext $context,
        ChartSeries $series,
        string $seriesColumn,
        ?string $seriesJsonPath = null,
        int $maxSeries = 6,
        string $sortDirection = 'desc',
        bool $seriesIsCurrency = false,
        ?Column $seriesColumnDef = null,
        ?bool $inCents = null,
        ?string $seriesEnumClass = null,
    ): array {
        $groupCol = $series->getGroupColumn();

        if ($groupCol === null || $groupCol === '') {
            return [
                'multi_series' => [],
                'truncated' => false,
                'bucket_count' => 0,
            ];
        }

        $rows = $this->resolveScopedCollection($context, applyTab: true);
        $tz = $context->state->timezone !== '' ? $context->state->timezone : 'UTC';
        $maxSeries = max(1, min(6, $maxSeries));
        $maxBuckets = $series->getMaxBuckets() ?? (new ChartDataResolver)->resolveMaxBuckets();

        $seriesDotCol = str_replace('->', '.', $seriesJsonPath ?? $seriesColumn);
        $seriesSegments = SearchQueryApplier::splitDotSegments($seriesDotCol);

        $groupDotCol = str_replace('->', '.', $groupCol);
        $groupSegments = SearchQueryApplier::splitDotSegments($groupDotCol);
        $dateBucket = $series->getDateBucket();

        $agg = $series->getAggregate();
        $aggCol = $series->getAggregateColumn() !== null
            ? str_replace('->', '.', $series->getAggregateColumn())
            : null;

        $bySeries = [];
        $parsedRows = [];

        foreach ($rows as $row) {
            $rawS = SearchQueryApplier::readDotValue($row, $seriesDotCol, $seriesSegments);
            $sKey = ChartSeries::normalizeBucketKey($rawS);

            if ($sKey === '') {
                continue;
            }

            $rawG = SearchQueryApplier::readDotValue($row, $groupDotCol, $groupSegments);
            $bKey = $dateBucket !== null
                ? $this->formatDateBucketKey(ScalarNormalizer::enumValue($rawG), $dateBucket, $tz)
                : ChartSeries::normalizeBucketKey($rawG);

            $bySeries[$sKey][] = $row;
            $parsedRows[] = [$bKey, $sKey, $row];
        }

        if ($bySeries === []) {
            return [
                'multi_series' => [],
                'truncated' => false,
                'bucket_count' => 0,
            ];
        }

        $seriesMagnitudes = [];

        foreach ($bySeries as $sKey => $sRows) {
            $seriesMagnitudes[] = [
                'key' => (string) $sKey,
                'mag' => abs((float) ($this->aggregateCollection(collect($sRows), $agg, $aggCol) ?? 0)),
            ];
        }

        usort($seriesMagnitudes, static function (array $a, array $b): int {
            $cmp = $b['mag'] <=> $a['mag'];

            return $cmp !== 0 ? $cmp : ($a['key'] <=> $b['key']);
        });

        $topSeriesKeys = array_slice(array_column($seriesMagnitudes, 'key'), 0, $maxSeries);
        $topSeriesLookup = array_flip($topSeriesKeys);
        $effectiveMaxBuckets = min($maxBuckets, max(1, intdiv(150, count($topSeriesKeys))));

        $bucketAllRows = [];
        $cellRows = [];

        foreach ($parsedRows as [$bKey, $sKey, $row]) {
            if (! isset($topSeriesLookup[$sKey])) {
                continue;
            }

            $bucketAllRows[$bKey][] = $row;
            $cellRows[$sKey][$bKey][] = $row;
        }

        $bucketStats = [];

        foreach ($bucketAllRows as $bKey => $bRows) {
            $bucketStats[] = [
                'key' => (string) $bKey,
                'value' => SqlSummaryCompiler::normalizeChartNumber($this->aggregateCollection(collect($bRows), $agg, $aggCol) ?? 0),
            ];
        }

        $isAsc = strtolower($sortDirection) === 'asc';

        if ($dateBucket !== null) {
            usort($bucketStats, static fn (array $a, array $b): int => $a['key'] <=> $b['key']);
        } else {
            usort($bucketStats, static function (array $a, array $b) use ($isAsc): int {
                $cmp = $isAsc ? ($a['value'] <=> $b['value']) : ($b['value'] <=> $a['value']);

                return $cmp !== 0 ? $cmp : ($a['key'] <=> $b['key']);
            });
        }

        $truncated = count($bucketStats) > $effectiveMaxBuckets;
        $bucketStats = array_slice($bucketStats, 0, $effectiveMaxBuckets);
        $orderedBucketKeys = array_column($bucketStats, 'key');

        $bucketPresentations = [];

        foreach ($orderedBucketKeys as $bKey) {
            $bucketPresentations[$bKey] = $series->resolveBucketPresentation($bKey === '' ? null : $bKey);
        }

        $multiSeries = [];

        foreach ($topSeriesKeys as $sKey) {
            $normalizedSeriesKey = $seriesIsCurrency ? strtoupper($sKey) : $sKey;
            $seriesLabel = $this->resolveCollectionSeriesLabel($sKey, $seriesIsCurrency, $seriesColumnDef, $seriesEnumClass);

            $labels = [];
            $values = [];
            $tones = [];
            $points = [];

            foreach ($orderedBucketKeys as $bKey) {
                $presentation = $bucketPresentations[$bKey];
                $cellCollection = isset($cellRows[$sKey][$bKey]) ? collect($cellRows[$sKey][$bKey]) : null;
                $val = $cellCollection !== null
                    ? SqlSummaryCompiler::normalizeChartNumber($this->aggregateCollection($cellCollection, $agg, $aggCol) ?? 0)
                    : 0;

                $labels[] = $presentation['label'];
                $values[] = $val;
                $tones[] = $presentation['tone'];
                $points[] = [
                    'key' => $bKey,
                    'label' => $presentation['label'],
                    'value' => $val,
                    'tone' => $presentation['tone'],
                ];
            }

            $meta = [
                'aggregate' => $agg->value,
                'aggregate_column' => $series->getAggregateColumn(),
                'group_by' => $groupCol,
                'bucket' => $dateBucket?->value,
                'series_column' => $seriesColumn,
                'series_key' => $normalizedSeriesKey,
                'composed_by_ai' => true,
                'truncated' => $truncated,
            ];

            if ($seriesIsCurrency) {
                $meta['format'] = 'money';
                $meta['currency'] = $normalizedSeriesKey;
                $meta['exponent'] = Iso4217::exponent($normalizedSeriesKey);

                if ($inCents !== null) {
                    $meta['in_cents'] = $inCents;
                }
            } elseif ($series->getMoneyCurrency() !== null) {
                $currencyCode = $series->getMoneyCurrency();
                $meta['format'] = 'money';
                $meta['currency'] = $currencyCode;
                $meta['exponent'] = Iso4217::exponent($currencyCode);

                if ($inCents !== null) {
                    $meta['in_cents'] = $inCents;
                }
            }

            $multiSeries[] = [
                'key' => $series->getKey().'__'.$normalizedSeriesKey,
                'label' => $seriesLabel,
                'type' => $series->getType()->value,
                'labels' => $labels,
                'values' => $values,
                'tones' => $tones,
                'points' => $points,
                'meta' => $meta,
            ];
        }

        return [
            'multi_series' => $multiSeries,
            'truncated' => $truncated,
            'bucket_count' => count($orderedBucketKeys),
        ];
    }

    /**
     * @param  Column<mixed>|null  $seriesColumnDef
     * @param  class-string<\UnitEnum>|null  $seriesEnumClass
     */
    private function resolveCollectionSeriesLabel(
        string $sKey,
        bool $seriesIsCurrency,
        ?Column $seriesColumnDef,
        ?string $seriesEnumClass = null,
    ): string {
        if ($sKey === '') {
            return 'Unassigned';
        }

        if ($seriesIsCurrency) {
            return strtoupper($sKey);
        }

        $component = $seriesColumnDef?->getComponent();
        $enumClass = ($component instanceof EnumCell ? $component->getEnumClass() : null) ?? $seriesEnumClass;

        if ($enumClass !== null && enum_exists($enumClass)) {
            foreach ($enumClass::cases() as $case) {
                if (ScalarNormalizer::toString($case) === $sKey) {
                    return method_exists($case, 'label')
                        ? (string) $case->label()
                        : Str::headline($case->name);
                }
            }
        }

        $headline = Str::headline($sKey);

        return $headline !== '' ? $headline : $sKey;
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public function distinctOptions(object $context, string $column, string $search, int $limit): array
    {
        $queryContext = $this->assertQueryContext($context);
        $dotCol = str_replace('->', '.', $column);
        $dotSegments = SearchQueryApplier::splitDotSegments($dotCol);
        $needle = mb_strtolower(trim($search), 'UTF-8');

        $seen = [];

        foreach ($this->resolveScopedCollection($queryContext, applyTab: true) as $row) {
            $raw = ScalarNormalizer::enumValue(SearchQueryApplier::readDotValue($row, $dotCol, $dotSegments));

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
        $request = $context->request;
        $memo = $this->requestMemo[$request] ?? [];

        if (isset($memo['__raw__'])) {
            /** @var Collection<int, TRow> $cached */
            $cached = $memo['__raw__'];

            return $cached;
        }

        $raw = $this->items instanceof Closure
            ? ($this->items)($context)
            : $this->items;

        if ($raw instanceof Collection) {
            /** @var Collection<int, TRow> $values */
            $values = $raw->values();
        } else {
            $items = [];

            foreach ($raw as $entry) {
                $items[] = $entry;
            }

            /** @var Collection<int, TRow> $values */
            $values = new Collection($items);
        }

        $memo = $this->requestMemo[$request] ?? [];
        $memo['__raw__'] = $values;
        $this->requestMemo[$request] = $memo;

        return $values;
    }

    /**
     * @return Collection<int, TRow>
     */
    protected function resolveScopedCollection(TableQueryContext $context, bool $applyTab = true): Collection
    {
        $effectiveApplyTab = $applyTab && $context->state->tab !== null && $context->state->tab !== '';
        $applyTabFlag = $effectiveApplyTab ? '1' : '0';

        $fingerprintPayload = [
            $context->endpoint,
            $context->state->search,
            self::normalizeFingerprintValue($context->state->filters),
            $context->state->filterPresets,
            $effectiveApplyTab ? $context->state->tab : null,
            $context->state->now,
            $context->state->timezone,
            array_map(static fn (Column $c): string => $c->getKey(), $context->visibleColumns),
            array_map(static fn (Filter $f): string => $f->getKey(), $context->visibleFilters),
        ];
        $fingerprint = hash('sha256', (string) json_encode($fingerprintPayload, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR));
        $memoKey = "scoped:{$applyTabFlag}:{$fingerprint}";

        $request = $context->request;
        $memo = $this->requestMemo[$request] ?? [];

        if (isset($memo[$memoKey])) {
            /** @var Collection<int, TRow> $cached */
            $cached = $memo[$memoKey];

            return $cached;
        }

        $collection = $this->resolveRawCollection($context);
        $builder = TableBuilder::resolve($context->table, $context->config, $context->request);

        $activeTabMatcher = null;

        if ($effectiveApplyTab) {
            foreach ($builder->tabs() as $tab) {
                if ($tab->getKey() === $context->state->tab && $tab->isAuthorized($context->request)) {
                    $activeTabMatcher = $this->compileTabMatcher($tab, $context);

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
        $searchMatcher = null;

        if ($searchConfig !== null && $searchTerm !== '' && mb_strlen($searchTerm, 'UTF-8') >= $searchConfig->getMinLength()) {
            $hiddenColumnKeys = TableQueryEngine::resolveHiddenSearchColumnKeys($builder, $context->config, $context->request, $context->endpoint);
            $searchMatcher = (new SearchQueryApplier)->compileRowMatcher(
                $searchConfig,
                $searchTerm,
                $context->visibleColumns,
                $context,
                $hiddenColumnKeys,
            );
        }

        $filterMatchers = [];

        foreach ($context->visibleFilters as $filter) {
            $key = $filter->getKey();

            if (! array_key_exists($key, $context->state->filters)) {
                continue;
            }

            $val = $context->state->filters[$key];

            if ($val === null || $val === '' || $val === []) {
                continue;
            }

            $compiled = $this->compileFilterMatcher($filter, $val, $context);

            if ($compiled !== null) {
                $filterMatchers[] = $compiled;
            }
        }

        if ($activeTabMatcher === null && $activePresets === [] && $searchMatcher === null && $filterMatchers === []) {
            $result = $collection;
        } else {
            $matched = [];

            foreach ($collection as $row) {
                if ($activeTabMatcher !== null && ! $activeTabMatcher($row)) {
                    continue;
                }

                foreach ($activePresets as $preset) {
                    if (! $preset->matchesRow($row, $context)) {
                        continue 2;
                    }
                }

                if ($searchMatcher !== null && ! $searchMatcher($row)) {
                    continue;
                }

                foreach ($filterMatchers as $filterMatcher) {
                    if (! $filterMatcher($row)) {
                        continue 2;
                    }
                }

                $matched[] = $row;
            }

            /** @var Collection<int, TRow> $result */
            $result = new Collection($matched);
        }

        $memo = $this->requestMemo[$request] ?? [];
        $memo[$memoKey] = $result;
        $this->requestMemo[$request] = $memo;

        return $result;
    }

    /**
     * Sort rows via Schwartzian transform (O(N) key extraction before O(N log N) comparator).
     *
     * @param  Collection<int, TRow>  $rows
     * @return Collection<int, TRow>
     */
    protected function applySorting(Collection $rows, TableQueryContext $context): Collection
    {
        $activeGroup = TableQueryEngine::resolveActiveGroup($context);
        $sorts = $context->state->sort;

        if (($activeGroup === null && $sorts === []) || $rows->count() <= 1) {
            return $rows;
        }

        $sortableByKey = [];

        foreach ($context->visibleColumns as $col) {
            if ($col->isSortable()) {
                $sortableByKey[$col->getKey()] = $col;
            }
        }

        $tz = $context->state->timezone !== '' ? $context->state->timezone : 'UTC';
        $specs = [];

        if ($activeGroup !== null) {
            $groupDot = str_replace('->', '.', $activeGroup->getColumn());
            $specs[] = [
                'dot' => $groupDot,
                'segments' => SearchQueryApplier::splitDotSegments($groupDot),
                'isDesc' => $activeGroup->getDirection() === 'desc',
                'nullsFirst' => false,
                'dateBucket' => $activeGroup->getDateBucket(),
            ];
        }

        foreach ($sorts as $clause) {
            $column = $sortableByKey[$clause->column] ?? null;

            if ($column === null) {
                continue;
            }

            $attr = $column->hasJsonPath()
                ? str_replace('->', '.', (string) $column->getJsonPath())
                : $column->getAttribute();

            $specs[] = [
                'dot' => $attr,
                'segments' => SearchQueryApplier::splitDotSegments($attr),
                'isDesc' => $clause->direction === 'desc',
                'nullsFirst' => ($column->getNullsPosition() ?? NullsPosition::Last) === NullsPosition::First,
                'dateBucket' => null,
            ];
        }

        $rowKeyAttr = $this->keyColumn !== '' ? $this->keyColumn : $context->config->getRowKey();
        $rowKeySegments = SearchQueryApplier::splitDotSegments($rowKeyAttr);
        $specCount = count($specs);

        $decorated = [];

        foreach ($rows as $row) {
            $tuple = [];

            foreach ($specs as $spec) {
                $val = ScalarNormalizer::enumValue(SearchQueryApplier::readDotValue($row, $spec['dot'], $spec['segments']));

                if ($spec['dateBucket'] !== null) {
                    $val = $this->formatDateBucketKey($val, $spec['dateBucket'], $tz);
                }

                if ($val === '') {
                    $val = null;
                } elseif ($val instanceof DateTimeInterface) {
                    $val = $val->getTimestamp();
                }

                $tuple[] = $val;
            }

            $rowKeyVal = ScalarNormalizer::enumValue(SearchQueryApplier::readDotValue($row, $rowKeyAttr, $rowKeySegments));

            if ($rowKeyVal === '') {
                $rowKeyVal = null;
            } elseif ($rowKeyVal instanceof DateTimeInterface) {
                $rowKeyVal = $rowKeyVal->getTimestamp();
            }

            $decorated[] = [$row, $tuple, $rowKeyVal];
        }

        $specMeta = array_map(
            static fn (array $spec): array => [$spec['isDesc'], $spec['nullsFirst']],
            $specs,
        );

        usort($decorated, static function (array $a, array $b) use ($specMeta, $specCount): int {
            $ta = $a[1];
            $tb = $b[1];

            for ($i = 0; $i < $specCount; $i++) {
                $ka = $ta[$i];
                $kb = $tb[$i];

                if ($ka === null && $kb === null) {
                    continue;
                }

                [$isDesc, $nullsFirst] = $specMeta[$i];

                if ($ka === null || $kb === null) {
                    if ($nullsFirst) {
                        return $ka === null ? -1 : 1;
                    }

                    return $ka === null ? 1 : -1;
                }

                $cmp = (is_numeric($ka) && is_numeric($kb))
                    ? ((float) $ka <=> (float) $kb)
                    : strnatcasecmp((string) $ka, (string) $kb);

                if ($cmp !== 0) {
                    return $isDesc ? -$cmp : $cmp;
                }
            }

            $ra = $a[2];
            $rb = $b[2];

            if ($ra === null && $rb === null) {
                return 0;
            }

            if ($ra === null || $rb === null) {
                return $ra === null ? 1 : -1;
            }

            return (is_numeric($ra) && is_numeric($rb))
                ? ((float) $ra <=> (float) $rb)
                : strnatcasecmp((string) $ra, (string) $rb);
        });

        return new Collection(array_column($decorated, 0));
    }

    /**
     * Compile a TableTab into a reusable per-row matcher, returning null for unconstrained tabs.
     *
     * @return Closure(mixed): bool|null
     */
    private function compileTabMatcher(TableTab $tab, TableQueryContext $context): ?Closure
    {
        if ($tab->hasMatchesValue() && $tab->getMatchColumn() !== null) {
            $dotCol = str_replace('->', '.', $tab->getMatchColumn());
            $segments = SearchQueryApplier::splitDotSegments($dotCol);
            $expected = $tab->getMatchValue();

            return static function (mixed $row) use ($dotCol, $segments, $expected): bool {
                return ScalarNormalizer::enumValue(SearchQueryApplier::readDotValue($row, $dotCol, $segments)) === $expected;
            };
        }

        $cb = $tab->getQueryCallback();

        if ($cb !== null) {
            $params = (new ReflectionFunction($cb))->getParameters();

            if ($params !== [] && ! ($params[0]->getType() instanceof ReflectionNamedType && str_contains($params[0]->getType()->getName(), 'Builder'))) {
                if (count($params) >= 2) {
                    return static fn (mixed $row): bool => (bool) $cb($row, $context);
                }

                return static fn (mixed $row): bool => (bool) $cb($row);
            }
        }

        return null;
    }

    /**
     * Compile an active filter into a reusable per-row matcher.
     *
     * @param  Filter<mixed>  $filter
     * @return Closure(mixed): bool|null
     */
    private function compileFilterMatcher(Filter $filter, mixed $value, TableQueryContext $context): ?Closure
    {
        if ($filter instanceof QueryBuilderFilter) {
            return static fn (mixed $row): bool => $filter->matchesRow($row, $value, $context);
        }

        $dotCol = $filter->hasJsonPath()
            ? str_replace('->', '.', (string) $filter->getJsonPath())
            : $filter->getColumn();
        $segments = SearchQueryApplier::splitDotSegments($dotCol);

        if ($filter instanceof SelectFilter) {
            if ($filter->isMultiple()) {
                if (! is_array($value)) {
                    return static fn (mixed $row): bool => true;
                }

                $expectedLookup = array_flip(array_map('strval', $value));

                return static function (mixed $row) use ($dotCol, $segments, $expectedLookup): bool {
                    $actual = ScalarNormalizer::enumValue(SearchQueryApplier::readDotValue($row, $dotCol, $segments));

                    return $actual !== null && isset($expectedLookup[(string) $actual]);
                };
            }

            $expected = (string) $value;

            return static function (mixed $row) use ($dotCol, $segments, $expected): bool {
                $actual = ScalarNormalizer::enumValue(SearchQueryApplier::readDotValue($row, $dotCol, $segments));

                return $actual !== null && (string) $actual === $expected;
            };
        }
        if ($filter instanceof BooleanFilter) {
            $expected = (bool) $value;

            return static function (mixed $row) use ($dotCol, $segments, $expected): bool {
                $actual = ScalarNormalizer::enumValue(SearchQueryApplier::readDotValue($row, $dotCol, $segments));

                return (bool) $actual === $expected;
            };
        }

        if ($filter instanceof NumberRangeFilter && is_array($value)) {
            $factor = (float) $filter->getMultiplier();
            $minBound = is_numeric($value['min'] ?? null) ? ((float) $value['min'] * $factor) : null;
            $maxBound = is_numeric($value['max'] ?? null) ? ((float) $value['max'] * $factor) : null;

            return static function (mixed $row) use ($dotCol, $segments, $minBound, $maxBound): bool {
                $actual = ScalarNormalizer::enumValue(SearchQueryApplier::readDotValue($row, $dotCol, $segments));

                if (! is_numeric($actual)) {
                    return false;
                }

                $actualNum = (float) $actual;

                if ($minBound !== null && $actualNum < $minBound) {
                    return false;
                }

                if ($maxBound !== null && $actualNum > $maxBound) {
                    return false;
                }

                return true;
            };
        }

        if ($filter instanceof DateRangeFilter && is_array($value)) {
            $tz = $context->state->timezone !== '' ? $context->state->timezone : 'UTC';
            $presetRaw = $value['preset'] ?? null;

            if (is_string($presetRaw) && $presetRaw !== '') {
                $preset = DatePreset::tryFrom($presetRaw);

                if ($preset === null) {
                    return static function (mixed $row) use ($dotCol, $segments): bool {
                        $actual = ScalarNormalizer::enumValue(SearchQueryApplier::readDotValue($row, $dotCol, $segments));

                        return $actual !== null && $actual !== '';
                    };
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

            $startTs = $startLocal?->utc()->getTimestamp();
            $endTs = $endLocal?->utc()->getTimestamp();
            $utcTz = new DateTimeZone('UTC');

            return static function (mixed $row) use ($dotCol, $segments, $startTs, $endTs, $utcTz): bool {
                $actual = ScalarNormalizer::enumValue(SearchQueryApplier::readDotValue($row, $dotCol, $segments));

                if ($actual === null || $actual === '') {
                    return false;
                }

                $actualTs = SearchQueryApplier::parseUtcTimestamp($actual, $utcTz);

                if ($startTs !== null && $actualTs < $startTs) {
                    return false;
                }

                if ($endTs !== null && $actualTs > $endTs) {
                    return false;
                }

                return true;
            };
        }

        return null;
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
        $segments = $dotCol !== null ? SearchQueryApplier::splitDotSegments($dotCol) : [];

        foreach ($rows as $row) {
            $val = $dotCol !== null ? SearchQueryApplier::readDotValue($row, $dotCol, $segments) : null;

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

    private static function normalizeFingerprintValue(mixed $value): mixed
    {
        $value = ScalarNormalizer::enumValue($value);

        if ($value instanceof DateTimeInterface) {
            return $value->format(DateTimeInterface::ATOM);
        }

        if (is_array($value)) {
            $normalized = [];

            foreach ($value as $k => $v) {
                $normalized[$k] = self::normalizeFingerprintValue($v);
            }

            if (! array_is_list($normalized)) {
                ksort($normalized);
            }

            return $normalized;
        }

        return $value;
    }

    private function formatDateBucketKey(mixed $raw, DateBucket $bucket, string $tz): string
    {
        if ($raw === null || $raw === '') {
            return '';
        }

        if ($tz === 'UTC' && is_string($raw) && preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[T ]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|\+00:00)?)?$/', $raw, $m) === 1) {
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
                $tzObj = new DateTimeZone($tz);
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
