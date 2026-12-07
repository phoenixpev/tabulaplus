<?php

declare(strict_types=1);

namespace Tabula\DataSources;

use Closure;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Tabula\Contracts\DataSource;
use Tabula\Contracts\DataSourceCapabilities;
use Tabula\Contracts\DataSourceResult;
use Tabula\Enums\PaginationMode;
use Tabula\Query\TableQueryContext;

/**
 * Laravel Scout DataSource adapter with zero hard Scout dependency, strict allowlisting, and bounded Eloquent hydration.
 *
 * @template TRow of mixed = Model
 *
 * @implements DataSource<TRow>
 */
class ScoutDataSource implements DataSource
{
    /** @var list<string> */
    protected array $engineFilterableColumns = [];

    /** @var list<string> */
    protected array $engineSortableColumns = [];

    protected int $hydrateUpTo = 1000;

    protected ?Closure $eloquentBaseQuery = null;

    protected string $keyColumn = 'id';

    /**
     * @param  class-string<Model>|Closure(string, TableQueryContext): object  $source
     */
    public function __construct(
        protected readonly string|Closure $source,
    ) {}

    /**
     * @param  class-string<Model>|Closure(string, TableQueryContext): object  $source
     */
    public static function make(string|Closure $source): static
    {
        return new static($source);
    }

    /**
     * @param  list<string>  $columns
     */
    public function engineFilterable(array $columns): static
    {
        $this->engineFilterableColumns = array_values(array_map('strval', $columns));

        return $this;
    }

    /**
     * @param  list<string>  $columns
     */
    public function engineSortable(array $columns): static
    {
        $this->engineSortableColumns = array_values(array_map('strval', $columns));

        return $this;
    }

    public function hydrateEloquentUpTo(int $maxIds = 1000, ?Closure $baseQuery = null): static
    {
        $this->hydrateUpTo = max(0, $maxIds);

        if ($baseQuery !== null) {
            $this->eloquentBaseQuery = $baseQuery;
        }

        return $this;
    }

    public function keyColumn(string $column): static
    {
        $this->keyColumn = $column;

        return $this;
    }

