<?php

declare(strict_types=1);

namespace Tabula\Query;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Tabula\Contracts\DataSourceResult;
use Tabula\Enums\NullsPosition;

/**
 * Shared SQL sorting, coalescing, query-stripping, and virtualized deferred-join pagination helpers.
 *
 * @internal
 */
final class SqlQueryHelpers
{
    /**
     * Clone the underlying base QueryBuilder with columns, orders, limit, and offset stripped.
     *
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     */
    public static function stripOrderingAndSelects(EloquentBuilder|QueryBuilder $query): QueryBuilder
    {
        $base = $query instanceof EloquentBuilder ? (clone $query)->toBase() : (clone $query);

        return $base
            ->cloneWithout(['columns', 'orders', 'limit', 'offset'])
            ->cloneWithoutBindings(['select', 'order']);
    }

    /**
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     * @param  list<mixed>  $bindings
     */
    public static function applyPortableRawNullsSort(
        EloquentBuilder|QueryBuilder $query,
        string $wrappedExpression,
        string $direction,
        ?NullsPosition $nulls,
        array $bindings = [],
    ): void {
        $dirSql = strtoupper($direction);

        if ($nulls === null) {
            $query->orderByRaw("{$wrappedExpression} {$dirSql}", $bindings);

            return;
        }

        $driver = $query->getConnection()->getDriverName();

        if (in_array($driver, ['pgsql', 'sqlite'], true)) {
            $nullsSql = $nulls === NullsPosition::First ? 'NULLS FIRST' : 'NULLS LAST';
            $query->orderByRaw("{$wrappedExpression} {$dirSql} {$nullsSql}", $bindings);

            return;
        }

        $whenNull = $nulls === NullsPosition::First ? 0 : 1;
        $whenNotNull = $nulls === NullsPosition::First ? 1 : 0;

        $query->orderByRaw("CASE WHEN {$wrappedExpression} IS NULL THEN {$whenNull} ELSE {$whenNotNull} END ASC", $bindings);
        $query->orderByRaw("{$wrappedExpression} {$dirSql}", $bindings);
    }

    /**
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     */
    public static function buildCoalesceSql(
        EloquentBuilder|QueryBuilder $query,
        string $wrappedExpression,
        mixed $fallback,
    ): string {
        if (is_int($fallback) || is_float($fallback)) {
            $literal = (string) $fallback;
        } elseif (is_bool($fallback)) {
            $literal = $fallback ? '1' : '0';
        } elseif ($fallback === null) {
            $literal = 'NULL';
        } else {
            $grammar = $query instanceof EloquentBuilder
                ? $query->getQuery()->getGrammar()
                : $query->getGrammar();
            $literal = $grammar->quoteString((string) $fallback);
        }

        return "COALESCE({$wrappedExpression}, {$literal})";
    }

    /**
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     */
    public static function ensureBaseStarSelect(EloquentBuilder|QueryBuilder $query): void
    {
        if ($query instanceof EloquentBuilder) {
            if ($query->getQuery()->columns === null) {
                $query->select([$query->getModel()->qualifyColumn('*')]);
            }

            return;
        }

        if ($query->columns === null) {
            $qualifier = self::resolveFromQualifier($query);

            if ($qualifier !== null && $qualifier !== '') {
                $query->select(["{$qualifier}.*"]);
            } else {
                $query->select([is_string($query->from) && $query->from !== '' ? "{$query->from}.*" : '*']);
            }
        }
    }

