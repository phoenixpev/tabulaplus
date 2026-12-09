<?php

declare(strict_types=1);

namespace Tabula\Tree;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Grammars\Grammar;
use Illuminate\Support\Collection;
use Tabula\Enums\Aggregate;
use Tabula\Enums\TreeRollupScope;
use Tabula\Enums\TreeStorage;
use Tabula\Query\SqlQueryHelpers;
use Tabula\Query\TableQueryContext;
use Tabula\Views\Modes\TreeGridView;

/**
 * Compiles and executes dialect-safe (sqlite, mysql, mariadb, pgsql) recursive CTEs,
 * materialized-path lookups, and nested-set queries strictly inside $table->query() scope.
 *
 * @internal
 */
final class TreeQueryCompiler
{
    /**
     * Compile the non-recursive `scoped_nodes` subquery preserving all global scopes,
     * tenant predicates, beforeQuery hooks, and authorized tab conditions.
     *
     * @param  EloquentBuilder<Model>  $baseQuery
     * @param  list<string>  $requiredColumns
     * @return array{sql: string, bindings: list<mixed>, driver: string, grammar: Grammar}
     */
    public function compileScopedNodesSubquery(EloquentBuilder $baseQuery, array $requiredColumns): array
    {
        $model = $baseQuery->getModel();
        $connection = $baseQuery->getConnection();
        $driver = $connection->getDriverName();
        $grammar = $connection->getQueryGrammar();

        $uniqueCols = array_values(array_unique(array_filter(
            $requiredColumns,
            static fn (string $col): bool => $col !== '',
        )));

        $rawBase = (clone $baseQuery)->toBase();
        $hasComplexClauses = ! empty($rawBase->groups)
            || ! empty($rawBase->havings)
            || (bool) $rawBase->distinct
            || ! empty($rawBase->unions);

        if ($hasComplexClauses) {
            $inner = (clone $baseQuery)
                ->setEagerLoads([])
                ->toBase()
                ->cloneWithout(['orders', 'limit', 'offset'])
                ->cloneWithoutBindings(['order']);

            if ($inner->columns === null) {
                $inner->select([$model->qualifyColumn('*')]);
            }

            $wrappedCols = array_map(
                static fn (string $col): string => '_tabula_inner.'.$grammar->wrap($col).' AS '.$grammar->wrap($col),
                $uniqueCols,
            );

            $sql = 'SELECT '.implode(', ', $wrappedCols).' FROM ('.$inner->toSql().') AS '.$grammar->wrap('_tabula_inner');

            return [
                'sql' => $sql,
                'bindings' => array_values($inner->getBindings()),
                'driver' => $driver,
                'grammar' => $grammar,
            ];
        }

        $stripped = SqlQueryHelpers::stripOrderingAndSelects((clone $baseQuery)->setEagerLoads([]));
        $selects = [];

        foreach ($uniqueCols as $col) {
            TreeGridView::assertValidIdentifier($col, 'CTE column');
            $selects[] = $model->qualifyColumn($col).' as '.$col;
        }

        $stripped->select($selects);

        return [
            'sql' => $stripped->toSql(),
            'bindings' => array_values($stripped->getBindings()),
            'driver' => $driver,
            'grammar' => $grammar,
        ];
    }

    /**
     * Fetch direct child counts for a batch of parent primary keys in a single tenant-scoped query.
     *
     * @param  EloquentBuilder<Model>  $baseQuery
     * @param  list<string|int>  $parentIds
     * @return array<string, int>
     */
    public function fetchChildCounts(
        EloquentBuilder $baseQuery,
        TreeGridView $view,
        array $parentIds,
        string $rowKey,
    ): array {
        if ($parentIds === []) {
            return [];
        }

        $storage = $view->getStorage();
        $connection = $baseQuery->getConnection();
        $grammar = $connection->getQueryGrammar();

        if ($storage === TreeStorage::NestedSet) {
            return $this->fetchNestedSetChildCounts($baseQuery, $view, $parentIds, $rowKey);
        }

        if ($storage === TreeStorage::MaterializedPath) {
            return $this->fetchMaterializedPathChildCounts($baseQuery, $view, $parentIds, $rowKey);
        }

        $parentCol = $view->getParentColumn();
        $scoped = $this->compileScopedNodesSubquery($baseQuery, [$rowKey, $parentCol]);
        $wrappedParent = $grammar->wrap($parentCol);
        $wrappedId = $grammar->wrap($rowKey);
        $counts = [];

        foreach (array_chunk(array_values(array_unique($parentIds, SORT_REGULAR)), 500) as $chunk) {
            $placeholders = implode(', ', array_fill(0, count($chunk), '?'));
            $sql = "SELECT _tabula_scope.{$wrappedParent} AS parent_id, COUNT(_tabula_scope.{$wrappedId}) AS child_count "
                ."FROM ({$scoped['sql']}) AS _tabula_scope "
                ."WHERE _tabula_scope.{$wrappedParent} IN ({$placeholders}) "
                ."GROUP BY _tabula_scope.{$wrappedParent}";

            $bindings = array_merge($scoped['bindings'], $chunk);
            $rows = $connection->select($sql, $bindings);

            foreach ($rows as $row) {
                if (isset($row->parent_id)) {
                    $counts[(string) $row->parent_id] = (int) $row->child_count;
                }
            }
        }

        return $counts;
    }

    /**
     * Constrain lazy childrenRelation() count/existence loading strictly inside the tenant/table-scoped nodes subquery.
     *
     * @param  EloquentBuilder<Model>  $query
     * @param  EloquentBuilder<Model>  $baseScoped
     */
    public function applyChildrenRelationConstraint(
        EloquentBuilder $query,
        EloquentBuilder $baseScoped,
        TreeGridView $view,
        string $relation,
        string $rowKey,
    ): void {
        $scoped = $this->compileScopedNodesSubquery($baseScoped, [$rowKey]);
        $grammar = $query->getConnection()->getQueryGrammar();
        $wScope = $grammar->wrap('_tabula_rel_scope');
        $wScopedKey = $grammar->wrap($rowKey);

        $constraint = static function (EloquentBuilder $relQuery) use ($scoped, $grammar, $wScope, $wScopedKey, $rowKey): void {
            $qualRelKey = $grammar->wrap($relQuery->getModel()->qualifyColumn($rowKey));
            $relQuery->whereRaw(
                "EXISTS (SELECT 1 FROM ({$scoped['sql']}) AS {$wScope} WHERE {$wScope}.{$wScopedKey} = {$qualRelKey})",
                $scoped['bindings'],
            );
        };

        if ($view->showsChildCounts()) {
            $query->withCount([$relation => $constraint]);
        } else {
            $query->withExists([$relation => $constraint]);
        }
    }