    public function capabilities(): DataSourceCapabilities
    {
        return new DataSourceCapabilities(
            offsetPagination: true,
            simplePagination: true,
            cursorPagination: false,
            grouping: false,
            summaries: false,
            tabCounts: false,
            charts: false,
            distinctOptions: false,
            jsonPaths: false,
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
        $term = trim($queryContext->state->search);
        $perPage = max(1, $queryContext->state->perPage);
        $page = max(1, $queryContext->state->page);
        $mode = match ($queryContext->config->getPaginationMode()) {
            PaginationMode::Simple => PaginationMode::Simple,
            PaginationMode::None => PaginationMode::None,
            default => PaginationMode::Offset,
        };

        $scoutBuilder = $this->createScoutBuilder($term, $queryContext);

        // Apply allowlisted engine filters strictly.
        foreach ($queryContext->state->filters as $filterKey => $filterValue) {
            if ($filterValue === null || $filterValue === '' || $filterValue === []) {
                continue;
            }

            if (! in_array($filterKey, $this->engineFilterableColumns, true)) {
                continue;
            }

            if (is_scalar($filterValue) && method_exists($scoutBuilder, 'where')) {
                $scoutBuilder = $scoutBuilder->where($filterKey, $filterValue);
            } elseif (is_array($filterValue) && method_exists($scoutBuilder, 'whereIn')) {
                $scoutBuilder = $scoutBuilder->whereIn($filterKey, array_values($filterValue));
            }
        }

        // Apply allowlisted engine sorts strictly.
        foreach ($queryContext->state->sort as $sortClause) {
            if (! in_array($sortClause->column, $this->engineSortableColumns, true)) {
                continue;
            }

            if (method_exists($scoutBuilder, 'orderBy')) {
                $scoutBuilder = $scoutBuilder->orderBy($sortClause->column, $sortClause->direction);
            }
        }

        // Hydrate Eloquent models up to bounded max IDs while preserving Scout hit relevance ordering.
        if ($this->hydrateUpTo > 0 && $this->canHydrateEloquent($queryContext) && method_exists($scoutBuilder, 'keys')) {
            $keyProbeBuilder = clone $scoutBuilder;

            if (method_exists($keyProbeBuilder, 'take')) {
                $keyProbeBuilder = $keyProbeBuilder->take($this->hydrateUpTo + 1);
            }

            $keysCollection = collect($keyProbeBuilder->keys())->values();

            if ($keysCollection->count() <= $this->hydrateUpTo) {
                $ids = $keysCollection->all();

                if ($mode === PaginationMode::None) {
                    if ($queryContext->config->isVirtualized()) {
                        $offset = max(0, $queryContext->state->rangeOffset ?? 0);
                        $limit = max(1, $queryContext->state->rangeLimit ?? $queryContext->config->getVirtualChunkSize());
                        $total = count($ids);
                        $sliceIds = $offset < $total ? array_slice($ids, $offset, $limit) : [];
                        /** @var Collection<int, TRow> $rows */
                        $rows = $this->hydrateIdsInOrder($queryContext, $sliceIds);

                        return $this->virtualizedUnpaginatedResult($rows, $offset, $limit, $total);
                    }

                    /** @var Collection<int, TRow> $rows */
                    $rows = $this->hydrateIdsInOrder($queryContext, $ids);

                    return $this->unpaginatedResult($rows);
                }

                $total = count($ids);
                $lastPage = max(1, (int) ceil($total / $perPage));
                $effectivePage = $queryContext->config->shouldClampOutOfRangePage() && $page > $lastPage
                    ? $lastPage
                    : $page;
                $pageIds = array_slice($ids, ($effectivePage - 1) * $perPage, $perPage);

                /** @var Collection<int, TRow> $rows */
                $rows = $this->hydrateIdsInOrder($queryContext, $pageIds);
                $count = $rows->count();
                $from = $count > 0 ? (($effectivePage - 1) * $perPage) + 1 : null;
                $to = $count > 0 ? ($from + $count - 1) : null;

                return new DataSourceResult(
                    rows: $rows,
                    mode: $mode,
                    currentPage: $mode === PaginationMode::Simple ? $page : $effectivePage,
                    perPage: $perPage,
                    total: $mode === PaginationMode::Simple ? null : $total,
                    lastPage: $mode === PaginationMode::Simple ? null : $lastPage,
                    from: $from,
                    to: $to,
                    hasMore: $effectivePage < $lastPage,
                    hasPrevious: $effectivePage > 1,
                );
            }
        }

        if ($mode === PaginationMode::None) {
            if ($queryContext->config->isVirtualized()) {
                $offset = max(0, $queryContext->state->rangeOffset ?? 0);
                $limit = max(1, $queryContext->state->rangeLimit ?? $queryContext->config->getVirtualChunkSize());

                if (method_exists($scoutBuilder, 'get')) {
                    /** @var Collection<int, TRow> $allRows */
                    $allRows = collect($scoutBuilder->get())->values();
                    $total = $allRows->count();
                    /** @var Collection<int, TRow> $rows */
                    $rows = $offset < $total
                        ? $allRows->slice($offset, $limit)->values()
                        : new Collection;

                    return $this->virtualizedUnpaginatedResult($rows, $offset, $limit, $total);
                }

                $firstPageIndex = intdiv($offset, $limit);
                $lastPageIndex = intdiv($offset + $limit - 1, $limit);
                $firstPaginator = $scoutBuilder->paginate($limit, 'page', $firstPageIndex + 1);
                $total = method_exists($firstPaginator, 'total') ? (int) $firstPaginator->total() : 0;

                if ($offset >= $total && method_exists($firstPaginator, 'total')) {
                    /** @var Collection<int, TRow> $emptyRows */
                    $emptyRows = new Collection;

                    return $this->virtualizedUnpaginatedResult($emptyRows, $offset, $limit, $total);
                }

                $combined = collect($firstPaginator->items())->values()->all();

                if ($lastPageIndex > $firstPageIndex) {
                    $secondPaginator = $scoutBuilder->paginate($limit, 'page', $lastPageIndex + 1);

                    foreach ($secondPaginator->items() as $item) {
                        $combined[] = $item;
                    }
                }

                if (! method_exists($firstPaginator, 'total')) {
                    $total = count($combined);
                }

                $localOffset = $offset - ($firstPageIndex * $limit);
                /** @var Collection<int, TRow> $rows */
                $rows = collect(array_slice($combined, $localOffset, $limit))->values();

                return $this->virtualizedUnpaginatedResult($rows, $offset, $limit, $total);
            }

            if (method_exists($scoutBuilder, 'get')) {
                /** @var Collection<int, TRow> $rows */
                $rows = collect($scoutBuilder->get())->values();
            } else {
                $fallbackPerPage = $this->hydrateUpTo > 0 ? $this->hydrateUpTo : 1000;
                $paginator = $scoutBuilder->paginate($fallbackPerPage, 'page', 1);
                /** @var Collection<int, TRow> $rows */
                $rows = collect($paginator->items())->values();
            }

            return $this->unpaginatedResult($rows);
        }

        // Direct Scout pagination when > hydrateEloquentUpTo or no Eloquent hydration.
        $paginator = method_exists($scoutBuilder, 'simplePaginate') && $mode === PaginationMode::Simple
            ? $scoutBuilder->simplePaginate($perPage, 'page', $page)
            : $scoutBuilder->paginate($perPage, 'page', $page);

        /** @var Collection<int, TRow> $rows */
        $rows = collect($paginator->items());
        $count = $rows->count();
        $currentPage = method_exists($paginator, 'currentPage') ? (int) $paginator->currentPage() : $page;
        $total = $mode === PaginationMode::Offset && method_exists($paginator, 'total') ? (int) $paginator->total() : null;
        $lastPage = $mode === PaginationMode::Offset && method_exists($paginator, 'lastPage') ? (int) $paginator->lastPage() : null;
        $from = $count > 0 ? (($currentPage - 1) * $perPage) + 1 : null;
        $to = $count > 0 ? ($from + $count - 1) : null;

        return new DataSourceResult(
            rows: $rows,
            mode: $mode,
            currentPage: $currentPage,
            perPage: $perPage,
            total: $total,
            lastPage: $lastPage,
            from: $from,
            to: $to,
            hasMore: method_exists($paginator, 'hasMorePages') ? (bool) $paginator->hasMorePages() : false,
            hasPrevious: $currentPage > 1,
        );
    }

    /**
     * @return TRow|null
     */
    public function findRow(string $rowKey, object $context): mixed
    {
        $queryContext = $this->assertQueryContext($context);
        $eloquent = $this->resolveEloquentBuilder($queryContext);

        if ($eloquent !== null) {
            $col = $eloquent->getModel()->qualifyColumn($queryContext->config->getRowKey());

            /** @var TRow|null $row */
            $row = $eloquent->where($col, $rowKey)->first();

            return $row;
        }

        return null;
    }

    /**
     * @return iterable<int, TRow>
     */
    public function cursor(object $context): iterable
    {
        return $this->execute($context)->rows;
    }

    /**
     * @param  array<int|string, mixed>  $summaries
     * @return array<string, mixed>
     */
    public function summarize(object $context, array $summaries): array
    {
        $this->assertQueryContext($context);

        return [];
    }

    /**
     * @param  array<int|string, mixed>  $summaries
     * @return list<array<string, mixed>>
     */
    public function groupCounts(object $context, object $group, array $summaries): array
    {
        $this->assertQueryContext($context);

        return [];
    }

    /**
     * @param  list<mixed>  $tabs
     * @return array<string, int>
     */
    public function tabCounts(object $context, array $tabs): array
    {
        $this->assertQueryContext($context);

        return [];
    }

    /**
     * @param  list<mixed>  $charts
     * @return array<string, mixed>
     */
    public function chartSeries(object $context, array $charts): array
    {
        $this->assertQueryContext($context);

        return [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function distinctOptions(object $context, string $column, string $search, int $limit): array
    {
        $this->assertQueryContext($context);

        return [];
    }

    private function createScoutBuilder(string $term, TableQueryContext $context): object
    {
        if ($this->source instanceof Closure) {
            $builder = ($this->source)($term, $context);

            if (! is_object($builder)) {
                throw new InvalidArgumentException('ScoutDataSource callback must return a Scout search builder object.');
            }

            return $builder;
        }

        if (! method_exists($this->source, 'search')) {
            throw new InvalidArgumentException("Model [{$this->source}] does not define a search() method for ScoutDataSource.");
        }

        return ($this->source)::search($term);
    }

    private function canHydrateEloquent(TableQueryContext $context): bool
    {
        return $this->resolveEloquentBuilder($context) !== null;
    }

    /**
     * @return EloquentBuilder<Model>|null
     */
    private function resolveEloquentBuilder(TableQueryContext $context): ?EloquentBuilder
    {
        if ($this->eloquentBaseQuery !== null) {
            $q = ($this->eloquentBaseQuery)($context);

            return $q instanceof EloquentBuilder ? $q : null;
        }

        if (is_string($this->source) && is_subclass_of($this->source, Model::class)) {
            return ($this->source)::query();
        }

        return null;
    }

    /**
     * @param  list<mixed>  $orderedIds
     * @return Collection<int, mixed>
     */
    private function hydrateIdsInOrder(TableQueryContext $context, array $orderedIds): Collection
    {
        if ($orderedIds === []) {
            return new Collection;
        }

        $eloquent = $this->resolveEloquentBuilder($context);

        if ($eloquent === null) {
            return new Collection;
        }

        $keyCol = $this->keyColumn !== '' ? $this->keyColumn : $context->config->getRowKey();
        $qualifiedKey = $eloquent->getModel()->qualifyColumn($keyCol);
        $models = [];

        if (count($orderedIds) <= 500) {
            $models = $eloquent->whereIn($qualifiedKey, $orderedIds)->get()->all();
        } else {
            foreach (array_chunk($orderedIds, 500) as $idChunk) {
                foreach ((clone $eloquent)->whereIn($qualifiedKey, $idChunk)->get() as $model) {
                    $models[] = $model;
                }
            }
        }

        $byId = [];

        foreach ($models as $model) {
            $byId[(string) $model->getAttribute($keyCol)] = $model;
        }

        $ordered = [];

        foreach ($orderedIds as $id) {
            if (isset($byId[(string) $id])) {
                $ordered[] = $byId[(string) $id];
            }
        }

        return new Collection($ordered);
    }

    /**
     * @param  Collection<int, TRow>  $rows
     * @return DataSourceResult<TRow>
     */
    private function virtualizedUnpaginatedResult(Collection $rows, int $offset, int $limit, int $total): DataSourceResult
    {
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

    /**
     * @param  Collection<int, TRow>  $rows
     * @return DataSourceResult<TRow>
     */
    private function unpaginatedResult(Collection $rows): DataSourceResult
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
        );
    }

    private function assertQueryContext(object $context): TableQueryContext
    {
        if (! $context instanceof TableQueryContext) {
            throw new InvalidArgumentException(sprintf(
                'ScoutDataSource expects a %s context, %s given.',
                TableQueryContext::class,
                $context::class,
            ));
        }

        return $context;
    }
}
