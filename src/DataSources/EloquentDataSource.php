<?php

declare(strict_types=1);

namespace Tabula\DataSources;

use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\LazyCollection;
use InvalidArgumentException;
use Tabula\AbstractTable;
use Tabula\Charts\ChartDataResolver;
use Tabula\Charts\ChartSeries;
use Tabula\Columns\Column;
use Tabula\Contracts\DataSource;
use Tabula\Contracts\DataSourceCapabilities;
use Tabula\Contracts\DataSourceResult;
use Tabula\Grouping\GroupSummaryResolver;
use Tabula\Grouping\RowGroup;
use Tabula\Query\DebugTelemetryCollector;
use Tabula\Query\QueryCacheBuffer;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Support\JsonPathSql;
use Tabula\Tabs\TabCountResolver;
use Tabula\Tabs\TableTab;

/**
 * Default Eloquent DataSource wrapping AbstractTable::query() with full capability support.
 *
 * @template TRow of Model = Model
 *
 * @implements DataSource<TRow>
 */
final class EloquentDataSource implements DataSource
{
    private readonly TableQueryEngine $engine;

    public function __construct(
        private readonly AbstractTable $table,
        ?TableQueryEngine $engine = null,
    ) {
        $this->engine = $engine ?? new TableQueryEngine;
    }

    public function capabilities(): DataSourceCapabilities
    {
        return DataSourceCapabilities::all();
    }

    /**
     * @return DataSourceResult<TRow>
     */
    public function execute(object $context): DataSourceResult
    {
        $queryContext = $this->assertQueryContext($context);

        /** @var DataSourceResult<TRow> $result */
        $result = $this->engine->executeEloquent($queryContext);

        return $result;
    }

    /**
     * Internal hook allowing TableQueryEngine to pass its active telemetry collector and hidden column keys.
     *
     * @param  list<string>  $hiddenColumnKeys
     * @param  Builder<Model>|null  $listingQuery
     * @return DataSourceResult<TRow>
     */
    public function executeWithCollector(
        TableQueryContext $context,
        array $hiddenColumnKeys = [],
        ?DebugTelemetryCollector $collector = null,
        ?QueryCacheBuffer $cacheBuffer = null,
        ?Builder $listingQuery = null,
    ): DataSourceResult {
        /** @var DataSourceResult<TRow> $result */
        $result = $this->engine->executeEloquent($context, $collector, $hiddenColumnKeys, $cacheBuffer, $listingQuery);

        return $result;
    }

    /**
     * @return TRow|null
     */
    public function findRow(string $rowKey, object $context): mixed
    {
        $queryContext = $this->assertQueryContext($context);

        $query = $this->table->query();
        $qualifiedKey = $query->getModel()->qualifyColumn($queryContext->config->getRowKey());

        /** @var TRow|null $row */
        $row = $query->where($qualifiedKey, $rowKey)->first();

        return $row;
    }