    /**
     * Compute a node's depth within tenant scope and its ordered ancestor IDs (root -> immediate parent).
     * Returns null when the node does not exist inside $baseQuery.
     *
     * @param  EloquentBuilder<Model>  $baseQuery
     * @return array{depth: int, ancestor_ids: list<string|int>}|null
     */
    public function resolveNodeDepthAndAncestors(
        EloquentBuilder $baseQuery,
        TreeGridView $view,
        string|int $nodeId,
        string $rowKey,
        int $maxHops,
    ): ?array {
        $storage = $view->getStorage();
        $connection = $baseQuery->getConnection();
        $driver = $connection->getDriverName();
        $grammar = $connection->getQueryGrammar();

        if ($storage === TreeStorage::NestedSet) {
            $leftCol = $view->getLeftColumn();
            $rightCol = $view->getRightColumn();
            $scoped = $this->compileScopedNodesSubquery($baseQuery, [$rowKey, $leftCol, $rightCol]);
            $wId = $grammar->wrap($rowKey);
            $wLft = $grammar->wrap($leftCol);
            $wRgt = $grammar->wrap($rightCol);

            $sql = "WITH scoped_nodes AS ({$scoped['sql']}) "
                ."SELECT a.{$wId} AS id "
                .'FROM scoped_nodes a '
                .'INNER JOIN scoped_nodes n '
                ."ON a.{$wLft} <= n.{$wLft} AND a.{$wRgt} >= n.{$wRgt} "
                ."WHERE n.{$wId} = ? "
                ."ORDER BY a.{$wLft} ASC "
                .'LIMIT '.max(1, $maxHops + 3);

            $rows = $connection->select($sql, array_merge($scoped['bindings'], [$nodeId]));

            if ($rows === []) {
                return null;
            }

            $ancestorIds = [];
            $nodeKeyStr = (string) $nodeId;

            foreach ($rows as $row) {
                if ((string) $row->id !== $nodeKeyStr) {
                    $ancestorIds[] = $row->id;
                }
            }

            return [
                'depth' => count($ancestorIds),
                'ancestor_ids' => $ancestorIds,
            ];
        }

        if ($storage === TreeStorage::MaterializedPath) {
            $pathCol = $view->getPathColumn();
            $scoped = $this->compileScopedNodesSubquery($baseQuery, [$rowKey, $pathCol]);
            $wId = $grammar->wrap($rowKey);
            $wPath = $grammar->wrap($pathCol);

            $nodeRow = $connection->selectOne(
                "SELECT s.{$wId} AS id, s.{$wPath} AS tree_path FROM ({$scoped['sql']}) AS s WHERE s.{$wId} = ?",
                array_merge($scoped['bindings'], [$nodeId]),
            );

            if ($nodeRow === null) {
                return null;
            }

            $pathVal = is_string($nodeRow->tree_path ?? null) ? $nodeRow->tree_path : '';

            if ($pathVal !== '') {
                $prefixes = $this->extractMaterializedPathAncestorPrefixes($pathVal, $view->getPathSeparator());

                if ($prefixes === []) {
                    return ['depth' => 0, 'ancestor_ids' => []];
                }

                $placeholders = implode(', ', array_fill(0, count($prefixes), '?'));
                $ancRows = $connection->select(
                    "SELECT s.{$wId} AS id, s.{$wPath} AS tree_path "
                    ."FROM ({$scoped['sql']}) AS s "
                    ."WHERE s.{$wPath} IN ({$placeholders}) AND s.{$wId} <> ?",
                    array_merge($scoped['bindings'], $prefixes, [$nodeId]),
                );

                usort($ancRows, static fn (object $a, object $b): int => strlen((string) ($a->tree_path ?? '')) <=> strlen((string) ($b->tree_path ?? '')));

                $ancestorIds = [];

                foreach ($ancRows as $ancRow) {
                    $ancestorIds[] = $ancRow->id;
                }

                return [
                    'depth' => count($ancestorIds),
                    'ancestor_ids' => $ancestorIds,
                ];
            }

            $model = $baseQuery->getModel();

            try {
                $hasParentCol = $connection->getSchemaBuilder()->hasColumn($model->getTable(), $view->getParentColumn());
            } catch (\Throwable) {
                $hasParentCol = false;
            }

            if (! $hasParentCol) {
                return ['depth' => 0, 'ancestor_ids' => []];
            }
        }

        $parentCol = $view->getParentColumn();
        $scoped = $this->compileScopedNodesSubquery($baseQuery, [$rowKey, $parentCol]);
        $sql = $this->compileUpwardCteSql($driver, $grammar, $scoped['sql'], $rowKey, $parentCol, 's.'.$grammar->wrap($rowKey).' = ?', max(0, $maxHops));

        $rows = $connection->select($sql, array_merge($scoped['bindings'], [$nodeId, max(0, $maxHops)]));

        if ($rows === []) {
            return null;
        }

        usort($rows, static fn (object $a, object $b): int => (int) $a->hops <=> (int) $b->hops);

        $ancestorIdsDescending = [];
        $maxHop = 0;

        foreach ($rows as $row) {
            $hops = (int) $row->hops;
            $maxHop = max($maxHop, $hops);

            if ($hops > 0) {
                $ancestorIdsDescending[] = $row->id;
            }
        }

        return [
            'depth' => $maxHop,
            'ancestor_ids' => array_reverse($ancestorIdsDescending),
        ];
    }