    /**
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     */
    public static function innerQueryNeedsListingSelects(EloquentBuilder|QueryBuilder $query, TableQueryContext $context): bool
    {
        $base = $query instanceof EloquentBuilder ? $query->getQuery() : $query;

        if (($base->groups !== null && $base->groups !== [])
            || ($base->havings !== null && $base->havings !== [])
            || (bool) $base->distinct) {
            return true;
        }

        if ($context->state->sort !== []) {
            $sortableByKey = [];

            foreach ($context->visibleColumns as $column) {
                if ($column->isSortable()) {
                    $sortableByKey[$column->getKey()] = $column;
                }
            }

            foreach ($context->state->sort as $clause) {
                $column = $sortableByKey[$clause->column] ?? null;

                if ($column !== null && ($column->isSubqueryAlias() || $column->getSortCallback() !== null)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Table name or alias usable to qualify columns of the base FROM clause.
     */
    public static function resolveFromQualifier(QueryBuilder $query): ?string
    {
        if (! is_string($query->from)) {
            return null;
        }

        $trimmed = trim($query->from);

        if (preg_match('/\s+as\s+([A-Za-z_][A-Za-z0-9_]*)\s*$/i', $trimmed, $matches) === 1) {
            return $matches[1];
        }

        if (preg_match('/^[A-Za-z_][A-Za-z0-9_.]*\s+([A-Za-z_][A-Za-z0-9_]*)$/', $trimmed, $matches) === 1) {
            return $matches[1];
        }

        if (preg_match('/^[A-Za-z_][A-Za-z0-9_.]*$/', $trimmed) === 1) {
            return $trimmed;
        }

        return null;
    }

    /**
     * Execute virtualized range loading via a two-step deferred join (PK inner slice + outer WHERE IN).
     *
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     * @param  callable(): int  $resolveTotal
     * @return DataSourceResult<mixed>
     */
    public static function paginateVirtualized(
        EloquentBuilder|QueryBuilder $query,
        TableQueryContext $context,
        string $plainKey,
        string $qualifiedKey,
        callable $resolveTotal,
        ?DebugTelemetryCollector $collector = null,
    ): DataSourceResult {
        $config = $context->config;
        $offset = max(0, $context->state->rangeOffset ?? 0);
        $limit = max(1, $context->state->rangeLimit ?? $config->getVirtualChunkSize());
        $total = (int) ($collector !== null ? $collector->measureStage('count_ms', $resolveTotal) : $resolveTotal());

        if ($total === 0 || $offset >= $total) {
            $empty = $query instanceof EloquentBuilder
                ? $query->getModel()->newCollection()
                : new Collection;

            return DataSourceResult::virtualRange($empty, $offset, $limit, $total);
        }

        $base = $query instanceof EloquentBuilder ? $query->getQuery() : $query;

        if ((bool) $base->distinct) {
            // DISTINCT cannot be sliced by key alone (ORDER BY columns must stay selected on
            // PostgreSQL/MySQL), so read the window directly instead of using a deferred join.
            $windowRows = $query instanceof EloquentBuilder
                ? (clone $query)->offset($offset)->limit($limit)->get()
                : (clone $query)->offset($offset)->limit($limit)->get()->values();

            return DataSourceResult::virtualRange($windowRows, $offset, $limit, $total);
        }

        $orderedIds = self::sliceOrderedKeys($query, $context, $plainKey, $qualifiedKey, $offset, $limit);

        if ($orderedIds === []) {
            $rows = $query instanceof EloquentBuilder
                ? $query->getModel()->newCollection()
                : new Collection;

            return DataSourceResult::virtualRange($rows, $offset, $limit, $total);
        }

        $fetched = self::fetchOuterRowsByKeys($query, $qualifiedKey, $orderedIds);
        $byId = [];

        foreach ($fetched as $item) {
            $byId[(string) data_get($item, $plainKey)] = $item;
        }

        $ordered = [];

        foreach ($orderedIds as $id) {
            $key = (string) $id;

            if (isset($byId[$key])) {
                $ordered[] = $byId[$key];
            }
        }

        $rows = $query instanceof EloquentBuilder
            ? $query->getModel()->newCollection($ordered)
            : new Collection($ordered);

        return DataSourceResult::virtualRange($rows, $offset, $limit, $total);
    }

    /**
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     * @return list<mixed>
     */
    private static function sliceOrderedKeys(
        EloquentBuilder|QueryBuilder $query,
        TableQueryContext $context,
        string $plainKey,
        string $qualifiedKey,
        int $offset,
        int $limit,
    ): array {
        $needsListing = self::innerQueryNeedsListingSelects($query, $context);

        if ($query instanceof EloquentBuilder) {
            if (! $needsListing) {
                return (clone $query)
                    ->setEagerLoads([])
                    ->toBase()
                    ->cloneWithout(['columns'])
                    ->cloneWithoutBindings(['select'])
                    ->select([$qualifiedKey])
                    ->offset($offset)
                    ->limit($limit)
                    ->pluck($plainKey)
                    ->all();
            }

            $inner = (clone $query)->setEagerLoads([]);
            $innerBase = $inner->getQuery();

            if ($innerBase->columns === null) {
                $inner->select([$qualifiedKey]);
            } elseif (! in_array($qualifiedKey, $innerBase->columns, true)) {
                $inner->addSelect([$qualifiedKey]);
            }

            return $inner
                ->toBase()
                ->offset($offset)
                ->limit($limit)
                ->get()
                ->pluck($plainKey)
                ->all();
        }

        if (! $needsListing) {
            return (clone $query)
                ->cloneWithout(['columns'])
                ->cloneWithoutBindings(['select'])
                ->select([$qualifiedKey])
                ->offset($offset)
                ->limit($limit)
                ->pluck($plainKey)
                ->all();
        }

        $inner = clone $query;

        if ($inner->columns === null) {
            $inner->select([$qualifiedKey]);
        } elseif (! in_array($qualifiedKey, $inner->columns, true)) {
            $inner->addSelect([$qualifiedKey]);
        }

        return $inner
            ->offset($offset)
            ->limit($limit)
            ->get()
            ->pluck($plainKey)
            ->all();
    }

    /**
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     * @param  list<mixed>  $orderedIds
     * @return list<mixed>
     */
    private static function fetchOuterRowsByKeys(
        EloquentBuilder|QueryBuilder $query,
        string $qualifiedKey,
        array $orderedIds,
    ): array {
        if ($query instanceof EloquentBuilder) {
            $outerQuery = clone $query;
            $outerBase = $outerQuery->getQuery()
                ->cloneWithout(['orders', 'limit', 'offset'])
                ->cloneWithoutBindings(['order']);

            if ($outerBase->columns === null && $outerBase->joins !== null && $outerBase->joins !== []) {
                $outerBase->select([$query->getModel()->qualifyColumn('*')]);
            }

            $outerQuery->setQuery($outerBase);

            if (count($orderedIds) <= 500) {
                return $outerQuery->whereIn($qualifiedKey, $orderedIds)->get()->all();
            }

            $models = [];

            foreach (array_chunk($orderedIds, 500) as $idChunk) {
                foreach ((clone $outerQuery)->whereIn($qualifiedKey, $idChunk)->get() as $model) {
                    $models[] = $model;
                }
            }

            return $models;
        }

        $outerBase = (clone $query)
            ->cloneWithout(['orders', 'limit', 'offset'])
            ->cloneWithoutBindings(['order']);

        if ($outerBase->columns === null && $outerBase->joins !== null && $outerBase->joins !== []) {
            $fromQualifier = self::resolveFromQualifier($outerBase);

            if ($fromQualifier !== null) {
                $outerBase->select(["{$fromQualifier}.*"]);
            }
        }

        if (count($orderedIds) <= 500) {
            return $outerBase->whereIn($qualifiedKey, $orderedIds)->get()->all();
        }

        $items = [];

        foreach (array_chunk($orderedIds, 500) as $idChunk) {
            foreach ((clone $outerBase)->whereIn($qualifiedKey, $idChunk)->get() as $item) {
                $items[] = $item;
            }
        }

        return $items;
    }
}