    /**
     * @return LazyCollection<int, TRow>
     */
    public function cursor(object $context): iterable
    {
        $queryContext = $this->assertQueryContext($context);
        $query = $this->engine->buildScopedQuery($queryContext, forListing: true);

        $chunkSize = 1000;
        $container = Container::getInstance();

        if ($container->bound('config')) {
            /** @var ConfigRepository $repo */
            $repo = $container->make('config');
            $configured = $repo->get('tabula.exports.chunk_size', 1000);
            if (is_int($configured) || is_numeric($configured)) {
                $chunkSize = max(1, (int) $configured);
            }
        }

        /** @var LazyCollection<int, TRow> $lazy */
        $lazy = $query->lazy($chunkSize);

        return $lazy;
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

        $query = $this->engine->buildScopedQuery($queryContext, forListing: false);
        $base = (clone $query)
            ->toBase()
            ->cloneWithout(['columns', 'orders', 'limit', 'offset'])
            ->cloneWithoutBindings(['select', 'order']);

        $grammar = $base->getGrammar();
        $expressions = [];
        $keyMap = [];
        $index = 0;

        foreach ($summaries as $summaryKey => $definition) {
            $column = is_array($definition) && is_string($definition['column'] ?? null)
                ? $definition['column']
                : (string) $summaryKey;
            $aggregate = is_array($definition) && is_string($definition['aggregate'] ?? null)
                ? strtolower($definition['aggregate'])
                : (is_string($definition) ? strtolower($definition) : 'sum');

            $sqlFn = match ($aggregate) {
                'sum' => 'SUM',
                'avg', 'average' => 'AVG',
                'min' => 'MIN',
                'max' => 'MAX',
                'count' => 'COUNT',
                default => throw new InvalidArgumentException("Unsupported summary aggregate [{$aggregate}]."),
            };

            $alias = "tabula_sum_{$index}";

            if ($column === '*') {
                $wrappedCol = '*';
            } elseif (JsonPathSql::isJsonPath($column)) {
                $wrappedCol = JsonPathSql::extract($query, $column, 'numeric');
            } else {
                $wrappedCol = $grammar->wrap($query->getModel()->qualifyColumn($column));
            }

            $expressions[] = sprintf('%s(%s) AS %s', $sqlFn, $wrappedCol, $grammar->wrap($alias));
            $keyMap[$alias] = (string) $summaryKey;
            $index++;
        }

        $row = $base->selectRaw(implode(', ', $expressions))->first();

        if ($row === null) {
            return [];
        }

        $results = [];

        foreach ($keyMap as $alias => $outputKey) {
            $val = $row->{$alias} ?? null;

            if (is_string($val) && is_numeric($val)) {
                $val = str_contains($val, '.') ? (float) $val : (int) $val;
            }

            $results[$outputKey] = $val;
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

        $summaryColumns = array_values(array_filter(
            $summaries !== [] ? $summaries : $queryContext->visibleColumns,
            static fn (mixed $col): bool => $col instanceof Column && $col->hasSummarizers(),
        ));

        return (new GroupSummaryResolver)->resolve($this->engine, $queryContext, $group, $summaryColumns);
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

        return (new TabCountResolver)->resolve($this->engine, $queryContext, $validTabs);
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

        return (new ChartDataResolver)->resolve($this->engine, $queryContext, $validCharts);
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public function distinctOptions(object $context, string $column, string $search, int $limit): array
    {
        $queryContext = $this->assertQueryContext($context);
        $query = $this->engine->buildScopedQuery($queryContext, forListing: false);

        $qualified = $query->getModel()->qualifyColumn($column);
        $base = (clone $query)
            ->toBase()
            ->cloneWithout(['columns', 'orders', 'limit', 'offset'])
            ->cloneWithoutBindings(['select', 'order'])
            ->select($qualified)
            ->distinct()
            ->whereNotNull($qualified);

        $trimmed = trim($search);

        if ($trimmed !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $trimmed);
            $pattern = "%{$escaped}%";
            $driver = $query->getConnection()->getDriverName();
            $wrapped = $base->getGrammar()->wrap($qualified);

            if ($driver === 'pgsql') {
                $base->whereRaw("{$wrapped} ILIKE ? ESCAPE '\\'", [$pattern]);
            } else {
                $base->whereRaw("LOWER({$wrapped}) LIKE ? ESCAPE '\\'", [mb_strtolower($pattern, 'UTF-8')]);
            }
        }

        $values = $base
            ->orderBy($qualified, 'asc')
            ->limit(max(1, $limit))
            ->pluck($column);

        $options = [];

        foreach ($values as $value) {
            if ($value === null) {
                continue;
            }

            $stringValue = (string) $value;
            $options[] = [
                'value' => $stringValue,
                'label' => $stringValue,
            ];
        }

        return $options;
    }

    private function assertQueryContext(object $context): TableQueryContext
    {
        if (! $context instanceof TableQueryContext) {
            throw new InvalidArgumentException(sprintf(
                'EloquentDataSource expects an instance of %s, [%s] given.',
                TableQueryContext::class,
                $context::class,
            ));
        }

        return $context;
    }
}
