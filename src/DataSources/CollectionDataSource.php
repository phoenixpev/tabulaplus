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
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tabula\Ai\DTO\AiColumnDistribution;
use Tabula\Ai\DTO\AiColumnProfileSpec;
use Tabula\Ai\DTO\AiDistributionProfile;
use Tabula\Charts\ChartDataResolver;
use Tabula\Charts\ChartSeries;
use Tabula\Columns\Column;
use Tabula\Columns\FormulaColumn;
use Tabula\Components\Cells\EnumCell;
use Tabula\Components\Cells\MoneyCell;
use Tabula\Contracts\DataSource;
use Tabula\Contracts\DataSourceCapabilities;
use Tabula\Contracts\DataSourceResult;
use Tabula\Contracts\SupportsOutlierProfiling;
use Tabula\Enums\Aggregate;
use Tabula\Enums\DateBucket;
use Tabula\Enums\DatePreset;
use Tabula\Enums\FxFallbackBehavior;
use Tabula\Enums\NullsPosition;
use Tabula\Enums\PaginationMode;
use Tabula\Enums\SummaryScope;
use Tabula\Filters\BooleanFilter;
use Tabula\Filters\CallbackFilter;
use Tabula\Filters\DateRangeFilter;
use Tabula\Filters\Filter;
use Tabula\Filters\NumberRangeFilter;
use Tabula\Filters\QueryBuilderFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Fx\FxExecutionContext;
use Tabula\Fx\FxRateKey;
use Tabula\Grouping\GroupSummaryResolver;
use Tabula\Grouping\RowGroup;
use Tabula\Portals\PartnerPortalContext;
use Tabula\Portals\PartnerPortalScopeEnforcer;
use Tabula\Query\SqlOutlierProfileCompiler;
use Tabula\Query\SqlSummaryCompiler;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Search\SearchQueryApplier;
use Tabula\Support\ContainerConfig;
use Tabula\Support\Iso4217;
use Tabula\Support\ScalarNormalizer;
use Tabula\TableBuilder;
use Tabula\Tabs\TableTab;
use Tabula\Tree\TreeCollectionResolver;
use Tabula\Views\Modes\TreeGridView;
use Throwable;
use WeakMap;

/**
 * In-memory DataSource wrapping an Illuminate Collection, array, or lazy Closure(): iterable.
 *
 * @template TRow of mixed = array<string, mixed>
 *
 * @implements DataSource<TRow>
 */
