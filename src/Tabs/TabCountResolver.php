<?php

declare(strict_types=1);

namespace Tabula\Tabs;

use BackedEnum;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Tabula\Contracts\DataSource;
use Tabula\DataSources\EloquentDataSource;
use Tabula\Enums\TabCountMode;
use Tabula\Query\QueryCacheBuffer;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Support\JsonPathSql;
use UnitEnum;

/**
 * Computes tab badge counts against the active filtered base query (excluding the active tab),
 * batching matchesValue() tabs on the same column into a single GROUP BY SQL query.
 */
final class TabCountResolver
{
    private const string NULL_SENTINEL = '__TABULA_NULL__';

    /**
     * @param  list<TableTab>  $tabs
     * @param  DataSource<mixed>|null  $dataSource
     */
    public function preloadCache(
        TableQueryContext $context,
        array $tabs,
        QueryCacheBuffer $cacheBuffer,
        ?DataSource $dataSource = null,
    ): void {
        if (TableQueryEngine::shouldBypassReadConnection($context->request, $context->table, $context->config)) {
            return;
        }

        $mode = $context->config->getTabCountsMode();

        if ($mode === TabCountMode::None || $tabs === []) {
            return;
        }

        $authorizedTabs = array_values(array_filter(
            $tabs,
            static fn (TableTab $tab): bool => $tab->isAuthorized($context->request),
        ));

        if ($authorizedTabs === []) {
            return;
        }

        $customDataSource = $dataSource ?? $context->table->dataSource();

        if ($customDataSource !== null && ! $customDataSource instanceof EloquentDataSource) {
            return;
        }

        [$groupedByColumn, $individualTabs] = $this->partitionTabs($authorizedTabs, $mode);

        $keys = [];

        foreach ($groupedByColumn as $column => $columnTabs) {
            $ttl = $this->resolveMinCacheSeconds($columnTabs);

            if ($ttl !== null && $ttl > 0) {
                $keys[] = QueryCacheBuffer::buildScopedKey($context, 'tabula:tab_count:', 'group:'.$column, includeTab: false);
            }
        }

        foreach ($individualTabs as $tab) {
            $ttl = $tab->getCacheCountsSeconds();

            if ($ttl !== null && $ttl > 0) {
                $keys[] = QueryCacheBuffer::buildScopedKey($context, 'tabula:tab_count:', 'tab:'.$tab->getKey(), includeTab: false);
            }
        }

        if ($keys !== []) {
            $cacheBuffer->preloadMany($keys);
        }
    }

    /**
     * @param  list<TableTab>  $tabs
     * @param  DataSource<mixed>|null  $dataSource
     * @return array<string, int>
     */
    public function resolve(
        TableQueryEngine $engine,
        TableQueryContext $context,
        array $tabs,
        ?QueryCacheBuffer $cacheBuffer = null,
        ?DataSource $dataSource = null,
    ): array {
        $mode = $context->config->getTabCountsMode();

        if ($mode === TabCountMode::None || $tabs === []) {
            return [];
        }

        $authorizedTabs = array_values(array_filter(
            $tabs,
            static fn (TableTab $tab): bool => $tab->isAuthorized($context->request),
        ));

        if ($authorizedTabs === []) {
            return [];
        }

        $baseContext = $this->withoutActiveTab($context);
        $customDataSource = $dataSource ?? $context->table->dataSource();

        if ($customDataSource !== null && ! $customDataSource instanceof EloquentDataSource) {
            if (! $customDataSource->capabilities()->tabCounts) {
                return [];
            }

            return $customDataSource->tabCounts($baseContext, $authorizedTabs);
        }

        [$groupedByColumn, $individualTabs] = $this->partitionTabs($authorizedTabs, $mode);

        $ownBuffer = $cacheBuffer === null;
        $buffer = $cacheBuffer ?? new QueryCacheBuffer($context->table->name(), $context->config->getCacheStore());

        if ($ownBuffer) {
            $this->preloadCache($baseContext, $authorizedTabs, $buffer, $customDataSource);
        }

        $baseQuery = null;
        $getBaseQuery = static function () use (&$baseQuery, $engine, $baseContext): Builder {
            if ($baseQuery === null) {
                $baseQuery = $engine->buildScopedQuery($baseContext, forListing: false, applyTab: false);
            }

            return $baseQuery;
        };

        $counts = [];

        foreach ($groupedByColumn as $column => $columnTabs) {
            $cacheTtl = $this->resolveMinCacheSeconds($columnTabs);
            $groupedMap = $this->rememberIfConfigured(
                $baseContext,
                'group:'.$column,
                $cacheTtl,
                fn (): array => $this->queryGroupedColumnCounts($getBaseQuery(), $column),
                $buffer,
            );

            foreach ($columnTabs as $tab) {
                $valKey = $this->normalizeGroupKey($tab->getMatchValue());
                $counts[$tab->getKey()] = $groupedMap[$valKey] ?? 0;
            }
        }

        foreach ($individualTabs as $tab) {
            $cacheTtl = $tab->getCacheCountsSeconds();
            $counts[$tab->getKey()] = $this->rememberIfConfigured(
                $baseContext,
                'tab:'.$tab->getKey(),
                $cacheTtl,
                function () use ($getBaseQuery, $tab, $baseContext): int {
                    $tabQuery = clone $getBaseQuery();
                    $tab->apply($tabQuery, $baseContext);

                    return (int) $tabQuery->toBase()->getCountForPagination();
                },
                $buffer,
            );
        }

        if ($ownBuffer) {
            $buffer->flushWrites();
        }

        return $counts;
    }

