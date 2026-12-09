<?php

declare(strict_types=1);

namespace Tabula\Tree;

use Tabula\Enums\TreeLoadStrategy;
use Tabula\Views\Modes\TreeGridView;

/**
 * Immutable per-execution tree metadata container attached to DataSourceResult and TableExecutionResult.
 *
 * @internal
 */
final readonly class TreeExecutionState
{
    /**
     * @param  array<string, array{
     *     parent_id: string|int|null,
     *     depth: int,
     *     has_children: bool,
     *     children_count: int|null,
     *     depth_capped: bool,
     *     expanded: bool,
     *     matched: bool,
     *     is_ancestor_context: bool,
     *     ancestor_ids: list<string|int>,
     *     rollups: array<string, array{
     *         value: int|float|string|null,
     *         formatted?: string|null,
     *         aggregate: string,
     *         label?: string|null,
     *         scope: string,
     *     }>,
     * }>  $nodesById
     */
    public function __construct(
        public TreeGridView $view,
        public TreeLoadStrategy $strategy,
        public int $maxDepth,
        public array $nodesById = [],
        public bool $truncated = false,
        public ?int $totalNodes = null,
        public ?int $matchedCount = null,
        public bool $isFilteredView = false,
    ) {}

    /**
     * @return array{
     *     parent_id: string|int|null,
     *     depth: int,
     *     has_children: bool,
     *     children_count: int|null,
     *     depth_capped: bool,
     *     expanded: bool,
     *     matched: bool,
     *     is_ancestor_context: bool,
     *     ancestor_ids: list<string|int>,
     *     rollups: array<string, array{
     *         value: int|float|string|null,
     *         formatted?: string|null,
     *         aggregate: string,
     *         label?: string|null,
     *         scope: string,
     *     }>,
     * }|null
     */
    public function getNode(string|int $rawId): ?array
    {
        return $this->nodesById[(string) $rawId] ?? null;
    }

    /**
     * @return array{
     *     strategy: string,
     *     max_depth: int,
     *     truncated: bool,
     *     total_nodes?: int|null,
     *     matched_count?: int|null,
     * }
     */
    public function toPaginationMeta(): array
    {
        $meta = [
            'strategy' => $this->strategy->value,
            'max_depth' => $this->maxDepth,
            'truncated' => $this->truncated,
        ];

        if ($this->totalNodes !== null) {
            $meta['total_nodes'] = $this->totalNodes;
        }

        if ($this->matchedCount !== null) {
            $meta['matched_count'] = $this->matchedCount;
        }

        return $meta;
    }
}