    /**
     * Resolve all in-scope ancestor primary keys for a set of matched node IDs.
     * Returned list excludes IDs already in $matchedIds.
     *
     * @param  EloquentBuilder<Model>  $baseQuery
     * @param  Collection<int, Model>  $matchedModels
     * @param  list<string|int>  $matchedIds
     * @return list<string|int>
     */
    public function resolveAncestorsForMatchedIds(
        EloquentBuilder $baseQuery,
        TreeGridView $view,
        Collection $matchedModels,
        array $matchedIds,
        string $rowKey,
        int $maxDepth,
    ): array {
        if ($matchedIds === []) {
            return [];
        }

        $matchedSet = [];

        foreach ($matchedIds as $id) {
            $matchedSet[(string) $id] = true;
        }

        $storage = $view->getStorage();
        $connection = $baseQuery->getConnection();
        $driver = $connection->getDriverName();
        $grammar = $connection->getQueryGrammar();

        if ($storage === TreeStorage::MaterializedPath) {
            $pathCol = $view->getPathColumn();
            $sep = $view->getPathSeparator();
            $candidatePrefixes = [];

            foreach ($matchedModels as $model) {
                $path = $model->getAttribute($pathCol);

                if (! is_string($path) || $path === '') {
                    continue;
                }

                foreach ($this->extractMaterializedPathAncestorPrefixes($path, $sep) as $prefix) {
                    $candidatePrefixes[$prefix] = $prefix;
                }
            }

            if ($candidatePrefixes === []) {
                return [];
            }

            $scoped = $this->compileScopedNodesSubquery($baseQuery, [$rowKey, $pathCol]);
            $wId = $grammar->wrap($rowKey);
            $wPath = $grammar->wrap($pathCol);
            $ancestorIds = [];

            foreach (array_chunk(array_values($candidatePrefixes), 400) as $prefixChunk) {
                $placeholders = implode(', ', array_fill(0, count($prefixChunk), '?'));
                $sql = "SELECT DISTINCT s.{$wId} AS id "
                    ."FROM ({$scoped['sql']}) AS s "
                    ."WHERE s.{$wPath} IN ({$placeholders})";

                foreach ($connection->select($sql, array_merge($scoped['bindings'], $prefixChunk)) as $row) {
                    $key = (string) $row->id;

                    if (! isset($matchedSet[$key]) && ! isset($ancestorIds[$key])) {
                        $ancestorIds[$key] = $row->id;
                    }
                }
            }

            return array_values($ancestorIds);
        }

        if ($storage === TreeStorage::NestedSet) {
            $leftCol = $view->getLeftColumn();
            $rightCol = $view->getRightColumn();
            $scoped = $this->compileScopedNodesSubquery($baseQuery, [$rowKey, $leftCol, $rightCol]);
            $wId = $grammar->wrap($rowKey);
            $wLft = $grammar->wrap($leftCol);
            $wRgt = $grammar->wrap($rightCol);
            $ancestorIds = [];

            foreach (array_chunk(array_values(array_unique($matchedIds, SORT_REGULAR)), 400) as $idChunk) {
                $placeholders = implode(', ', array_fill(0, count($idChunk), '?'));
                $sql = "WITH scoped_nodes AS ({$scoped['sql']}) "
                    ."SELECT DISTINCT a.{$wId} AS id "
                    .'FROM scoped_nodes a '
                    .'INNER JOIN scoped_nodes m '
                    ."ON a.{$wLft} < m.{$wLft} AND a.{$wRgt} > m.{$wRgt} "
                    ."WHERE m.{$wId} IN ({$placeholders})";

                foreach ($connection->select($sql, array_merge($scoped['bindings'], $idChunk)) as $row) {
                    $key = (string) $row->id;

                    if (! isset($matchedSet[$key]) && ! isset($ancestorIds[$key])) {
                        $ancestorIds[$key] = $row->id;
                    }
                }
            }

            return array_values($ancestorIds);
        }

        $parentCol = $view->getParentColumn();
        $scoped = $this->compileScopedNodesSubquery($baseQuery, [$rowKey, $parentCol]);
        $wId = $grammar->wrap($rowKey);
        $ancestorIds = [];

        foreach (array_chunk(array_values(array_unique($matchedIds, SORT_REGULAR)), 400) as $idChunk) {
            $placeholders = implode(', ', array_fill(0, count($idChunk), '?'));
            $sql = $this->compileUpwardCteSql($driver, $grammar, $scoped['sql'], $rowKey, $parentCol, "s.{$wId} IN ({$placeholders})", $maxDepth);
            $rows = $connection->select($sql, array_merge($scoped['bindings'], $idChunk, [$maxDepth]));

            foreach ($rows as $row) {
                $key = (string) $row->id;

                if (! isset($matchedSet[$key]) && ! isset($ancestorIds[$key])) {
                    $ancestorIds[$key] = $row->id;
                }
            }
        }

        return array_values($ancestorIds);
    }

    /**
     * Resolve bounded eager AdjacencyList subtree IDs + depths ordered breadth-first to preserve parent chains when capped.
     *
     * @param  EloquentBuilder<Model>  $baseQuery
     * @return array{ids: list<string|int>, depths: array<string, int>, truncated: bool}
     */
    public function resolveEagerAdjacencySubtree(
        EloquentBuilder $baseQuery,
        TreeGridView $view,
        TableQueryContext $context,
        string $rowKey,
        int $maxDepth,
        int $maxNodes,
    ): array {
        $connection = $baseQuery->getConnection();
        $driver = $connection->getDriverName();
        $grammar = $connection->getQueryGrammar();
        $parentCol = $view->getParentColumn();
        $scoped = $this->compileScopedNodesSubquery($baseQuery, [$rowKey, $parentCol]);

        $wId = $grammar->wrap($rowKey);
        $wParent = $grammar->wrap($parentCol);
        $anchorBindings = [];

        $rootQueryCb = $view->getRootQuery();

        if ($rootQueryCb !== null) {
            $rootSeedBuilder = clone $baseQuery;
            $rootQueryCb($rootSeedBuilder, $context);
            $rootScoped = $this->compileScopedNodesSubquery($rootSeedBuilder, [$rowKey]);
            $rootWhereSql = "s.{$wId} IN (SELECT _tr.{$wId} FROM ({$rootScoped['sql']}) AS _tr)";
            $anchorBindings = $rootScoped['bindings'];
        } else {
            $rootValue = $view->getRootValue();

            if ($rootValue === null) {
                $rootWhereSql = "s.{$wParent} IS NULL";
            } else {
                $rootWhereSql = "s.{$wParent} = ?";
                $anchorBindings = [$rootValue];
            }
        }

        $limit = max(1, $maxNodes) + 1;
        $sql = $this->compileEagerAdjacencyCteSql($driver, $grammar, $scoped['sql'], $rowKey, $parentCol, $rootWhereSql, $maxDepth, $limit);
        $bindings = array_merge($scoped['bindings'], $anchorBindings, [$maxDepth]);

        $rows = $connection->select($sql, $bindings);
        $truncated = count($rows) > $maxNodes;

        if ($truncated) {
            $rows = array_slice($rows, 0, $maxNodes);
        }

        $ids = [];
        $depths = [];

        foreach ($rows as $row) {
            $key = (string) $row->id;
            $ids[] = $row->id;
            $depths[$key] = (int) $row->depth;
        }

        return [
            'ids' => $ids,
            'depths' => $depths,
            'truncated' => $truncated,
        ];
    }

