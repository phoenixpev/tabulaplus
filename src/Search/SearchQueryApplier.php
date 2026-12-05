<?php

declare(strict_types=1);

namespace Tabula\Search;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Tabula\Columns\Column;
use Tabula\Enums\SearchMode;
use Tabula\Query\TableQueryContext;
use Tabula\Support\JsonPathSql;

/**
 * Applies wildcard-escaped, driver-portable global search clauses inside a nested OR group.
 */
final class SearchQueryApplier
{
    /**
     * @param  Builder<Model>  $query
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  list<string>  $hiddenColumnKeys
     */
    public function apply(
        Builder $query,
        SearchConfig $config,
        string $term,
        array $visibleColumns,
        TableQueryContext $context,
        array $hiddenColumnKeys = [],
    ): void {
        $trimmed = trim($term);

        if ($trimmed === '' || mb_strlen($trimmed, 'UTF-8') < $config->getMinLength()) {
            return;
        }

        $customQuery = $config->getQueryCallback();

        if ($customQuery !== null) {
            $customQuery($query, $trimmed, $context);

            return;
        }

        $targets = $this->resolveTargets($config, $visibleColumns, $hiddenColumnKeys);

        if ($targets === []) {
            return;
        }

        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $trimmed);
        $mode = $config->getMode();
        $pattern = match ($mode) {
            SearchMode::Contains, SearchMode::Custom => "%{$escaped}%",
            SearchMode::StartsWith => "{$escaped}%",
            SearchMode::Exact => $escaped,
        };

        $query->where(function (Builder $nested) use ($targets, $mode, $pattern, $trimmed, $context): void {
            $isFirst = true;

            foreach ($targets as $target) {
                $boolean = $isFirst ? 'and' : 'or';
                $isFirst = false;

                if ($target['callback'] !== null) {
                    $callback = $target['callback'];
                    $nested->where(
                        static function (Builder $sub) use ($callback, $trimmed, $context): void {
                            $callback($sub, $trimmed, $context);
                        },
                        boolean: $boolean,
                    );

                    continue;
                }

                if ($target['jsonPath'] !== null) {
                    $expr = JsonPathSql::extract($nested, $target['jsonPath']);
                    $this->applyExpressionMatch($nested, $expr, $mode, $pattern, $trimmed, $boolean);

                    continue;
                }

                $attribute = $target['attribute'];

                if (str_contains($attribute, '.')) {
                    $pos = (int) strrpos($attribute, '.');
                    $relation = substr($attribute, 0, $pos);
                    $field = substr($attribute, $pos + 1);

                    $callback = function (Builder $relQuery) use ($field, $mode, $pattern, $trimmed): void {
                        $this->applyColumnMatch(
                            $relQuery,
                            $relQuery->getModel()->qualifyColumn($field),
                            $mode,
                            $pattern,
                            $trimmed,
                            'and',
                        );
                    };

                    if ($boolean === 'or') {
                        $nested->orWhereHas($relation, $callback);
                    } else {
                        $nested->whereHas($relation, $callback);
                    }

                    continue;
                }

                $this->applyColumnMatch(
                    $nested,
                    $nested->getModel()->qualifyColumn($attribute),
                    $mode,
                    $pattern,
                    $trimmed,
                    $boolean,
                );
            }
        });
    }

    /**
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  list<string>  $hiddenColumnKeys
     * @return list<array{attribute: string, jsonPath: string|null, callback: Closure|null}>
     */
    private function resolveTargets(SearchConfig $config, array $visibleColumns, array $hiddenColumnKeys): array
    {
        $byKey = [];

        foreach ($visibleColumns as $column) {
            $byKey[$column->getKey()] = $column;
        }

        $targets = [];

        if (! $config->isAuto() && $config->getColumns() !== []) {
            foreach ($config->getColumns() as $columnKey) {
                if (in_array($columnKey, $hiddenColumnKeys, true)) {
                    continue;
                }

                if (isset($byKey[$columnKey])) {
                    $column = $byKey[$columnKey];
                    $targets[] = [
                        'attribute' => $column->getAttribute(),
                        'jsonPath' => $column->getJsonPath(),
                        'callback' => $column->getSearchCallback(),
                    ];

                    continue;
                }

                $targets[] = [
                    'attribute' => $columnKey,
                    'jsonPath' => JsonPathSql::isJsonPath($columnKey) ? $columnKey : null,
                    'callback' => null,
                ];
            }

            return $targets;
        }

        foreach ($visibleColumns as $column) {
            if (! $column->isSearchable()) {
                continue;
            }

            $targets[] = [
                'attribute' => $column->getAttribute(),
                'jsonPath' => $column->getJsonPath(),
                'callback' => $column->getSearchCallback(),
            ];
        }

        return $targets;
    }

    /**
     * @param  Builder<Model>  $query
     */
    private function applyColumnMatch(
        Builder $query,
        string $qualifiedColumn,
        SearchMode $mode,
        string $pattern,
        string $trimmed,
        string $boolean,
    ): void {
        $wrapped = $query->getQuery()->getGrammar()->wrap($qualifiedColumn);
        $this->applyExpressionMatch($query, $wrapped, $mode, $pattern, $trimmed, $boolean);
    }

    /**
     * @param  Builder<Model>  $query
     */
    private function applyExpressionMatch(
        Builder $query,
        string $wrappedExpression,
        SearchMode $mode,
        string $pattern,
        string $trimmed,
        string $boolean,
    ): void {
        $driver = $query->getConnection()->getDriverName();
        $method = $boolean === 'or' ? 'orWhereRaw' : 'whereRaw';

        if ($driver === 'pgsql') {
            $query->{$method}("{$wrappedExpression} ILIKE ? ESCAPE '\\'", [$pattern]);

            return;
        }

        if ($mode === SearchMode::Exact) {
            $query->{$method}("LOWER({$wrappedExpression}) = ?", [mb_strtolower($trimmed, 'UTF-8')]);

            return;
        }

        $query->{$method}(
            "LOWER({$wrappedExpression}) LIKE ? ESCAPE '\\'",
            [mb_strtolower($pattern, 'UTF-8')],
        );
    }
}
