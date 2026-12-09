<?php

declare(strict_types=1);

namespace Tabula\Tree;

use Closure;
use Illuminate\Support\Collection;
use Tabula\Enums\Aggregate;
use Tabula\Enums\TreeLoadStrategy;
use Tabula\Enums\TreeRollupScope;
use Tabula\Enums\TreeStorage;
use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\Query\TableQueryContext;
use Tabula\Search\SearchQueryApplier;
use Tabula\Support\ScalarNormalizer;
use Tabula\TableBuilder;
use Tabula\Views\Modes\TreeGridView;

/**
 * Deterministic DFS tree builder, cycle breaker, depth capper, and O(N) post-order rollup calculator.
 *
 * @internal
 */
final class TreeAssembler
{
    public function __construct(
        private readonly TreeQueryCompiler $compiler = new TreeQueryCompiler,
        private readonly TreeRollupResolver $rollupResolver = new TreeRollupResolver,
    ) {}

    /**
     * Read and normalize a node's scalar primary key using dot-path syntax.
     */
    public static function extractNodeId(mixed $row, string $rowKey): string|int
    {
        $segments = SearchQueryApplier::splitDotSegments($rowKey);
        $raw = ScalarNormalizer::enumValue(SearchQueryApplier::readDotValue($row, $rowKey, $segments));

        if ((! is_int($raw) && ! is_string($raw)) || $raw === '') {
            throw InvalidRowKeyException::malformed();
        }

        return $raw;
    }

    /**
     * Read a node's parent identifier normalizing `rootValue` (e.g., 0 or null) to null.
     */
    public static function extractParentId(mixed $row, TreeGridView $view): string|int|null
    {
        $parentCol = $view->getParentColumn();
        $segments = SearchQueryApplier::splitDotSegments($parentCol);
        $rawParent = ScalarNormalizer::enumValue(SearchQueryApplier::readDotValue($row, $parentCol, $segments));

        if ($rawParent === null || $rawParent === '') {
            return null;
        }

        $rootValue = ScalarNormalizer::enumValue($view->getRootValue());

        if ($rootValue !== null) {
            if ($rawParent === $rootValue) {
                return null;
            }

            if ((is_int($rawParent) || is_float($rawParent)) && is_numeric($rootValue) && (float) $rawParent === (float) $rootValue) {
                return null;
            }

            if (is_string($rawParent) && is_int($rootValue) && ctype_digit($rawParent) && (int) $rawParent === $rootValue) {
                return null;
            }
        }

        return (is_int($rawParent) || is_string($rawParent)) ? $rawParent : null;
    }