    /**
     * Compute maximum depth height beneath $rootModel inside $baseQuery (0 for a leaf).
     *
     * @param  EloquentBuilder<Model>  $baseQuery
     */
    public function resolveSubtreeHeight(
        EloquentBuilder $baseQuery,
        TreeGridView $view,
        Model $rootModel,
        string $rowKey,
        int $hopCap,
    ): int {
        $storage = $view->getStorage();
        $connection = $baseQuery->getConnection();
        $driver = $connection->getDriverName();
        $grammar = $connection->getQueryGrammar();
        $rootId = $rootModel->getAttribute($rowKey);

        if ($storage === TreeStorage::NestedSet) {
            $leftCol = $view->getLeftColumn();
            $rightCol = $view->getRightColumn();
            $rootLft = $rootModel->getAttribute($leftCol);
            $rootRgt = $rootModel->getAttribute($rightCol);

            $scoped = $this->compileScopedNodesSubquery($baseQuery, [$rowKey, $leftCol, $rightCol]);
            $wId = $grammar->wrap($rowKey);
            $wLft = $grammar->wrap($leftCol);
            $wRgt = $grammar->wrap($rightCol);

            if (! is_numeric($rootLft) || ! is_numeric($rootRgt)) {
                $boundsRow = $connection->selectOne(
                    "SELECT s.{$wLft} AS lft, s.{$wRgt} AS rgt FROM ({$scoped['sql']}) AS s WHERE s.{$wId} = ?",
                    array_merge($scoped['bindings'], [$rootId]),
                );

                if ($boundsRow === null || ! is_numeric($boundsRow->lft ?? null) || ! is_numeric($boundsRow->rgt ?? null)) {
                    return 0;
                }

                $rootLft = $boundsRow->lft;
                $rootRgt = $boundsRow->rgt;
            }

            $nodes = $connection->select(
                "SELECT s.{$wLft} AS lft, s.{$wRgt} AS rgt FROM ({$scoped['sql']}) AS s "
                ."WHERE s.{$wLft} >= ? AND s.{$wRgt} <= ? ORDER BY s.{$wLft} ASC",
                array_merge($scoped['bindings'], [(int) $rootLft, (int) $rootRgt]),
            );

            return $this->computeNestedSetStackHeight($nodes);
        }

        if ($storage === TreeStorage::MaterializedPath) {
            $pathCol = $view->getPathColumn();
            $sep = $view->getPathSeparator();
            $rootPath = $rootModel->getAttribute($pathCol);
            $scoped = $this->compileScopedNodesSubquery($baseQuery, [$rowKey, $pathCol]);
            $wId = $grammar->wrap($rowKey);
            $wPath = $grammar->wrap($pathCol);

            if (! is_string($rootPath) || $rootPath === '') {
                $pathRow = $connection->selectOne(
                    "SELECT s.{$wPath} AS tree_path FROM ({$scoped['sql']}) AS s WHERE s.{$wId} = ?",
                    array_merge($scoped['bindings'], [$rootId]),
                );
                $rootPath = is_string($pathRow->tree_path ?? null) ? $pathRow->tree_path : '';
            }

            if ($rootPath === '') {
                return 0;
            }

            $rootSegs = $this->countPathSegments($rootPath, $sep);
            $prefix = $this->normalizeMaterializedPathPrefix($rootPath, $sep);
            $likePattern = $this->escapeLike($prefix).'%';

            $descRows = $connection->select(
                "SELECT s.{$wPath} AS tree_path FROM ({$scoped['sql']}) AS s "
                ."WHERE s.{$wId} <> ? AND s.{$wPath} LIKE ? ESCAPE '!'",
                array_merge($scoped['bindings'], [$rootId, $likePattern]),
            );

            $maxHeight = 0;

            foreach ($descRows as $row) {
                $p = is_string($row->tree_path ?? null) ? $row->tree_path : '';

                if ($p !== '') {
                    $maxHeight = max($maxHeight, max(0, $this->countPathSegments($p, $sep) - $rootSegs));
                }
            }

            return $maxHeight;
        }

        $parentCol = $view->getParentColumn();
        $scoped = $this->compileScopedNodesSubquery($baseQuery, [$rowKey, $parentCol]);
        $sql = $this->compileSubtreeHeightCteSql($driver, $grammar, $scoped['sql'], $rowKey, $parentCol, max(1, $hopCap));

        $row = $connection->selectOne($sql, array_merge($scoped['bindings'], [$rootId, max(1, $hopCap)]));

        return $row !== null ? max(0, (int) ($row->max_height ?? 0)) : 0;
    }

    /**
     * Compute descendant rollups for a set of root IDs inside a single SQL query (per batch of roots).
     *
     * @param  EloquentBuilder<Model>  $baseQuery
     * @param  list<string|int>  $rootIds
     * @param  array<string, TreeRollup>  $rollups
     * @param  array<string, string>  $columnAttributeMap
     * @return array<string, array<string, array{
     *     value: int|float|string|null,
     *     aggregate: string,
     *     label: string,
     *     scope: string,
     *     formatted: string|null,
     * }>>
     */
    public function computeDescendantRollups(
        EloquentBuilder $baseQuery,
        TreeGridView $view,
        array $rootIds,
        array $rollups,
        string $rowKey,
        int $maxDepth,
        array $columnAttributeMap = [],
    ): array {
        if ($rootIds === [] || $rollups === []) {
            return [];
        }

        $storage = $view->getStorage();
        $connection = $baseQuery->getConnection();
        $driver = $connection->getDriverName();
        $grammar = $connection->getQueryGrammar();

        $requiredCols = [$rowKey];

        if ($storage === TreeStorage::NestedSet) {
            $requiredCols[] = $view->getLeftColumn();
            $requiredCols[] = $view->getRightColumn();
        } elseif ($storage === TreeStorage::MaterializedPath) {
            $requiredCols[] = $view->getPathColumn();
        } else {
            $requiredCols[] = $view->getParentColumn();
        }

        $colSpecs = [];
        $selectExprs = [];
        $index = 0;

        foreach ($rollups as $colKey => $rollup) {
            $agg = $rollup->getAggregate();
            $explicitSource = $rollup->getSourceColumn();
            $sourceCol = $explicitSource ?? ($columnAttributeMap[$colKey] ?? $colKey);
            $alias = "rollup_{$index}";
            $index++;

            $usesColumn = $agg !== Aggregate::Count || $explicitSource !== null;

            if ($usesColumn) {
                TreeGridView::assertValidIdentifier($sourceCol, 'TreeRollup column');
                $requiredCols[] = $sourceCol;
                $targetExpr = 's.'.$grammar->wrap($sourceCol);
            } else {
                $targetExpr = '1';
            }

            $valueExpr = $rollup->getScope() === TreeRollupScope::DescendantsOnly
                ? "CASE WHEN d_rel_depth > 0 THEN {$targetExpr} ELSE NULL END"
                : $targetExpr;

            $sqlFn = match ($agg) {
                Aggregate::Sum => 'SUM',
                Aggregate::Count => 'COUNT',
                Aggregate::Min => 'MIN',
                Aggregate::Max => 'MAX',
                Aggregate::Avg => 'AVG',
            };

            $selectExprs[] = [
                'alias' => $alias,
                'colKey' => $colKey,
                'rollup' => $rollup,
                'sqlExpr' => "{$sqlFn}({$valueExpr}) AS ".$grammar->wrap($alias),
            ];
        }

        $scoped = $this->compileScopedNodesSubquery($baseQuery, array_values(array_unique($requiredCols)));
        $results = [];

        foreach (array_chunk(array_values(array_unique($rootIds, SORT_REGULAR)), 250) as $rootChunk) {
            $countChunk = count($rootChunk);
            $placeholders = implode(', ', array_fill(0, $countChunk, '?'));

            if ($storage === TreeStorage::NestedSet) {
                [$sql, $bindings] = $this->compileNestedSetRollupQuery($grammar, $scoped, $view, $rowKey, $selectExprs, $placeholders, $rootChunk);
            } elseif ($storage === TreeStorage::MaterializedPath) {
                [$sql, $bindings] = $this->compileMaterializedPathRollupQuery($driver, $grammar, $scoped, $view, $rowKey, $selectExprs, $placeholders, $rootChunk);
            } else {
                $exprSqls = array_map(
                    static fn (array $spec): string => str_replace('d_rel_depth', 'd.depth', $spec['sqlExpr']),
                    $selectExprs,
                );
                $sql = $this->compileDownwardRollupCteSql($driver, $grammar, $scoped['sql'], $rowKey, $view->getParentColumn(), $exprSqls, $countChunk, $maxDepth);
                $bindings = array_merge($scoped['bindings'], $rootChunk, [$maxDepth]);
            }

            $rows = $connection->select($sql, $bindings);

            foreach ($rows as $row) {
                $rootIdKey = (string) $row->root_id;

                foreach ($selectExprs as $spec) {
                    $alias = $spec['alias'];
                    /** @var TreeRollup $rollup */
                    $rollup = $spec['rollup'];
                    $rawVal = $row->{$alias} ?? null;
                    $val = $this->normalizeAggregateValue($rawVal, $rollup->getAggregate());

                    $results[$rootIdKey][$spec['colKey']] = [
                        'value' => $val,
                        'formatted' => $rollup->formatValue($val),
                        'aggregate' => $rollup->getAggregate()->value,
                        'label' => $rollup->getLabel($spec['colKey']),
                        'scope' => $rollup->getScope()->value,
                    ];
                }
            }
        }

        return $results;
    }

