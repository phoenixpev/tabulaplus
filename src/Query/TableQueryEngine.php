<?php

declare(strict_types=1);

namespace Tabula\Query;

use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Columns\ComputedColumn;
use Tabula\Columns\CountColumn;
use Tabula\Columns\ExistsColumn;
use Tabula\Columns\SumColumn;
use Tabula\Contracts\DataSourceResult;
use Tabula\DataSources\EloquentDataSource;
use Tabula\Enums\CountStrategy;
use Tabula\Enums\NullsPosition;
use Tabula\Enums\PaginationMode;
use Tabula\Events\TableQueryExecuted;
use Tabula\Exceptions\UnsupportedCursorSortException;
use Tabula\Filters\Filter;
use Tabula\Search\SearchQueryApplier;
use Tabula\TableBuilder;
use Tabula\TableConfig;

/**
 * Executes scoped table queries across Eloquent or custom DataSource adapters with telemetry and pagination strategies.
 */
final class TableQueryEngine
{
    public function __construct(
        private readonly SearchQueryApplier $searchApplier = new SearchQueryApplier,
    ) {}

    /**
     * @param  array{endpoint?: string}  $options
     */
    public function execute(
        AbstractTable $table,
        TableConfig $config,
        TableQueryState $state,
        Request $request,
        array $options = [],
    ): TableExecutionResult {
        $builder = TableBuilder::resolve($table, $config, $request);

        foreach ($builder->columns() as $column) {
            $column->assertValidEditableConfiguration();
        }

        $visibleColumns = [];
        $hiddenColumnKeys = [];

        foreach ($builder->columns() as $column) {
            if ($column->isVisible($request)) {
                $visibleColumns[] = $column;
            } else {
                $hiddenColumnKeys[] = $column->getKey();
            }
        }

        $visibleFilters = array_values(array_filter(
            $builder->filters(),
            static fn (Filter $filter): bool => $filter->isVisible($request),
        ));

        $endpoint = $options['endpoint'] ?? 'get';

        $context = new TableQueryContext(
            table: $table,
            config: $config,
            state: $state,
            request: $request,
            visibleColumns: $visibleColumns,
            visibleFilters: $visibleFilters,
            endpoint: $endpoint,
        );

        $customDataSource = $table->dataSource();
        $dataSource = $customDataSource ?? new EloquentDataSource($table, $this);

        if ($customDataSource !== null) {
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

        $collector = DebugTelemetryCollector::start();

        try {
            /** @var DataSourceResult<mixed> $result */
            $result = $collector->measureStage('rows_ms', static function () use ($dataSource, $context, $hiddenColumnKeys, $customDataSource): DataSourceResult {
                if ($customDataSource === null && $dataSource instanceof EloquentDataSource) {
                    return $dataSource->executeWithCollector($context, $hiddenColumnKeys);
                }

                return $dataSource->execute($context);
            });

            $pageData = $table->afterPaginate($result->rows, $context);
            $context = $context->withPageData($pageData);
            $table->authorizeMany($result->rows, $request);
        } finally {
            $collector->stop();
        }

        $this->dispatchExecutedEvent($table, $config, $request, $endpoint, $collector, $result->rows->count());

        $debug = $this->shouldEmitDebug($config)
            ? $collector->toDebugArray()
            : null;

        return new TableExecutionResult(
            result: $result,
            context: $context,
            debug: $debug,
        );
    }

    /**
     * Execute the full Eloquent query pipeline (invoked by EloquentDataSource::execute()).
     *
     * @param  list<string>  $hiddenColumnKeys
     * @return DataSourceResult<Model>
     */
    public function executeEloquent(
        TableQueryContext $context,
        ?DebugTelemetryCollector $collector = null,
        array $hiddenColumnKeys = [],
    ): DataSourceResult {
        $this->assertCursorSortSafety($context);

        if ($hiddenColumnKeys === []) {
            $builder = TableBuilder::resolve($context->table, $context->config, $context->request);

            foreach ($builder->columns() as $column) {
                if (! $column->isVisible($context->request)) {
                    $hiddenColumnKeys[] = $column->getKey();
                }
            }
        }

        $query = $this->buildScopedQuery($context, forListing: true, hiddenColumnKeys: $hiddenColumnKeys);

        $mode = $context->config->getPaginationMode();

        return match ($mode) {
            PaginationMode::Offset => $this->paginateOffset($query, $context, $collector),
            PaginationMode::Simple => $this->paginateSimple($query, $context),
            PaginationMode::Cursor, PaginationMode::LoadMore => $this->paginateCursor($query, $context, $mode),
        };
    }

    /**
     * Build a scoped Eloquent query applying read connection, selects, eager loads, aggregates, beforeQuery, search, filters, and sorting.
     *
     * @param  list<string>  $hiddenColumnKeys
     * @return Builder<Model>
     */
    public function buildScopedQuery(
        TableQueryContext $context,
        bool $forListing = true,
        array $hiddenColumnKeys = [],
    ): Builder {
        $table = $context->table;
        $config = $context->config;
        $state = $context->state;

        $query = $table->query();

        $this->applyReadConnection($query, $config, $context->request);

        if ($forListing) {
            $this->applyColumnSelects($query, $context->visibleColumns);
            $this->applyColumnEagerLoads($query, $context->visibleColumns);
            $this->applyColumnAggregates($query, $context->visibleColumns);
        }

        $table->beforeQuery($query, $context);

        $searchConfig = $table->search();

        if ($searchConfig !== null && trim($state->search) !== '') {
            $this->searchApplier->apply(
                $query,
                $searchConfig,
                $state->search,
                $context->visibleColumns,
                $context,
                $hiddenColumnKeys,
            );
        }

        foreach ($context->visibleFilters as $filter) {
            $key = $filter->getKey();

            if (! array_key_exists($key, $state->filters)) {
                continue;
            }

            $value = $state->filters[$key];

            if ($value === null || $value === '' || $value === []) {
                continue;
            }

            $filter->apply($query, $value, $context);
        }

        if ($forListing) {
            $this->applySorting($query, $context);
        }

        return $query;
    }

    private function assertCursorSortSafety(TableQueryContext $context): void
    {
        $mode = $context->config->getPaginationMode();

        if (! in_array($mode, [PaginationMode::Cursor, PaginationMode::LoadMore], true)) {
            return;
        }

        $offending = [];

        foreach ($context->visibleColumns as $column) {
            if (! $column->isSortable()) {
                continue;
            }

            if ($column->isSubqueryAlias() || $column->getSortCallback() !== null || $column->usesDotRelation()) {
                $offending[] = $column->getKey();
            }
        }

        if ($offending !== []) {
            throw UnsupportedCursorSortException::forColumns($context->table::class, $offending);
        }
    }

    /**
     * @param  Builder<Model>  $query
     */
    private function applyReadConnection(Builder $query, TableConfig $config, Request $request): void
    {
        $readConnection = $config->getReadConnection();

        if ($readConnection === null || $request->header('X-Tabula-Fresh') === '1') {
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
     * @param  Builder<Model>  $query
     * @param  list<Column<mixed>>  $visibleColumns
     */
    private function applyColumnSelects(Builder $query, array $visibleColumns): void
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
            if ($column instanceof ComputedColumn) {
                $column->applySelectRaw($query);
            }
        }
    }

    /**
     * @param  Builder<Model>  $query
     * @param  list<Column<mixed>>  $visibleColumns
     */
    private function applyColumnEagerLoads(Builder $query, array $visibleColumns): void
    {
        $relations = [];

        foreach ($visibleColumns as $column) {
            foreach ($column->getEagerLoads() as $relation) {
                $relations[] = $relation;
            }
        }

        if ($relations !== []) {
            $query->with(array_values(array_unique($relations)));
        }
    }

    /**
     * @param  Builder<Model>  $query
     * @param  list<Column<mixed>>  $visibleColumns
     */
    private function applyColumnAggregates(Builder $query, array $visibleColumns): void
    {
        foreach ($visibleColumns as $column) {
            if ($column instanceof CountColumn || $column instanceof SumColumn || $column instanceof ExistsColumn) {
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

        $lastDirection = null;
        $lastColumn = null;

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

            $sortTarget = $column->isSubqueryAlias()
                ? $column->getAttribute()
                : $query->getModel()->qualifyColumn($column->getAttribute());

            $nulls = $column->getNullsPosition();

            if ($nulls !== null && ! $isCursorMode) {
                $this->applyPortableNullsSort($query, $sortTarget, $direction, $nulls);

                continue;
            }

            $query->orderBy($sortTarget, $direction);
        }

        $rowKey = $context->config->getRowKey();
        $isFinalColumnRowKey = $lastColumn !== null
            && ! $lastColumn->isSubqueryAlias()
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
     */
    private function applyPortableNullsSort(
        Builder $query,
        string $sortTarget,
        string $direction,
        NullsPosition $nulls,
    ): void {
        $driver = $query->getConnection()->getDriverName();
        $wrapped = $query->getQuery()->getGrammar()->wrap($sortTarget);

        if (in_array($driver, ['pgsql', 'sqlite'], true)) {
            $dirSql = strtoupper($direction);
            $nullsSql = $nulls === NullsPosition::First ? 'NULLS FIRST' : 'NULLS LAST';
            $query->orderByRaw("{$wrapped} {$dirSql} {$nullsSql}");

            return;
        }

        $whenNull = $nulls === NullsPosition::First ? 0 : 1;
        $whenNotNull = $nulls === NullsPosition::First ? 1 : 0;

        $query->orderByRaw("CASE WHEN {$wrapped} IS NULL THEN {$whenNull} ELSE {$whenNotNull} END ASC");
        $query->orderBy($sortTarget, $direction);
    }

    /**
     * @param  Builder<Model>  $query
     * @return DataSourceResult<Model>
     */
    private function paginateOffset(
        Builder $query,
        TableQueryContext $context,
        ?DebugTelemetryCollector $collector,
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
            $total = $measureCount(fn (): int => $this->countCached($query, $context));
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
        );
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
        $paginator = (clone $query)->cursorPaginate($perPage, ['*'], 'cursor', $context->state->cursor);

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

    /**
     * @param  Builder<Model>  $query
     */
    private function countCached(Builder $query, TableQueryContext $context): int
    {
        $container = Container::getInstance();

        if (! $container->bound('cache')) {
            return $this->countExact($query);
        }

        $routeParams = [];

        foreach ($context->table->context()->routeParameters() as $key => $value) {
            $routeParams[(string) $key] = $value instanceof Model ? $value->getRouteKey() : $value;
        }

        ksort($routeParams);

        $filters = $context->state->filters;
        ksort($filters);

        $cachePayload = [
            $context->table::class,
            $context->table->name(),
            $routeParams,
            $context->state->search,
            $filters,
            $context->state->tab,
            $context->state->filterPresets,
        ];

        $cacheKey = 'tabula:count:'.hash('sha256', json_encode($cachePayload, JSON_THROW_ON_ERROR));
        $ttl = max(1, $context->config->getCountCacheTtl());

        /** @var CacheFactory $cache */
        $cache = $container->make('cache');

        return (int) $cache->store()->remember($cacheKey, $ttl, fn (): int => $this->countExact($query));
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

        if (! $container->bound('config') || ! $container->bound('events')) {
            return;
        }

        /** @var ConfigRepository $repo */
        $repo = $container->make('config');

        if ($repo->get('tabula.observability.events', true) !== true) {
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
        if ($config->isDebug()) {
            return true;
        }

        $container = Container::getInstance();

        if (! $container->bound('config')) {
            return false;
        }

        /** @var ConfigRepository $repo */
        $repo = $container->make('config');

        return $repo->get('tabula.debug', false) === true;
    }
}