    /**
     * Derive effective parent ID map and depth hints for an eager forest according to storage strategy.
     *
     * @param  Collection<int, mixed>  $models
     * @param  array<string, mixed>  $modelsById
     * @return array<string, string|int|null>
     */
    public function resolveEffectiveParentIds(
        Collection $models,
        array $modelsById,
        TreeGridView $view,
        string $rowKey,
    ): array {
        $storage = $view->getStorage();
        $parentById = [];

        if ($storage === TreeStorage::NestedSet) {
            $leftCol = $view->getLeftColumn();
            $rightCol = $view->getRightColumn();
            $lftSegs = SearchQueryApplier::splitDotSegments($leftCol);
            $rgtSegs = SearchQueryApplier::splitDotSegments($rightCol);

            $sortable = [];

            foreach ($models as $index => $row) {
                $id = self::extractNodeId($row, $rowKey);
                $lft = SearchQueryApplier::readDotValue($row, $leftCol, $lftSegs);
                $rgt = SearchQueryApplier::readDotValue($row, $rightCol, $rgtSegs);

                if (is_numeric($lft) && is_numeric($rgt) && (int) $lft < (int) $rgt) {
                    $sortable[] = [
                        'id' => $id,
                        'lft' => (int) $lft,
                        'rgt' => (int) $rgt,
                        'order' => $index,
                    ];
                }
            }

            if (count($sortable) === count($modelsById) && $sortable !== []) {
                usort($sortable, static function (array $a, array $b): int {
                    $cmp = $a['lft'] <=> $b['lft'];

                    return $cmp !== 0 ? $cmp : ($a['order'] <=> $b['order']);
                });

                /** @var list<array{id: string|int, rgt: int}> $stack */
                $stack = [];

                foreach ($sortable as $node) {
                    while ($stack !== [] && end($stack)['rgt'] < $node['lft']) {
                        array_pop($stack);
                    }

                    $idKey = (string) $node['id'];
                    $parentById[$idKey] = $stack !== [] ? end($stack)['id'] : null;
                    $stack[] = ['id' => $node['id'], 'rgt' => $node['rgt']];
                }

                return $parentById;
            }
        }

        if ($storage === TreeStorage::MaterializedPath) {
            $pathCol = $view->getPathColumn();
            $sep = $view->getPathSeparator();
            $pathSegs = SearchQueryApplier::splitDotSegments($pathCol);
            $pathToId = [];

            foreach ($modelsById as $idKey => $row) {
                $p = SearchQueryApplier::readDotValue($row, $pathCol, $pathSegs);

                if (is_string($p) && $p !== '') {
                    $pathToId[$p] = $this->extractNodeId($row, $rowKey);
                    $trimmedPath = trim($p, $sep);
                    if ($trimmedPath !== '') {
                        $pathToId['__trim__:'.$trimmedPath] = $pathToId[$p];
                    }
                }
            }

            foreach ($modelsById as $idKey => $row) {
                $p = SearchQueryApplier::readDotValue($row, $pathCol, $pathSegs);
                $resolvedParent = null;

                if (is_string($p) && $p !== '') {
                    $prefixes = $this->compiler->extractMaterializedPathAncestorPrefixes($p, $sep);

                    for ($i = count($prefixes) - 1; $i >= 0; $i--) {
                        $candidate = $prefixes[$i];

                        if (isset($pathToId[$candidate]) && (string) $pathToId[$candidate] !== $idKey) {
                            $resolvedParent = $pathToId[$candidate];

                            break;
                        }

                        $trimmedCand = trim($candidate, $sep);

                        if ($trimmedCand !== '' && isset($pathToId['__trim__:'.$trimmedCand]) && (string) $pathToId['__trim__:'.$trimmedCand] !== $idKey) {
                            $resolvedParent = $pathToId['__trim__:'.$trimmedCand];

                            break;
                        }
                    }
                }

                if ($resolvedParent === null) {
                    $fallbackParent = self::extractParentId($row, $view);

                    if ($fallbackParent !== null && isset($modelsById[(string) $fallbackParent]) && (string) $fallbackParent !== $idKey) {
                        $resolvedParent = $fallbackParent;
                    }
                }

                $parentById[$idKey] = $resolvedParent;
            }

            return $parentById;
        }

        foreach ($modelsById as $idKey => $row) {
            $parentId = self::extractParentId($row, $view);

            if ($parentId !== null && ((string) $parentId === $idKey || ! isset($modelsById[(string) $parentId]))) {
                $parentId = null;
            }

            $parentById[$idKey] = $parentId;
        }

        return $parentById;
    }