    public function compileVisitedPathAnchor(string $driver, string $colExpr): string
    {
        return match ($driver) {
            'mysql', 'mariadb' => "CAST(CONCAT(',', {$colExpr}, ',') AS CHAR(4000))",
            default => "',' || CAST({$colExpr} AS TEXT) || ','",
        };
    }

    public function compileVisitedPathAppend(string $driver, string $pathExpr, string $childExpr): string
    {
        return match ($driver) {
            'mysql', 'mariadb' => "CONCAT({$pathExpr}, {$childExpr}, ',')",
            default => "{$pathExpr} || CAST({$childExpr} AS TEXT) || ','",
        };
    }

    public function compileNotVisitedPredicate(string $driver, string $pathExpr, string $childExpr): string
    {
        return match ($driver) {
            'mysql', 'mariadb' => "LOCATE(CONCAT(',', {$childExpr}, ','), {$pathExpr}) = 0",
            'pgsql' => "STRPOS({$pathExpr}, ',' || CAST({$childExpr} AS TEXT) || ',') = 0",
            default => "INSTR({$pathExpr}, ',' || CAST({$childExpr} AS TEXT) || ',') = 0",
        };
    }

    public function compileUpwardCteSql(
        string $driver,
        Grammar $grammar,
        string $scopedSql,
        string $idCol,
        string $parentCol,
        string $anchorWhereSql,
        int $hopCap,
    ): string {
        $wId = $grammar->wrap($idCol);
        $wParent = $grammar->wrap($parentCol);
        $anchorPath = $this->compileVisitedPathAnchor($driver, "s.{$wId}");
        $appendPath = $this->compileVisitedPathAppend($driver, 'a.visited_path', "p.{$wId}");
        $notVisited = $this->compileNotVisitedPredicate($driver, 'a.visited_path', "p.{$wId}");

        return "WITH RECURSIVE scoped_nodes AS ({$scopedSql}), "
            .'ancestors AS ('
            ."SELECT s.{$wId} AS id, s.{$wParent} AS parent_id, 0 AS hops, {$anchorPath} AS visited_path "
            .'FROM scoped_nodes s '
            ."WHERE {$anchorWhereSql} "
            .'UNION ALL '
            ."SELECT p.{$wId} AS id, p.{$wParent} AS parent_id, a.hops + 1 AS hops, {$appendPath} AS visited_path "
            .'FROM scoped_nodes p '
            ."INNER JOIN ancestors a ON p.{$wId} = a.parent_id "
            .'WHERE a.hops < ? '
            ."AND {$notVisited}"
            .') '
            .'SELECT id, parent_id, hops FROM ancestors';
    }

    /**
     * @param  list<string>  $aggregateExprs
     */
    public function compileDownwardRollupCteSql(
        string $driver,
        Grammar $grammar,
        string $scopedSql,
        string $idCol,
        string $parentCol,
        array $aggregateExprs,
        int $placeholderCount,
        int $hopCap,
    ): string {
        $wId = $grammar->wrap($idCol);
        $wParent = $grammar->wrap($parentCol);
        $placeholders = implode(', ', array_fill(0, max(1, $placeholderCount), '?'));
        $anchorPath = $this->compileVisitedPathAnchor($driver, "s.{$wId}");
        $appendPath = $this->compileVisitedPathAppend($driver, 'd.visited_path', "c.{$wId}");
        $notVisited = $this->compileNotVisitedPredicate($driver, 'd.visited_path', "c.{$wId}");
        $aggList = implode(', ', $aggregateExprs);

        return "WITH RECURSIVE scoped_nodes AS ({$scopedSql}), "
            .'descendants AS ('
            ."SELECT s.{$wId} AS root_id, s.{$wId} AS node_id, 0 AS depth, {$anchorPath} AS visited_path "
            .'FROM scoped_nodes s '
            ."WHERE s.{$wId} IN ({$placeholders}) "
            .'UNION ALL '
            ."SELECT d.root_id, c.{$wId} AS node_id, d.depth + 1 AS depth, {$appendPath} AS visited_path "
            .'FROM scoped_nodes c '
            ."INNER JOIN descendants d ON c.{$wParent} = d.node_id "
            .'WHERE d.depth < ? '
            ."AND {$notVisited}"
            .') '
            ."SELECT d.root_id, {$aggList} "
            .'FROM descendants d '
            ."INNER JOIN scoped_nodes s ON s.{$wId} = d.node_id "
            .'GROUP BY d.root_id';
    }

    public function compileEagerAdjacencyCteSql(
        string $driver,
        Grammar $grammar,
        string $scopedSql,
        string $idCol,
        string $parentCol,
        string $rootAnchorWhereSql,
        int $hopCap,
        int $limit,
    ): string {
        $wId = $grammar->wrap($idCol);
        $wParent = $grammar->wrap($parentCol);
        $anchorPath = $this->compileVisitedPathAnchor($driver, "s.{$wId}");
        $appendPath = $this->compileVisitedPathAppend($driver, 't.visited_path', "c.{$wId}");
        $notVisited = $this->compileNotVisitedPredicate($driver, 't.visited_path', "c.{$wId}");

        return "WITH RECURSIVE scoped_nodes AS ({$scopedSql}), "
            .'tree_walk AS ('
            ."SELECT s.{$wId} AS id, 0 AS depth, {$anchorPath} AS visited_path "
            .'FROM scoped_nodes s '
            ."WHERE {$rootAnchorWhereSql} "
            .'UNION ALL '
            ."SELECT c.{$wId} AS id, t.depth + 1 AS depth, {$appendPath} AS visited_path "
            .'FROM scoped_nodes c '
            ."INNER JOIN tree_walk t ON c.{$wParent} = t.id "
            .'WHERE t.depth < ? '
            ."AND {$notVisited}"
            .') '
            .'SELECT id, depth FROM tree_walk ORDER BY depth ASC LIMIT '.max(1, $limit);
    }

    public function compileSubtreeHeightCteSql(
        string $driver,
        Grammar $grammar,
        string $scopedSql,
        string $idCol,
        string $parentCol,
        int $hopCap,
    ): string {
        $wId = $grammar->wrap($idCol);
        $wParent = $grammar->wrap($parentCol);
        $anchorPath = $this->compileVisitedPathAnchor($driver, "s.{$wId}");
        $appendPath = $this->compileVisitedPathAppend($driver, 'd.visited_path', "c.{$wId}");
        $notVisited = $this->compileNotVisitedPredicate($driver, 'd.visited_path', "c.{$wId}");

        return "WITH RECURSIVE scoped_nodes AS ({$scopedSql}), "
            .'subtree AS ('
            ."SELECT s.{$wId} AS id, 0 AS depth, {$anchorPath} AS visited_path "
            .'FROM scoped_nodes s '
            ."WHERE s.{$wId} = ? "
            .'UNION ALL '
            ."SELECT c.{$wId} AS id, d.depth + 1 AS depth, {$appendPath} AS visited_path "
            .'FROM scoped_nodes c '
            ."INNER JOIN subtree d ON c.{$wParent} = d.id "
            .'WHERE d.depth < ? '
            ."AND {$notVisited}"
            .') '
            .'SELECT COALESCE(MAX(depth), 0) AS max_height FROM subtree';
    }

