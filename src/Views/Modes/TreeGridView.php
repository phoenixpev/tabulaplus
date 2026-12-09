<?php

declare(strict_types=1);

namespace Tabula\Views\Modes;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use InvalidArgumentException;
use ReflectionFunction;
use ReflectionNamedType;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\ComponentInteractionResult;
use Tabula\Enums\TreeLoadStrategy;
use Tabula\Enums\TreeRollupScope;
use Tabula\Enums\TreeSearchBehavior;
use Tabula\Enums\TreeSelectionMode;
use Tabula\Enums\TreeStorage;
use Tabula\Query\TableQueryEngine;
use Tabula\Security\PolicyResolver;
use Tabula\Summaries\Summarizer;
use Tabula\Support\ContainerConfig;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\Tree\TreeRollup;

/**
 * Opt-in hierarchical tree-grid view mode ("tabula:view-tree") supporting lazy/eager loading,
 * adjacency list / materialized path / nested set storages, ancestor-retaining search,
 * parent-node rollups, and cycle/depth-safe reparenting.
 */
class TreeGridView extends TableViewMode
{
    protected string $parentColumn = 'parent_id';

    protected mixed $rootValue = null;

    protected ?Closure $rootQueryCallback = null;

    protected ?string $childrenRelation = null;

    protected ?string $hierarchyColumn = null;

    protected ?string $orderColumn = null;

    protected TreeStorage $storage = TreeStorage::AdjacencyList;

    protected string $pathColumn = 'path';

    protected string $pathSeparator = '/';

    protected string $leftColumn = '_lft';

    protected string $rightColumn = '_rgt';

    protected TreeLoadStrategy $strategy = TreeLoadStrategy::Lazy;

    protected int $maxDepth = 5;

    protected int $maxEagerNodes = 2000;

    protected int $childrenPerPage = 50;

    protected int $defaultExpandedDepth = 0;

    protected int $indentPx = 24;

    protected bool $showConnectors = true;

    protected bool $showChildCounts = true;

    protected bool $includeAncestorsOnMatch = true;

    protected TreeSearchBehavior $searchBehavior = TreeSearchBehavior::RetainAncestors;

    protected TreeSelectionMode $selectionMode = TreeSelectionMode::Independent;

    /** @var array<string, TreeRollup> */
    protected array $rollups = [];

    protected ?Closure $rollupUsing = null;

    protected bool $reparentable = false;

    protected ?Closure $onReparentHandler = null;

    protected bool $transactionalReparent = true;

    protected bool $allowRootDrop = true;

    protected bool|Closure $canAcceptChildren = true;

    protected bool|Closure $authorizeReparent = true;

    protected bool $explicitAuthorizeReparent = false;

    protected bool $requireTargetUpdatePolicy = false;

    protected bool $allowUndo = true;

    protected int $undoTtlSeconds = 30;

    protected ?string $undoLabel = null;

    /** @var array<string, Closure> */
    protected array $undoHandlers = [];

    public static function make(): static
    {
        return new static;
    }