    /**
     * Assemble a deterministic, cycle-safe DFS forest for Eager mode OR Lazy RetainAncestors search mode.
     *
     * @param  Collection<int, mixed>  $models
     * @param  array<string, true>|null  $matchedIds  Map of raw node ID => true when search/filter is active
     * @param  Closure(Collection<int, mixed>, TableQueryContext): Collection<int, mixed>|null  $sortChildren
     * @return array{rows: Collection<int, mixed>, state: TreeExecutionState}
     */
    public function assembleForest(
        Collection $models,
        TreeGridView $view,
        TableQueryContext $context,
        string $rowKey,
        TreeLoadStrategy $strategy,
        ?array $matchedIds = null,
        bool $truncated = false,
        ?int $totalNodes = null,
        ?int $matchedCount = null,
        bool $isFilteredView = false,
        ?Closure $sortChildren = null,
    ): array {
        $effectiveMaxDepth = $view->getEffectiveMaxDepth();

        if ($models->isEmpty()) {
            return [
                'rows' => new Collection,
                'state' => new TreeExecutionState(
                    view: $view,
                    strategy: $strategy,
                    maxDepth: $effectiveMaxDepth,
                    nodesById: [],
                    truncated: $truncated,
                    totalNodes: $totalNodes ?? 0,
                    matchedCount: $matchedCount,
                    isFilteredView: $isFilteredView,
                ),
            ];
        }

        $modelsById = [];
        $idsByString = [];

        foreach ($models as $row) {
            $id = self::extractNodeId($row, $rowKey);
            $idKey = (string) $id;

            if (! isset($modelsById[$idKey])) {
                $modelsById[$idKey] = $row;
                $idsByString[$idKey] = $id;
            }
        }

        $parentById = $this->resolveEffectiveParentIds($models, $modelsById, $view, $rowKey);

        $roots = [];
        $childrenMap = [];

        foreach ($modelsById as $idKey => $row) {
            $parentId = $parentById[$idKey] ?? null;

            if ($parentId === null || ! isset($modelsById[(string) $parentId])) {
                $roots[] = $row;
            } else {
                $childrenMap[(string) $parentId][] = $row;
            }
        }

        if ($sortChildren !== null) {
            if (count($roots) > 1) {
                $roots = $sortChildren(new Collection($roots), $context)->values()->all();
            }

            foreach ($childrenMap as $pKey => $children) {
                if (count($children) > 1) {
                    $childrenMap[$pKey] = $sortChildren(new Collection($children), $context)->values()->all();
                }
            }
        }

        $orderedRows = [];
        $nodeMeta = [];
        $emitted = [];
        $defaultExpandedDepth = $view->getDefaultExpandedDepth();
        $showChildCounts = $view->showsChildCounts();
        $builder = TableBuilder::resolve($context->table, $context->config, $context->request);
        $rollups = $view->resolveAuthorizedRollups($builder, $context->request, $context->endpoint, $context->config);
        $columnsByAttr = TreeRollupResolver::resolveColumnAttributeMap($context);
        $shouldComputePostOrderRollups = $rollups !== [];

        /** @var array<string, array<string, array{sum: float, count: int, min: float|null, max: float|null}>> $descStats */
        $descStats = [];
        /** @var array<string, array<string, array{sum: float, count: int, min: float|null, max: float|null}>> $selfDescStats */
        $selfDescStats = [];

        $walk = function (
            mixed $row,
            ?string $parentKeyStr,
            array $ancestorIds,
            array $branchVisited,
        ) use (
            &$walk,
            &$orderedRows,
            &$nodeMeta,
            &$emitted,
            &$childrenMap,
            &$descStats,
            &$selfDescStats,
            $idsByString,
            $rowKey,
            $effectiveMaxDepth,
            $defaultExpandedDepth,
            $showChildCounts,
            $isFilteredView,
            $matchedIds,
            $rollups,
            $columnsByAttr,
            $shouldComputePostOrderRollups,
        ): bool {
            $id = self::extractNodeId($row, $rowKey);
            $idKey = (string) $id;

            if (isset($branchVisited[$idKey]) || isset($emitted[$idKey])) {
                return false;
            }

            $emitted[$idKey] = true;
            $branchVisited[$idKey] = true;
            $depth = count($ancestorIds);
            $depthCapped = $depth >= $effectiveMaxDepth;

            $isMatched = $isFilteredView && ($matchedIds !== null && isset($matchedIds[$idKey]));
            $isAncestorContext = $isFilteredView && ! $isMatched;

            $slotIndex = count($orderedRows);
            $orderedRows[] = $row;

            $nextAncestorIds = $ancestorIds;
            $nextAncestorIds[] = $id;

            $directChildren = $depthCapped ? [] : ($childrenMap[$idKey] ?? []);
            $emittedChildKeys = [];
            $anyDescendantMatched = false;

            foreach ($directChildren as $childRow) {
                $childId = self::extractNodeId($childRow, $rowKey);
                $childKey = (string) $childId;

                if (isset($branchVisited[$childKey]) || isset($emitted[$childKey])) {
                    continue;
                }

                $childSubtreeHasMatch = $walk($childRow, $idKey, $nextAncestorIds, $branchVisited);
                $emittedChildKeys[] = $childKey;

                if ($childSubtreeHasMatch) {
                    $anyDescendantMatched = true;
                }
            }

            $childCount = count($emittedChildKeys);
            $hasChildren = ! $depthCapped && $childCount > 0;

            $expanded = $isFilteredView
                ? ($hasChildren && ($anyDescendantMatched || $isAncestorContext))
                : ($hasChildren && $depth < $defaultExpandedDepth);

            $nodeRollups = [];

            if ($shouldComputePostOrderRollups) {
                $ownAgg = [];
                $descAgg = [];
                $selfAndDescAgg = [];

                foreach ($rollups as $colKey => $rollup) {
                    $emptyStat = ['sum' => 0.0, 'count' => 0, 'min' => null, 'max' => null];
                    $descStat = $emptyStat;

                    foreach ($emittedChildKeys as $cKey) {
                        if (isset($selfDescStats[$cKey][$colKey])) {
                            $descStat = self::mergeStats($descStat, $selfDescStats[$cKey][$colKey]);
                        }
                    }

                    $ownMetric = self::readOwnRollupMetric($row, $colKey, $rollup, $columnsByAttr);
                    $selfAndDescStat = $ownMetric !== null
                        ? self::mergeStats($descStat, ['sum' => $ownMetric, 'count' => 1, 'min' => $ownMetric, 'max' => $ownMetric])
                        : $descStat;

                    $descStats[$idKey][$colKey] = $descStat;
                    $selfDescStats[$idKey][$colKey] = $selfAndDescStat;
                    unset($ownAgg);

                    $chosenStat = $rollup->getScope() === TreeRollupScope::DescendantsOnly
                        ? $descStat
                        : $selfAndDescStat;

                    if ($hasChildren || $rollup->shouldIncludeInLeaves()) {
                        $val = self::finalizeStatValue($chosenStat, $rollup->getAggregate());
                        $nodeRollups[$colKey] = [
                            'value' => $val,
                            'formatted' => $rollup->formatValue($val, $row),
                            'aggregate' => $rollup->getAggregate()->value,
                            'label' => $rollup->getLabel($colKey),
                            'scope' => $rollup->getScope()->value,
                        ];
                    }
                }
            }

            $nodeMeta[$idKey] = [
                'parent_id' => $parentKeyStr !== null ? ($idsByString[$parentKeyStr] ?? null) : null,
                'depth' => $depth,
                'has_children' => $hasChildren,
                'children_count' => $depthCapped
                    ? ($showChildCounts ? 0 : null)
                    : ($showChildCounts ? $childCount : null),
                'depth_capped' => $depthCapped,
                'expanded' => $expanded,
                'matched' => $isMatched,
                'is_ancestor_context' => $isAncestorContext,
                'ancestor_ids' => $ancestorIds,
                'rollups' => $nodeRollups,
            ];

            return $isMatched || $anyDescendantMatched;
        };

        foreach ($roots as $rootRow) {
            $rootId = (string) self::extractNodeId($rootRow, $rowKey);

            if (! isset($emitted[$rootId])) {
                $walk($rootRow, null, [], []);
            }
        }

        // Rescue ONLY genuine disconnected cycle clusters (never promote depth-pruned descendants of emitted trees)
        foreach ($modelsById as $idKey => $row) {
            if (isset($emitted[$idKey])) {
                continue;
            }

            $cur = $idKey;
            $seen = [];
            $isDisconnectedCycle = false;

            while (isset($parentById[$cur]) && $parentById[$cur] !== null) {
                if (isset($emitted[$cur])) {
                    break;
                }

                if (isset($seen[$cur])) {
                    $isDisconnectedCycle = true;

                    break;
                }

                $seen[$cur] = true;
                $next = (string) $parentById[$cur];

                if (! isset($modelsById[$next])) {
                    break;
                }

                $cur = $next;
            }

            if ($isDisconnectedCycle && ! isset($emitted[$cur])) {
                $walk($modelsById[$cur], null, [], []);
            }
        }

        $orderedCollection = $models->isNotEmpty() && is_object($models->first()) && method_exists($models->first(), 'newCollection')
            ? $models->first()->newCollection($orderedRows)
            : new Collection($orderedRows);

        $customCallback = $view->getRollupUsing();

        if ($customCallback !== null) {
            $customMap = $this->rollupResolver->evaluateCustomRollups($customCallback, $orderedCollection, $context, $rollups, $view);

            foreach ($customMap as $idKey => $customCols) {
                if (! isset($nodeMeta[$idKey])) {
                    continue;
                }

                foreach ($customCols as $colKey => $entry) {
                    $nodeMeta[$idKey]['rollups'][$colKey] = $entry;
                }
            }
        }

        return [
            'rows' => $orderedCollection,
            'state' => new TreeExecutionState(
                view: $view,
                strategy: $strategy,
                maxDepth: $effectiveMaxDepth,
                nodesById: $nodeMeta,
                truncated: $truncated,
                totalNodes: $totalNodes ?? count($orderedRows),
                matchedCount: $matchedCount,
                isFilteredView: $isFilteredView,
            ),
        ];
    }