    /**
     * Extract proper ancestor prefixes from a materialized path string (preserving delimiter style).
     *
     * @return list<string>
     */
    public function extractMaterializedPathAncestorPrefixes(string $path, string $separator): array
    {
        if ($path === '' || $separator === '') {
            return [];
        }

        $hasLeading = str_starts_with($path, $separator);
        $hasTrailing = strlen($path) > strlen($separator) && str_ends_with($path, $separator);
        $trimmed = trim($path, $separator);

        if ($trimmed === '') {
            return [];
        }

        $segments = array_values(array_filter(
            explode($separator, $trimmed),
            static fn (string $seg): bool => $seg !== '',
        ));

        $count = count($segments);

        if ($count <= 1) {
            return [];
        }

        $prefixes = [];
        $running = '';

        for ($i = 0; $i < $count - 1; $i++) {
            $running = $i === 0 ? $segments[0] : $running.$separator.$segments[$i];
            $plain = ($hasLeading ? $separator : '').$running;
            $prefixes[$plain] = $plain;

            if ($hasTrailing) {
                $withTrailing = $plain.$separator;
                $prefixes[$withTrailing] = $withTrailing;
            }
        }

        return array_values($prefixes);
    }

    public function normalizeMaterializedPathPrefix(string $path, string $separator): string
    {
        if ($path === '') {
            return $separator;
        }

        return str_ends_with($path, $separator) ? $path : $path.$separator;
    }