    private function withoutActiveTab(TableQueryContext $context): TableQueryContext
    {
        $stateWithoutTab = new TableQueryState(
            page: $context->state->page,
            cursor: $context->state->cursor,
            perPage: $context->state->perPage,
            sort: $context->state->sort,
            search: $context->state->search,
            filters: $context->state->filters,
            tab: null,
            filterPresets: $context->state->filterPresets,
            groupBy: $context->state->groupBy,
            view: $context->state->view,
            mode: $context->state->mode,
            now: $context->state->now,
            timezone: $context->state->timezone,
        );

        return new TableQueryContext(
            table: $context->table,
            config: $context->config,
            state: $stateWithoutTab,
            request: $context->request,
            visibleColumns: $context->visibleColumns,
            visibleFilters: $context->visibleFilters,
            endpoint: $context->endpoint,
        );
    }

    /**
     * @param  list<TableTab>  $authorizedTabs
     * @return array{0: array<string, list<TableTab>>, 1: list<TableTab>}
     */
    private function partitionTabs(array $authorizedTabs, TabCountMode $mode): array
    {
        $groupedByColumn = [];
        $individualTabs = [];

        foreach ($authorizedTabs as $tab) {
            if ($tab->shouldIncludeInGroupedCounts()) {
                $col = $tab->getMatchColumn();

                if ($col !== null) {
                    if (! JsonPathSql::isJsonPath($col) && str_contains($col, '.')) {
                        $individualTabs[] = $tab;
                    } else {
                        $groupedByColumn[$col][] = $tab;
                    }
                }

                continue;
            }

            if ($mode === TabCountMode::Auto && $tab->shouldComputeIndividualCount()) {
                $individualTabs[] = $tab;
            }
        }

        return [$groupedByColumn, $individualTabs];
    }

    /**
     * @param  Builder<Model>  $baseQuery
     * @return array<string, int>
     */
    private function queryGroupedColumnCounts(Builder $baseQuery, string $column): array
    {
        $base = (clone $baseQuery)
            ->toBase()
            ->cloneWithout(['columns', 'orders', 'limit', 'offset'])
            ->cloneWithoutBindings(['select', 'order']);

        if (JsonPathSql::isJsonPath($column)) {
            $expr = JsonPathSql::extract($baseQuery, $column);
            $rows = $base
                ->selectRaw("{$expr} AS tabula_tab_val, COUNT(*) AS tabula_tab_count")
                ->groupByRaw($expr)
                ->get();
        } else {
            $qualified = $baseQuery->getModel()->qualifyColumn($column);
            $wrapped = $base->getGrammar()->wrap($qualified);
            $rows = $base
                ->selectRaw("{$wrapped} AS tabula_tab_val, COUNT(*) AS tabula_tab_count")
                ->groupBy($qualified)
                ->get();
        }

        $map = [];

        foreach ($rows as $row) {
            $key = $this->normalizeGroupKey($row->tabula_tab_val ?? null);
            $map[$key] = (int) ($row->tabula_tab_count ?? 0);
        }

        return $map;
    }

    private function normalizeGroupKey(mixed $value): string
    {
        if ($value === null) {
            return self::NULL_SENTINEL;
        }

        if ($value instanceof BackedEnum) {
            return (string) $value->value;
        }

        if ($value instanceof UnitEnum) {
            return $value->name;
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return (string) $value;
    }

    /**
     * @param  list<TableTab>  $tabs
     */
    private function resolveMinCacheSeconds(array $tabs): ?int
    {
        $ttls = [];

        foreach ($tabs as $tab) {
            $ttl = $tab->getCacheCountsSeconds();

            if ($ttl !== null && $ttl > 0) {
                $ttls[] = $ttl;
            }
        }

        return $ttls === [] ? null : min($ttls);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $resolver
     * @return T
     */
    private function rememberIfConfigured(
        TableQueryContext $context,
        string $segment,
        ?int $ttlSeconds,
        callable $resolver,
        ?QueryCacheBuffer $cacheBuffer = null,
    ): mixed {
        if ($ttlSeconds === null || $ttlSeconds <= 0) {
            return $resolver();
        }

        $container = Container::getInstance();

        if (! $container->bound('cache')) {
            return $resolver();
        }

        $cacheKey = QueryCacheBuffer::buildScopedKey($context, 'tabula:tab_count:', $segment, includeTab: false);

        if ($cacheBuffer === null) {
            $buffer = new QueryCacheBuffer($context->table->name(), $context->config->getCacheStore());

            if (! TableQueryEngine::shouldBypassReadConnection($context->request, $context->table, $context->config)) {
                $buffer->preload($cacheKey);
            }

            $value = $buffer->resolveOrDefer($cacheKey, $ttlSeconds, $resolver);
            $buffer->flushWrites();

            return $value;
        }

        return $cacheBuffer->resolveOrDefer($cacheKey, $ttlSeconds, $resolver);
    }
}