class CollectionDataSource implements DataSource, SupportsOutlierProfiling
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
        $activeMode = TableQueryEngine::resolveActiveViewMode($queryContext);

        if ($activeMode instanceof TreeGridView) {
            $collections = $this->resolveTreeCollections($queryContext);
            $rowKey = $this->keyColumn !== '' ? $this->keyColumn : $queryContext->config->getRowKey();

            /** @var DataSourceResult<TRow> $treeResult */
            $treeResult = (new TreeCollectionResolver)->execute(
                tabScopedRows: $collections['tabScoped'],
                filteredRows: $collections['filtered'],
                view: $activeMode,
                context: $queryContext,
                rowKey: $rowKey,
                sortUsing: fn (Collection $rows, TableQueryContext $ctx): Collection => $this->applySorting($rows, $ctx),
            );

            return $treeResult;
        }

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
    public function summarize(object $context, array $summaries, ?FxExecutionContext $fxContext = null): array
    {
        $queryContext = $this->assertQueryContext($context);

        if ($summaries === []) {
            return [];
        }

        $rows = $this->resolveScopedCollection($queryContext, applyTab: true);
        $columnsByKey = [];

        foreach ($queryContext->visibleColumns as $col) {
            if ($col instanceof FormulaColumn) {
                $col->activateRequest($queryContext->request);
            }

            $columnsByKey[$col->getKey()] = $col;
        }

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

            $colObj = $columnsByKey[$column] ?? null;

            if ($agg !== Aggregate::Count && $fxContext !== null && $fxContext->active && $colObj !== null && $colObj->getComponent() instanceof MoneyCell) {
                $fxRes = $this->summarizeCollectionColumnsWithFx($rows, [$colObj], $queryContext, $fxContext, $agg->value);
                $results[(string) $summaryKey] = $fxRes[$colObj->getKey()] ?? null;

                continue;
            }

            if ($colObj instanceof FormulaColumn && $agg !== Aggregate::Count) {
                $results[(string) $summaryKey] = $this->aggregateFormulaCollection($rows, $agg, $colObj);

                continue;
            }

            $results[(string) $summaryKey] = $this->aggregateCollection($rows, $agg, $column === '*' ? null : $column);
        }

        return $results;
    }

    /**
     * Compute FX-normalized aggregates for MoneyCell columns over an in-memory collection slice.
     *
     * @param  Collection<int, TRow>  $rows
     * @param  list<Column<mixed>>  $columns
     * @return array<string, int|float|array<string, int|float>|null>
     */
    public function summarizeCollectionColumnsWithFx(
        Collection $rows,
        array $columns,
        TableQueryContext $context,
        FxExecutionContext $fxContext,
        string $aggregate = 'sum',
    ): array {
        $agg = Aggregate::tryFrom(strtolower($aggregate) === 'average' ? 'avg' : strtolower($aggregate)) ?? Aggregate::Sum;
        $results = [];
        $reporting = (string) $fxContext->reportingCurrency;

        foreach ($columns as $col) {
            $component = $col->getComponent();
            $fxMeta = SqlSummaryCompiler::resolveMoneyColumnMeta($col, $fxContext);

            if ($fxMeta === null || ! $component instanceof MoneyCell) {
                continue;
            }

            $currCol = $fxMeta['currency_column'];
            $fixedCurr = $fxMeta['fixed_currency'];
            $inCents = $fxMeta['in_cents'];
            $decimals = $fxMeta['decimals'];
            $currDot = $currCol !== null ? str_replace('->', '.', $currCol) : null;
            $currSegs = $currDot !== null ? SearchQueryApplier::splitDotSegments($currDot) : [];
            $dateDot = ($fxContext->dateColumn !== null && trim($fxContext->dateColumn) !== '') ? str_replace('->', '.', $fxContext->dateColumn) : null;
            $dateSegs = $dateDot !== null ? SearchQueryApplier::splitDotSegments($dateDot) : [];

            $converted = [];
            $nativeBuckets = [];

            foreach ($rows as $row) {
                $rawAmount = $col->extractValue($row);

                if ($rawAmount === null || ! is_numeric($rawAmount)) {
                    continue;
                }

                $rawCurr = $currDot !== null
                    ? ScalarNormalizer::toNullableString(ScalarNormalizer::enumValue(self::readFilterDotValue($row, $currDot, $currSegs, str_contains((string) $currCol, '->'))))
                    : $fixedCurr;
                $normCurr = $rawCurr !== null ? FxRateKey::normalizeCurrency($rawCurr) : '';
                $dateStr = null;

                if ($dateDot !== null) {
                    $rawDate = ScalarNormalizer::enumValue(self::readFilterDotValue($row, $dateDot, $dateSegs, str_contains((string) $fxContext->dateColumn, '->')));
                    $dateStr = $rawDate !== null ? substr((string) $rawDate, 0, 10) : null;
                }

                $quote = $normCurr !== '' ? $fxContext->quoteForDate($normCurr, $dateStr) : null;

                if ($quote === null) {
                    if ($fxContext->fallbackBehavior === FxFallbackBehavior::KeepNative) {
                        $bucketKey = $normCurr !== '' ? $normCurr : 'UNKNOWN';
                        $nativeBuckets[$bucketKey][] = (float) $rawAmount;
                    }

                    continue;
                }

                $dec = $fxContext->converter->convertDecimal(
                    is_int($rawAmount) ? $rawAmount : (string) $rawAmount,
                    $normCurr,
                    $reporting,
                    $quote->rate,
                    $inCents,
                    $decimals,
                );

                if ($dec !== null) {
                    $num = (float) $dec;
                    $converted[] = $num;
                    $nativeBuckets[$reporting][] = $num;
                }
            }

            if ($fxContext->fallbackBehavior === FxFallbackBehavior::KeepNative && $fxContext->hasMissingRates()) {
                $map = [];

                foreach ($nativeBuckets as $curr => $vals) {
                    $rawAgg = $this->finalizeAggregateNumbers($vals, $agg);

                    if ($rawAgg !== null) {
                        $map[$curr] = SqlSummaryCompiler::normalizeFxAggregate($rawAgg, $inCents, $decimals, $agg->sqlFunction(), $curr) ?? $rawAgg;
                    }
                }

                ksort($map);
                $results[$col->getKey()] = $map;

                continue;
            }

            $rawAgg = $this->finalizeAggregateNumbers($converted, $agg);
            $results[$col->getKey()] = SqlSummaryCompiler::normalizeFxAggregate($rawAgg, $inCents, $decimals, $agg->sqlFunction(), $reporting);
        }

        return $results;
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

        $rows = $this->resolveScopedCollection($queryContext, applyTab: true);
        $summaryColumns = array_values(array_filter(
            $summaries !== [] ? $summaries : $queryContext->visibleColumns,
            static fn (mixed $col): bool => $col instanceof Column && $col->hasSummarizers(),
        ));

        return $this->aggregateGroupsFromCollection($rows, $queryContext, $group, $summaryColumns, $fxContext);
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
        $rows = $this->resolveScopedCollection($context, applyTab: true);

        return $this->groupCollectionColumnsMulti($rows, $context, $groups, $summaryColumns, $fxContext);
    }

    /**
     * Resolve single- or multi-level grouping over a pre-filtered collection slice.
     *
     * @param  Collection<int, TRow>  $rows
     * @param  list<RowGroup>  $groups
     * @param  list<Column<mixed>>  $summaryColumns
     * @return array{groups: list<array<string, mixed>>, truncated: bool}
     */
    public function groupCollectionColumnsMulti(
        Collection $rows,
        TableQueryContext $context,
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
            $single = $this->aggregateGroupsFromCollection($rows, $context, $groups[0], $summaryColumns, $fxContext);
            $truncated = count($single) > $maxGroups;

            return [
                'groups' => $truncated ? array_slice($single, 0, $maxGroups) : $single,
                'truncated' => $truncated,
            ];
        }

        $tz = $context->state->timezone !== '' ? $context->state->timezone : 'UTC';
        $leafRowsByPath = [];
        $leafKeysByPath = [];

        foreach ($rows as $row) {
            $pathKeys = [];

            foreach ($groups as $group) {
                $pathKeys[] = $this->extractCollectionGroupKey($row, $group, $tz);
            }

            $encoded = GroupSummaryResolver::encodePath($pathKeys);
            $leafKeysByPath[$encoded] ??= $pathKeys;
            $leafRowsByPath[$encoded][] = $row;
        }

        // Order leaf paths according to each level's declared direction.
        $paths = array_keys($leafKeysByPath);
        usort($paths, static function (string $pathA, string $pathB) use ($leafKeysByPath, $groups): int {
            $ka = $leafKeysByPath[$pathA];
            $kb = $leafKeysByPath[$pathB];

            foreach ($groups as $depth => $group) {
                $cmp = strnatcasecmp($ka[$depth] ?? '', $kb[$depth] ?? '');

                if ($cmp !== 0) {
                    return $group->getDirection() === 'desc' ? -$cmp : $cmp;
                }
            }

            return 0;
        });

        $truncated = count($paths) > $maxGroups;

        if ($truncated) {
            $paths = array_slice($paths, 0, $maxGroups);
        }

        $leaves = [];

        foreach ($paths as $encodedPath) {
            $groupCollection = new Collection($leafRowsByPath[$encodedPath]);
            $metrics = [];

            foreach ($summaryColumns as $col) {
                $colKey = $col->getKey();
                $fxMeta = SqlSummaryCompiler::resolveMoneyColumnMeta($col, $fxContext);
                $dotCol = $col->hasJsonPath() ? str_replace('->', '.', (string) $col->getJsonPath()) : str_replace('->', '.', $col->getAttribute());
                $segments = SearchQueryApplier::splitDotSegments($dotCol);

                foreach ($col->getSummarizers() as $pos => $summarizer) {
                    if (! in_array($summarizer->getScope(), [SummaryScope::Filtered, SummaryScope::Both], true)) {
                        continue;
                    }

                    $aggName = $summarizer->aggregateName();
                    $agg = Aggregate::tryFrom($aggName === 'average' ? 'avg' : $aggName);

                    if ($agg === null) {
                        continue;
                    }

                    $mKey = "{$colKey}:{$pos}";

                    if ($agg === Aggregate::Count) {
                        $metrics[$mKey] = [
                            'kind' => 'count',
                            'colKey' => $colKey,
                            'pos' => $pos,
                            'summarizer' => $summarizer,
                            'value' => $groupCollection->count(),
                            'fxMeta' => null,
                        ];

                        continue;
                    }

                    if ($fxMeta !== null && $fxContext !== null && $fxContext->active) {
                        $currCol = $fxMeta['currency_column'];
                        $currDot = $currCol !== null ? str_replace('->', '.', $currCol) : null;
                        $currSegs = $currDot !== null ? SearchQueryApplier::splitDotSegments($currDot) : [];
                        $dateDot = ($fxContext->dateColumn !== null && trim($fxContext->dateColumn) !== '') ? str_replace('->', '.', $fxContext->dateColumn) : null;
                        $dateSegs = $dateDot !== null ? SearchQueryApplier::splitDotSegments($dateDot) : [];
                        $reporting = (string) $fxContext->reportingCurrency;

                        if ($fxContext->fallbackBehavior === FxFallbackBehavior::KeepNative && $fxContext->hasMissingRates()) {
                            $buckets = [];

                            foreach ($groupCollection as $r) {
                                $rawVal = $col->extractValue($r);

                                if ($rawVal === null || ! is_numeric($rawVal)) {
                                    continue;
                                }

                                $rawCurr = $currDot !== null
                                    ? ScalarNormalizer::toNullableString(ScalarNormalizer::enumValue(self::readFilterDotValue($r, $currDot, $currSegs, str_contains((string) $currCol, '->'))))
                                    : $fxMeta['fixed_currency'];
                                $normCurr = $rawCurr !== null ? FxRateKey::normalizeCurrency($rawCurr) : '';
                                $dateStr = $dateDot !== null ? (($rd = ScalarNormalizer::enumValue(self::readFilterDotValue($r, $dateDot, $dateSegs, str_contains((string) $fxContext->dateColumn, '->')))) !== null ? substr((string) $rd, 0, 10) : null) : null;
                                $quote = $normCurr !== '' ? $fxContext->quoteForDate($normCurr, $dateStr) : null;

                                if ($quote !== null) {
                                    $targetCurr = $reporting;
                                    $v = (float) $fxContext->converter->convertDecimal((string) $rawVal, $normCurr, $reporting, $quote->rate, $fxMeta['in_cents'], $fxMeta['decimals']);
                                } else {
                                    $targetCurr = $normCurr !== '' ? $normCurr : 'UNKNOWN';
                                    $v = (float) $rawVal;
                                }

                                $buckets[$targetCurr] ??= ['sum' => 0.0, 'count' => 0, 'min' => null, 'max' => null];
                                $buckets[$targetCurr]['sum'] += $v;
                                $buckets[$targetCurr]['count']++;

                                if ($buckets[$targetCurr]['min'] === null || $v < $buckets[$targetCurr]['min']) {
                                    $buckets[$targetCurr]['min'] = $v;
                                }

                                if ($buckets[$targetCurr]['max'] === null || $v > $buckets[$targetCurr]['max']) {
                                    $buckets[$targetCurr]['max'] = $v;
                                }
                            }

                            $metrics[$mKey] = [
                                'kind' => 'currency_map',
                                'colKey' => $colKey,
                                'pos' => $pos,
                                'summarizer' => $summarizer,
                                'sqlFn' => $agg->sqlFunction(),
                                'buckets' => $buckets,
                                'fxMeta' => $fxMeta,
                            ];

                            continue;
                        }

                        $convertedVals = [];

                        foreach ($groupCollection as $r) {
                            $rawVal = $col->extractValue($r);

                            if ($rawVal === null || ! is_numeric($rawVal)) {
                                continue;
                            }

                            $rawCurr = $currDot !== null
                                ? ScalarNormalizer::toNullableString(ScalarNormalizer::enumValue(self::readFilterDotValue($r, $currDot, $currSegs, str_contains((string) $currCol, '->'))))
                                : $fxMeta['fixed_currency'];
                            $normCurr = $rawCurr !== null ? FxRateKey::normalizeCurrency($rawCurr) : '';
                            $dateStr = $dateDot !== null ? (($rd = ScalarNormalizer::enumValue(self::readFilterDotValue($r, $dateDot, $dateSegs, str_contains((string) $fxContext->dateColumn, '->')))) !== null ? substr((string) $rd, 0, 10) : null) : null;
                            $quote = $normCurr !== '' ? $fxContext->quoteForDate($normCurr, $dateStr) : null;

                            if ($quote === null) {
                                continue;
                            }

                            $dec = $fxContext->converter->convertDecimal((string) $rawVal, $normCurr, $reporting, $quote->rate, $fxMeta['in_cents'], $fxMeta['decimals']);

                            if ($dec !== null) {
                                $convertedVals[] = (float) $dec;
                            }
                        }

                        $metrics[$mKey] = match ($agg) {
                            Aggregate::Avg => [
                                'kind' => 'avg',
                                'colKey' => $colKey,
                                'pos' => $pos,
                                'summarizer' => $summarizer,
                                'sum' => $convertedVals !== [] ? array_sum($convertedVals) : null,
                                'count' => count($convertedVals),
                                'fxMeta' => $fxMeta,
                            ],
                            Aggregate::Min => [
                                'kind' => 'min',
                                'colKey' => $colKey,
                                'pos' => $pos,
                                'summarizer' => $summarizer,
                                'value' => $convertedVals !== [] ? min($convertedVals) : null,
                                'fxMeta' => $fxMeta,
                            ],
                            Aggregate::Max => [
                                'kind' => 'max',
                                'colKey' => $colKey,
                                'pos' => $pos,
                                'summarizer' => $summarizer,
                                'value' => $convertedVals !== [] ? max($convertedVals) : null,
                                'fxMeta' => $fxMeta,
                            ],
                            default => [
                                'kind' => 'sum',
                                'colKey' => $colKey,
                                'pos' => $pos,
                                'summarizer' => $summarizer,
                                'value' => $convertedVals !== [] ? array_sum($convertedVals) : null,
                                'fxMeta' => $fxMeta,
                            ],
                        };

                        continue;
                    }

                    $nums = [];

                    foreach ($groupCollection as $r) {
                        $v = SearchQueryApplier::readDotValue($r, $dotCol, $segments);

                        if (is_numeric($v)) {
                            $nums[] = (float) $v;
                        }
                    }

                    $metrics[$mKey] = match ($agg) {
                        Aggregate::Avg => [
                            'kind' => 'avg',
                            'colKey' => $colKey,
                            'pos' => $pos,
                            'summarizer' => $summarizer,
                            'sum' => $nums !== [] ? array_sum($nums) : null,
                            'count' => count($nums),
                            'fxMeta' => null,
                        ],
                        Aggregate::Min => [
                            'kind' => 'min',
                            'colKey' => $colKey,
                            'pos' => $pos,
                            'summarizer' => $summarizer,
                            'value' => $nums !== [] ? min($nums) : null,
                            'fxMeta' => null,
                        ],
                        Aggregate::Max => [
                            'kind' => 'max',
                            'colKey' => $colKey,
                            'pos' => $pos,
                            'summarizer' => $summarizer,
                            'value' => $nums !== [] ? max($nums) : null,
                            'fxMeta' => null,
                        ],
                        default => [
                            'kind' => 'sum',
                            'colKey' => $colKey,
                            'pos' => $pos,
                            'summarizer' => $summarizer,
                            'value' => $nums !== [] ? array_sum($nums) : null,
                            'fxMeta' => null,
                        ],
                    };
                }
            }

            $leaves[] = [
                'path_keys' => $leafKeysByPath[$encodedPath],
                'encoded_path' => $encodedPath,
                'count' => $groupCollection->count(),
                'metrics' => $metrics,
            ];
        }

        $tree = (new GroupSummaryResolver)->foldLeavesIntoTree(
            groups: $groups,
            leaves: $leaves,
            depth: 0,
            parentPathKeys: [],
            fxContext: $fxContext,
        );

        return [
            'groups' => $tree,
            'truncated' => $truncated,
        ];
    }

    private function extractCollectionGroupKey(mixed $row, RowGroup $group, string $tz): string
    {
        $dotPath = $group->getJsonPath() !== null
            ? str_replace('->', '.', (string) $group->getJsonPath())
            : $group->getColumn();
        $dotSegments = SearchQueryApplier::splitDotSegments($dotPath);
        $raw = ScalarNormalizer::enumValue(self::readFilterDotValue($row, $dotPath, $dotSegments, $group->getJsonPath() !== null));

        if ($group->getDateBucket() !== null) {
            return GroupSummaryResolver::formatRawDateBucketKey($raw, $group->getDateBucket(), $tz);
        }

        return $raw === null ? '' : (string) $raw;
    }

    /**
     * Resolve the scoped collection excluding a single filter key (used by period comparisons).
     *
     * @return Collection<int, TRow>
     */
    public function resolveScopedCollectionExcludingFilter(
        TableQueryContext $context,
        ?string $excludeFilterKey = null,
    ): Collection {
        return $this->resolveScopedCollection($context, applyTab: true, excludeFilterKey: $excludeFilterKey);
    }

    /**
     * Filter an already-scoped collection to explicit local/UTC period bounds.
     *
     * @param  Collection<int, TRow>  $rows
     * @return Collection<int, TRow>
     */
    public function filterCollectionByDateWindow(
        Collection $rows,
        string $dateColumn,
        CarbonImmutable $utcStart,
        CarbonImmutable $utcEnd,
        bool $useWhereDate = false,
        string $timezone = 'UTC',
        ?string $localStart = null,
        ?string $localEnd = null,
    ): Collection {
        $dotCol = str_replace('->', '.', $dateColumn);
        $hasJsonPath = str_contains($dateColumn, '->');
        $segments = SearchQueryApplier::splitDotSegments($dotCol);
        $startTs = $utcStart->setMicrosecond(0)->utc()->getTimestamp();
        $endTs = $utcEnd->setMicrosecond(0)->utc()->getTimestamp();
        $utcTz = new DateTimeZone('UTC');
        $localStartStr = $localStart ?? $utcStart->setTimezone($timezone)->toDateString();
        $localEndStr = $localEnd ?? $utcEnd->setTimezone($timezone)->toDateString();

        $matched = [];

        foreach ($rows as $row) {
            $actual = ScalarNormalizer::enumValue(self::readFilterDotValue($row, $dotCol, $segments, $hasJsonPath));

            if ($actual === null || $actual === '') {
                continue;
            }

            if ($useWhereDate) {
                $parsed = $this->parseCollectionDate($actual);

                if ($parsed === null) {
                    continue;
                }

                $localDate = $parsed->setTimezone($timezone)->toDateString();

                if ($localDate < $localStartStr || $localDate > $localEndStr) {
                    continue;
                }

                $matched[] = $row;

                continue;
            }

            $actualTs = SearchQueryApplier::parseUtcTimestamp($actual, $utcTz);

            if ($actualTs < $startTs || $actualTs > $endTs) {
                continue;
            }

            $matched[] = $row;
        }

        /** @var Collection<int, TRow> $result */
        $result = new Collection($matched);

        return $result;
    }

    /**
     * Compute group subtotals over an explicit pre-filtered collection slice.
     *
     * @param  Collection<int, TRow>  $rows
     * @param  list<Column<mixed>>  $summaryColumns
     * @return list<array<string, mixed>>
     */
    public function groupCollectionColumns(
        Collection $rows,
        TableQueryContext $context,
        RowGroup $group,
        array $summaryColumns,
        ?FxExecutionContext $fxContext = null,
    ): array {
        return $this->aggregateGroupsFromCollection($rows, $context, $group, $summaryColumns, $fxContext);
    }

    /**
     * Compute batched summary values (including optional groupByCurrency) over a pre-filtered collection slice.
     *
     * @param  Collection<int, TRow>  $rows
     * @param  list<Column<mixed>>  $summaryColumns
     * @return array<string, mixed>
     */
    public function summarizeCollectionColumns(
        Collection $rows,
        array $summaryColumns,
        TableQueryContext $context,
        ?FxExecutionContext $fxContext = null,
    ): array {
        foreach ($summaryColumns as $col) {
            if ($col instanceof FormulaColumn) {
                $col->activateRequest($context->request);
            }
        }

        $results = [];

        foreach ($summaryColumns as $col) {
            $colKey = $col->getKey();
            $component = $col->getComponent();
            $currencyCol = $component instanceof MoneyCell ? $component->getCurrencyColumn() : null;
            $fallbackCurr = $component instanceof MoneyCell ? $component->getCurrency() : 'USD';
            $dotAttr = $col->hasJsonPath()
                ? str_replace('->', '.', (string) $col->getJsonPath())
                : $col->getAttribute();
            $normalizedCurrencyCol = $currencyCol !== null ? str_replace('->', '.', $currencyCol) : null;
            $currencySegments = $normalizedCurrencyCol !== null ? SearchQueryApplier::splitDotSegments($normalizedCurrencyCol) : [];

            foreach ($col->getSummarizers() as $idx => $summarizer) {
                $aggName = $summarizer->aggregateName();
                $agg = Aggregate::tryFrom($aggName === 'average' ? 'avg' : $aggName);

                if ($agg === null) {
                    continue;
                }

                if ($agg !== Aggregate::Count && $fxContext !== null && $fxContext->active && $component instanceof MoneyCell) {
                    $fxRes = $this->summarizeCollectionColumnsWithFx($rows, [$col], $context, $fxContext, $agg->value);
                    $results["{$colKey}:{$idx}"] = $fxRes[$colKey] ?? null;

                    continue;
                }

                if ($summarizer->isGroupByCurrency() || $normalizedCurrencyCol !== null) {
                    $buckets = [];

                    foreach ($rows as $row) {
                        $curr = $normalizedCurrencyCol !== null
                            ? ScalarNormalizer::toNullableString(ScalarNormalizer::enumValue(SearchQueryApplier::readDotValue($row, $normalizedCurrencyCol, $currencySegments)))
                            : $fallbackCurr;
                        $currKey = ($curr !== null && $curr !== '') ? $curr : $fallbackCurr;
                        $buckets[$currKey][] = $row;
                    }

                    $byCurr = [];

                    foreach ($buckets as $curr => $bucketRows) {
                        $bucketCol = new Collection($bucketRows);
                        $byCurr[$curr] = ($col instanceof FormulaColumn && $agg !== Aggregate::Count)
                            ? $this->aggregateFormulaCollection($bucketCol, $agg, $col)
                            : $this->aggregateCollection($bucketCol, $agg, $agg === Aggregate::Count ? null : $dotAttr);
                    }

                    $results["{$colKey}:{$idx}"] = $byCurr;

                    continue;
                }

                $results["{$colKey}:{$idx}"] = ($col instanceof FormulaColumn && $agg !== Aggregate::Count)
                    ? $this->aggregateFormulaCollection($rows, $agg, $col)
                    : $this->aggregateCollection($rows, $agg, $agg === Aggregate::Count ? null : $dotAttr);
            }
        }

        return $results;
    }

    /**
     * Compute intra-window sparkline bucket series over a collection slice.
     *
     * @param  Collection<int, TRow>  $rows
     * @param  list<array{key: string, column: Column<mixed>, aggregate: string}>  $metrics
     * @return array<string, list<int|float|null>>
     */
    public function bucketCollectionSparklines(
        Collection $rows,
        string $dateColumn,
        CarbonImmutable $utcStart,
        CarbonImmutable $utcEnd,
        int $buckets,
        array $metrics,
    ): array {
        $dotDate = str_replace('->', '.', $dateColumn);
        $hasJsonDate = str_contains($dateColumn, '->');
        $dateSegments = SearchQueryApplier::splitDotSegments($dotDate);
        $startUnix = $utcStart->setMicrosecond(0)->utc()->getTimestamp();
        $endUnix = $utcEnd->setMicrosecond(0)->utc()->getTimestamp();
        $totalSeconds = max(1, ($endUnix - $startUnix) + 1);
        $bucketSeconds = max(1.0, $totalSeconds / $buckets);
        $utcTz = new DateTimeZone('UTC');

        $bucketedRows = array_fill(0, $buckets, []);

        foreach ($rows as $row) {
            $rawDate = ScalarNormalizer::enumValue(self::readFilterDotValue($row, $dotDate, $dateSegments, $hasJsonDate));

            if ($rawDate === null || $rawDate === '') {
                continue;
            }

            $ts = SearchQueryApplier::parseUtcTimestamp($rawDate, $utcTz);

            if ($ts < $startUnix || $ts > $endUnix) {
                continue;
            }

            $idx = (int) floor(($ts - $startUnix) / $bucketSeconds);
            $idx = max(0, min($buckets - 1, $idx));
            $bucketedRows[$idx][] = $row;
        }

        $series = [];

        foreach ($metrics as $metric) {
            $metricKey = $metric['key'];
            $column = $metric['column'];
            $aggName = strtolower($metric['aggregate']);
            $agg = Aggregate::tryFrom($aggName === 'average' ? 'avg' : $aggName) ?? Aggregate::Sum;
            $dotAttr = $column->hasJsonPath()
                ? str_replace('->', '.', (string) $column->getJsonPath())
                : $column->getAttribute();
            $zeroFill = $agg === Aggregate::Sum || $agg === Aggregate::Count;
            $values = [];

            for ($b = 0; $b < $buckets; $b++) {
                $slice = $bucketedRows[$b];

                if ($slice === []) {
                    $values[] = $zeroFill ? 0 : null;

                    continue;
                }

                $col = new Collection($slice);
                $val = ($column instanceof FormulaColumn && $agg !== Aggregate::Count)
                    ? $this->aggregateFormulaCollection($col, $agg, $column)
                    : $this->aggregateCollection($col, $agg, $agg === Aggregate::Count ? null : $dotAttr);

                $values[] = $val ?? ($zeroFill ? 0 : null);
            }

            $series[$metricKey] = $values;
        }

        return $series;
    }

    /**
     * Group a collection slice by entity key and compute per-entity metric values for rowKeyMatcher comparisons.
     *
     * @param  Collection<int, TRow>  $rows
     * @param  list<int|string>  $entityKeys
     * @param  list<array{col_key: string, column: Column<mixed>, aggregate: string, currency_column: string|null}>  $metricSpecs
     * @return array{values: array<string, array<string, int|float|null>>, currencies: array<string, list<string>>}
     */
    public function summarizeCollectionEntities(
        Collection $rows,
        string $entityColumn,
        array $entityKeys,
        array $metricSpecs,
    ): array {
        $dotEntity = str_replace('->', '.', $entityColumn);
        $entitySegments = SearchQueryApplier::splitDotSegments($dotEntity);
        $allowedKeys = array_flip(array_map('strval', $entityKeys));
        $byEntity = [];

        foreach ($rows as $row) {
            $rawEntity = ScalarNormalizer::enumValue(SearchQueryApplier::readDotValue($row, $dotEntity, $entitySegments));
            $strEntity = ScalarNormalizer::toNullableString($rawEntity);

            if ($strEntity === null || ! isset($allowedKeys[$strEntity])) {
                continue;
            }

            $byEntity[$strEntity][] = $row;
        }

        $values = [];
        $currencies = [];

        foreach ($byEntity as $entityStr => $entityRows) {
            $entityCollection = new Collection($entityRows);

            foreach ($metricSpecs as $spec) {
                $colKey = $spec['col_key'];
                $column = $spec['column'];
                $agg = Aggregate::tryFrom(strtolower($spec['aggregate']) === 'average' ? 'avg' : strtolower($spec['aggregate'])) ?? Aggregate::Sum;
                $dotAttr = $column->hasJsonPath()
                    ? str_replace('->', '.', (string) $column->getJsonPath())
                    : $column->getAttribute();

                $values[$entityStr][$colKey] = ($column instanceof FormulaColumn && $agg !== Aggregate::Count)
                    ? $this->aggregateFormulaCollection($entityCollection, $agg, $column)
                    : $this->aggregateCollection($entityCollection, $agg, $agg === Aggregate::Count ? null : $dotAttr);

                $currCol = $spec['currency_column'];

                if ($currCol !== null) {
                    $currSegs = SearchQueryApplier::splitDotSegments($currCol);
                    $foundCurrs = [];

                    foreach ($entityRows as $eRow) {
                        $c = ScalarNormalizer::toNullableString(ScalarNormalizer::enumValue(SearchQueryApplier::readDotValue($eRow, $currCol, $currSegs)));

                        if ($c !== null && $c !== '') {
                            $foundCurrs[$c] = true;
                        }
                    }

                    $currencies[$entityStr] = array_keys($foundCurrs);
                }
            }
        }

        return [
            'values' => $values,
            'currencies' => $currencies,
        ];
    }

    /**
     * @param  Collection<int, TRow>  $rows
     * @param  list<Column<mixed>>  $summaryColumns
     * @return list<array<string, mixed>>
     */
    private function aggregateGroupsFromCollection(
        Collection $rows,
        TableQueryContext $queryContext,
        RowGroup $group,
        array $summaryColumns,
        ?FxExecutionContext $fxContext = null,
    ): array {
        $buckets = [];
        $tz = $queryContext->state->timezone !== '' ? $queryContext->state->timezone : 'UTC';
        $dotPath = $group->getJsonPath() !== null
            ? str_replace('->', '.', (string) $group->getJsonPath())
            : $group->getColumn();
        $dotSegments = SearchQueryApplier::splitDotSegments($dotPath);
        $dateBucket = $group->getDateBucket();

        foreach ($rows as $row) {
            $raw = ScalarNormalizer::enumValue(self::readFilterDotValue($row, $dotPath, $dotSegments, $group->getJsonPath() !== null));

            if ($dateBucket !== null) {
                $groupKey = GroupSummaryResolver::formatRawDateBucketKey($raw, $dateBucket, $tz);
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
                $fxMeta = SqlSummaryCompiler::resolveMoneyColumnMeta($col, $fxContext);

                foreach ($col->getSummarizers() as $summarizer) {
                    $aggName = $summarizer->aggregateName();
                    $agg = Aggregate::tryFrom($aggName === 'average' ? 'avg' : $aggName);

                    if ($agg !== null && $agg !== Aggregate::Count && $fxMeta !== null && $fxContext !== null && $fxContext->active) {
                        $fxRes = $this->summarizeCollectionColumnsWithFx($groupCollection, [$col], $queryContext, $fxContext, $agg->value);
                        $val = $fxRes[$colKey] ?? null;
                        $entry = [
                            'key' => $summarizer->getKey(),
                            'label' => $summarizer->getLabel(),
                            'value' => $val,
                            'scope' => 'filtered',
                            'fx_normalized' => ! is_array($val),
                        ];

                        if (! is_array($val) && $fxContext->reportingCurrency !== null) {
                            $entry['currency'] = $fxContext->reportingCurrency;
                        }

                        $entries[] = $entry;

                        continue;
                    }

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

                    if (is_int($firstVal) || is_float($firstVal) || is_string($firstVal) || is_array($firstVal)) {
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

        $rows = $this->resolveScopedCollection($queryContext, applyTab: true);
        $tz = $queryContext->state->timezone !== '' ? $queryContext->state->timezone : 'UTC';
        $chartResolver = new ChartDataResolver;
        $defaultMax = $chartResolver->resolveMaxBuckets();
        $stripSensitiveForEmbed = $queryContext->endpoint === 'embed'
            && $queryContext->config->shouldEmbedStripSensitiveColumns();
        $sensitiveAttributes = [];

        if ($stripSensitiveForEmbed) {
            $builder = TableBuilder::resolve($queryContext->table, $queryContext->config, $queryContext->request);
            $sensitiveAttributes = TableQueryEngine::resolveSensitiveColumnTargets($builder)['attributes'];
        }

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
                $raw = self::readFilterDotValue($row, $dotCol, $dotSegments, $series->getJsonPath() !== null);
                $bucketKey = $dateBucket !== null
                    ? $this->formatDateBucketKey(ScalarNormalizer::enumValue($raw), $dateBucket, $tz)
                    : ChartSeries::normalizeBucketKey($raw);

                $buckets[$bucketKey][] = $row;
            }

            $agg = $series->getAggregate();
            $aggColRaw = $series->getAggregateColumn();
            $aggCol = $aggColRaw !== null ? str_replace('->', '.', $aggColRaw) : null;
            $metricCol = null;

            if ($aggColRaw !== null) {
                foreach ($queryContext->visibleColumns as $vc) {
                    if ($vc->getKey() === $aggColRaw || $vc->getAttribute() === $aggColRaw) {
                        $metricCol = $vc;

                        break;
                    }
                }
            }

            $useFx = $fxContext !== null
                && $fxContext->active
                && $agg !== Aggregate::Count
                && $aggColRaw !== null
                && (($metricCol?->getComponent() instanceof MoneyCell) || $series->getMoneyCurrency() !== null);

            $items = [];

            foreach ($buckets as $key => $bucketRows) {
                $bucketCol = collect($bucketRows);

                if ($useFx && $fxContext !== null) {
                    $value = $this->aggregateCollectionWithFx($bucketCol, $agg, $aggColRaw, $metricCol, $series, $fxContext) ?? 0;
                } else {
                    $value = $this->aggregateCollection($bucketCol, $agg, $aggCol) ?? 0;
                }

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
            $meta = $series->buildMeta();

            if ($useFx && $fxContext !== null && $fxContext->reportingCurrency !== null) {
                $meta['format'] = 'money';
                $meta['currency'] = $fxContext->reportingCurrency;
                $meta['exponent'] = Iso4217::exponent($fxContext->reportingCurrency);
                $meta['fx_normalized'] = true;
            }

            $formatted = [
                'key' => $series->getKey(),
                'label' => $series->getLabel(),
                'type' => $series->getType()->value,
                'labels' => array_column($items, 'label'),
                'values' => array_column($items, 'value'),
                'tones' => array_column($items, 'tone'),
                'points' => $items,
                'meta' => $meta,
            ];

            $rawKeys = array_map(static fn (array $pt): string => (string) ($pt['key'] ?? ''), $items);
            $chartResolver->attachCrossFilterMeta($formatted, $series, $queryContext->visibleFilters, $stripSensitiveForEmbed, $sensitiveAttributes, $queryContext->request, $rawKeys);

            $output[$series->getKey()] = $formatted;
        }

        return $output;
    }

    /**
     * @param  Collection<int, mixed>  $rows
     * @param  Column<mixed>|null  $metricCol
     */
    private function aggregateCollectionWithFx(
        Collection $rows,
        Aggregate $agg,
        string $aggColRaw,
        ?Column $metricCol,
        ChartSeries $series,
        FxExecutionContext $fxContext,
    ): int|float|null {
        $component = $metricCol?->getComponent();
        $currCol = ($component instanceof MoneyCell ? $component->getCurrencyColumn() : null) ?? $fxContext->fxColumn;
        $fixedCurr = $currCol === null
            ? ($component instanceof MoneyCell ? $component->getCurrency() : $series->getMoneyCurrency())
            : null;
        $inCents = $component instanceof MoneyCell ? $component->isInCents() : true;
        $decimals = $component instanceof MoneyCell ? Iso4217::exponent($fxContext->reportingCurrency ?? $component->getCurrency()) : null;
        $reporting = (string) $fxContext->reportingCurrency;

        $amtDot = str_replace('->', '.', $metricCol !== null ? ($metricCol->getJsonPath() ?? $metricCol->getAttribute()) : $aggColRaw);
        $amtSegs = SearchQueryApplier::splitDotSegments($amtDot);
        $currDot = $currCol !== null ? str_replace('->', '.', $currCol) : null;
        $currSegs = $currDot !== null ? SearchQueryApplier::splitDotSegments($currDot) : [];
        $dateDot = ($fxContext->dateColumn !== null && trim($fxContext->dateColumn) !== '') ? str_replace('->', '.', $fxContext->dateColumn) : null;
        $dateSegs = $dateDot !== null ? SearchQueryApplier::splitDotSegments($dateDot) : [];

        $converted = [];

        foreach ($rows as $row) {
            $rawVal = self::readFilterDotValue($row, $amtDot, $amtSegs, str_contains($aggColRaw, '->'));

            if ($rawVal === null || ! is_numeric($rawVal)) {
                continue;
            }

            $rawCurr = $currDot !== null
                ? ScalarNormalizer::toNullableString(ScalarNormalizer::enumValue(self::readFilterDotValue($row, $currDot, $currSegs, str_contains((string) $currCol, '->'))))
                : $fixedCurr;
            $normCurr = $rawCurr !== null ? FxRateKey::normalizeCurrency($rawCurr) : '';
            $dateStr = $dateDot !== null ? (($rd = ScalarNormalizer::enumValue(self::readFilterDotValue($row, $dateDot, $dateSegs, str_contains((string) $fxContext->dateColumn, '->')))) !== null ? substr((string) $rd, 0, 10) : null) : null;
            $quote = $normCurr !== '' ? $fxContext->quoteForDate($normCurr, $dateStr) : null;

            if ($quote === null) {
                continue;
            }

            $dec = $fxContext->converter->convertDecimal(
                is_int($rawVal) ? $rawVal : (string) $rawVal,
                $normCurr,
                $reporting,
                $quote->rate,
                $inCents,
                $decimals,
            );

            if ($dec !== null) {
                $converted[] = (float) $dec;
            }
        }

        $rawAgg = $this->finalizeAggregateNumbers($converted, $agg);

        return SqlSummaryCompiler::normalizeFxAggregate($rawAgg, $inCents, $decimals, $agg->sqlFunction(), $reporting);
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
        $scoped = $this->resolveScopedCollection($context, applyTab: true);
        $totalRows = $scoped->count();

        if ($totalRows === 0) {
            return new AiDistributionProfile(
                totalRows: 0,
                profiledRows: 0,
                truncated: false,
                profileSource: 'collection',
                columns: SqlOutlierProfileCompiler::buildEmptyDistributions($columnSpecs),
                crossColumnNullAnomalies: [],
            );
        }

        $effectiveCap = max(1, $rowScanCap);
        $truncated = $totalRows > $effectiveCap;
        $rows = $truncated ? $scoped->take($effectiveCap)->values() : $scoped;
        $profiledRows = $rows->count();

        $tz = $context->state->timezone !== '' ? $context->state->timezone : 'UTC';
        $nowTs = ($context->state->now !== '' ? CarbonImmutable::parse($context->state->now, 'UTC') : CarbonImmutable::now('UTC'))
            ->getTimestamp();

        $specDotPaths = [];
        $specSegments = [];
        $specByKey = [];
        $enumAllowlists = [];
        $enumColCount = 0;

        $colAcc = [];

        foreach ($columnSpecs as $idx => $spec) {
            $dotPath = $spec->jsonPath !== null
                ? str_replace('->', '.', $spec->jsonPath)
                : str_replace('->', '.', $spec->attribute);
            $specDotPaths[$idx] = $dotPath;
            $specSegments[$idx] = SearchQueryApplier::splitDotSegments($dotPath);
            $specByKey[$spec->key] = $idx;

            $allowedMap = [];

            if ($spec->kind === 'enum' && $spec->allowedEnumValues !== [] && $enumColCount < SqlOutlierProfileCompiler::MAX_ENUM_COLUMNS) {
                $options = array_slice($spec->allowedEnumValues, 0, SqlOutlierProfileCompiler::MAX_ENUM_OPTIONS);

                foreach ($options as $opt) {
                    $allowedMap[$opt] = 0;
                }

                $enumAllowlists[$idx] = $allowedMap;
                $enumColCount++;
            }

            $colAcc[$idx] = [
                'nn' => 0,
                'null' => 0,
                'empty' => $spec->kind === 'string' ? 0 : null,
                'zero' => in_array($spec->kind, ['numeric', 'money'], true) ? 0 : null,
                'neg' => in_array($spec->kind, ['numeric', 'money'], true) ? 0 : null,
                'future' => $spec->kind === 'date' ? 0 : null,
                'min' => null,
                'max' => null,
                'minTs' => null,
                'maxTs' => null,
                'sum' => 0.0,
                'sumSq' => 0.0,
                'nums' => [],
                'trueCount' => 0,
                'enumCounts' => $allowedMap,
                'otherCount' => 0,
            ];
        }

        $limitedPairs = array_slice($crossNullPairs, 0, SqlOutlierProfileCompiler::MAX_CROSS_NULL_PAIRS);
        $pairMeta = [];
        $pairStats = [];

        foreach ($limitedPairs as $pIdx => $pair) {
            $enumDot = str_replace('->', '.', $pair['enum_attribute']);
            $targetDot = str_replace('->', '.', $pair['target_attribute']);
            $enumVals = array_slice($pair['enum_values'], 0, SqlOutlierProfileCompiler::MAX_CROSS_NULL_VALUES);

            if ($enumVals === []) {
                continue;
            }

            $pairMeta[$pIdx] = [
                'enum_key' => $pair['enum_key'],
                'target_key' => $pair['target_key'],
                'enum_idx' => $specByKey[$pair['enum_key']] ?? null,
                'target_idx' => $specByKey[$pair['target_key']] ?? null,
                'enum_dot' => $enumDot,
                'enum_segs' => SearchQueryApplier::splitDotSegments($enumDot),
                'target_dot' => $targetDot,
                'target_segs' => SearchQueryApplier::splitDotSegments($targetDot),
                'values' => $enumVals,
            ];

            foreach ($enumVals as $val) {
                $pairStats[$pIdx][$val] = ['total' => 0, 'missing' => 0];
            }
        }

        foreach ($rows as $row) {
            $extracted = [];

            foreach ($columnSpecs as $idx => $spec) {
                $val = ScalarNormalizer::enumValue(SearchQueryApplier::readDotValue($row, $specDotPaths[$idx], $specSegments[$idx]));
                $extracted[$idx] = $val;

                if ($val === null) {
                    $colAcc[$idx]['null']++;

                    continue;
                }

                if ($spec->kind === 'numeric' || $spec->kind === 'money') {
                    if (! is_numeric($val)) {
                        $colAcc[$idx]['null']++;

                        continue;
                    }

                    $num = (float) $val;
                    $colAcc[$idx]['nn']++;
                    $colAcc[$idx]['nums'][] = $num;
                    $colAcc[$idx]['sum'] += $num;
                    $colAcc[$idx]['sumSq'] += $num * $num;

                    if ($num == 0.0) {
                        $colAcc[$idx]['zero']++;
                    }

                    if ($num < 0.0) {
                        $colAcc[$idx]['neg']++;
                    }

                    if ($colAcc[$idx]['min'] === null || $num < $colAcc[$idx]['min']) {
                        $colAcc[$idx]['min'] = $num;
                    }

                    if ($colAcc[$idx]['max'] === null || $num > $colAcc[$idx]['max']) {
                        $colAcc[$idx]['max'] = $num;
                    }
                } elseif ($spec->kind === 'date') {
                    if ($val === '') {
                        $colAcc[$idx]['null']++;

                        continue;
                    }

                    $dt = $this->parseCollectionDate($val);

                    if ($dt === null) {
                        $colAcc[$idx]['null']++;

                        continue;
                    }

                    $colAcc[$idx]['nn']++;
                    $ts = $dt->getTimestamp();

                    if ($ts > $nowTs) {
                        $colAcc[$idx]['future']++;
                    }

                    if ($colAcc[$idx]['minTs'] === null || $ts < $colAcc[$idx]['minTs']) {
                        $colAcc[$idx]['minTs'] = $ts;
                        $colAcc[$idx]['min'] = $dt->setTimezone($tz)->toDateString();
                    }

                    if ($colAcc[$idx]['maxTs'] === null || $ts > $colAcc[$idx]['maxTs']) {
                        $colAcc[$idx]['maxTs'] = $ts;
                        $colAcc[$idx]['max'] = $dt->setTimezone($tz)->toDateString();
                    }
                } elseif ($spec->kind === 'string') {
                    $colAcc[$idx]['nn']++;
                    $str = ScalarNormalizer::toString($val);

                    if (trim($str) === '') {
                        $colAcc[$idx]['empty']++;
                    }
                } elseif ($spec->kind === 'boolean') {
                    $colAcc[$idx]['nn']++;
                    $boolVal = is_string($val)
                        ? (filter_var($val, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? (bool) $val)
                        : (bool) $val;

                    if ($boolVal) {
                        $colAcc[$idx]['trueCount']++;
                    }
                } elseif ($spec->kind === 'enum') {
                    $colAcc[$idx]['nn']++;

                    if (isset($enumAllowlists[$idx])) {
                        $strVal = ScalarNormalizer::toString($val);

                        if (array_key_exists($strVal, $colAcc[$idx]['enumCounts'])) {
                            $colAcc[$idx]['enumCounts'][$strVal]++;
                        } else {
                            $colAcc[$idx]['otherCount']++;
                        }
                    }
                }
            }

            foreach ($pairMeta as $pIdx => $pm) {
                $eVal = $pm['enum_idx'] !== null
                    ? $extracted[$pm['enum_idx']]
                    : ScalarNormalizer::enumValue(SearchQueryApplier::readDotValue($row, $pm['enum_dot'], $pm['enum_segs']));

                if ($eVal === null) {
                    continue;
                }

                $eStr = ScalarNormalizer::toString($eVal);

                if (! isset($pairStats[$pIdx][$eStr])) {
                    continue;
                }

                $pairStats[$pIdx][$eStr]['total']++;

                $tVal = $pm['target_idx'] !== null
                    ? $extracted[$pm['target_idx']]
                    : ScalarNormalizer::enumValue(SearchQueryApplier::readDotValue($row, $pm['target_dot'], $pm['target_segs']));

                if ($tVal === null) {
                    $pairStats[$pIdx][$eStr]['missing']++;
                }
            }
        }

        $quantileColsUsed = 0;
        $distributions = [];

        foreach ($columnSpecs as $idx => $spec) {
            $acc = $colAcc[$idx];
            $nn = $acc['nn'];
            $nullCount = $acc['null'];
            $nullRate = $profiledRows > 0 ? round($nullCount / $profiledRows, 6) : 0.0;

            $min = $acc['min'];
            $max = $acc['max'];
            $avg = null;
            $stddev = null;
            $p05 = null;
            $p25 = null;
            $p50 = null;
            $p75 = null;
            $p95 = null;
            $quantileMethod = null;
            $upperFence = null;
            $lowerFence = null;
            $highOutliers = null;
            $lowOutliers = null;
            $enumCounts = [];

            if (($spec->kind === 'numeric' || $spec->kind === 'money') && $nn > 0) {
                $min = fmod((float) $min, 1.0) === 0.0 ? (int) $min : (float) $min;
                $max = fmod((float) $max, 1.0) === 0.0 ? (int) $max : (float) $max;
                $avgRaw = $acc['sum'] / $nn;
                $stddevRaw = ((float) $min === (float) $max)
                    ? 0.0
                    : sqrt(max(0.0, ($acc['sumSq'] / $nn) - ($avgRaw * $avgRaw)));
                $avg = round($avgRaw, 6);
                $stddev = round($stddevRaw, 6);

                if ($nn >= 10 && $quantileColsUsed < SqlOutlierProfileCompiler::MAX_QUANTILE_COLUMNS) {
                    $quantileColsUsed++;
                    $nums = $acc['nums'];
                    sort($nums, SORT_NUMERIC);

                    $p05Val = $this->linearQuantile($nums, 0.05);
                    $p25Val = $this->linearQuantile($nums, 0.25);
                    $p50Val = $this->linearQuantile($nums, 0.50);
                    $p75Val = $this->linearQuantile($nums, 0.75);
                    $p95Val = $this->linearQuantile($nums, 0.95);

                    $p05 = round($p05Val, 6);
                    $p25 = round($p25Val, 6);
                    $p50 = round($p50Val, 6);
                    $p75 = round($p75Val, 6);
                    $p95 = round($p95Val, 6);
                    $quantileMethod = 'in_memory';

                    $iqr = $p75Val - $p25Val;

                    if ($iqr > 0.0) {
                        $upperFence = round($p75Val + (1.5 * $iqr), 6);
                        $lowerFence = round($p25Val - (1.5 * $iqr), 6);
                    } elseif ($stddev > 0.0) {
                        $upperFence = round($avg + ($sigmaThreshold * $stddev), 6);
                        $lowerFence = round($avg - ($sigmaThreshold * $stddev), 6);
                    }

                    if ($upperFence !== null && $lowerFence !== null) {
                        $highOutliers = 0;
                        $lowOutliers = 0;

                        foreach ($nums as $v) {
                            if ($v > $upperFence) {
                                $highOutliers++;
                            } elseif ($v < $lowerFence) {
                                $lowOutliers++;
                            }
                        }
                    } else {
                        $highOutliers = 0;
                        $lowOutliers = 0;
                    }
                }
            } elseif ($spec->kind === 'boolean') {
                $enumCounts = [
                    'true' => $acc['trueCount'],
                    'false' => max(0, $nn - $acc['trueCount']),
                ];
            } elseif ($spec->kind === 'enum' && isset($enumAllowlists[$idx])) {
                $enumCounts = $acc['enumCounts'];

                if ($acc['otherCount'] > 0) {
                    $enumCounts['__other__'] = $acc['otherCount'];
                }
            }

            $distributions[] = new AiColumnDistribution(
                key: $spec->key,
                label: $spec->label,
                kind: $spec->kind,
                nonNullCount: $nn,
                nullCount: $nullCount,
                nullRate: $nullRate,
                emptyStringCount: $acc['empty'],
                zeroCount: $acc['zero'],
                negativeCount: $acc['neg'],
                min: $min,
                max: $max,
                avg: $avg,
                stddev: $stddev,
                p05: $p05,
                p25: $p25,
                p50: $p50,
                p75: $p75,
                p95: $p95,
                quantileMethod: $quantileMethod,
                upperFence: $upperFence,
                lowerFence: $lowerFence,
                highOutlierCount: $highOutliers,
                lowOutlierCount: $lowOutliers,
                futureCount: $acc['future'],
                enumCounts: $enumCounts,
                filterMeta: $spec->toFilterMeta(),
            );
        }

        $crossAnomalies = [];

        foreach ($pairMeta as $pIdx => $pm) {
            foreach ($pm['values'] as $val) {
                $groupTotal = $pairStats[$pIdx][$val]['total'];
                $missingCount = $pairStats[$pIdx][$val]['missing'];

                if ($missingCount <= 0 || $groupTotal <= 0) {
                    continue;
                }

                $missingRate = round($missingCount / $groupTotal, 6);

                if ($groupTotal > 50 && $missingRate < 0.01) {
                    continue;
                }

                $crossAnomalies[] = [
                    'enum_column' => $pm['enum_key'],
                    'enum_value' => $val,
                    'target_column' => $pm['target_key'],
                    'missing_count' => $missingCount,
                    'group_total' => $groupTotal,
                    'missing_rate' => $missingRate,
                ];
            }
        }

        return new AiDistributionProfile(
            totalRows: $totalRows,
            profiledRows: $profiledRows,
            truncated: $truncated,
            profileSource: 'collection',
            columns: $distributions,
            crossColumnNullAnomalies: $crossAnomalies,
        );
    }

    /**
     * Count matching rows in the scoped collection without pagination slicing.
     */
    public function countScoped(TableQueryContext $context): int
    {
        return $this->resolveScopedCollection($context, applyTab: true)->count();
    }

    /**
     * @param  non-empty-list<float>  $sorted
     */
    private function linearQuantile(array $sorted, float $p): float
    {
        $n = count($sorted);
        $pos = $p * ($n - 1);
        $lo = (int) floor($pos);
        $hi = (int) ceil($pos);
        $frac = $pos - $lo;

        return $sorted[$lo] + ($frac * ($sorted[$hi] - $sorted[$lo]));
    }

    private function parseCollectionDate(mixed $val): ?CarbonImmutable
    {
        if ($val instanceof DateTimeInterface) {
            return CarbonImmutable::instance($val);
        }

        try {
            return CarbonImmutable::parse((string) $val, 'UTC');
        } catch (Throwable) {
            return null;
        }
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
    protected function resolveScopedCollection(
        TableQueryContext $context,
        bool $applyTab = true,
        ?string $excludeFilterKey = null,
    ): Collection {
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
            $excludeFilterKey,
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

        $portalContext = PartnerPortalContext::fromRequest($context->request);
        $portalMatcher = null;

        if ($portalContext !== null) {
            $portalConfig = $portalContext->config ?? $context->config->getPartnerPortalConfig();

            if ($portalConfig === null) {
                throw new HttpException(403, 'Partner portal is not configured on this table.');
            }

            $scopeEnforcer = new PartnerPortalScopeEnforcer;
            $scopeEnforcer->assertScopeFiltersUnmodified($context->state->filters, $portalContext->grant, $portalConfig);
            $portalMatcher = static fn (mixed $row): bool => $scopeEnforcer->rowMatchesScope($row, $portalContext->grant, $portalConfig);
        }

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

        if ($portalContext === null && $context->state->filterPresets !== []) {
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
                $builder->extraSearchColumns(),
            );
        }

        $filterMatchers = [];

        foreach ($context->visibleFilters as $filter) {
            $key = $filter->getKey();

            if ($excludeFilterKey !== null && $key === $excludeFilterKey) {
                continue;
            }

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

        if ($portalMatcher === null && $activeTabMatcher === null && $activePresets === [] && $searchMatcher === null && $filterMatchers === []) {
            $result = $collection;
        } else {
            $matched = [];

            foreach ($collection as $row) {
                if ($portalMatcher !== null && ! $portalMatcher($row)) {
                    continue;
                }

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
        $activeGroups = TableQueryEngine::resolveActiveGroups($context);
        $sorts = $context->state->sort;

        if (($activeGroups === [] && $sorts === []) || $rows->count() <= 1) {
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

        foreach ($activeGroups as $activeGroup) {
            $groupDot = str_replace('->', '.', $activeGroup->getJsonPath() ?? $activeGroup->getColumn());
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
                'column' => $column instanceof FormulaColumn ? $column : null,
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
                $specColumn = $spec['column'] ?? null;

                if ($specColumn instanceof FormulaColumn) {
                    $specColumn->activateRequest($context->request);
                    $val = ScalarNormalizer::enumValue($specColumn->extractValue($row));
                } else {
                    $val = ScalarNormalizer::enumValue(SearchQueryApplier::readDotValue($row, $spec['dot'], $spec['segments']));
                }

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

        $hasJsonPath = $filter->hasJsonPath();
        $dotCol = $hasJsonPath
            ? str_replace('->', '.', (string) $filter->getJsonPath())
            : $filter->getColumn();
        $segments = SearchQueryApplier::splitDotSegments($dotCol);

        if ($filter instanceof CallbackFilter) {
            if (! ($hasJsonPath && $filter->getInputType() === 'text')) {
                return null;
            }

            if (! is_scalar($value) || trim((string) $value) === '') {
                return null;
            }

            $needle = mb_strtolower(trim((string) $value), 'UTF-8');

            return static function (mixed $row) use ($dotCol, $segments, $hasJsonPath, $needle): bool {
                $actual = ScalarNormalizer::toNullableString(
                    ScalarNormalizer::enumValue(self::readFilterDotValue($row, $dotCol, $segments, $hasJsonPath)),
                );

                if ($actual === null) {
                    return false;
                }

                return str_contains(mb_strtolower($actual, 'UTF-8'), $needle);
            };
        }

        if ($filter instanceof SelectFilter) {
            if ($filter->isMultiple()) {
                if (! is_array($value)) {
                    return static fn (mixed $row): bool => true;
                }

                $expected = array_values(array_filter(
                    array_map(static fn (mixed $item): ?string => ScalarNormalizer::toNullableString($item), $value),
                    static fn (?string $item): bool => $item !== null && $item !== '',
                ));

                if ($expected === []) {
                    return null;
                }

                $expectedLookup = array_flip($expected);
                $isJsonArray = $filter->isJsonArray();

                return static function (mixed $row) use ($dotCol, $segments, $hasJsonPath, $expectedLookup, $isJsonArray): bool {
                    $actual = ScalarNormalizer::enumValue(self::readFilterDotValue($row, $dotCol, $segments, $hasJsonPath));

                    if ($actual === null) {
                        return false;
                    }

                    if ($isJsonArray && is_string($actual)) {
                        $trimmed = trim($actual);

                        if (! str_starts_with($trimmed, '[') || ! str_ends_with($trimmed, ']')) {
                            return false;
                        }

                        $decoded = json_decode($trimmed, true);

                        if (! is_array($decoded)) {
                            return false;
                        }

                        $actual = $decoded;
                    }

                    if (is_array($actual)) {
                        foreach ($actual as $item) {
                            $normalized = ScalarNormalizer::toNullableString(ScalarNormalizer::enumValue($item));

                            if ($normalized !== null && isset($expectedLookup[$normalized])) {
                                return true;
                            }
                        }

                        return false;
                    }

                    if ($isJsonArray) {
                        return false;
                    }

                    $normalized = ScalarNormalizer::toNullableString($actual);

                    return $normalized !== null && isset($expectedLookup[$normalized]);
                };
            }

            $expected = (string) $value;

            return static function (mixed $row) use ($dotCol, $segments, $hasJsonPath, $expected): bool {
                $actual = ScalarNormalizer::toNullableString(
                    ScalarNormalizer::enumValue(self::readFilterDotValue($row, $dotCol, $segments, $hasJsonPath)),
                );

                return $actual !== null && $actual === $expected;
            };
        }
        if ($filter instanceof BooleanFilter) {
            $expected = (bool) $value;

            return static function (mixed $row) use ($dotCol, $segments, $hasJsonPath, $expected): bool {
                $actual = ScalarNormalizer::enumValue(self::readFilterDotValue($row, $dotCol, $segments, $hasJsonPath));

                return (bool) $actual === $expected;
            };
        }

        if ($filter instanceof NumberRangeFilter && is_array($value)) {
            $factor = (float) $filter->getMultiplier();
            $minBound = is_numeric($value['min'] ?? null) ? ((float) $value['min'] * $factor) : null;
            $maxBound = is_numeric($value['max'] ?? null) ? ((float) $value['max'] * $factor) : null;

            return static function (mixed $row) use ($dotCol, $segments, $hasJsonPath, $minBound, $maxBound): bool {
                $actual = ScalarNormalizer::enumValue(self::readFilterDotValue($row, $dotCol, $segments, $hasJsonPath));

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
                    return static function (mixed $row) use ($dotCol, $segments, $hasJsonPath): bool {
                        $actual = ScalarNormalizer::enumValue(self::readFilterDotValue($row, $dotCol, $segments, $hasJsonPath));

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

            return static function (mixed $row) use ($dotCol, $segments, $hasJsonPath, $startTs, $endTs, $utcTz): bool {
                $actual = ScalarNormalizer::enumValue(self::readFilterDotValue($row, $dotCol, $segments, $hasJsonPath));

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
     * @param  list<string>  $segments
     */
    private static function readFilterDotValue(mixed $row, string $dotCol, array $segments, bool $hasJsonPath): mixed
    {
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

        $nestedSegments = array_slice($segments, 1);

        return SearchQueryApplier::readDotValue($decoded, implode('.', $nestedSegments), $nestedSegments);
    }

    /**
     * @param  Collection<int, mixed>  $rows
     */
    private function aggregateFormulaCollection(Collection $rows, Aggregate $aggregate, FormulaColumn $column): int|float|null
    {
        $nums = [];

        foreach ($rows as $row) {
            $val = $column->extractValue($row);

            if (is_numeric($val)) {
                $nums[] = (float) $val;
            }
        }

        return $this->finalizeAggregateNumbers($nums, $aggregate);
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

        return $this->finalizeAggregateNumbers($nums, $aggregate);
    }

    /**
     * @param  list<float>  $nums
     */
    private function finalizeAggregateNumbers(array $nums, Aggregate $aggregate): int|float|null
    {
        if ($nums === []) {
            return null;
        }

        $res = match ($aggregate) {
            Aggregate::Sum => array_sum($nums),
            Aggregate::Avg => array_sum($nums) / count($nums),
            Aggregate::Min => min($nums),
            Aggregate::Max => max($nums),
            Aggregate::Count => count($nums),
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

    /**
     * Resolve tab-scoped (unfiltered) and fully filtered collections for TreeCollectionResolver / TableTreeChildrenController.
     *
     * @internal
     *
     * @return array{tabScoped: Collection<int, TRow>, filtered: Collection<int, TRow>}
     */
    public function resolveTreeCollections(TableQueryContext $context): array
    {
        $state = $context->state;
        $unfilteredState = new TableQueryState(
            page: 1,
            cursor: null,
            perPage: $state->perPage,
            sort: [],
            search: '',
            filters: [],
            tab: $state->tab,
            filterPresets: [],
            groupBy: null,
            view: $state->view,
            mode: $state->mode,
            now: $state->now,
            timezone: $state->timezone,
        );

        return [
            'tabScoped' => $this->resolveScopedCollection($context->withState($unfilteredState), applyTab: true),
            'filtered' => $this->resolveScopedCollection($context, applyTab: true),
        ];
    }

    /**
     * Sort collection rows using CollectionDataSource comparator logic (for internal tree engines).
     *
     * @internal
     *
     * @param  Collection<int, TRow>  $rows
     * @return Collection<int, TRow>
     */
    public function sortTreeCollection(Collection $rows, TableQueryContext $context): Collection
    {
        return $this->applySorting($rows, $context);
    }

    public function getKeyColumn(): string
    {
        return $this->keyColumn;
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
