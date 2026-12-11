<?php

declare(strict_types=1);

namespace Tabula\Http\Controllers;

use Illuminate\Contracts\Support\Responsable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\DataSources\CollectionDataSource;
use Tabula\DataSources\EloquentDataSource;
use Tabula\Enums\TreeLoadStrategy;
use Tabula\Enums\TreeStorage;
use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\Filters\Filter;
use Tabula\Http\Concerns\InteractsWithTableRequests;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Query\TableRequestValidator;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\Support\ContainerConfig;
use Tabula\Support\FriendlyValidationMessages;
use Tabula\TableBuilder;
use Tabula\Tree\TreeAssembler;
use Tabula\Tree\TreeCollectionResolver;
use Tabula\Tree\TreeQueryCompiler;
use Tabula\Tree\TreeRollupResolver;
use Tabula\Views\Modes\TreeGridView;

/**
 * Handles GET {uri}/tree/{rowKey}/children (and scoped sub-table children) for lazy tree expansion.
 */
final class TableTreeChildrenController
{
    use InteractsWithTableRequests;

    public function __construct(
        private readonly TableRouteRegistry $registry,
        private readonly RowKeyEncoderManager $rowKeyEncoders,
        private readonly TableRequestValidator $validator,
        private readonly TableQueryEngine $engine,
        private readonly TablePayloadSerializer $serializer,
        private readonly TreeQueryCompiler $compiler = new TreeQueryCompiler,
        private readonly TreeAssembler $assembler = new TreeAssembler,
        private readonly TreeRollupResolver $rollupResolver = new TreeRollupResolver,
    ) {}

