<?php

declare(strict_types=1);

namespace Tabula\Tree;

use Closure;
use Illuminate\Support\Collection;
use ReflectionFunction;
use ReflectionNamedType;
use Tabula\Contracts\DataSourceResult;
use Tabula\Enums\Aggregate;
use Tabula\Enums\PaginationMode;
use Tabula\Enums\TreeLoadStrategy;
use Tabula\Enums\TreeRollupScope;
use Tabula\Query\TableQueryContext;
use Tabula\Search\SearchQueryApplier;
use Tabula\Support\ScalarNormalizer;
use Tabula\TableBuilder;
use Tabula\Views\Modes\TreeGridView;

/**
 * In-memory TreeGridView execution engine for CollectionDataSource with full lazy/eager/search/rollup parity.
 *
 * @internal
 */
final class TreeCollectionResolver
{
    public function __construct(
        private readonly TreeAssembler $assembler = new TreeAssembler,
        private readonly TreeRollupResolver $rollupResolver = new TreeRollupResolver,
    ) {}

    /**
     * Determine whether active search, visible filter, or authorized filter preset constrains the query.
     */
    public static function hasActiveSearchOrFilters(TableQueryContext $context): bool
    {
        $state = $context->state;
        $searchConfig = $context->table->search();
        $trimmedSearch = trim($state->search);

        if ($searchConfig !== null && $trimmedSearch !== '' && mb_strlen($trimmedSearch, 'UTF-8') >= $searchConfig->getMinLength()) {
            return true;
        }

        foreach ($context->visibleFilters as $filter) {
            $key = $filter->getKey();

            if (! array_key_exists($key, $state->filters)) {
                continue;
            }

            $value = $state->filters[$key];

            if ($value !== null && $value !== '' && $value !== []) {
                return true;
            }
        }

        if ($state->filterPresets !== []) {
            $builder = TableBuilder::resolve($context->table, $context->config, $context->request);

            foreach ($builder->filterPresets() as $preset) {
                if ($preset->isAuthorized($context->request) && in_array($preset->getKey(), $state->filterPresets, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Execute Lazy or Eager TreeGridView queries against in-memory CollectionDataSource rows.
     *
     * @param  Collection<int, mixed>  $tabScopedRows  Rows filtered by active tab only (full tenant hierarchy)
     * @param  Collection<int, mixed>  $filteredRows  Rows filtered by tab + search + filters + presets
     * @param  Closure(Collection<int, mixed>, TableQueryContext): Collection<int, mixed>  $sortUsing
     * @return DataSourceResult<mixed>
     */
    public function execute(
        Collection $tabScopedRows,
        Collection $filteredRows,
        TreeGridView $view,
        TableQueryContext $context,
        string $rowKey,
        Closure $sortUsing,
    ): DataSourceResult {
        $isFiltered = self::hasActiveSearchOrFilters($context);
        $strategy = $view->getStrategy();
        $siblingSorter = $this->makeSiblingSorter($view, $sortUsing, $rowKey);

        if ($strategy === TreeLoadStrategy::Eager) {
            return $this->executeEager($tabScopedRows, $filteredRows, $view, $context, $rowKey, $isFiltered, $siblingSorter);
        }

        return $this->executeLazy($tabScopedRows, $filteredRows, $view, $context, $rowKey, $isFiltered, $siblingSorter);
    }

    /**
     * Fetch a paginated slice of direct children for Lazy child expansion on CollectionDataSource.
     *
     * @param  Collection<int, mixed>  $tabScopedRows
     * @param  Collection<int, mixed>  $filteredRows
     * @param  Closure(Collection<int, mixed>, TableQueryContext): Collection<int, mixed>  $sortUsing
     * @return array{
     *     not_found?: bool,
     *     max_depth_exceeded?: bool,
     *     depth: int,
     *     rows: Collection<int, mixed>,
     *     total: int,
     *     has_more: bool,
     *     state: ?TreeExecutionState,
     * }
     */
    public function childrenForParent(
        Collection $tabScopedRows,
        Collection $filteredRows,
        string|int $parentId,
        TreeGridView $view,
        TableQueryContext $context,
        string $rowKey,
        int $page,
        int $perPage,
        bool $unfiltered,
        Closure $sortUsing,
    ): array {
        $index = $this->buildHierarchyIndex($tabScopedRows, $view, $rowKey);
        $parentKeyStr = (string) $parentId;

        if (! isset($index['modelsById'][$parentKeyStr])) {
            return ['not_found' => true, 'depth' => 0, 'rows' => new Collection, 'total' => 0, 'has_more' => false, 'state' => null];
        }

        $effectiveMaxDepth = $view->getEffectiveMaxDepth();
        [$parentDepth, $ancestorIds] = $this->resolveNodeDepthAndAncestorsFromIndex($index, $parentKeyStr, $effectiveMaxDepth + 1);

        if ($parentDepth >= $effectiveMaxDepth) {
            return ['max_depth_exceeded' => true, 'depth' => $parentDepth, 'rows' => new Collection, 'total' => 0, 'has_more' => false, 'state' => null];
        }

        $allowedIds = null;

        if (! $unfiltered && self::hasActiveSearchOrFilters($context)) {
            $allowedIds = [];

            foreach ($filteredRows as $row) {
                $allowedIds[(string) TreeAssembler::extractNodeId($row, $rowKey)] = true;
            }
        }

        $children = [];

        foreach ($index['childrenIds'][$parentKeyStr] ?? [] as $childIdKey) {
            if ($allowedIds !== null && ! isset($allowedIds[$childIdKey])) {
                continue;
            }

            if (isset($index['modelsById'][$childIdKey])) {
                $children[] = $index['modelsById'][$childIdKey];
            }
        }

        $siblingSorter = $this->makeSiblingSorter($view, $sortUsing, $rowKey);
        $sortedChildren = $siblingSorter(new Collection($children), $context)->values();

        $total = $sortedChildren->count();
        $offset = max(0, ($page - 1) * $perPage);
        $pageRows = $sortedChildren->slice($offset, $perPage)->values();
        $hasMore = ($offset + $pageRows->count()) < $total;
        $childDepth = $parentDepth + 1;

        $childCountsById = [];
        $hasChildrenMap = [];

        foreach ($pageRows as $row) {
            $idStr = (string) TreeAssembler::extractNodeId($row, $rowKey);
            $cnt = count($index['childrenIds'][$idStr] ?? []);
            $childCountsById[$idStr] = $cnt;
            $hasChildrenMap[$idStr] = $childDepth < $effectiveMaxDepth && $cnt > 0;
        }

        $rollupsById = $this->computeInMemoryRollupsForNodes($index, $pageRows, $hasChildrenMap, $view, $context, $rowKey, $effectiveMaxDepth);
        $sharedAncestors = array_merge($ancestorIds, [$index['idsByString'][$parentKeyStr] ?? $parentId]);

        $state = $this->assembler->buildUniformLevelState(
            rows: $pageRows,
            view: $view,
            rowKey: $rowKey,
            strategy: TreeLoadStrategy::Lazy,
            fixedDepth: $childDepth,
            fixedParentId: $index['idsByString'][$parentKeyStr] ?? $parentId,
            childCountsById: $childCountsById,
            rollupsById: $rollupsById,
            sharedAncestorIds: $sharedAncestors,
            matched: false,
            forceFlat: false,
            totalNodes: $total,
            isFilteredView: false,
        );

        return [
            'depth' => $childDepth,
            'rows' => $pageRows,
            'total' => $total,
            'has_more' => $hasMore,
            'state' => $state,
        ];
    }

    /**
     * @param  Collection<int, mixed>  $tabScopedRows
     * @param  Collection<int, mixed>  $filteredRows
     * @param  Closure(Collection<int, mixed>, TableQueryContext): Collection<int, mixed>  $siblingSorter
     * @return DataSourceResult<mixed>
     */
    private function executeEager(
        Collection $tabScopedRows,
        Collection $filteredRows,
        TreeGridView $view,
        TableQueryContext $context,
        string $rowKey,
        bool $isFiltered,
        Closure $siblingSorter,
    ): DataSourceResult {
        $effectiveMaxDepth = $view->getEffectiveMaxDepth();
        $maxEagerNodes = $view->getEffectiveMaxEagerNodes();

        if ($isFiltered && ! $view->shouldIncludeAncestorsOnMatch()) {
            $sorted = $siblingSorter($filteredRows, $context)->values();
            $truncated = $sorted->count() > $maxEagerNodes;
            $pageRows = $truncated ? $sorted->take($maxEagerNodes)->values() : $sorted;
            $matchedCount = $pageRows->count();
            $rollups = $this->evaluateCustomRollupsOnly($view, $context, $pageRows, $rowKey);

            $treeState = $this->assembler->buildUniformLevelState(
                rows: $pageRows,
                view: $view,
                rowKey: $rowKey,
                strategy: TreeLoadStrategy::Eager,
                fixedDepth: 0,
                fixedParentId: null,
                childCountsById: [],
                rollupsById: $rollups,
                matched: true,
                forceFlat: true,
                totalNodes: $matchedCount,
                matchedCount: $matchedCount,
                isFilteredView: true,
            );

            $treeState = new TreeExecutionState(
                view: $treeState->view,
                strategy: $treeState->strategy,
                maxDepth: $treeState->maxDepth,
                nodesById: $treeState->nodesById,
                truncated: $truncated,
                totalNodes: $matchedCount,
                matchedCount: $matchedCount,
                isFilteredView: true,
            );

            return $this->buildUnpaginatedResult($pageRows, $treeState);
        }

        $index = $this->buildHierarchyIndex($tabScopedRows, $view, $rowKey);

        if ($isFiltered) {
            $sortedMatches = $siblingSorter($filteredRows, $context)->values();
            $matchedSet = [];
            $selectedIds = [];

            foreach ($sortedMatches as $row) {
                $idStr = (string) TreeAssembler::extractNodeId($row, $rowKey);

                if (! isset($index['modelsById'][$idStr])) {
                    continue;
                }

                if (count($matchedSet) >= $maxEagerNodes) {
                    break;
                }

                $matchedSet[$idStr] = true;
                $selectedIds[$idStr] = $index['modelsById'][$idStr];
            }

            $truncated = $sortedMatches->count() > $maxEagerNodes;

            // Walk upward to retain all connected ancestors within maxDepth while respecting maxEagerNodes
            foreach (array_keys($matchedSet) as $mKey) {
                $cur = $index['parentById'][$mKey] ?? null;
                $hops = 0;
                $visited = [$mKey => true];
                $chain = [];

                while ($cur !== null && $hops < $effectiveMaxDepth) {
                    $curStr = (string) $cur;

                    if (isset($visited[$curStr]) || ! isset($index['modelsById'][$curStr])) {
                        break;
                    }

                    $visited[$curStr] = true;

                    if (! isset($selectedIds[$curStr])) {
                        $chain[$curStr] = $index['modelsById'][$curStr];
                    }

                    $cur = $index['parentById'][$curStr] ?? null;
                    $hops++;
                }

                if ($chain !== []) {
                    if (count($selectedIds) + count($chain) > $maxEagerNodes) {
                        $truncated = true;
                        $remaining = max(0, $maxEagerNodes - count($selectedIds));

                        foreach (array_slice($chain, -$remaining, $remaining, true) as $k => $m) {
                            $selectedIds[$k] = $m;
                        }
                    } else {
                        foreach ($chain as $k => $m) {
                            $selectedIds[$k] = $m;
                        }
                    }
                }
            }

            $forestModels = new Collection(array_values($selectedIds));

            $assembled = $this->assembler->assembleForest(
                models: $forestModels,
                view: $view,
                context: $context,
                rowKey: $rowKey,
                strategy: TreeLoadStrategy::Eager,
                matchedIds: $matchedSet,
                truncated: $truncated,
                totalNodes: $forestModels->count(),
                matchedCount: count($matchedSet),
                isFilteredView: true,
                sortChildren: $siblingSorter,
            );

            return $this->buildUnpaginatedResult($assembled['rows'], $assembled['state']);
        }

        // Unfiltered Eager: BFS slice from roots respecting maxDepth and maxEagerNodes
        [$bfsModels, $truncated] = $this->sliceBfsEagerNodes($index, $view, $context, $effectiveMaxDepth, $maxEagerNodes);

        $assembled = $this->assembler->assembleForest(
            models: $bfsModels,
            view: $view,
            context: $context,
            rowKey: $rowKey,
            strategy: TreeLoadStrategy::Eager,
            matchedIds: null,
            truncated: $truncated,
            totalNodes: $bfsModels->count(),
            matchedCount: null,
            isFilteredView: false,
            sortChildren: $siblingSorter,
        );

        return $this->buildUnpaginatedResult($assembled['rows'], $assembled['state']);
    }

    /**
     * @param  Collection<int, mixed>  $tabScopedRows
     * @param  Collection<int, mixed>  $filteredRows
     * @param  Closure(Collection<int, mixed>, TableQueryContext): Collection<int, mixed>  $siblingSorter
     * @return DataSourceResult<mixed>
     */
    private function executeLazy(
        Collection $tabScopedRows,
        Collection $filteredRows,
        TreeGridView $view,
        TableQueryContext $context,
        string $rowKey,
        bool $isFiltered,
        Closure $siblingSorter,
    ): DataSourceResult {
        $effectiveMaxDepth = $view->getEffectiveMaxDepth();

        if ($isFiltered) {
            $sortedMatches = $siblingSorter($filteredRows, $context)->values();
            $paginated = $this->paginateCollection($sortedMatches, $context);
            $matchedPageRows = $paginated->rows;
            $matchedCount = $matchedPageRows->count();

            if (! $view->shouldIncludeAncestorsOnMatch()) {
                $rollups = $this->evaluateCustomRollupsOnly($view, $context, $matchedPageRows, $rowKey);
                $treeState = $this->assembler->buildUniformLevelState(
                    rows: $matchedPageRows,
                    view: $view,
                    rowKey: $rowKey,
                    strategy: TreeLoadStrategy::Lazy,
                    fixedDepth: 0,
                    fixedParentId: null,
                    childCountsById: [],
                    rollupsById: $rollups,
                    matched: true,
                    forceFlat: true,
                    totalNodes: $paginated->total,
                    matchedCount: $matchedCount,
                    isFilteredView: true,
                );

                return $this->attachTreeStateToResult($paginated, $matchedPageRows, $treeState);
            }

            $index = $this->buildHierarchyIndex($tabScopedRows, $view, $rowKey);
            $matchedSet = [];
            $forestModelsById = [];

            foreach ($matchedPageRows as $row) {
                $idStr = (string) TreeAssembler::extractNodeId($row, $rowKey);
                $matchedSet[$idStr] = true;
                $forestModelsById[$idStr] = $index['modelsById'][$idStr] ?? $row;

                $cur = $index['parentById'][$idStr] ?? null;
                $hops = 0;
                $visited = [$idStr => true];

                while ($cur !== null && $hops < $effectiveMaxDepth) {
                    $curStr = (string) $cur;

                    if (isset($visited[$curStr]) || ! isset($index['modelsById'][$curStr])) {
                        break;
                    }

                    $visited[$curStr] = true;
                    $forestModelsById[$curStr] = $index['modelsById'][$curStr];
                    $cur = $index['parentById'][$curStr] ?? null;
                    $hops++;
                }
            }

            $assembled = $this->assembler->assembleForest(
                models: new Collection(array_values($forestModelsById)),
                view: $view,
                context: $context,
                rowKey: $rowKey,
                strategy: TreeLoadStrategy::Lazy,
                matchedIds: $matchedSet,
                truncated: false,
                totalNodes: $paginated->total ?? $matchedCount,
                matchedCount: $matchedCount,
                isFilteredView: true,
                sortChildren: $siblingSorter,
            );

            return $this->attachTreeStateToResult($paginated, $assembled['rows'], $assembled['state']);
        }

        // Lazy unfiltered roots
        $index = $this->buildHierarchyIndex($tabScopedRows, $view, $rowKey);
        $roots = $this->resolveRootModelsFromIndex($index, $view, $context);
        $sortedRoots = $siblingSorter(new Collection($roots), $context)->values();
        $paginated = $this->paginateCollection($sortedRoots, $context);

        $childCountsById = [];
        $hasChildrenMap = [];

        foreach ($paginated->rows as $row) {
            $idStr = (string) TreeAssembler::extractNodeId($row, $rowKey);
            $cnt = count($index['childrenIds'][$idStr] ?? []);
            $childCountsById[$idStr] = $cnt;
            $hasChildrenMap[$idStr] = $effectiveMaxDepth > 0 && $cnt > 0;
        }

        $rollupsById = $this->computeInMemoryRollupsForNodes($index, $paginated->rows, $hasChildrenMap, $view, $context, $rowKey, $effectiveMaxDepth);

        $treeState = $this->assembler->buildUniformLevelState(
            rows: $paginated->rows,
            view: $view,
            rowKey: $rowKey,
            strategy: TreeLoadStrategy::Lazy,
            fixedDepth: 0,
            fixedParentId: null,
            childCountsById: $childCountsById,
            rollupsById: $rollupsById,
            sharedAncestorIds: [],
            matched: false,
            forceFlat: false,
            totalNodes: $paginated->total,
            isFilteredView: false,
        );

        return $this->attachTreeStateToResult($paginated, $paginated->rows, $treeState);
    }

    /**
     * @param  Collection<int, mixed>  $rows
     * @return array{
     *     modelsById: array<string, mixed>,
     *     idsByString: array<string, string|int>,
     *     parentById: array<string, string|int|null>,
     *     childrenIds: array<string, list<string>>,
     *     rootIds: list<string>,
     * }
     */
    private function buildHierarchyIndex(Collection $rows, TreeGridView $view, string $rowKey): array
    {
        $modelsById = [];
        $idsByString = [];

        foreach ($rows as $row) {
            $id = TreeAssembler::extractNodeId($row, $rowKey);
            $idKey = (string) $id;

            if (! isset($modelsById[$idKey])) {
                $modelsById[$idKey] = $row;
                $idsByString[$idKey] = $id;
            }
        }

        $parentById = $this->assembler->resolveEffectiveParentIds($rows, $modelsById, $view, $rowKey);
        $childrenIds = [];
        $rootIds = [];

        foreach ($modelsById as $idKey => $_) {
            $parentId = $parentById[$idKey] ?? null;

            if ($parentId === null || ! isset($modelsById[(string) $parentId])) {
                $rootIds[] = $idKey;
            } else {
                $childrenIds[(string) $parentId][] = $idKey;
            }
        }

        return [
            'modelsById' => $modelsById,
            'idsByString' => $idsByString,
            'parentById' => $parentById,
            'childrenIds' => $childrenIds,
            'rootIds' => $rootIds,
        ];
    }

    /**
     * @param  array{
     *     modelsById: array<string, mixed>,
     *     idsByString: array<string, string|int>,
     *     parentById: array<string, string|int|null>,
     *     childrenIds: array<string, list<string>>,
     *     rootIds: list<string>,
     * }  $index
     * @return list<mixed>
     */
    private function resolveRootModelsFromIndex(array $index, TreeGridView $view, TableQueryContext $context): array
    {
        $rootCb = $view->getRootQuery();

        if ($rootCb !== null) {
            $params = (new ReflectionFunction($rootCb))->getParameters();

            if ($params !== []) {
                $firstType = $params[0]->getType();
                $expectsQuery = $firstType instanceof ReflectionNamedType && str_contains($firstType->getName(), 'Builder');

                if (! $expectsQuery) {
                    $roots = [];

                    foreach ($index['modelsById'] as $row) {
                        $matched = count($params) >= 2 ? (bool) $rootCb($row, $context) : (bool) $rootCb($row);

                        if ($matched) {
                            $roots[] = $row;
                        }
                    }

                    return $roots;
                }
            }
        }

        $roots = [];

        foreach ($index['rootIds'] as $rootIdKey) {
            $roots[] = $index['modelsById'][$rootIdKey];
        }

        return $roots;
    }

    /**
     * @param  array{
     *     modelsById: array<string, mixed>,
     *     idsByString: array<string, string|int>,
     *     parentById: array<string, string|int|null>,
     *     childrenIds: array<string, list<string>>,
     *     rootIds: list<string>,
     * }  $index
     * @return array{0: Collection<int, mixed>, 1: bool}
     */
    private function sliceBfsEagerNodes(
        array $index,
        TreeGridView $view,
        TableQueryContext $context,
        int $effectiveMaxDepth,
        int $maxEagerNodes,
    ): array {
        $queue = [];
        $visited = [];
        $roots = $this->resolveRootModelsFromIndex($index, $view, $context);
        $rootIdMap = [];

        foreach ($roots as $rootRow) {
            foreach ($index['modelsById'] as $idStr => $indexedRow) {
                if ($indexedRow === $rootRow) {
                    $rootIdMap[] = $idStr;

                    break;
                }
            }
        }

        foreach ($rootIdMap as $rKey) {
            $queue[] = [$rKey, 0];
            $visited[$rKey] = true;
        }

        $kept = [];
        $truncated = false;
        $cursor = 0;

        while ($cursor < count($queue)) {
            [$nodeKey, $depth] = $queue[$cursor];
            $cursor++;

            if (count($kept) >= $maxEagerNodes) {
                $truncated = true;

                break;
            }

            $kept[] = $index['modelsById'][$nodeKey];

            if ($depth >= $effectiveMaxDepth) {
                continue;
            }

            foreach ($index['childrenIds'][$nodeKey] ?? [] as $childKey) {
                if (! isset($visited[$childKey]) && isset($index['modelsById'][$childKey])) {
                    $visited[$childKey] = true;
                    $queue[] = [$childKey, $depth + 1];
                }
            }
        }

        return [new Collection($kept), $truncated];
    }

    /**
     * @param  array{
     *     modelsById: array<string, mixed>,
     *     idsByString: array<string, string|int>,
     *     parentById: array<string, string|int|null>,
     *     childrenIds: array<string, list<string>>,
     *     rootIds: list<string>,
     * }  $index
     * @return array{0: int, 1: list<string|int>}
     */
    private function resolveNodeDepthAndAncestorsFromIndex(array $index, string $nodeKeyStr, int $hopCap): array
    {
        $ancestorsDesc = [];
        $cur = $index['parentById'][$nodeKeyStr] ?? null;
        $visited = [$nodeKeyStr => true];

        while ($cur !== null && count($ancestorsDesc) < $hopCap) {
            $curStr = (string) $cur;

            if (isset($visited[$curStr]) || ! isset($index['modelsById'][$curStr])) {
                break;
            }

            $visited[$curStr] = true;
            $ancestorsDesc[] = $index['idsByString'][$curStr] ?? $cur;
            $cur = $index['parentById'][$curStr] ?? null;
        }

        return [count($ancestorsDesc), array_reverse($ancestorsDesc)];
    }

    /**
     * @param  array{
     *     modelsById: array<string, mixed>,
     *     idsByString: array<string, string|int>,
     *     parentById: array<string, string|int|null>,
     *     childrenIds: array<string, list<string>>,
     *     rootIds: list<string>,
     * }  $index
     * @param  Collection<int, mixed>  $nodes
     * @param  array<string, bool>  $hasChildrenMap
     * @return array<string, array<string, array{
     *     value: int|float|string|null,
     *     formatted?: string|null,
     *     aggregate: string,
     *     label?: string|null,
     *     scope: string,
     * }>>
     */
    private function computeInMemoryRollupsForNodes(
        array $index,
        Collection $nodes,
        array $hasChildrenMap,
        TreeGridView $view,
        TableQueryContext $context,
        string $rowKey,
        int $effectiveMaxDepth,
    ): array {
        if ($nodes->isEmpty() || ! $view->hasRollups()) {
            return [];
        }

        $builder = TableBuilder::resolve($context->table, $context->config, $context->request);
        $rollups = $view->resolveAuthorizedRollups($builder, $context->request, $context->endpoint, $context->config);
        $customCallback = $view->getRollupUsing();

        if ($rollups === [] && $customCallback === null) {
            return [];
        }

        $result = [];

        if ($rollups !== []) {
            $attrMap = TreeRollupResolver::resolveColumnAttributeMap($context);

            foreach ($nodes as $row) {
                $id = TreeAssembler::extractNodeId($row, $rowKey);
                $idKey = (string) $id;
                $hasChildren = $hasChildrenMap[$idKey] ?? false;

                // Collect bounded cycle-safe subtree starting at $idKey
                $descendants = [];
                $visited = [$idKey => true];
                $queue = [[$idKey, 0]];
                $qIdx = 0;

                while ($qIdx < count($queue)) {
                    [$curKey, $d] = $queue[$qIdx];
                    $qIdx++;

                    if ($d >= $effectiveMaxDepth) {
                        continue;
                    }

                    foreach ($index['childrenIds'][$curKey] ?? [] as $cKey) {
                        if (! isset($visited[$cKey]) && isset($index['modelsById'][$cKey])) {
                            $visited[$cKey] = true;
                            $descendants[] = $index['modelsById'][$cKey];
                            $queue[] = [$cKey, $d + 1];
                        }
                    }
                }

                foreach ($rollups as $colKey => $rollup) {
                    if (! $hasChildren && ! $rollup->shouldIncludeInLeaves()) {
                        continue;
                    }

                    $targetRows = $rollup->getScope() === TreeRollupScope::DescendantsOnly
                        ? $descendants
                        : array_merge([$row], $descendants);

                    $val = $this->aggregateInMemory($targetRows, $colKey, $rollup, $attrMap);
                    $result[$idKey][$colKey] = [
                        'value' => $val,
                        'formatted' => $rollup->formatValue($val, $row),
                        'aggregate' => $rollup->getAggregate()->value,
                        'label' => $rollup->getLabel($colKey),
                        'scope' => $rollup->getScope()->value,
                    ];
                }
            }
        }

        if ($customCallback !== null) {
            $customMap = $this->rollupResolver->evaluateCustomRollups($customCallback, $nodes, $context, $rollups, $view);

            foreach ($customMap as $idKey => $entries) {
                foreach ($entries as $colKey => $entry) {
                    $result[$idKey][$colKey] = $entry;
                }
            }
        }

        return $result;
    }

    /**
     * @param  list<mixed>  $rows
     * @param  array<string, string>  $attrMap
     */
    private function aggregateInMemory(array $rows, string $colKey, TreeRollup $rollup, array $attrMap): int|float|null
    {
        $agg = $rollup->getAggregate();
        $explicitSource = $rollup->getSourceColumn();

        if ($agg === Aggregate::Count && $explicitSource === null) {
            return count($rows);
        }

        $attr = $explicitSource ?? ($attrMap[$colKey] ?? $colKey);
        $segments = SearchQueryApplier::splitDotSegments($attr);

        if ($agg === Aggregate::Count) {
            $count = 0;

            foreach ($rows as $r) {
                if (ScalarNormalizer::enumValue(SearchQueryApplier::readDotValue($r, $attr, $segments)) !== null) {
                    $count++;
                }
            }

            return $count;
        }

        $values = [];

        foreach ($rows as $r) {
            $val = ScalarNormalizer::enumValue(SearchQueryApplier::readDotValue($r, $attr, $segments));

            if (is_numeric($val)) {
                $values[] = (float) $val;
            }
        }

        if ($values === []) {
            return null;
        }

        $raw = match ($agg) {
            Aggregate::Sum => array_sum($values),
            Aggregate::Avg => array_sum($values) / count($values),
            Aggregate::Min => min($values),
            Aggregate::Max => max($values),
        };

        return TreeRollupResolver::normalizeNumber($raw, $agg);
    }

    /**
     * @param  Collection<int, mixed>  $nodes
     * @return array<string, array<string, array{
     *     value: int|float|string|null,
     *     formatted?: string|null,
     *     aggregate: string,
     *     label?: string|null,
     *     scope: string,
     * }>>
     */
    private function evaluateCustomRollupsOnly(
        TreeGridView $view,
        TableQueryContext $context,
        Collection $nodes,
        string $rowKey,
    ): array {
        unset($rowKey);
        $custom = $view->getRollupUsing();

        if ($custom === null || $nodes->isEmpty()) {
            return [];
        }

        $builder = TableBuilder::resolve($context->table, $context->config, $context->request);
        $rollups = $view->resolveAuthorizedRollups($builder, $context->request, $context->endpoint, $context->config);

        return $this->rollupResolver->evaluateCustomRollups($custom, $nodes, $context, $rollups, $view);
    }

    /**
     * @param  Closure(Collection<int, mixed>, TableQueryContext): Collection<int, mixed>  $sortUsing
     * @return Closure(Collection<int, mixed>, TableQueryContext): Collection<int, mixed>
     */
    private function makeSiblingSorter(TreeGridView $view, Closure $sortUsing, string $rowKey): Closure
    {
        $orderColumn = $view->getOrderColumn();
        $storage = $view->getStorage();
        $leftCol = $view->getLeftColumn();

        return static function (Collection $siblings, TableQueryContext $context) use ($sortUsing, $orderColumn, $storage, $leftCol, $rowKey): Collection {
            if ($siblings->count() <= 1) {
                return $siblings;
            }

            if ($context->state->sort !== []) {
                return $sortUsing($siblings, $context);
            }

            $tieCol = $orderColumn ?? ($storage === TreeStorage::NestedSet ? $leftCol : null);

            if ($tieCol === null) {
                return $siblings->values();
            }

            $segments = SearchQueryApplier::splitDotSegments($tieCol);
            $rkSegments = SearchQueryApplier::splitDotSegments($rowKey);
            $decorated = [];

            foreach ($siblings as $idx => $item) {
                $ord = ScalarNormalizer::enumValue(SearchQueryApplier::readDotValue($item, $tieCol, $segments));
                $rk = ScalarNormalizer::enumValue(SearchQueryApplier::readDotValue($item, $rowKey, $rkSegments));
                $decorated[] = [$item, $ord, $rk, $idx];
            }

            usort($decorated, static function (array $a, array $b): int {
                $oa = $a[1];
                $ob = $b[1];

                if ($oa === null && $ob !== null) {
                    return 1;
                }

                if ($oa !== null && $ob === null) {
                    return -1;
                }

                if ($oa !== $ob) {
                    $cmp = (is_numeric($oa) && is_numeric($ob))
                        ? ((float) $oa <=> (float) $ob)
                        : strnatcasecmp((string) $oa, (string) $ob);

                    if ($cmp !== 0) {
                        return $cmp;
                    }
                }

                $ra = $a[2];
                $rb = $b[2];

                if ($ra !== $rb) {
                    return (is_numeric($ra) && is_numeric($rb))
                        ? ((float) $ra <=> (float) $rb)
                        : strnatcasecmp((string) $ra, (string) $rb);
                }

                return $a[3] <=> $b[3];
            });

            return new Collection(array_column($decorated, 0));
        };
    }

    /**
     * @param  Collection<int, mixed>  $sorted
     * @return DataSourceResult<mixed>
     */
    private function paginateCollection(Collection $sorted, TableQueryContext $context): DataSourceResult
    {
        $mode = $context->config->getPaginationMode();

        if ($mode === PaginationMode::None) {
            if ($context->config->isVirtualized()) {
                $offset = max(0, $context->state->rangeOffset ?? 0);
                $limit = max(1, $context->state->rangeLimit ?? $context->config->getVirtualChunkSize());
                $total = $sorted->count();
                $rows = $offset < $total
                    ? $sorted->slice($offset, $limit)->values()
                    : new Collection;

                return DataSourceResult::virtualRange($rows, $offset, $limit, $total);
            }

            $rows = $sorted->values();
            $count = $rows->count();

            return new DataSourceResult(
                rows: $rows,
                mode: PaginationMode::None,
                currentPage: 1,
                perPage: $count,
                total: $count,
                lastPage: 1,
                from: $count > 0 ? 1 : null,
                to: $count > 0 ? $count : null,
                hasMore: false,
                hasPrevious: false,
            );
        }

        $perPage = max(1, $context->state->perPage);
        $page = max(1, $context->state->page);

        if ($mode === PaginationMode::Simple) {
            $offset = ($page - 1) * $perPage;
            $slice = $sorted->slice($offset, $perPage + 1)->values();
            $hasMore = $slice->count() > $perPage;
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
        $effectivePage = $context->config->shouldClampOutOfRangePage() && $page > $lastPage
            ? $lastPage
            : $page;
        $offset = ($effectivePage - 1) * $perPage;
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
     * @param  Collection<int, mixed>  $rows
     * @return DataSourceResult<mixed>
     */
    private function buildUnpaginatedResult(Collection $rows, TreeExecutionState $treeState): DataSourceResult
    {
        $count = $rows->count();

        return new DataSourceResult(
            rows: $rows,
            mode: PaginationMode::None,
            currentPage: 1,
            perPage: $count,
            total: $count,
            lastPage: 1,
            from: $count > 0 ? 1 : null,
            to: $count > 0 ? $count : null,
            hasMore: false,
            hasPrevious: false,
            treeState: $treeState,
        );
    }

    /**
     * @param  DataSourceResult<mixed>  $paginated
     * @param  Collection<int, mixed>  $rows
     * @return DataSourceResult<mixed>
     */
    private function attachTreeStateToResult(
        DataSourceResult $paginated,
        Collection $rows,
        TreeExecutionState $treeState,
    ): DataSourceResult {
        return new DataSourceResult(
            rows: $rows,
            mode: $paginated->mode,
            currentPage: $paginated->currentPage,
            perPage: $paginated->perPage,
            total: $paginated->total,
            totalIsEstimate: $paginated->totalIsEstimate,
            totalCapped: $paginated->totalCapped,
            lastPage: $paginated->lastPage,
            from: $paginated->from,
            to: $paginated->to,
            nextCursor: $paginated->nextCursor,
            prevCursor: $paginated->prevCursor,
            hasMore: $paginated->hasMore,
            hasPrevious: $paginated->hasPrevious,
            dateWindow: $paginated->dateWindow,
            gridPagination: $paginated->gridPagination,
            virtual: $paginated->virtual,
            treeState: $treeState,
        );
    }
}