    /**
     * Build TreeExecutionState for Lazy root rows OR Lazy child rows OR Lazy FlatMatches.
     *
     * @param  Collection<int, mixed>  $rows
     * @param  array<string, int>  $childCountsById
     * @param  array<string, array<string, array{value: int|float|string|null, formatted?: string|null, aggregate: string, label?: string|null, scope: string}>>  $rollupsById
     * @param  list<string|int>  $sharedAncestorIds
     */
    public function buildUniformLevelState(
        Collection $rows,
        TreeGridView $view,
        string $rowKey,
        TreeLoadStrategy $strategy,
        ?int $fixedDepth,
        string|int|null $fixedParentId,
        array $childCountsById,
        array $rollupsById = [],
        array $sharedAncestorIds = [],
        bool $matched = false,
        bool $forceFlat = false,
        ?int $totalNodes = null,
        ?int $matchedCount = null,
        bool $isFilteredView = false,
    ): TreeExecutionState {
        $effectiveMaxDepth = $view->getEffectiveMaxDepth();
        $showChildCounts = $view->showsChildCounts();
        $nodesById = [];

        foreach ($rows as $row) {
            $rawId = self::extractNodeId($row, $rowKey);
            $idKey = (string) $rawId;

            if ($forceFlat) {
                $nodesById[$idKey] = [
                    'parent_id' => null,
                    'depth' => 0,
                    'has_children' => false,
                    'children_count' => $showChildCounts ? 0 : null,
                    'depth_capped' => false,
                    'expanded' => false,
                    'matched' => $matched,
                    'is_ancestor_context' => false,
                    'ancestor_ids' => [],
                    'rollups' => $rollupsById[$idKey] ?? [],
                ];

                continue;
            }

            $depth = $fixedDepth ?? 0;
            $depthCapped = $depth >= $effectiveMaxDepth;
            $rawChildCount = $childCountsById[$idKey] ?? 0;
            $hasChildren = ! $depthCapped && $rawChildCount > 0;

            $nodesById[$idKey] = [
                'parent_id' => $fixedParentId,
                'depth' => $depth,
                'has_children' => $hasChildren,
                'children_count' => $depthCapped
                    ? ($showChildCounts ? 0 : null)
                    : ($showChildCounts ? $rawChildCount : null),
                'depth_capped' => $depthCapped,
                'expanded' => false,
                'matched' => $matched,
                'is_ancestor_context' => false,
                'ancestor_ids' => $sharedAncestorIds,
                'rollups' => $rollupsById[$idKey] ?? [],
            ];
        }

        return new TreeExecutionState(
            view: $view,
            strategy: $strategy,
            maxDepth: $effectiveMaxDepth,
            nodesById: $nodesById,
            truncated: false,
            totalNodes: $totalNodes,
            matchedCount: $matchedCount,
            isFilteredView: $isFilteredView,
        );
    }