    public function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }

    public function countPathSegments(string $path, string $separator): int
    {
        $trimmed = trim($path, $separator);

        if ($trimmed === '') {
            return 0;
        }

        return count(array_filter(
            explode($separator, $trimmed),
            static fn (string $seg): bool => $seg !== '',
        ));
    }

    /**
     * Resolve all in-scope node IDs belonging to $rootId's subtree (including $rootId) for MaterializedPath storage.
     *
     * @param  EloquentBuilder<Model>  $baseQuery
     * @return list<string|int>
     */
    public function resolveMaterializedPathSubtreeIds(
        EloquentBuilder $baseQuery,
        TreeGridView $view,
        string|int $rootId,
        string $rowKey,
    ): array {
        $pathCol = $view->getPathColumn();
        $sep = $view->getPathSeparator();
        $scoped = $this->compileScopedNodesSubquery($baseQuery, [$rowKey, $pathCol]);
        $connection = $baseQuery->getConnection();
        $grammar = $connection->getQueryGrammar();
        $wId = $grammar->wrap($rowKey);
        $wPath = $grammar->wrap($pathCol);

        $rootRow = $connection->selectOne(
            "SELECT s.{$wId} AS id, s.{$wPath} AS tree_path FROM ({$scoped['sql']}) AS s WHERE s.{$wId} = ?",
            array_merge($scoped['bindings'], [$rootId]),
        );

        if ($rootRow === null) {
            return [];
        }

        $rootPath = is_string($rootRow->tree_path ?? null) ? $rootRow->tree_path : '';

        if ($rootPath === '') {
            return [$rootRow->id];
        }

        $prefix = $this->normalizeMaterializedPathPrefix($rootPath, $sep);
        $likePattern = $this->escapeLike($prefix).'%';

        $rows = $connection->select(
            "SELECT s.{$wId} AS id FROM ({$scoped['sql']}) AS s "
            ."WHERE s.{$wId} = ? OR s.{$wPath} LIKE ? ESCAPE '!'",
            array_merge($scoped['bindings'], [$rootId, $likePattern]),
        );

        $ids = [];

        foreach ($rows as $row) {
            $ids[] = $row->id;
        }

        return $ids !== [] ? $ids : [$rootRow->id];
    }

    /**
     * Fetch direct child IDs for a parent node in NestedSet storage without requiring parent_id.
     *
     * @param  EloquentBuilder<Model>  $baseQuery
     * @return list<string|int>
     */
    public function fetchNestedSetDirectChildIds(
        EloquentBuilder $baseQuery,
        TreeGridView $view,
        string|int $parentId,
        string $rowKey,
    ): array {
        $leftCol = $view->getLeftColumn();
        $rightCol = $view->getRightColumn();
        $scoped = $this->compileScopedNodesSubquery($baseQuery, [$rowKey, $leftCol, $rightCol]);
        $connection = $baseQuery->getConnection();
        $grammar = $connection->getQueryGrammar();

        $wId = $grammar->wrap($rowKey);
        $wLft = $grammar->wrap($leftCol);
        $wRgt = $grammar->wrap($rightCol);

        $sql = "WITH scoped_nodes AS ({$scoped['sql']}) "
            ."SELECT c.{$wId} AS id "
            .'FROM scoped_nodes p '
            .'INNER JOIN scoped_nodes c '
            ."ON c.{$wLft} > p.{$wLft} AND c.{$wRgt} < p.{$wRgt} "
            ."AND NOT EXISTS (SELECT 1 FROM scoped_nodes m WHERE m.{$wLft} > p.{$wLft} AND m.{$wRgt} < p.{$wRgt} AND c.{$wLft} > m.{$wLft} AND c.{$wRgt} < m.{$wRgt}) "
            ."WHERE p.{$wId} = ?";

        return array_map(
            static fn (object $row): mixed => $row->id,
            $connection->select($sql, array_merge($scoped['bindings'], [$parentId])),
        );
    }

    /**
     * Fetch direct child IDs for a parent node in MaterializedPath storage without requiring parent_id.
     *
     * @param  EloquentBuilder<Model>  $baseQuery
     * @return list<string|int>
     */
    public function fetchMaterializedPathDirectChildIds(
        EloquentBuilder $baseQuery,
        TreeGridView $view,
        string|int $parentId,
        string $rowKey,
    ): array {
        $pathCol = $view->getPathColumn();
        $sep = $view->getPathSeparator();
        $scoped = $this->compileScopedNodesSubquery($baseQuery, [$rowKey, $pathCol]);
        $connection = $baseQuery->getConnection();
        $driver = $connection->getDriverName();
        $grammar = $connection->getQueryGrammar();

        $wId = $grammar->wrap($rowKey);
        $wPath = $grammar->wrap($pathCol);

        $matchPC = $this->compileMaterializedPathDescendantMatchSql($driver, "p.{$wPath}", "c.{$wPath}", $sep);
        $matchPM = $this->compileMaterializedPathDescendantMatchSql($driver, "p.{$wPath}", "m.{$wPath}", $sep);
        $matchMC = $this->compileMaterializedPathDescendantMatchSql($driver, "m.{$wPath}", "c.{$wPath}", $sep);

        $sql = "WITH scoped_nodes AS ({$scoped['sql']}) "
            ."SELECT c.{$wId} AS id "
            .'FROM scoped_nodes p '
            .'INNER JOIN scoped_nodes c '
            ."ON c.{$wId} <> p.{$wId} AND ({$matchPC['sql']}) "
            .'AND NOT EXISTS ('
            .'SELECT 1 FROM scoped_nodes m '
            ."WHERE m.{$wId} <> p.{$wId} AND m.{$wId} <> c.{$wId} "
            ."AND ({$matchPM['sql']}) AND ({$matchMC['sql']})"
            .') '
            ."WHERE p.{$wId} = ?";

        $bindings = array_merge(
            $scoped['bindings'],
            $matchPC['bindings'],
            $matchPM['bindings'],
            $matchMC['bindings'],
            [$parentId],
        );

        return array_map(
            static fn (object $row): mixed => $row->id,
            $connection->select($sql, $bindings),
        );
    }

    /**
     * Filter lazy NestedSet root rows using NOT EXISTS against scoped ancestors (_lft/_rgt).
     *
     * @param  EloquentBuilder<Model>  $rootsQuery
     * @param  EloquentBuilder<Model>  $baseScoped
     */
    public function applyNestedSetRootFilter(
        EloquentBuilder $rootsQuery,
        EloquentBuilder $baseScoped,
        TreeGridView $view,
        string $rowKey,
    ): void {
        $leftCol = $view->getLeftColumn();
        $rightCol = $view->getRightColumn();
        $scoped = $this->compileScopedNodesSubquery($baseScoped, [$rowKey, $leftCol, $rightCol]);
        $grammar = $rootsQuery->getConnection()->getQueryGrammar();
        $model = $rootsQuery->getModel();

        $qualLft = $grammar->wrap($model->qualifyColumn($leftCol));
        $qualRgt = $grammar->wrap($model->qualifyColumn($rightCol));
        $wAnc = $grammar->wrap('_tabula_ns_anc');
        $wAncLft = $grammar->wrap($leftCol);
        $wAncRgt = $grammar->wrap($rightCol);

        $rootsQuery->whereRaw(
            "NOT EXISTS (SELECT 1 FROM ({$scoped['sql']}) AS {$wAnc} "
            ."WHERE {$wAnc}.{$wAncLft} < {$qualLft} AND {$wAnc}.{$wAncRgt} > {$qualRgt})",
            $scoped['bindings'],
        );
    }

    /**
     * Filter lazy MaterializedPath root rows using NOT EXISTS against scoped ancestor path prefixes.
     *
     * @param  EloquentBuilder<Model>  $rootsQuery
     * @param  EloquentBuilder<Model>  $baseScoped
     */
    public function applyMaterializedPathRootFilter(
        EloquentBuilder $rootsQuery,
        EloquentBuilder $baseScoped,
        TreeGridView $view,
        string $rowKey,
    ): void {
        $pathCol = $view->getPathColumn();
        $sep = $view->getPathSeparator();
        $scoped = $this->compileScopedNodesSubquery($baseScoped, [$rowKey, $pathCol]);
        $connection = $rootsQuery->getConnection();
        $driver = $connection->getDriverName();
        $grammar = $connection->getQueryGrammar();
        $model = $rootsQuery->getModel();

        $qualId = $grammar->wrap($model->qualifyColumn($rowKey));
        $qualPath = $grammar->wrap($model->qualifyColumn($pathCol));
        $wAnc = $grammar->wrap('_tabula_mp_anc');
        $wAncId = $grammar->wrap($rowKey);
        $wAncPath = $grammar->wrap($pathCol);

        $match = $this->compileMaterializedPathDescendantMatchSql($driver, "{$wAnc}.{$wAncPath}", $qualPath, $sep);

        $rootsQuery->whereRaw(
            "NOT EXISTS (SELECT 1 FROM ({$scoped['sql']}) AS {$wAnc} "
            ."WHERE {$wAnc}.{$wAncId} <> {$qualId} AND ({$match['sql']}))",
            array_merge($scoped['bindings'], $match['bindings']),
        );
    }

    /**
     * Build a dialect-safe SQL predicate matching descendant paths strictly under an ancestor row's normalized path.
     *
     * @return array{sql: string, bindings: list<string>}
     */
    public function compileMaterializedPathDescendantMatchSql(
        string $driver,
        string $ancPathRef,
        string $descPathRef,
        string $separator,
    ): array {
        $sepLen = mb_strlen($separator, 'UTF-8');
        $lenFn = $driver === 'sqlite' ? 'LENGTH' : 'CHAR_LENGTH';
        $appendSep = match ($driver) {
            'mysql', 'mariadb' => "CONCAT({$ancPathRef}, ?)",
            default => "{$ancPathRef} || ?",
        };
        $safeSubstrStart = "CASE WHEN {$lenFn}({$ancPathRef}) >= {$sepLen} THEN {$lenFn}({$ancPathRef}) - {$sepLen} + 1 ELSE 1 END";
        $normPrefixExpr = "CASE WHEN {$lenFn}({$ancPathRef}) >= {$sepLen} "
            ."THEN CASE WHEN SUBSTR({$ancPathRef}, {$safeSubstrStart}) = ? THEN {$ancPathRef} ELSE {$appendSep} END "
            ."ELSE {$appendSep} END";

        $sql = "{$ancPathRef} IS NOT NULL AND {$ancPathRef} <> '' AND {$descPathRef} IS NOT NULL "
            ."AND SUBSTR({$descPathRef}, 1, {$lenFn}({$normPrefixExpr})) = {$normPrefixExpr}";

        return [
            'sql' => $sql,
            'bindings' => [$separator, $separator, $separator, $separator, $separator, $separator],
        ];
    }

    /**
     * @param  EloquentBuilder<Model>  $baseQuery
     * @param  list<string|int>  $parentIds
     * @return array<string, int>
     */
    private function fetchMaterializedPathChildCounts(
        EloquentBuilder $baseQuery,
        TreeGridView $view,
        array $parentIds,
        string $rowKey,
    ): array {
        $pathCol = $view->getPathColumn();
        $sep = $view->getPathSeparator();
        $scoped = $this->compileScopedNodesSubquery($baseQuery, [$rowKey, $pathCol]);
        $connection = $baseQuery->getConnection();
        $driver = $connection->getDriverName();
        $grammar = $connection->getQueryGrammar();

        $wId = $grammar->wrap($rowKey);
        $wPath = $grammar->wrap($pathCol);

        $matchPC = $this->compileMaterializedPathDescendantMatchSql($driver, "p.{$wPath}", "c.{$wPath}", $sep);
        $matchPM = $this->compileMaterializedPathDescendantMatchSql($driver, "p.{$wPath}", "m.{$wPath}", $sep);
        $matchMC = $this->compileMaterializedPathDescendantMatchSql($driver, "m.{$wPath}", "c.{$wPath}", $sep);

        $counts = [];

        foreach (array_chunk(array_values(array_unique($parentIds, SORT_REGULAR)), 400) as $chunk) {
            $placeholders = implode(', ', array_fill(0, count($chunk), '?'));

            $sql = "WITH scoped_nodes AS ({$scoped['sql']}) "
                ."SELECT p.{$wId} AS parent_id, COUNT(c.{$wId}) AS child_count "
                .'FROM scoped_nodes p '
                .'INNER JOIN scoped_nodes c '
                ."ON c.{$wId} <> p.{$wId} AND ({$matchPC['sql']}) "
                .'AND NOT EXISTS ('
                .'SELECT 1 FROM scoped_nodes m '
                ."WHERE m.{$wId} <> p.{$wId} AND m.{$wId} <> c.{$wId} "
                ."AND ({$matchPM['sql']}) AND ({$matchMC['sql']})"
                .') '
                ."WHERE p.{$wId} IN ({$placeholders}) "
                ."GROUP BY p.{$wId}";

            $bindings = array_merge(
                $scoped['bindings'],
                $matchPC['bindings'],
                $matchPM['bindings'],
                $matchMC['bindings'],
                $chunk,
            );

            foreach ($connection->select($sql, $bindings) as $row) {
                $counts[(string) $row->parent_id] = (int) $row->child_count;
            }
        }

        return $counts;
    }

    /**
     * @param  EloquentBuilder<Model>  $baseQuery
     * @param  list<string|int>  $parentIds
     * @return array<string, int>
     */
    private function fetchNestedSetChildCounts(
        EloquentBuilder $baseQuery,
        TreeGridView $view,
        array $parentIds,
        string $rowKey,
    ): array {
        $leftCol = $view->getLeftColumn();
        $rightCol = $view->getRightColumn();
        $scoped = $this->compileScopedNodesSubquery($baseQuery, [$rowKey, $leftCol, $rightCol]);
        $connection = $baseQuery->getConnection();
        $grammar = $connection->getQueryGrammar();

        $wId = $grammar->wrap($rowKey);
        $wLft = $grammar->wrap($leftCol);
        $wRgt = $grammar->wrap($rightCol);

        $counts = [];

        foreach (array_chunk(array_values(array_unique($parentIds, SORT_REGULAR)), 400) as $chunk) {
            $placeholders = implode(', ', array_fill(0, count($chunk), '?'));

            // Match direct children inside NestedSet: nodes whose interval lies strictly inside p
            // and have no intervening ancestor strictly between p and c in scoped_nodes.
            $sql = "WITH scoped_nodes AS ({$scoped['sql']}) "
                ."SELECT p.{$wId} AS parent_id, COUNT(c.{$wId}) AS child_count "
                .'FROM scoped_nodes p '
                .'INNER JOIN scoped_nodes c '
                ."ON c.{$wLft} > p.{$wLft} AND c.{$wRgt} < p.{$wRgt} "
                ."AND NOT EXISTS (SELECT 1 FROM scoped_nodes m WHERE m.{$wLft} > p.{$wLft} AND m.{$wRgt} < p.{$wRgt} AND c.{$wLft} > m.{$wLft} AND c.{$wRgt} < m.{$wRgt}) "
                ."WHERE p.{$wId} IN ({$placeholders}) "
                ."GROUP BY p.{$wId}";

            $rows = $connection->select($sql, array_merge($scoped['bindings'], $chunk));

            foreach ($rows as $row) {
                $counts[(string) $row->parent_id] = (int) $row->child_count;
            }
        }

        return $counts;
    }

    /**
     * @param  array{sql: string, bindings: list<mixed>}  $scoped
     * @param  list<array{alias: string, colKey: string, rollup: TreeRollup, sqlExpr: string}>  $selectExprs
     * @param  list<string|int>  $rootChunk
     * @return array{0: string, 1: list<mixed>}
     */
    private function compileNestedSetRollupQuery(
        Grammar $grammar,
        array $scoped,
        TreeGridView $view,
        string $rowKey,
        array $selectExprs,
        string $placeholders,
        array $rootChunk,
    ): array {
        $wId = $grammar->wrap($rowKey);
        $wLft = $grammar->wrap($view->getLeftColumn());
        $wRgt = $grammar->wrap($view->getRightColumn());

        $exprSqls = array_map(
            static fn (array $spec): string => str_replace('d_rel_depth', "(CASE WHEN s.{$wId} = r.{$wId} THEN 0 ELSE 1 END)", $spec['sqlExpr']),
            $selectExprs,
        );
        $aggList = implode(', ', $exprSqls);

        $sql = "WITH scoped_nodes AS ({$scoped['sql']}) "
            ."SELECT r.{$wId} AS root_id, {$aggList} "
            .'FROM scoped_nodes r '
            .'INNER JOIN scoped_nodes s '
            ."ON s.{$wLft} >= r.{$wLft} AND s.{$wRgt} <= r.{$wRgt} "
            ."WHERE r.{$wId} IN ({$placeholders}) "
            ."GROUP BY r.{$wId}";

        return [$sql, array_merge($scoped['bindings'], $rootChunk)];
    }

    /**
     * @param  array{sql: string, bindings: list<mixed>}  $scoped
     * @param  list<array{alias: string, colKey: string, rollup: TreeRollup, sqlExpr: string}>  $selectExprs
     * @param  list<string|int>  $rootChunk
     * @return array{0: string, 1: list<mixed>}
     */
    private function compileMaterializedPathRollupQuery(
        string $driver,
        Grammar $grammar,
        array $scoped,
        TreeGridView $view,
        string $rowKey,
        array $selectExprs,
        string $placeholders,
        array $rootChunk,
    ): array {
        $wId = $grammar->wrap($rowKey);
        $wPath = $grammar->wrap($view->getPathColumn());
        $sep = $view->getPathSeparator();
        $match = $this->compileMaterializedPathDescendantMatchSql($driver, "r.{$wPath}", "s.{$wPath}", $sep);

        $matchCond = "s.{$wId} = r.{$wId} OR ({$match['sql']})";

        $exprSqls = array_map(
            static fn (array $spec): string => str_replace('d_rel_depth', "(CASE WHEN s.{$wId} = r.{$wId} THEN 0 ELSE 1 END)", $spec['sqlExpr']),
            $selectExprs,
        );
        $aggList = implode(', ', $exprSqls);

        $sql = "WITH scoped_nodes AS ({$scoped['sql']}) "
            ."SELECT r.{$wId} AS root_id, {$aggList} "
            .'FROM scoped_nodes r '
            .'INNER JOIN scoped_nodes s '
            ."ON ({$matchCond}) "
            ."WHERE r.{$wId} IN ({$placeholders}) "
            ."GROUP BY r.{$wId}";

        $bindings = array_merge($scoped['bindings'], $match['bindings'], $rootChunk);

        return [$sql, $bindings];
    }

    /**
     * @param  list<object>  $nodes
     */
    private function computeNestedSetStackHeight(array $nodes): int
    {
        if (count($nodes) <= 1) {
            return 0;
        }

        $rightStack = [];
        $maxHeight = 0;

        foreach ($nodes as $node) {
            $lft = (int) $node->lft;
            $rgt = (int) $node->rgt;

            while ($rightStack !== [] && end($rightStack) < $lft) {
                array_pop($rightStack);
            }

            $depth = count($rightStack);
            $maxHeight = max($maxHeight, $depth);
            $rightStack[] = $rgt;
        }

        return $maxHeight;
    }

    private function normalizeAggregateValue(mixed $raw, Aggregate $aggregate): int|float|null
    {
        if ($raw === null) {
            return $aggregate === Aggregate::Count ? 0 : null;
        }

        if ($aggregate === Aggregate::Count) {
            return (int) $raw;
        }

        if (! is_numeric($raw)) {
            return null;
        }

        $float = (float) $raw;
        $rounded = round($float, 6);

        if (abs($rounded - round($rounded)) < 1e-9 && abs($rounded) <= PHP_INT_MAX) {
            return (int) round($rounded);
        }

        return $rounded;
    }
}
