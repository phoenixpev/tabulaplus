<?php

declare(strict_types=1);

namespace Tabula\DataSources;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\LazyCollection;
use InvalidArgumentException;
use Tabula\AbstractTable;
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
use Tabula\Grouping\GroupSummaryResolver;
use Tabula\Grouping\RowGroup;
use Tabula\Query\DebugTelemetryCollector;
use Tabula\Query\QueryCacheBuffer;
use Tabula\Query\SqlOutlierProfileCompiler;
use Tabula\Query\SqlSummaryCompiler;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Support\ContainerConfig;
use Tabula\Tabs\TabCountResolver;
use Tabula\Tabs\TableTab;

/**
 * Default Eloquent DataSource wrapping AbstractTable::query() with full capability support.
 *
 * @template TRow of Model = Model
 *
 * @implements DataSource<TRow>
 */
final class EloquentDataSource implements DataSource, SupportsOutlierProfiling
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

        $chunkSize = ContainerConfig::int('tabula.exports.chunk_size', 1000, min: 1);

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
        $columnsByKey = [];

        foreach ($queryContext->visibleColumns as $col) {
            if ($col instanceof FormulaColumn) {
                $col->activateRequest($queryContext->request);
            }

            $columnsByKey[$col->getKey()] = $col;
        }

        return SqlSummaryCompiler::executeDataSourceSummaries($query, $summaries, 'tabula_sum_', $columnsByKey);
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

        $summaryColumns = [];

        foreach (($summaries !== [] ? $summaries : $queryContext->visibleColumns) as $col) {
            if ($col instanceof Column && $col->hasSummarizers()) {
                if ($col instanceof FormulaColumn) {
                    $col->activateRequest($queryContext->request);
                }

                $summaryColumns[] = $col;
            }
        }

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
        $query = $this->engine->buildScopedQuery($context, forListing: false);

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
}