    /**
     * Extract a node's own metric for O(N) post-order rollup aggregation.
     *
     * @param  array<string, string>  $columnsByAttr
     */
    private static function readOwnRollupMetric(
        mixed $row,
        string $colKey,
        TreeRollup $rollup,
        array $columnsByAttr,
    ): ?float {
        $agg = $rollup->getAggregate();
        $explicitSource = $rollup->getSourceColumn();

        if ($agg === Aggregate::Count && $explicitSource === null) {
            return 1.0;
        }

        $attr = $explicitSource ?? ($columnsByAttr[$colKey] ?? $colKey);
        $segments = SearchQueryApplier::splitDotSegments($attr);
        $raw = ScalarNormalizer::enumValue(SearchQueryApplier::readDotValue($row, $attr, $segments));

        if ($agg === Aggregate::Count) {
            return $raw !== null ? 1.0 : null;
        }

        return is_numeric($raw) ? (float) $raw : null;
    }

    /**
     * @param  array{sum: float, count: int, min: float|null, max: float|null}  $a
     * @param  array{sum: float, count: int, min: float|null, max: float|null}  $b
     * @return array{sum: float, count: int, min: float|null, max: float|null}
     */
    private static function mergeStats(array $a, array $b): array
    {
        return [
            'sum' => $a['sum'] + $b['sum'],
            'count' => $a['count'] + $b['count'],
            'min' => match (true) {
                $a['min'] === null => $b['min'],
                $b['min'] === null => $a['min'],
                default => min($a['min'], $b['min']),
            },
            'max' => match (true) {
                $a['max'] === null => $b['max'],
                $b['max'] === null => $a['max'],
                default => max($a['max'], $b['max']),
            },
        ];
    }

    /**
     * @param  array{sum: float, count: int, min: float|null, max: float|null}  $stat
     */
    private static function finalizeStatValue(array $stat, Aggregate $aggregate): int|float|null
    {
        if ($stat['count'] === 0) {
            return $aggregate === Aggregate::Count ? 0 : null;
        }

        $raw = match ($aggregate) {
            Aggregate::Count => $stat['count'],
            Aggregate::Sum => $stat['sum'],
            Aggregate::Min => $stat['min'],
            Aggregate::Max => $stat['max'],
            Aggregate::Avg => $stat['sum'] / $stat['count'],
        };

        return TreeRollupResolver::normalizeNumber($raw, $aggregate);
    }
}