    public function __invoke(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleForTable($table, $request),
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleForTable(AbstractTable $table, Request $request): JsonResponse
    {
        $config = $table->resolveConfig();
        $builder = TableBuilder::resolve($table, $config, $request);

        $treeView = null;

        foreach ($builder->viewModes() as $viewMode) {
            if ($viewMode instanceof TreeGridView && $viewMode->isAuthorized($request)) {
                $treeView = $viewMode;

                break;
            }
        }

        if ($treeView === null) {
            return $this->notFoundResponse();
        }

        $encodedRowKey = (string) $request->route('rowKey', '');

        try {
            $decodedParentId = $this->decodeRowKey($table, $config, $request, $encodedRowKey);
        } catch (InvalidRowKeyException) {
            return $this->unauthorizedResponse($request, 'access this row');
        }

        $maxChildrenPerPage = ContainerConfig::int('tabula.tree.max_children_per_page', 500, 1);
        $defaultPerPage = $treeView->getEffectiveChildrenPerPage();

        $paginationRules = [
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.$maxChildrenPerPage],
        ];
        $validatedPageInput = Validator::make(
            [
                'page' => $request->query('page'),
                'per_page' => $request->query('per_page'),
            ],
            $paginationRules,
            FriendlyValidationMessages::forRules($paginationRules),
        )->validate();

        $page = isset($validatedPageInput['page']) ? (int) $validatedPageInput['page'] : 1;
        $perPage = isset($validatedPageInput['per_page']) ? (int) $validatedPageInput['per_page'] : $defaultPerPage;
        $unfiltered = $request->boolean('unfiltered', false);

        $rawQueryState = Arr::except($request->query(), ['page', 'per_page', 'unfiltered', 'cursor', 'range_offset', 'range_limit']);

        if (! isset($rawQueryState['mode']) || $rawQueryState['mode'] === '') {
            $rawQueryState['mode'] = 'tree';
        }

        $state = $this->validator->validateQueryStateArray($table, $config, $rawQueryState, $request);

        if ($unfiltered) {
            $state = new TableQueryState(
                page: 1,
                cursor: null,
                perPage: $state->perPage,
                sort: $state->sort,
                search: '',
                filters: [],
                tab: $state->tab,
                filterPresets: [],
                groupBy: null,
                view: $state->view,
                mode: 'tree',
                now: $state->now,
                timezone: $state->timezone,
            );
        }

        $visibleColumns = array_values(array_filter(
            $builder->columns(),
            static fn (Column $col): bool => $col->isVisible($request),
        ));
        $visibleFilters = array_values(array_filter(
            $builder->filters(),
            static fn (Filter $filter): bool => $filter->isVisible($request),
        ));

        $context = new TableQueryContext(
            table: $table,
            config: $config,
            state: $state,
            request: $request,
            visibleColumns: $visibleColumns,
            visibleFilters: $visibleFilters,
            endpoint: 'tree_children',
        );

        $effectiveMaxDepth = $treeView->getEffectiveMaxDepth();
        $rowKey = $config->getRowKey();
        $customDataSource = $table->dataSource();

        if ($customDataSource instanceof CollectionDataSource) {
            return $this->handleCollectionChildren(
                dataSource: $customDataSource,
                table: $table,
                builder: $builder,
                treeView: $treeView,
                context: $context,
                parentId: $decodedParentId,
                encodedRowKey: $encodedRowKey,
                page: $page,
                perPage: $perPage,
                unfiltered: $unfiltered,
            );
        }

        if ($customDataSource !== null && ! $customDataSource instanceof EloquentDataSource) {
            $parentRow = $customDataSource->findRow((string) $decodedParentId, $context);

            if ($parentRow === null) {
                return $this->notFoundResponse();
            }

            return response()->json([
                'parent_key' => $encodedRowKey,
                'depth' => 1,
                'data' => [],
                'meta' => [
                    'current_page' => $page,
                    'per_page' => $perPage,
                    'total' => 0,
                    'has_more' => false,
                ],
            ]);
        }

        $hiddenColumnKeys = TableQueryEngine::resolveHiddenSearchColumnKeys($builder, $config, $request, 'tree_children');
        $baseUnfiltered = $this->engine->buildScopedQuery(
            context: $context,
            forListing: false,
            hiddenColumnKeys: $hiddenColumnKeys,
            applyTab: true,
            applySearchAndFilters: false,
        );

        $executionOutcome = $config->resolveGuardrails()->runWithTimeout(
            $baseUnfiltered->getConnection(),
            function () use (
                $baseUnfiltered,
                $treeView,
                $decodedParentId,
                $rowKey,
                $effectiveMaxDepth,
                $context,
                $hiddenColumnKeys,
                $unfiltered,
                $page,
                $perPage,
                $table,
                $request,
            ): array {
                $nodeInfo = $this->compiler->resolveNodeDepthAndAncestors(
                    baseQuery: $baseUnfiltered,
                    view: $treeView,
                    nodeId: $decodedParentId,
                    rowKey: $rowKey,
                    maxHops: $effectiveMaxDepth + 1,
                );

                if ($nodeInfo === null) {
                    return ['error' => $this->notFoundResponse()];
                }

                $parentDepth = $nodeInfo['depth'];

                if ($parentDepth >= $effectiveMaxDepth) {
                    return [
                        'error' => response()->json([
                            'message' => trans('tabula::tabula.errors.tree_max_depth_exceeded', ['max' => $effectiveMaxDepth]),
                            'code' => 'tree_max_depth_exceeded',
                        ], 422),
                    ];
                }

                $childDepth = $parentDepth + 1;
                $childrenQuery = $this->engine->buildScopedQuery(
                    context: $context,
                    forListing: true,
                    hiddenColumnKeys: $hiddenColumnKeys,
                    applyTab: true,
                    applySearchAndFilters: ! $unfiltered,
                );

                $this->constrainDirectChildren($childrenQuery, $baseUnfiltered, $treeView, $decodedParentId, $rowKey);

                $childrenRelation = $treeView->getChildrenRelation();

                if ($childrenRelation !== null) {
                    $this->compiler->applyChildrenRelationConstraint($childrenQuery, $baseUnfiltered, $treeView, $childrenRelation, $rowKey);
                }

                $total = (int) (clone $childrenQuery)->toBase()->getCountForPagination();
                $childRows = $total > 0
                    ? (clone $childrenQuery)->forPage($page, $perPage)->get()->values()
                    : $childrenQuery->getModel()->newCollection();
                $hasMore = ($page * $perPage) < $total;

                $pageData = $table->afterPaginate($childRows, $context);
                $context = $context->withPageData($pageData);
                $table->authorizeMany($childRows, $request);

                $childCountsById = [];
                $hasChildrenMap = [];

                if ($childRows->isNotEmpty() && $childDepth < $effectiveMaxDepth) {
                    if ($childrenRelation !== null) {
                        $countAttr = Str::snake($childrenRelation).'_count';
                        $existsAttr = Str::snake($childrenRelation).'_exists';

                        foreach ($childRows as $model) {
                            $rawId = $model->getAttribute($rowKey);

                            if (! is_int($rawId) && ! is_string($rawId)) {
                                continue;
                            }

                            $idKey = (string) $rawId;

                            if ($treeView->showsChildCounts()) {
                                $cnt = (int) ($model->getAttribute($countAttr) ?? 0);
                                $childCountsById[$idKey] = $cnt;
                                $hasChildrenMap[$idKey] = $cnt > 0;
                            } else {
                                $exists = (bool) $model->getAttribute($existsAttr);
                                $childCountsById[$idKey] = $exists ? 1 : 0;
                                $hasChildrenMap[$idKey] = $exists;
                            }
                        }
                    } else {
                        $childIds = [];

                        foreach ($childRows as $model) {
                            $rawId = $model->getAttribute($rowKey);

                            if (is_int($rawId) || is_string($rawId)) {
                                $childIds[] = $rawId;
                            }
                        }

                        $childCountsById = $this->compiler->fetchChildCounts($baseUnfiltered, $treeView, $childIds, $rowKey);

                        foreach ($childIds as $cid) {
                            $idKey = (string) $cid;
                            $hasChildrenMap[$idKey] = ($childCountsById[$idKey] ?? 0) > 0;
                        }
                    }
                }

                $rollupsById = ($treeView->hasRollups() && $childRows->isNotEmpty())
                    ? $this->rollupResolver->resolveForSqlModels($baseUnfiltered, $treeView, $context, $childRows, $hasChildrenMap, $rowKey, $effectiveMaxDepth)
                    : [];

                return [
                    'error' => null,
                    'nodeInfo' => $nodeInfo,
                    'childDepth' => $childDepth,
                    'childRows' => $childRows,
                    'total' => $total,
                    'hasMore' => $hasMore,
                    'childCountsById' => $childCountsById,
                    'rollupsById' => $rollupsById,
                ];
            },
            $table::class,
        );

        if (($executionOutcome['error'] ?? null) instanceof JsonResponse) {
            return $executionOutcome['error'];
        }

        $nodeInfo = $executionOutcome['nodeInfo'];
        $childDepth = $executionOutcome['childDepth'];
        $childRows = $executionOutcome['childRows'];
        $total = $executionOutcome['total'];
        $hasMore = $executionOutcome['hasMore'];
        $childCountsById = $executionOutcome['childCountsById'];
        $rollupsById = $executionOutcome['rollupsById'];

        $sharedAncestorIds = array_merge($nodeInfo['ancestor_ids'], [$decodedParentId]);

        $treeState = $this->assembler->buildUniformLevelState(
            rows: $childRows,
            view: $treeView,
            rowKey: $rowKey,
            strategy: TreeLoadStrategy::Lazy,
            fixedDepth: $childDepth,
            fixedParentId: $decodedParentId,
            childCountsById: $childCountsById,
            rollupsById: $rollupsById,
            sharedAncestorIds: $sharedAncestorIds,
            matched: false,
            forceFlat: false,
            totalNodes: $total,
            isFilteredView: false,
        );

        $serializedRows = $this->serializer->serializeRowModels(
            table: $table,
            config: $config,
            state: $state,
            models: $childRows,
            request: $request,
            builder: $builder,
            treeState: $treeState,
        );

        return response()->json([
            'parent_key' => $encodedRowKey,
            'depth' => $childDepth,
            'data' => $serializedRows,
            'meta' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'has_more' => $hasMore,
            ],
        ]);
    }

    /**
     * @param  CollectionDataSource<mixed>  $dataSource
     * @param  AbstractTable<mixed>  $table
     */
    private function handleCollectionChildren(
        CollectionDataSource $dataSource,
        AbstractTable $table,
        TableBuilder $builder,
        TreeGridView $treeView,
        TableQueryContext $context,
        string|int $parentId,
        string $encodedRowKey,
        int $page,
        int $perPage,
        bool $unfiltered,
    ): JsonResponse {
        $config = $context->config;
        $rowKey = $dataSource->getKeyColumn() !== '' ? $dataSource->getKeyColumn() : $config->getRowKey();
        $collections = $dataSource->resolveTreeCollections($context);

        $res = (new TreeCollectionResolver($this->assembler, $this->rollupResolver))->childrenForParent(
            tabScopedRows: $collections['tabScoped'],
            filteredRows: $collections['filtered'],
            parentId: $parentId,
            view: $treeView,
            context: $context,
            rowKey: $rowKey,
            page: $page,
            perPage: $perPage,
            unfiltered: $unfiltered,
            sortUsing: static fn ($rows, $ctx) => $dataSource->sortTreeCollection($rows, $ctx),
        );

        if ($res['not_found'] ?? false) {
            return $this->notFoundResponse();
        }

        if ($res['max_depth_exceeded'] ?? false) {
            return response()->json([
                'message' => trans('tabula::tabula.errors.tree_max_depth_exceeded', ['max' => $treeView->getEffectiveMaxDepth()]),
                'code' => 'tree_max_depth_exceeded',
            ], 422);
        }

        $pageData = $table->afterPaginate($res['rows'], $context);
        $context = $context->withPageData($pageData);
        $table->authorizeMany($res['rows'], $context->request);

        $serializedRows = $this->serializer->serializeRowModels(
            table: $table,
            config: $config,
            state: $context->state,
            models: $res['rows'],
            request: $context->request,
            builder: $builder,
            treeState: $res['state'],
        );

        return response()->json([
            'parent_key' => $encodedRowKey,
            'depth' => $res['depth'],
            'data' => $serializedRows,
            'meta' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $res['total'],
                'has_more' => $res['has_more'],
            ],
        ]);
    }

    /**
     * Restrict query to direct children of $parentId while preserving active search/filter/tab/sort clauses.
     *
     * @param  Builder<Model>  $childrenQuery
     * @param  Builder<Model>  $baseUnfiltered
     */
    private function constrainDirectChildren(
        Builder $childrenQuery,
        Builder $baseUnfiltered,
        TreeGridView $view,
        string|int $parentId,
        string $rowKey,
    ): void {
        if ($view->getStorage() === TreeStorage::NestedSet) {
            $childIds = $this->compiler->fetchNestedSetDirectChildIds($baseUnfiltered, $view, $parentId, $rowKey);
            $qualifiedKey = $childrenQuery->getModel()->qualifyColumn($rowKey);

            if ($childIds === []) {
                $childrenQuery->whereRaw('1 = 0');
            } else {
                $childrenQuery->whereIn($qualifiedKey, $childIds);
            }

            return;
        }

        if ($view->getStorage() === TreeStorage::MaterializedPath) {
            $childIds = $this->compiler->fetchMaterializedPathDirectChildIds($baseUnfiltered, $view, $parentId, $rowKey);
            $qualifiedKey = $childrenQuery->getModel()->qualifyColumn($rowKey);

            if ($childIds === []) {
                $childrenQuery->whereRaw('1 = 0');
            } else {
                $childrenQuery->whereIn($qualifiedKey, $childIds);
            }

            return;
        }

        $childrenQuery->where(
            $childrenQuery->getModel()->qualifyColumn($view->getParentColumn()),
            $parentId,
        );
    }
}