    public static function assertValidIdentifier(string $identifier, string $context = 'column'): string
    {
        if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $identifier) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'Invalid %s identifier [%s]. Identifiers must match /^[a-zA-Z_][a-zA-Z0-9_]*$/.',
                $context,
                $identifier,
            ));
        }

        return $identifier;
    }

    public function key(): string
    {
        return 'tree';
    }

    public function label(): string
    {
        return 'Tree';
    }

    public function component(): string
    {
        return 'tabula:view-tree';
    }

    public function icon(): ?string
    {
        return $this->customIcon ?? 'tree';
    }

    public function parentColumn(string $column = 'parent_id'): static
    {
        $this->parentColumn = self::assertValidIdentifier($column, 'parentColumn');

        return $this;
    }

    public function getParentColumn(): string
    {
        return $this->parentColumn;
    }

    public function rootValue(mixed $value = null): static
    {
        $this->rootValue = $value;

        return $this;
    }

    public function getRootValue(): mixed
    {
        return $this->rootValue;
    }

    public function rootQuery(?Closure $callback): static
    {
        $this->rootQueryCallback = $callback;

        return $this;
    }

    public function getRootQuery(): ?Closure
    {
        return $this->rootQueryCallback;
    }

    public function childrenRelation(?string $relation): static
    {
        if ($relation !== null) {
            $relation = self::assertValidIdentifier($relation, 'childrenRelation');
        }

        $this->childrenRelation = $relation;

        return $this;
    }

    public function getChildrenRelation(): ?string
    {
        return $this->childrenRelation;
    }

    public function hierarchyColumn(?string $column): static
    {
        $this->hierarchyColumn = $column !== null && trim($column) !== '' ? trim($column) : null;

        return $this;
    }

    public function getHierarchyColumn(): ?string
    {
        return $this->hierarchyColumn;
    }

    public function orderColumn(?string $column): static
    {
        $this->orderColumn = $column !== null
            ? self::assertValidIdentifier($column, 'orderColumn')
            : null;

        return $this;
    }

    public function getOrderColumn(): ?string
    {
        return $this->orderColumn;
    }

    public function storage(TreeStorage $storage): static
    {
        $this->storage = $storage;

        return $this;
    }

    public function getStorage(): TreeStorage
    {
        return $this->storage;
    }

    public function materializedPath(string $column = 'path', string $separator = '/'): static
    {
        if ($separator === '') {
            throw new InvalidArgumentException('TreeGridView materializedPath separator cannot be empty.');
        }

        $this->storage = TreeStorage::MaterializedPath;
        $this->pathColumn = self::assertValidIdentifier($column, 'pathColumn');
        $this->pathSeparator = $separator;

        return $this;
    }

    public function getPathColumn(): string
    {
        return $this->pathColumn;
    }

    public function getPathSeparator(): string
    {
        return $this->pathSeparator;
    }

    public function nestedSet(string $leftColumn = '_lft', string $rightColumn = '_rgt'): static
    {
        $this->storage = TreeStorage::NestedSet;
        $this->leftColumn = self::assertValidIdentifier($leftColumn, 'leftColumn');
        $this->rightColumn = self::assertValidIdentifier($rightColumn, 'rightColumn');

        return $this;
    }

    public function getLeftColumn(): string
    {
        return $this->leftColumn;
    }

    public function getRightColumn(): string
    {
        return $this->rightColumn;
    }

    public function strategy(TreeLoadStrategy $strategy): static
    {
        $this->strategy = $strategy;

        return $this;
    }

    public function getStrategy(): TreeLoadStrategy
    {
        return $this->strategy;
    }

    public function lazy(int $childrenPerPage = 50): static
    {
        $this->strategy = TreeLoadStrategy::Lazy;
        $this->childrenPerPage($childrenPerPage);

        return $this;
    }

    public function eager(?int $maxNodes = null, ?int $defaultExpandedDepth = null): static
    {
        $this->strategy = TreeLoadStrategy::Eager;

        if ($maxNodes !== null) {
            $this->maxEagerNodes($maxNodes);
        }

        if ($defaultExpandedDepth !== null) {
            $this->defaultExpandedDepth($defaultExpandedDepth);
        }

        return $this;
    }

    public function maxDepth(int $depth): static
    {
        $this->maxDepth = max(0, $depth);

        return $this;
    }

    public function getMaxDepth(): int
    {
        return $this->maxDepth;
    }

    public function getEffectiveMaxDepth(): int
    {
        $limit = ContainerConfig::int('tabula.tree.max_depth_limit', 20, 0);

        return max(0, min($this->maxDepth, $limit));
    }

    public function maxEagerNodes(int $maxNodes): static
    {
        $this->maxEagerNodes = max(1, $maxNodes);

        return $this;
    }

    public function getMaxEagerNodes(): int
    {
        return $this->maxEagerNodes;
    }

    public function getEffectiveMaxEagerNodes(): int
    {
        $limit = ContainerConfig::int('tabula.tree.max_eager_nodes_limit', 10000, 1);

        return max(1, min($this->maxEagerNodes, $limit));
    }

    public function childrenPerPage(int $perPage): static
    {
        $this->childrenPerPage = max(1, $perPage);

        return $this;
    }

    public function getChildrenPerPage(): int
    {
        return $this->childrenPerPage;
    }

    public function getEffectiveChildrenPerPage(): int
    {
        $limit = ContainerConfig::int('tabula.tree.max_children_per_page', 500, 1);

        return max(1, min($this->childrenPerPage, $limit));
    }

    public function defaultExpandedDepth(int $depth): static
    {
        $this->defaultExpandedDepth = max(0, $depth);

        return $this;
    }

    public function getDefaultExpandedDepth(): int
    {
        return $this->defaultExpandedDepth;
    }

    public function indentPx(int $px): static
    {
        $this->indentPx = max(4, $px);

        return $this;
    }

    public function getIndentPx(): int
    {
        return $this->indentPx;
    }

    public function showConnectors(bool $show = true): static
    {
        $this->showConnectors = $show;

        return $this;
    }

    public function showsConnectors(): bool
    {
        return $this->showConnectors;
    }

    public function showChildCounts(bool $show = true): static
    {
        $this->showChildCounts = $show;

        return $this;
    }

    public function showsChildCounts(): bool
    {
        return $this->showChildCounts;
    }

    public function includeAncestorsOnMatch(bool $include = true): static
    {
        $this->includeAncestorsOnMatch = $include;
        $this->searchBehavior = $include
            ? TreeSearchBehavior::RetainAncestors
            : TreeSearchBehavior::FlatMatches;

        return $this;
    }

    public function searchBehavior(TreeSearchBehavior $behavior): static
    {
        $this->searchBehavior = $behavior;
        $this->includeAncestorsOnMatch = $behavior === TreeSearchBehavior::RetainAncestors;

        return $this;
    }

    public function getSearchBehavior(): TreeSearchBehavior
    {
        return $this->searchBehavior;
    }

    public function shouldIncludeAncestorsOnMatch(): bool
    {
        return $this->includeAncestorsOnMatch && $this->searchBehavior === TreeSearchBehavior::RetainAncestors;
    }

    public function selectionMode(TreeSelectionMode $mode): static
    {
        $this->selectionMode = $mode;

        return $this;
    }

    public function getSelectionMode(): TreeSelectionMode
    {
        return $this->selectionMode;
    }

    /**
     * @param  array<string, TreeRollup|Summarizer>  $rollups
     */
    public function rollups(array $rollups): static
    {
        $normalized = [];

        foreach ($rollups as $columnKey => $entry) {
            if (! is_string($columnKey) || trim($columnKey) === '') {
                throw new InvalidArgumentException('TreeGridView rollup keys must be non-empty column key strings.');
            }

            if ($entry instanceof Summarizer) {
                $normalized[$columnKey] = TreeRollup::fromSummarizer($entry);

                continue;
            }

            if ($entry instanceof TreeRollup) {
                $normalized[$columnKey] = $entry;

                continue;
            }

            throw new InvalidArgumentException(sprintf(
                'TreeGridView rollup [%s] must be an instance of %s or %s.',
                $columnKey,
                TreeRollup::class,
                Summarizer::class,
            ));
        }

        $this->rollups = $normalized;

        return $this;
    }

    /**
     * @return array<string, TreeRollup>
     */
    public function getRollups(): array
    {
        return $this->rollups;
    }

    public function rollupUsing(?Closure $callback): static
    {
        $this->rollupUsing = $callback;

        return $this;
    }

    public function getRollupUsing(): ?Closure
    {
        return $this->rollupUsing;
    }

    public function hasRollups(): bool
    {
        return $this->rollups !== [] || $this->rollupUsing !== null;
    }

    /**
     * Filter declared rollups to drop any targeting a column where !$column->isVisible($request)
     * or a MaskedTextCell column (unless explicit unmasked export permission applies and not stripped for embed).
     *
     * @return array<string, TreeRollup>
     */
    public function resolveAuthorizedRollups(
        TableBuilder $builder,
        Request $request,
        ?string $endpoint = null,
        ?TableConfig $config = null,
    ): array {
        if ($this->rollups === []) {
            return [];
        }

        $policy = $this->resolveRollupAuthorizationPolicy($builder, $request, $endpoint, $config);
        $disallowedKeys = $policy['disallowed_keys'];
        $disallowedTargets = $policy['disallowed_targets'];
        $visibleAttributes = $policy['visible_attributes'];

        $authorized = [];

        foreach ($this->rollups as $colKey => $rollup) {
            if (isset($disallowedKeys[$colKey]) || TableQueryEngine::matchesSensitiveTarget($colKey, $disallowedTargets)) {
                continue;
            }

            $resolvedAttr = $visibleAttributes[$colKey] ?? null;

            if ($resolvedAttr !== null && TableQueryEngine::matchesSensitiveTarget($resolvedAttr, $disallowedTargets)) {
                continue;
            }

            $sourceColumn = $rollup->getSourceColumn();

            if ($sourceColumn !== null && TableQueryEngine::matchesSensitiveTarget($sourceColumn, $disallowedTargets)) {
                continue;
            }

            $authorized[$colKey] = $rollup;
        }

        return $authorized;
    }

    /**
     * Filter computed rollup cell values (including custom rollupUsing outputs) against column visibility & MaskedTextCell policy.
     *
     * @template TEntry
     *
     * @param  array<string, TEntry>  $rollupValues
     * @return array<string, TEntry>
     */
    public function filterAuthorizedRollupValues(
        array $rollupValues,
        TableBuilder $builder,
        Request $request,
        ?string $endpoint = null,
        ?TableConfig $config = null,
    ): array {
        if ($rollupValues === []) {
            return [];
        }

        $policy = $this->resolveRollupAuthorizationPolicy($builder, $request, $endpoint, $config);
        $disallowedKeys = $policy['disallowed_keys'];
        $disallowedTargets = $policy['disallowed_targets'];
        $authorizedDeclared = $this->resolveAuthorizedRollups($builder, $request, $endpoint, $config);

        $filtered = [];

        foreach ($rollupValues as $colKey => $entry) {
            $keyStr = (string) $colKey;

            if (isset($disallowedKeys[$keyStr]) || TableQueryEngine::matchesSensitiveTarget($keyStr, $disallowedTargets)) {
                continue;
            }

            if (isset($this->rollups[$keyStr]) && ! isset($authorizedDeclared[$keyStr])) {
                continue;
            }

            $filtered[$keyStr] = $entry;
        }

        return $filtered;
    }

    public function reparentable(bool|Closure $enabledOrHandler = true, bool $transactional = true): static
    {
        if (is_bool($enabledOrHandler)) {
            $this->reparentable = $enabledOrHandler;

            if (! $enabledOrHandler) {
                $this->onReparentHandler = null;
            }
        } else {
            $this->reparentable = true;
            $this->onReparentHandler = $enabledOrHandler;
        }

        $this->transactionalReparent = $transactional;

        return $this;
    }

    public function onReparent(?Closure $handler, bool $transactional = true): static
    {
        $this->onReparentHandler = $handler;
        $this->transactionalReparent = $transactional;

        if ($handler !== null) {
            $this->reparentable = true;
        }

        return $this;
    }

    public function isReparentable(): bool
    {
        return $this->reparentable;
    }

    public function hasReparentHandler(): bool
    {
        return $this->onReparentHandler !== null;
    }

    public function getReparentHandler(): ?Closure
    {
        return $this->onReparentHandler;
    }

    public function isTransactionalReparent(): bool
    {
        return $this->transactionalReparent;
    }

    public function allowRootDrop(bool $allow = true): static
    {
        $this->allowRootDrop = $allow;

        return $this;
    }

    public function allowsRootDrop(): bool
    {
        return $this->allowRootDrop;
    }

    public function canAcceptChildren(bool|Closure $predicate): static
    {
        $this->canAcceptChildren = $predicate;

        return $this;
    }

    public function evaluatesAcceptChildren(mixed $row, Request $request): bool
    {
        if (is_bool($this->canAcceptChildren)) {
            return $this->canAcceptChildren;
        }

        $reflection = new ReflectionFunction($this->canAcceptChildren);
        $params = $reflection->getParameters();

        if ($params === []) {
            return (bool) ($this->canAcceptChildren)();
        }

        $firstType = $params[0]->getType();

        if ($firstType instanceof ReflectionNamedType && is_a($firstType->getName(), Request::class, true)) {
            return count($params) >= 2
                ? (bool) ($this->canAcceptChildren)($request, $row)
                : (bool) ($this->canAcceptChildren)($request);
        }

        return count($params) >= 2
            ? (bool) ($this->canAcceptChildren)($row, $request)
            : (bool) ($this->canAcceptChildren)($row);
    }

    public function authorizeReparent(bool|Closure $condition): static
    {
        $this->authorizeReparent = $condition;
        $this->explicitAuthorizeReparent = true;

        return $this;
    }

    public function hasExplicitAuthorizeReparent(): bool
    {
        return $this->explicitAuthorizeReparent;
    }

    public function requireTargetUpdatePolicy(bool $require = true): static
    {
        $this->requireTargetUpdatePolicy = $require;

        return $this;
    }

    public function requiresTargetUpdatePolicy(): bool
    {
        return $this->requireTargetUpdatePolicy;
    }

    public function allowUndo(bool $allow = true, int $ttlSeconds = 30, ?string $label = null): static
    {
        $this->allowUndo = $allow;
        $this->undoTtlSeconds = max(1, $ttlSeconds);
        $this->undoLabel = $label;

        return $this;
    }

    public function allowsUndo(): bool
    {
        return $this->allowUndo;
    }

    public function getUndoTtlSeconds(): int
    {
        return $this->undoTtlSeconds;
    }

    public function getUndoLabel(): ?string
    {
        return $this->undoLabel;
    }

    public function undo(string $name, Closure $handler): static
    {
        $this->undoHandlers[$name] = $handler;

        return $this;
    }

    public function getUndoHandler(string $name): ?Closure
    {
        return $this->undoHandlers[$name] ?? null;
    }

    public function isReparentAuthorized(
        Request $request,
        mixed $source = null,
        mixed $targetParent = null,
        bool $forRowSerialization = false,
    ): bool {
        if (is_bool($this->authorizeReparent)) {
            return $this->authorizeReparent;
        }

        $closure = $this->authorizeReparent;
        $reflection = new ReflectionFunction($closure);
        $params = $reflection->getParameters();

        if ($params === []) {
            return (bool) $closure();
        }

        if ($source === null) {
            if (count($params) === 1) {
                $firstType = $params[0]->getType();

                if ($firstType instanceof ReflectionNamedType && is_a($firstType->getName(), Request::class, true)) {
                    return (bool) $closure($request);
                }

                if ($firstType === null && in_array(strtolower($params[0]->getName()), ['req', 'request'], true)) {
                    return (bool) $closure($request);
                }
            }

            return true;
        }

        if (count($params) === 1) {
            $firstType = $params[0]->getType();

            if ($firstType instanceof ReflectionNamedType && is_a($firstType->getName(), Request::class, true)) {
                return (bool) $closure($request);
            }

            if ($firstType === null && in_array(strtolower($params[0]->getName()), ['req', 'request'], true)) {
                return (bool) $closure($request);
            }

            return (bool) $closure($source);
        }

        $firstType = $params[0]->getType();
        $firstIsRequest = ($firstType instanceof ReflectionNamedType && is_a($firstType->getName(), Request::class, true))
            || ($firstType === null && in_array(strtolower($params[0]->getName()), ['req', 'request'], true));

        if ($firstIsRequest) {
            if (count($params) === 2) {
                return (bool) $closure($request, $source);
            }

            $targetParam = $params[2];

            if ($targetParent === null && $targetParam->hasType() && ! $targetParam->allowsNull()) {
                return $forRowSerialization;
            }

            return (bool) $closure($request, $source, $targetParent);
        }

        $secondType = $params[1]->getType();
        $secondIsRequest = ($secondType instanceof ReflectionNamedType && is_a($secondType->getName(), Request::class, true))
            || ($secondType === null && count($params) === 2 && in_array(strtolower($params[1]->getName()), ['req', 'request'], true));

        if ($secondIsRequest) {
            return (bool) $closure($source, $request);
        }

        $targetParam = $params[1];

        if ($targetParent === null && $targetParam->hasType() && ! $targetParam->allowsNull()) {
            return $forRowSerialization;
        }

        return count($params) >= 3
            ? (bool) $closure($source, $targetParent, $request)
            : (bool) $closure($source, $targetParent);
    }

    public function isReparentAuthorizedForRow(Request $request, mixed $source): bool
    {
        return $this->isReparentAuthorized($request, $source, null, forRowSerialization: true);
    }

    /**
     * @param  array{placement: string, sibling: mixed}  $position
     */
    public function executeReparent(
        mixed $source,
        mixed $targetParent,
        array $position,
        Request $request,
    ): ComponentInteractionResult {
        $handler = $this->onReparentHandler;

        if ($handler === null) {
            return ComponentInteractionResult::updated($source);
        }

        $reflection = new ReflectionFunction($handler);
        $paramCount = count($reflection->getParameters());

        $result = match (true) {
            $paramCount >= 4 => $handler($source, $targetParent, $position, $request),
            $paramCount === 3 => $this->invokeThreeParamReparent($handler, $reflection->getParameters()[2], $source, $targetParent, $position, $request),
            $paramCount === 2 => $handler($source, $targetParent),
            $paramCount === 1 => $handler($source),
            default => $handler(),
        };

        if ($result instanceof ComponentInteractionResult) {
            return $result;
        }

        $freshSource = $source instanceof Model ? ($source->fresh() ?? $source) : $source;

        return ComponentInteractionResult::updated($freshSource);
    }

    /**
     * @param  AbstractTable<mixed>|null  $table
     * @return array<string, mixed>
     */
    protected function resolveSchemaProps(
        Request $request,
        ?AbstractTable $table = null,
        ?TableConfig $config = null,
    ): array {
        return $this->schemaProps($request, $table, $config);
    }

    /**
     * @param  AbstractTable<mixed>|null  $table
     * @return array<string, mixed>
     */
    public function schemaProps(
        Request $request,
        ?AbstractTable $table = null,
        ?TableConfig $config = null,
        ?string $endpoint = null,
        ?TableBuilder $builder = null,
    ): array {
        $canReparent = $this->reparentable
            && ($table !== null && $config !== null
                ? PolicyResolver::authorizeTreeReparentForSchema($this, $table, $config, $request)
                : $this->isReparentAuthorized($request));

        $resolvedBuilder = $builder ?? ($table !== null && $config !== null ? TableBuilder::resolve($table, $config, $request) : null);
        $authorizedRollups = $resolvedBuilder !== null
            ? $this->resolveAuthorizedRollups($resolvedBuilder, $request, $endpoint, $config)
            : $this->rollups;

        $rollupsSchema = [];

        foreach ($authorizedRollups as $colKey => $rollup) {
            $rollupsSchema[$colKey] = $rollup->toSchema($colKey);
        }

        return [
            'strategy' => $this->strategy->value,
            'storage' => $this->storage->value,
            'hierarchy_column' => $this->hierarchyColumn,
            'max_depth' => $this->getEffectiveMaxDepth(),
            'default_expanded_depth' => $this->defaultExpandedDepth,
            'children_per_page' => $this->getEffectiveChildrenPerPage(),
            'indent_px' => $this->indentPx,
            'show_connectors' => $this->showConnectors,
            'show_child_counts' => $this->showChildCounts,
            'include_ancestors_on_match' => $this->shouldIncludeAncestorsOnMatch(),
            'selection_mode' => $this->selectionMode->value,
            'can_reparent' => $canReparent,
            'allow_root_drop' => $this->allowRootDrop,
            'has_order_column' => $this->orderColumn !== null,
            'rollups' => $rollupsSchema,
        ];
    }

    /**
     * @param  array{placement: string, sibling: mixed}  $position
     */
    private function invokeThreeParamReparent(
        Closure $handler,
        \ReflectionParameter $thirdParam,
        mixed $source,
        mixed $targetParent,
        array $position,
        Request $request,
    ): mixed {
        $type = $thirdParam->getType();

        if ($type instanceof ReflectionNamedType && is_a($type->getName(), Request::class, true)) {
            return $handler($source, $targetParent, $request);
        }

        return $handler($source, $targetParent, $position);
    }

    /**
     * @return array{
     *     disallowed_keys: array<string, true>,
     *     disallowed_targets: array<string, true>,
     *     visible_attributes: array<string, string>,
     * }
     */
    private function resolveRollupAuthorizationPolicy(
        TableBuilder $builder,
        Request $request,
        ?string $endpoint = null,
        ?TableConfig $config = null,
    ): array {
        $stripMaskedForEmbed = $endpoint === 'embed' && ($config === null || $config->shouldEmbedStripSensitiveColumns());
        $permittedTargets = [];
        $visibleAttributes = [];
        $disallowedColumns = [];

        foreach ($builder->columns() as $column) {
            $component = $column->getComponent();
            $isMaskedDisallowed = $component instanceof MaskedTextCell
                && ($stripMaskedForEmbed || ! $component->allowsExportUnmasked($request));

            if (! $column->isVisible($request) || $isMaskedDisallowed) {
                $disallowedColumns[] = ['column' => $column, 'masked' => $isMaskedDisallowed];

                continue;
            }

            $attr = $column->getAttribute();
            $visibleAttributes[$column->getKey()] = $attr;
            $permittedTargets[$attr] = true;

            if ($column->getJsonPath() !== null) {
                $permittedTargets[(string) $column->getJsonPath()] = true;
            }
        }

        $disallowedKeys = [];
        $disallowedTargets = [];

        foreach ($disallowedColumns as $item) {
            /** @var Column<mixed> $column */
            $column = $item['column'];
            $isMasked = $item['masked'];
            $colKey = $column->getKey();
            $attr = $column->getAttribute();
            $jsonPath = $column->getJsonPath();

            $disallowedKeys[$colKey] = true;
            $disallowedTargets[$colKey] = true;

            if ($isMasked || ! isset($permittedTargets[$attr])) {
                $disallowedTargets[$attr] = true;
            }

            if ($jsonPath !== null && ($isMasked || ! isset($permittedTargets[(string) $jsonPath]))) {
                $disallowedTargets[(string) $jsonPath] = true;
            }
        }

        return [
            'disallowed_keys' => $disallowedKeys,
            'disallowed_targets' => $disallowedTargets,
            'visible_attributes' => $visibleAttributes,
        ];
    }

    /**
     * Convenience factory helper for formatting default rollup scope values.
     */
    public static function defaultRollupScope(): TreeRollupScope
    {
        return TreeRollupScope::SelfAndDescendants;
    }
}
