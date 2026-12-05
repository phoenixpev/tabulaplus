<?php

declare(strict_types=1);

namespace Tabula\Sorting;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;
use Tabula\Enums\NullsPosition;

/**
 * Portable correlated subquery sort helpers avoiding SQL joins and duplicate rows.
 */
final class SortByRelation
{
    public static function belongsTo(string $relation, string $column, ?NullsPosition $nulls = null): Closure
    {
        return static function (Builder $query, string $direction) use ($relation, $column, $nulls): void {
            $dir = strtolower($direction) === 'desc' ? 'desc' : 'asc';
            $relationInstance = $query->getModel()->{$relation}();

            if (! $relationInstance instanceof BelongsTo) {
                throw new InvalidArgumentException(sprintf(
                    'SortByRelation::belongsTo() requires [%s] to be a BelongsTo relation on [%s].',
                    $relation,
                    $query->getModel()::class,
                ));
            }

            $related = $relationInstance->getRelated();
            $parentTable = $query->getModel()->getTable();
            $relatedTable = $related->getTable();

            /** @var Builder<Model> $subquery */
            $subquery = $related->newQuery();

            if ($relatedTable === $parentTable) {
                $alias = 'tabula_sort_rel';
                $subquery
                    ->from("{$relatedTable} as {$alias}")
                    ->select("{$alias}.{$column}")
                    ->whereColumn(
                        "{$alias}.{$relationInstance->getOwnerKeyName()}",
                        '=',
                        $relationInstance->getQualifiedForeignKeyName(),
                    )
                    ->limit(1);
            } else {
                $subquery
                    ->select($related->qualifyColumn($column))
                    ->whereColumn(
                        $relationInstance->getQualifiedOwnerKeyName(),
                        '=',
                        $relationInstance->getQualifiedForeignKeyName(),
                    )
                    ->limit(1);
            }

            if ($nulls !== null) {
                $driver = $query->getConnection()->getDriverName();
                $subBase = $subquery->toBase();
                $subSql = $subBase->toSql();
                $bindings = $subBase->getBindings();

                if (in_array($driver, ['pgsql', 'sqlite'], true)) {
                    $dirSql = strtoupper($dir);
                    $nullsSql = $nulls === NullsPosition::First ? 'NULLS FIRST' : 'NULLS LAST';
                    $query->orderByRaw("({$subSql}) {$dirSql} {$nullsSql}", $bindings);

                    return;
                }

                $whenNull = $nulls === NullsPosition::First ? 0 : 1;
                $whenNotNull = $nulls === NullsPosition::First ? 1 : 0;
                $query->orderByRaw("CASE WHEN ({$subSql}) IS NULL THEN {$whenNull} ELSE {$whenNotNull} END ASC", $bindings);
            }

            $query->orderBy($subquery, $dir);
        };
    }
}
