<?php

declare(strict_types=1);

namespace Tabula\Tree;

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;
use Tabula\AbstractTable;
use Tabula\Actions\UndoTokenStore;
use Tabula\Columns\Column;
use Tabula\Components\ComponentInteractionResult;
use Tabula\Contracts\DataSource;
use Tabula\DataSources\CollectionDataSource;
use Tabula\DataSources\EloquentDataSource;
use Tabula\Enums\TreeStorage;
use Tabula\Events\TableRowReparented;
use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\Exports\ExportValueExtractor;
use Tabula\Http\Concerns\InteractsWithTableRequests;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Security\ActorResolver;
use Tabula\Security\PolicyResolver;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\Security\RowLockManager;
use Tabula\Security\UnauthorizedMessageResolver;
use Tabula\Support\ContainerConfig;
use Tabula\Support\FriendlyValidationMessages;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\Views\Modes\TreeGridView;

/**
 * Handles transactional cycle/depth-safe reparenting, undo restoration, and affected-ancestor rollup serialization.
 *
 * @internal
 */
final class TreeReparentService
{
    use InteractsWithTableRequests;

    public function __construct(
        private readonly RowKeyEncoderManager $rowKeyEncoders,
        private readonly TablePayloadSerializer $serializer,
        private readonly UndoTokenStore $undoStore,
        private readonly ActorResolver $actorResolver,
        private readonly TreeQueryCompiler $compiler = new TreeQueryCompiler,
        private readonly TreeRollupResolver $rollupResolver = new TreeRollupResolver,
        private readonly ?RowLockManager $rowLocks = null,
    ) {}

    /**
     * Resolve the authorized TreeGridView on $builder, if any.
     */
    public static function resolveAuthorizedTreeView(TableBuilder $builder, Request $request): ?TreeGridView
    {
        foreach ($builder->viewModes() as $viewMode) {
            if ($viewMode instanceof TreeGridView && $viewMode->isAuthorized($request)) {
                return $viewMode;
            }
        }

        return null;
    }

    /**
     * Execute POST {uri}/set `operation: 'reparent_row'`.
     *
     * @param  AbstractTable<mixed>  $table
     */
    public function handleReparent(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        Request $request,
    ): Response {
        $treeView = self::resolveAuthorizedTreeView($builder, $request);

        if ($treeView === null || ! $treeView->isReparentable()) {
            return $this->notFoundResponse();
        }

        $rules = [
            'row_key' => ['required', 'string', 'max:255'],
            'target_parent_key' => ['nullable', 'string', 'max:255'],
            'position' => ['nullable', 'string', Rule::in(['inside', 'before', 'after'])],
            'sibling_key' => ['nullable', 'string', 'max:255'],
        ];
        $validated = Validator::make(
            $request->all(),
            $rules,
            FriendlyValidationMessages::forRules($rules),
            [
                'row_key' => 'row',
                'target_parent_key' => 'target parent',
                'position' => 'drop position',
                'sibling_key' => 'sibling row',
            ],
        )->validate();

        $customDataSource = $table->dataSource();
        $isEloquent = $customDataSource === null || $customDataSource instanceof EloquentDataSource;

        if (! $isEloquent && ! $treeView->hasReparentHandler()) {
            return $this->errorJson(
                trans('tabula::tabula.errors.tree_invalid_target'),
                'tree_invalid_target',
                422,
            );
        }

        $rowKeyEncoded = (string) $validated['row_key'];
        $targetParentEncoded = isset($validated['target_parent_key']) && $validated['target_parent_key'] !== ''
            ? (string) $validated['target_parent_key']
            : null;
        $position = isset($validated['position']) && is_string($validated['position']) && $validated['position'] !== ''
            ? $validated['position']
            : 'inside';
        $siblingEncoded = isset($validated['sibling_key']) && $validated['sibling_key'] !== ''
            ? (string) $validated['sibling_key']
            : null;

        try {
            $sourceId = $this->decodeRowKey($table, $config, $request, $rowKeyEncoded);
            $targetParentId = $targetParentEncoded !== null
                ? $this->decodeRowKey($table, $config, $request, $targetParentEncoded)
                : null;
            $siblingId = $siblingEncoded !== null
                ? $this->decodeRowKey($table, $config, $request, $siblingEncoded)
                : null;
        } catch (InvalidRowKeyException) {
            return $this->unauthorizedResponse($request, 'access this row');
        }

        $context = $this->buildSetContext($table, $config, $builder, $request);

        if (! $isEloquent) {
            return $this->handleCustomDataSourceReparent(
                $table,
                $config,
                $builder,
                $treeView,
                $customDataSource,
                $context,
                $request,
                $sourceId,
                $targetParentId,
                $siblingId,
                $rowKeyEncoded,
                $targetParentEncoded,
                $position,
            );
        }

        $rowKey = $config->getRowKey();
        $sourceModel = $this->loadScopedModel($table, $config, $builder, $sourceId, $request);

        if (! $sourceModel instanceof Model) {
            return $this->notFoundResponse();
        }

        $targetParentModel = null;

        if ($targetParentId !== null) {
            $targetParentModel = $this->loadScopedModel($table, $config, $builder, $targetParentId, $request);

            if (! $targetParentModel instanceof Model) {
                return $this->notFoundResponse();
            }
        }

        $siblingModel = null;

        if ($siblingId !== null) {
            $siblingModel = $this->loadScopedModel($table, $config, $builder, $siblingId, $request);

            if (! $siblingModel instanceof Model) {
                return $this->notFoundResponse();
            }
        }

        // Authorization MUST run before _version conflict checks & validation
        if (! PolicyResolver::authorizeTreeReparent($treeView, $table, $config, $request, $sourceModel, $targetParentModel)) {
            return $this->unauthorizedResponse($request, 'reorganize tree items');
        }

        $lockResponse = $this->checkLocks($table, $config, $sourceId, $sourceModel, $targetParentId, $targetParentModel, $request);

        if ($lockResponse !== null) {
            return $lockResponse;
        }

        $body = $request->all();
        $versionColumn = $config->getVersionColumn();

        if ($versionColumn !== null && array_key_exists('version', $body)) {
            $serverVersion = $this->serializer->resolveRowVersion($config, $sourceModel);

            if ($body['version'] !== $serverVersion) {
                $freshSerialized = $this->serializeTreeModels(
                    $table,
                    $config,
                    $builder,
                    $treeView,
                    new Collection([$sourceModel]),
                    $request,
                )[0] ?? $this->serializer->serializeRow($table, $config, $sourceModel, $request);

                return response()->json([
                    'message' => trans('tabula::tabula.errors.version_conflict'),
                    'code' => 'version_conflict',
                    'row' => $freshSerialized,
                ], 409);
            }
        }

        $baseScoped = $this->buildBaseScopedQuery($table, $config, $context);
        $precheckError = $this->validateReparentRules(
            baseScoped: $baseScoped,
            treeView: $treeView,
            request: $request,
            rowKey: $rowKey,
            sourceModel: $sourceModel,
            sourceId: $sourceId,
            targetParentModel: $targetParentModel,
            targetParentId: $targetParentId,
            siblingModel: $siblingModel,
            siblingId: $siblingId,
        );

        if ($precheckError !== null) {
            return $precheckError;
        }

        if ($this->isPrecognition($request)) {
            return $this->precognitionSuccessResponse();
        }

        $oldDepthInfo = $this->compiler->resolveNodeDepthAndAncestors(
            $baseScoped,
            $treeView,
            $sourceId,
            $rowKey,
            max($treeView->getEffectiveMaxDepth() + 2, 25),
        );
        $oldAncestorIds = $oldDepthInfo['ancestor_ids'] ?? [];
        $oldParentId = $oldAncestorIds !== []
            ? $oldAncestorIds[count($oldAncestorIds) - 1]
            : TreeAssembler::extractParentId($sourceModel, $treeView);

        $oldSnapshot = [
            'row_id' => $sourceId,
            'old_parent_id' => $oldParentId,
            'old_order' => $treeView->getOrderColumn() !== null ? $sourceModel->getAttribute($treeView->getOrderColumn()) : null,
            'old_path' => $treeView->getStorage() === TreeStorage::MaterializedPath ? $sourceModel->getAttribute($treeView->getPathColumn()) : null,
        ];

        $request->attributes->set('tabula.table', $table);
        $request->attributes->set('tabula.config', $config);

        $connection = $baseScoped->getConnection();
        $driver = $connection->getDriverName();
        $transactional = $treeView->isTransactionalReparent();

        $runReparent = function () use (
            $table,
            $config,
            $builder,
            $treeView,
            $context,
            $request,
            $rowKey,
            $driver,
            $sourceId,
            $targetParentId,
            $siblingId,
            $position,
        ): array {
            $preLockBaseScoped = $this->buildBaseScopedQuery($table, $config, $context);
            $this->acquireReparentLocks(
                table: $table,
                baseScoped: $preLockBaseScoped,
                treeView: $treeView,
                rowKey: $rowKey,
                driver: $driver,
                sourceId: $sourceId,
                targetParentId: $targetParentId,
                siblingId: $siblingId,
            );

            $freshSource = $this->loadScopedModel($table, $config, $builder, $sourceId, $request);

            if (! $freshSource instanceof Model) {
                return ['error' => $this->notFoundResponse()];
            }

            $freshTarget = $targetParentId !== null
                ? $this->loadScopedModel($table, $config, $builder, $targetParentId, $request)
                : null;

            if ($targetParentId !== null && ! $freshTarget instanceof Model) {
                return ['error' => $this->notFoundResponse()];
            }

            $freshSibling = $siblingId !== null
                ? $this->loadScopedModel($table, $config, $builder, $siblingId, $request)
                : null;

            if ($siblingId !== null && ! $freshSibling instanceof Model) {
                return ['error' => $this->notFoundResponse()];
            }

            $freshBaseScoped = $this->buildBaseScopedQuery($table, $config, $context);
            $txError = $this->validateReparentRules(
                baseScoped: $freshBaseScoped,
                treeView: $treeView,
                request: $request,
                rowKey: $rowKey,
                sourceModel: $freshSource,
                sourceId: $sourceId,
                targetParentModel: $freshTarget,
                targetParentId: $targetParentId,
                siblingModel: $freshSibling,
                siblingId: $siblingId,
            );

            if ($txError !== null) {
                return ['error' => $txError];
            }

            if ($treeView->hasReparentHandler()) {
                $interactionResult = $treeView->executeReparent(
                    $freshSource,
                    $freshTarget,
                    ['placement' => $position, 'sibling' => $freshSibling],
                    $request,
                );

                return ['result' => $interactionResult];
            }

            $this->performDefaultStorageReparent(
                table: $table,
                baseScoped: $freshBaseScoped,
                treeView: $treeView,
                rowKey: $rowKey,
                sourceModel: $freshSource,
                targetParentModel: $freshTarget,
                targetParentId: $targetParentId,
                siblingModel: $freshSibling,
                siblingId: $siblingId,
                position: $position,
            );

            $updated = $this->loadScopedModel($table, $config, $builder, $sourceId, $request) ?? $freshSource;

            return ['result' => ComponentInteractionResult::updated($updated)];
        };

        try {
            $outcome = $transactional
                ? $connection->transaction($runReparent)
                : $runReparent();
        } catch (AuthorizationException $e) {
            return $this->unauthorizedResponse($request, 'reorganize tree items', $e);
        }

        if (isset($outcome['error']) && $outcome['error'] instanceof Response) {
            return $outcome['error'];
        }

        /** @var ComponentInteractionResult $result */
        $result = $outcome['result'];

        TableQueryEngine::markFreshWriteSession($request, $table, $config);

        $encoder = $this->rowKeyEncoders->encoder($config->getRowKeyEncoder());
        $oldParentKeyEncoded = $oldParentId !== null
            ? $encoder->encode(
                $oldParentId,
                $this->rowKeyEncoders->tableScope($table),
                $this->rowKeyEncoders->routeScope($table),
                $this->rowKeyEncoders->actorScope($request),
            )
            : null;

        $this->dispatchEvent(new TableRowReparented(
            tableClass: $table::class,
            tableName: $table->name(),
            rowKey: $rowKeyEncoded,
            oldParentKey: $oldParentKeyEncoded,
            targetParentKey: $targetParentEncoded,
            position: $position,
            user: $request->user(),
            ip: $request->ip(),
        ));

        $serializedUndo = null;
        $customUndo = $result->getUndo();

        if ($customUndo !== null) {
            $serializedUndo = $this->undoStore->issue(
                actorId: $this->actorResolver->resolve($request),
                tableName: $table->name(),
                actionKey: 'tree:reparent',
                columnKey: null,
                handler: $customUndo['handler'],
                payload: $customUndo['payload'],
                label: $customUndo['label'],
                ttlSeconds: $customUndo['ttl_seconds'],
            );
        } elseif ($treeView->allowsUndo()) {
            $serializedUndo = $this->undoStore->issue(
                actorId: $this->actorResolver->resolve($request),
                tableName: $table->name(),
                actionKey: 'tree:reparent',
                columnKey: null,
                handler: 'restore_parent',
                payload: $oldSnapshot,
                label: $treeView->getUndoLabel() ?? trans('tabula::tabula.actions.undo'),
                ttlSeconds: $treeView->getUndoTtlSeconds(),
            );
        }

        $reloadedSource = $result->getRow() instanceof Model
            ? ($this->loadScopedModel($table, $config, $builder, $sourceId, $request) ?? $result->getRow())
            : null;

        $serializedRow = $reloadedSource instanceof Model
            ? ($this->serializeTreeModels($table, $config, $builder, $treeView, new Collection([$reloadedSource]), $request)[0] ?? null)
            : null;

        // Gather old ancestors + new ancestors (including direct old/new parents) for rollup & child_count refresh
        $newDepthInfo = $targetParentId !== null
            ? $this->compiler->resolveNodeDepthAndAncestors(
                $this->buildBaseScopedQuery($table, $config, $context),
                $treeView,
                $targetParentId,
                $rowKey,
                max($treeView->getEffectiveMaxDepth() + 2, 25),
            )
            : null;
        $newAncestorIds = $targetParentId !== null
            ? array_merge($newDepthInfo['ancestor_ids'] ?? [], [$targetParentId])
            : [];

        $affectedIds = [];

        foreach (array_merge($oldAncestorIds, $newAncestorIds) as $aid) {
            $str = (string) $aid;

            if ($str !== (string) $sourceId && ! isset($affectedIds[$str])) {
                $affectedIds[$str] = $aid;
            }
        }

        $affectedRows = [];

        if ($affectedIds !== []) {
            $affectedModels = $this->loadScopedModelsById($table, $config, $builder, array_values($affectedIds), $request);

            if ($affectedModels !== []) {
                $affectedRows = $this->serializeTreeModels(
                    $table,
                    $config,
                    $builder,
                    $treeView,
                    new Collection(array_values($affectedModels)),
                    $request,
                );
            }
        }

        return response()->json([
            'ok' => true,
            'status' => $result->getStatus(),
            'message' => $result->getMessage(),
            'refresh' => $result->getRefresh(),
            'row' => $serializedRow,
            'affected_rows' => $affectedRows,
            'undo' => $serializedUndo,
            'meta' => $result->getMeta(),
        ]);
    }

    /**
     * Built-in undo handler for `tree:reparent` (`restore_parent`), re-validating authorization, cycle, and depth caps.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $payload
     */
    public function executeRestoreUndo(
        AbstractTable $table,
        TableConfig $config,
        array $payload,
        Request $request,
    ): ComponentInteractionResult {
        $builder = TableBuilder::resolve($table, $config, $request);
        $treeView = self::resolveAuthorizedTreeView($builder, $request);

        if ($treeView === null || ! $treeView->isReparentable()) {
            throw new AuthorizationException(trans('tabula::tabula.errors.not_found'));
        }

        $sourceId = $payload['row_id'] ?? null;

        if (! is_int($sourceId) && ! is_string($sourceId)) {
            throw new AuthorizationException(trans('tabula::tabula.errors.not_found'));
        }

        $oldParentId = $payload['old_parent_id'] ?? null;

        if ($oldParentId !== null && ! is_int($oldParentId) && ! is_string($oldParentId)) {
            $oldParentId = null;
        }

        $rowKey = $config->getRowKey();
        $customDataSource = $table->dataSource();
        $isEloquent = $customDataSource === null || $customDataSource instanceof EloquentDataSource;

        if (! $isEloquent) {
            if (! $treeView->hasReparentHandler()) {
                throw new AuthorizationException(trans('tabula::tabula.errors.tree_invalid_target'));
            }

            $context = $this->buildSetContext($table, $config, $builder, $request);
            $sourceRow = $customDataSource->findRow((string) $sourceId, $context);

            if ($sourceRow === null) {
                throw new AuthorizationException(trans('tabula::tabula.errors.not_found'));
            }

            $targetRow = $oldParentId !== null ? $customDataSource->findRow((string) $oldParentId, $context) : null;

            if ($oldParentId !== null && $targetRow === null) {
                throw new AuthorizationException(trans('tabula::tabula.errors.not_found'));
            }

            if (! PolicyResolver::authorizeTreeReparent($treeView, $table, $config, $request, $sourceRow, $targetRow)) {
                throw UnauthorizedMessageResolver::exception($request, 'reorganize tree items');
            }

            return $treeView->executeReparent(
                $sourceRow,
                $targetRow,
                ['placement' => 'inside', 'sibling' => null],
                $request,
            );
        }

        $sourceModel = $this->loadScopedModel($table, $config, $builder, $sourceId, $request);

        if (! $sourceModel instanceof Model) {
            throw new AuthorizationException(trans('tabula::tabula.errors.not_found'));
        }

        $targetParentModel = $oldParentId !== null
            ? $this->loadScopedModel($table, $config, $builder, $oldParentId, $request)
            : null;

        if ($oldParentId !== null && ! $targetParentModel instanceof Model) {
            throw new AuthorizationException(trans('tabula::tabula.errors.not_found'));
        }

        if (! PolicyResolver::authorizeTreeReparent($treeView, $table, $config, $request, $sourceModel, $targetParentModel)) {
            throw UnauthorizedMessageResolver::exception($request, 'reorganize tree items');
        }

        $context = $this->buildSetContext($table, $config, $builder, $request);
        $baseScoped = $this->buildBaseScopedQuery($table, $config, $context);
        $connection = $baseScoped->getConnection();
        $driver = $connection->getDriverName();

        $runUndo = function () use (
            $table,
            $config,
            $builder,
            $treeView,
            $context,
            $request,
            $rowKey,
            $driver,
            $sourceId,
            $oldParentId,
            $payload,
        ): ComponentInteractionResult {
            $preLockBaseScoped = $this->buildBaseScopedQuery($table, $config, $context);
            $this->acquireReparentLocks(
                table: $table,
                baseScoped: $preLockBaseScoped,
                treeView: $treeView,
                rowKey: $rowKey,
                driver: $driver,
                sourceId: $sourceId,
                targetParentId: $oldParentId,
                siblingId: null,
            );

            $freshSource = $this->loadScopedModel($table, $config, $builder, $sourceId, $request);

            if (! $freshSource instanceof Model) {
                throw new AuthorizationException(trans('tabula::tabula.errors.not_found'));
            }

            $freshTarget = $oldParentId !== null
                ? $this->loadScopedModel($table, $config, $builder, $oldParentId, $request)
                : null;

            if ($oldParentId !== null && ! $freshTarget instanceof Model) {
                throw new AuthorizationException(trans('tabula::tabula.errors.not_found'));
            }

            if (! PolicyResolver::authorizeTreeReparent($treeView, $table, $config, $request, $freshSource, $freshTarget)) {
                throw UnauthorizedMessageResolver::exception($request, 'reorganize tree items');
            }

            $freshBaseScoped = $this->buildBaseScopedQuery($table, $config, $context);
            $error = $this->validateReparentRules(
                baseScoped: $freshBaseScoped,
                treeView: $treeView,
                request: $request,
                rowKey: $rowKey,
                sourceModel: $freshSource,
                sourceId: $sourceId,
                targetParentModel: $freshTarget,
                targetParentId: $oldParentId,
                siblingModel: null,
                siblingId: null,
            );

            if ($error !== null) {
                throw new AuthorizationException(trans('tabula::tabula.errors.tree_invalid_target'));
            }

            if ($treeView->hasReparentHandler()) {
                return $treeView->executeReparent(
                    $freshSource,
                    $freshTarget,
                    ['placement' => 'inside', 'sibling' => null],
                    $request,
                );
            }

            $this->performDefaultStorageReparent(
                table: $table,
                baseScoped: $freshBaseScoped,
                treeView: $treeView,
                rowKey: $rowKey,
                sourceModel: $freshSource,
                targetParentModel: $freshTarget,
                targetParentId: $oldParentId,
                siblingModel: null,
                siblingId: null,
                position: 'inside',
                restoreOrderValue: $payload['old_order'] ?? null,
            );

            $fresh = $this->loadScopedModel($table, $config, $builder, $sourceId, $request) ?? $freshSource;

            return ComponentInteractionResult::updated($fresh);
        };

        $outcome = ($treeView->isTransactionalReparent() && $connection->transactionLevel() === 0)
            ? $connection->transaction($runUndo)
            : $runUndo();

        TableQueryEngine::markFreshWriteSession($request, $table, $config);

        return $outcome;
    }

    /**
     * Serialize an arbitrary batch of tree models with full `_tree` metadata (depth, children_count, parent_key, rollups).
     *
     * @param  Collection<int, Model>  $models
     * @param  array<string, array{user_id: string|int, name: string, expires_at: string}|null>|null  $rowLockMap
     * @return list<array<string, mixed>>
     */
    public function serializeTreeModels(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        TreeGridView $treeView,
        Collection $models,
        Request $request,
        ?array $rowLockMap = null,
    ): array {
        if ($models->isEmpty()) {
            return [];
        }

        $context = $this->buildSetContext($table, $config, $builder, $request);
        $baseScoped = $this->buildBaseScopedQuery($table, $config, $context);
        $rowKey = $config->getRowKey();
        $effectiveMaxDepth = $treeView->getEffectiveMaxDepth();
        $showChildCounts = $treeView->showsChildCounts();
        $cycleCap = max($effectiveMaxDepth + 2, 25);

        $ids = [];
        $depthInfos = [];

        foreach ($models as $model) {
            $id = $model->getAttribute($rowKey);

            if (! is_int($id) && ! is_string($id)) {
                continue;
            }

            $ids[] = $id;
            $depthInfos[(string) $id] = $this->compiler->resolveNodeDepthAndAncestors($baseScoped, $treeView, $id, $rowKey, $cycleCap);
        }

        $childCounts = $ids !== []
            ? $this->compiler->fetchChildCounts($baseScoped, $treeView, $ids, $rowKey)
            : [];

        $hasChildrenMap = [];

        foreach ($ids as $id) {
            $idStr = (string) $id;
            $depth = $depthInfos[$idStr]['depth'] ?? 0;
            $depthCapped = $depth >= $effectiveMaxDepth;
            $hasChildrenMap[$idStr] = ! $depthCapped && (($childCounts[$idStr] ?? 0) > 0);
        }

        $rollupsById = $treeView->hasRollups()
            ? $this->rollupResolver->resolveForSqlModels($baseScoped, $treeView, $context, $models, $hasChildrenMap, $rowKey, $effectiveMaxDepth)
            : [];

        $nodesById = [];

        foreach ($ids as $id) {
            $idStr = (string) $id;
            $info = $depthInfos[$idStr] ?? ['depth' => 0, 'ancestor_ids' => []];
            $depth = $info['depth'];
            $ancestorIds = $info['ancestor_ids'];
            $parentId = $ancestorIds !== [] ? $ancestorIds[count($ancestorIds) - 1] : null;
            $depthCapped = $depth >= $effectiveMaxDepth;
            $rawCount = $childCounts[$idStr] ?? 0;
            $hasChildren = ! $depthCapped && $rawCount > 0;

            $nodesById[$idStr] = [
                'parent_id' => $parentId,
                'depth' => $depth,
                'has_children' => $hasChildren,
                'children_count' => $depthCapped
                    ? ($showChildCounts ? 0 : null)
                    : ($showChildCounts ? $rawCount : null),
                'depth_capped' => $depthCapped,
                'expanded' => false,
                'matched' => false,
                'is_ancestor_context' => false,
                'ancestor_ids' => $ancestorIds,
                'rollups' => $rollupsById[$idStr] ?? [],
            ];
        }

        $treeState = new TreeExecutionState(
            view: $treeView,
            strategy: $treeView->getStrategy(),
            maxDepth: $effectiveMaxDepth,
            nodesById: $nodesById,
        );

        return $this->serializer->serializeRowModels(
            table: $table,
            config: $config,
            state: $context->state,
            models: $models,
            request: $request,
            builder: $builder,
            rowLockMap: $rowLockMap,
            treeState: $treeState,
        );
    }

    /**
     * Resolve serialized ancestor rows (for rollup side-channel on component_interaction / batch_component_interaction).
     *
     * @param  list<Model>  $seedModels
     * @param  list<string|int>  $excludeIds
     * @return list<array<string, mixed>>
     */
    public function resolveAffectedAncestorRows(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        TreeGridView $treeView,
        array $seedModels,
        Request $request,
        array $excludeIds = [],
    ): array {
        if ($seedModels === []) {
            return [];
        }

        $rowKey = $config->getRowKey();
        $excludeMap = [];

        foreach ($excludeIds as $eid) {
            $excludeMap[(string) $eid] = true;
        }

        $seedIds = [];

        foreach ($seedModels as $seed) {
            $id = $seed->getAttribute($rowKey);

            if (is_int($id) || is_string($id)) {
                $seedIds[] = $id;
                $excludeMap[(string) $id] = true;
            }
        }

        if ($seedIds === []) {
            return [];
        }

        $context = $this->buildSetContext($table, $config, $builder, $request);
        $baseScoped = $this->buildBaseScopedQuery($table, $config, $context);
        $ancestorIds = $this->compiler->resolveAncestorsForMatchedIds(
            baseQuery: $baseScoped,
            view: $treeView,
            matchedModels: new Collection($seedModels),
            matchedIds: $seedIds,
            rowKey: $rowKey,
            maxDepth: $treeView->getEffectiveMaxDepth(),
        );

        $filteredAncestorIds = [];

        foreach ($ancestorIds as $aid) {
            if (! isset($excludeMap[(string) $aid])) {
                $filteredAncestorIds[] = $aid;
            }
        }

        if ($filteredAncestorIds === []) {
            return [];
        }

        $models = $this->loadScopedModelsById($table, $config, $builder, $filteredAncestorIds, $request);

        if ($models === []) {
            return [];
        }

        return $this->serializeTreeModels(
            $table,
            $config,
            $builder,
            $treeView,
            new Collection(array_values($models)),
            $request,
        );
    }

    /**
     * @param  EloquentBuilder<Model>  $baseScoped
     */
    private function validateReparentRules(
        EloquentBuilder $baseScoped,
        TreeGridView $treeView,
        Request $request,
        string $rowKey,
        Model $sourceModel,
        string|int $sourceId,
        ?Model $targetParentModel,
        string|int|null $targetParentId,
        ?Model $siblingModel,
        string|int|null $siblingId,
    ): ?JsonResponse {
        if ($targetParentId !== null && (string) $targetParentId === (string) $sourceId) {
            return $this->errorJson(
                trans('tabula::tabula.errors.tree_cycle_detected'),
                'tree_cycle_detected',
                422,
            );
        }

        if ($targetParentModel === null && ! $treeView->allowsRootDrop()) {
            return $this->errorJson(
                trans('tabula::tabula.errors.tree_invalid_target'),
                'tree_invalid_target',
                422,
            );
        }

        if ($targetParentModel !== null && ! $treeView->evaluatesAcceptChildren($targetParentModel, $request)) {
            return $this->errorJson(
                trans('tabula::tabula.errors.tree_invalid_target'),
                'tree_invalid_target',
                422,
            );
        }

        if ($siblingModel !== null) {
            if ($siblingId !== null && (string) $siblingId === (string) $sourceId) {
                return $this->errorJson(
                    trans('tabula::tabula.errors.tree_invalid_target'),
                    'tree_invalid_target',
                    422,
                );
            }

            $siblingInfo = $this->compiler->resolveNodeDepthAndAncestors(
                $baseScoped,
                $treeView,
                $siblingId,
                $rowKey,
                max($treeView->getEffectiveMaxDepth() + 2, 25),
            );
            $siblingParentId = ($siblingInfo !== null && $siblingInfo['ancestor_ids'] !== [])
                ? $siblingInfo['ancestor_ids'][count($siblingInfo['ancestor_ids']) - 1]
                : TreeAssembler::extractParentId($siblingModel, $treeView);

            if ((string) ($siblingParentId ?? '') !== (string) ($targetParentId ?? '')) {
                return $this->errorJson(
                    trans('tabula::tabula.errors.tree_invalid_target'),
                    'tree_invalid_target',
                    422,
                );
            }
        }

        $effectiveMaxDepth = $treeView->getEffectiveMaxDepth();
        $cycleHopCap = max($effectiveMaxDepth + 1, ContainerConfig::int('tabula.tree.max_depth_limit', 20, 1) + 5);
        $targetParentDepth = -1;

        if ($targetParentId !== null) {
            $targetInfo = $this->compiler->resolveNodeDepthAndAncestors(
                $baseScoped,
                $treeView,
                $targetParentId,
                $rowKey,
                $cycleHopCap,
            );

            if ($targetInfo === null) {
                return $this->notFoundResponse();
            }

            foreach ($targetInfo['ancestor_ids'] as $ancId) {
                if ((string) $ancId === (string) $sourceId) {
                    return $this->errorJson(
                        trans('tabula::tabula.errors.tree_cycle_detected'),
                        'tree_cycle_detected',
                        422,
                    );
                }
            }

            $targetParentDepth = $targetInfo['depth'];
        }

        $movedSubtreeHeight = $this->compiler->resolveSubtreeHeight(
            $baseScoped,
            $treeView,
            $sourceModel,
            $rowKey,
            $effectiveMaxDepth + 2,
        );

        if (($targetParentDepth + 1) + $movedSubtreeHeight > $effectiveMaxDepth) {
            return $this->errorJson(
                trans('tabula::tabula.errors.tree_max_depth_exceeded', ['max' => $effectiveMaxDepth]),
                'tree_max_depth_exceeded',
                422,
            );
        }

        return null;
    }

    /**
     * @param  EloquentBuilder<Model>  $baseScoped
     */
    private function performDefaultStorageReparent(
        AbstractTable $table,
        EloquentBuilder $baseScoped,
        TreeGridView $treeView,
        string $rowKey,
        Model $sourceModel,
        ?Model $targetParentModel,
        string|int|null $targetParentId,
        ?Model $siblingModel,
        string|int|null $siblingId,
        string $position,
        mixed $restoreOrderValue = null,
    ): void {
        $storage = $treeView->getStorage();
        $parentCol = $treeView->getParentColumn();
        $orderCol = $treeView->getOrderColumn();
        $targetParentRaw = $targetParentId ?? $treeView->getRootValue();
        $sourceId = $sourceModel->getAttribute($rowKey);

        if ($storage === TreeStorage::MaterializedPath) {
            $pathCol = $treeView->getPathColumn();
            $sep = $treeView->getPathSeparator();
            $oldPath = (string) ($sourceModel->getAttribute($pathCol) ?? '');
            $hasLeading = $oldPath !== '' ? str_starts_with($oldPath, $sep) : false;
            $hasTrailing = $oldPath !== '' && strlen($oldPath) > strlen($sep) && str_ends_with($oldPath, $sep);

            $trimmedOld = trim($oldPath, $sep);
            $oldSegs = $trimmedOld !== ''
                ? array_values(array_filter(explode($sep, $trimmedOld), static fn (string $s): bool => $s !== ''))
                : [];
            $ownSeg = $oldSegs !== [] ? $oldSegs[count($oldSegs) - 1] : (string) $sourceId;

            if ($targetParentModel !== null) {
                $targetPath = (string) ($targetParentModel->getAttribute($pathCol) ?? '');
                $hasLeading = $targetPath !== '' ? str_starts_with($targetPath, $sep) : $hasLeading;
                $hasTrailing = $targetPath !== '' && strlen($targetPath) > strlen($sep) && str_ends_with($targetPath, $sep)
                    ? true
                    : $hasTrailing;
                $trimmedTarget = trim($targetPath, $sep);
                $newCore = $trimmedTarget !== '' ? $trimmedTarget.$sep.$ownSeg : $ownSeg;
            } else {
                $newCore = $ownSeg;
            }

            $newPath = ($hasLeading ? $sep : '').$newCore.($hasTrailing ? $sep : '');
            $updates = [$pathCol => $newPath];

            if ($this->modelHasColumn($sourceModel, $parentCol)) {
                $updates[$parentCol] = $targetParentRaw;
            }

            if ($orderCol !== null && $restoreOrderValue !== null && $this->modelHasColumn($sourceModel, $orderCol)) {
                $updates[$orderCol] = $restoreOrderValue;
            }

            // Update descendants before mutating source path so old prefix matches cleanly
            if ($oldPath !== '') {
                $oldDescPrefix = $this->compiler->normalizeMaterializedPathPrefix($oldPath, $sep);
                $newDescPrefix = $this->compiler->normalizeMaterializedPathPrefix($newPath, $sep);
                $scoped = $this->compiler->compileScopedNodesSubquery($baseScoped, [$rowKey, $pathCol]);
                $grammar = $baseScoped->getConnection()->getQueryGrammar();
                $wId = $grammar->wrap($rowKey);
                $wPath = $grammar->wrap($pathCol);
                $likePattern = $this->compiler->escapeLike($oldDescPrefix).'%';

                $descRows = $baseScoped->getConnection()->select(
                    "SELECT s.{$wId} AS id, s.{$wPath} AS tree_path FROM ({$scoped['sql']}) AS s "
                    ."WHERE s.{$wId} <> ? AND s.{$wPath} LIKE ? ESCAPE '!'",
                    array_merge($scoped['bindings'], [$sourceId, $likePattern]),
                );

                $oldPrefixLen = strlen($oldDescPrefix);

                foreach ($descRows as $descRow) {
                    $curDescPath = (string) $descRow->tree_path;

                    if (str_starts_with($curDescPath, $oldDescPrefix)) {
                        $updatedDescPath = $newDescPrefix.substr($curDescPath, $oldPrefixLen);
                        $this->scopedUpdateByIds($table, $rowKey, [$descRow->id], [$pathCol => $updatedDescPath]);
                    }
                }
            }

            $this->scopedUpdateByIds($table, $rowKey, [$sourceId], $updates);

            if ($orderCol !== null && $restoreOrderValue === null && $this->modelHasColumn($sourceModel, $orderCol)) {
                $this->resequenceSiblings($table, $baseScoped, $treeView, $rowKey, $sourceId, $targetParentId, $siblingId, $position);
            }

            return;
        }

        if ($storage === TreeStorage::NestedSet) {
            $this->performNestedSetReparent(
                table: $table,
                baseScoped: $baseScoped,
                treeView: $treeView,
                rowKey: $rowKey,
                sourceModel: $sourceModel,
                targetParentModel: $targetParentModel,
                targetParentId: $targetParentId,
                siblingModel: $siblingModel,
                position: $position,
            );

            if ($orderCol !== null && $this->modelHasColumn($sourceModel, $orderCol)) {
                if ($restoreOrderValue !== null) {
                    $this->scopedUpdateByIds($table, $rowKey, [$sourceId], [$orderCol => $restoreOrderValue]);
                } else {
                    $this->resequenceSiblings($table, $baseScoped, $treeView, $rowKey, $sourceId, $targetParentId, $siblingId, $position);
                }
            }

            return;
        }

        // AdjacencyList default
        $sourceModel->forceFill([$parentCol => $targetParentRaw]);

        if ($orderCol !== null && $restoreOrderValue !== null) {
            $sourceModel->forceFill([$orderCol => $restoreOrderValue]);
        }

        $sourceModel->save();

        if ($orderCol !== null && $restoreOrderValue === null) {
            $this->resequenceSiblings($table, $baseScoped, $treeView, $rowKey, $sourceId, $targetParentId, $siblingId, $position);
        }
    }

    /**
     * Execute positive-integer NestedSet subtree move without ever producing negative bounds.
     *
     * @param  EloquentBuilder<Model>  $baseScoped
     */
    private function performNestedSetReparent(
        AbstractTable $table,
        EloquentBuilder $baseScoped,
        TreeGridView $treeView,
        string $rowKey,
        Model $sourceModel,
        ?Model $targetParentModel,
        string|int|null $targetParentId,
        ?Model $siblingModel,
        string $position,
    ): void {
        $leftCol = $treeView->getLeftColumn();
        $rightCol = $treeView->getRightColumn();
        $parentCol = $treeView->getParentColumn();
        $sourceId = $sourceModel->getAttribute($rowKey);

        $srcLft = (int) $sourceModel->getAttribute($leftCol);
        $srcRgt = (int) $sourceModel->getAttribute($rightCol);
        $width = $srcRgt - $srcLft + 1;

        $scoped = $this->compiler->compileScopedNodesSubquery($baseScoped, [$rowKey, $leftCol, $rightCol]);
        $connection = $baseScoped->getConnection();
        $grammar = $connection->getQueryGrammar();
        $wId = $grammar->wrap($rowKey);
        $wLft = $grammar->wrap($leftCol);
        $wRgt = $grammar->wrap($rightCol);

        $allScoped = $connection->select(
            "SELECT s.{$wId} AS id, s.{$wLft} AS lft, s.{$wRgt} AS rgt FROM ({$scoped['sql']}) AS s",
            $scoped['bindings'],
        );

        $maxRgt = $srcRgt;
        $subtreeIds = [];
        $remainingIds = [];

        foreach ($allScoped as $row) {
            $lft = (int) $row->lft;
            $rgt = (int) $row->rgt;
            $maxRgt = max($maxRgt, $rgt);

            if ($lft >= $srcLft && $rgt <= $srcRgt) {
                $subtreeIds[] = $row->id;
            } else {
                $remainingIds[] = $row->id;
            }
        }

        $insertAt = match (true) {
            $siblingModel !== null && $position === 'before' => (int) $siblingModel->getAttribute($leftCol),
            $siblingModel !== null && $position === 'after' => (int) $siblingModel->getAttribute($rightCol) + 1,
            $targetParentModel !== null => (int) $targetParentModel->getAttribute($rightCol),
            default => $maxRgt + 1,
        };

        $wTableLft = $grammar->wrap($leftCol);
        $wTableRgt = $grammar->wrap($rightCol);

        // Step 1: Park moved subtree strictly above maxRgt (positive integers only)
        $parkOffset = $maxRgt + 1 - $srcLft;

        if ($subtreeIds !== []) {
            foreach (array_chunk($subtreeIds, 400) as $chunk) {
                $q = $table->query();
                $q->whereIn($q->getModel()->qualifyColumn($rowKey), $chunk)->update([
                    $leftCol => DB::raw("{$wTableLft} + ({$parkOffset})"),
                    $rightCol => DB::raw("{$wTableRgt} + ({$parkOffset})"),
                ]);
            }
        }

        // Step 2: Close hole [srcLft..srcRgt] on remaining scoped nodes
        if ($remainingIds !== []) {
            foreach (array_chunk($remainingIds, 400) as $chunk) {
                $qLft = $table->query();
                $qLft->whereIn($qLft->getModel()->qualifyColumn($rowKey), $chunk)
                    ->where($qLft->getModel()->qualifyColumn($leftCol), '>', $srcRgt)
                    ->update([$leftCol => DB::raw("{$wTableLft} - {$width}")]);

                $qRgt = $table->query();
                $qRgt->whereIn($qRgt->getModel()->qualifyColumn($rowKey), $chunk)
                    ->where($qRgt->getModel()->qualifyColumn($rightCol), '>', $srcRgt)
                    ->update([$rightCol => DB::raw("{$wTableRgt} - {$width}")]);
            }
        }

        $adjustedInsertAt = $insertAt > $srcRgt ? $insertAt - $width : $insertAt;

        // Step 3: Open gap of $width at $adjustedInsertAt on remaining scoped nodes
        if ($remainingIds !== []) {
            foreach (array_chunk($remainingIds, 400) as $chunk) {
                $qLft = $table->query();
                $qLft->whereIn($qLft->getModel()->qualifyColumn($rowKey), $chunk)
                    ->where($qLft->getModel()->qualifyColumn($leftCol), '>=', $adjustedInsertAt)
                    ->update([$leftCol => DB::raw("{$wTableLft} + {$width}")]);

                $qRgt = $table->query();
                $qRgt->whereIn($qRgt->getModel()->qualifyColumn($rowKey), $chunk)
                    ->where($qRgt->getModel()->qualifyColumn($rightCol), '>=', $adjustedInsertAt)
                    ->update([$rightCol => DB::raw("{$wTableRgt} + {$width}")]);
            }
        }

        // Step 4: Drop parked subtree into [$adjustedInsertAt .. $adjustedInsertAt + $width - 1]
        $dropOffset = $adjustedInsertAt - ($maxRgt + 1);

        if ($subtreeIds !== []) {
            foreach (array_chunk($subtreeIds, 400) as $chunk) {
                $q = $table->query();
                $q->whereIn($q->getModel()->qualifyColumn($rowKey), $chunk)->update([
                    $leftCol => DB::raw("{$wTableLft} + ({$dropOffset})"),
                    $rightCol => DB::raw("{$wTableRgt} + ({$dropOffset})"),
                ]);
            }
        }

        if ($this->modelHasColumn($sourceModel, $parentCol)) {
            $this->scopedUpdateByIds($table, $rowKey, [$sourceId], [$parentCol => $targetParentId ?? $treeView->getRootValue()]);
        }
    }

    /**
     * Resequence siblings cleanly when TreeGridView::orderColumn() is configured.
     *
     * @param  EloquentBuilder<Model>  $baseScoped
     */
    private function resequenceSiblings(
        AbstractTable $table,
        EloquentBuilder $baseScoped,
        TreeGridView $treeView,
        string $rowKey,
        string|int $sourceId,
        string|int|null $targetParentId,
        string|int|null $siblingId,
        string $position,
    ): void {
        $orderCol = (string) $treeView->getOrderColumn();
        $parentCol = $treeView->getParentColumn();
        $siblingsQuery = clone $baseScoped;
        $model = $siblingsQuery->getModel();
        $qualKey = $model->qualifyColumn($rowKey);
        $qualParent = $model->qualifyColumn($parentCol);
        $qualOrder = $model->qualifyColumn($orderCol);

        $siblingsQuery->where($qualKey, '<>', $sourceId);

        $storage = $treeView->getStorage();

        if ($storage !== TreeStorage::AdjacencyList && ! $this->modelHasColumn($model, $parentCol)) {
            if ($targetParentId === null) {
                if ($storage === TreeStorage::NestedSet) {
                    $this->compiler->applyNestedSetRootFilter($siblingsQuery, $baseScoped, $treeView, $rowKey);
                } else {
                    $this->compiler->applyMaterializedPathRootFilter($siblingsQuery, $baseScoped, $treeView, $rowKey);
                }
            } else {
                $childIds = $storage === TreeStorage::NestedSet
                    ? $this->compiler->fetchNestedSetDirectChildIds($baseScoped, $treeView, $targetParentId, $rowKey)
                    : $this->compiler->fetchMaterializedPathDirectChildIds($baseScoped, $treeView, $targetParentId, $rowKey);

                if ($childIds === []) {
                    $siblingsQuery->whereRaw('1 = 0');
                } else {
                    $siblingsQuery->whereIn($qualKey, $childIds);
                }
            }
        } elseif ($targetParentId === null) {
            if ($treeView->getRootValue() === null) {
                $siblingsQuery->whereNull($qualParent);
            } else {
                $siblingsQuery->where($qualParent, $treeView->getRootValue());
            }
        } else {
            $siblingsQuery->where($qualParent, $targetParentId);
        }

        $siblings = $siblingsQuery
            ->orderBy($qualOrder, 'asc')
            ->orderBy($qualKey, 'asc')
            ->get([$qualKey, $qualOrder]);

        $orderedIds = [];

        foreach ($siblings as $sib) {
            $orderedIds[] = $sib->getAttribute($rowKey);
        }

        if ($siblingId !== null && ($position === 'before' || $position === 'after')) {
            $newOrder = [];
            $inserted = false;

            foreach ($orderedIds as $cid) {
                if ((string) $cid === (string) $siblingId) {
                    if ($position === 'before') {
                        $newOrder[] = $sourceId;
                        $newOrder[] = $cid;
                    } else {
                        $newOrder[] = $cid;
                        $newOrder[] = $sourceId;
                    }
                    $inserted = true;
                } else {
                    $newOrder[] = $cid;
                }
            }

            if (! $inserted) {
                $newOrder[] = $sourceId;
            }

            $orderedIds = $newOrder;
        } else {
            $orderedIds[] = $sourceId;
        }

        foreach ($orderedIds as $idx => $id) {
            $this->scopedUpdateByIds($table, $rowKey, [$id], [$orderCol => $idx + 1]);
        }
    }

    /**
     * @param  DataSource<mixed>  $dataSource
     * @param  AbstractTable<mixed>  $table
     */
    private function handleCustomDataSourceReparent(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        TreeGridView $treeView,
        DataSource $dataSource,
        TableQueryContext $context,
        Request $request,
        string|int $sourceId,
        string|int|null $targetParentId,
        string|int|null $siblingId,
        string $rowKeyEncoded,
        ?string $targetParentEncoded,
        string $position,
    ): Response {
        $sourceRow = $dataSource->findRow((string) $sourceId, $context);

        if ($sourceRow === null) {
            return $this->notFoundResponse();
        }

        $targetRow = $targetParentId !== null ? $dataSource->findRow((string) $targetParentId, $context) : null;

        if ($targetParentId !== null && $targetRow === null) {
            return $this->notFoundResponse();
        }

        $siblingRow = $siblingId !== null ? $dataSource->findRow((string) $siblingId, $context) : null;

        if ($siblingId !== null && $siblingRow === null) {
            return $this->notFoundResponse();
        }

        if (! PolicyResolver::authorizeTreeReparent($treeView, $table, $config, $request, $sourceRow, $targetRow)) {
            return $this->unauthorizedResponse($request, 'reorganize tree items');
        }

        if ($targetParentId !== null && (string) $targetParentId === (string) $sourceId) {
            return $this->errorJson(trans('tabula::tabula.errors.tree_cycle_detected'), 'tree_cycle_detected', 422);
        }

        if ($targetRow === null && ! $treeView->allowsRootDrop()) {
            return $this->errorJson(trans('tabula::tabula.errors.tree_invalid_target'), 'tree_invalid_target', 422);
        }

        if ($targetRow !== null && ! $treeView->evaluatesAcceptChildren($targetRow, $request)) {
            return $this->errorJson(trans('tabula::tabula.errors.tree_invalid_target'), 'tree_invalid_target', 422);
        }

        if ($siblingRow !== null) {
            $sibParentId = TreeAssembler::extractParentId($siblingRow, $treeView);

            if ((string) ($sibParentId ?? '') !== (string) ($targetParentId ?? '') || (string) $siblingId === (string) $sourceId) {
                return $this->errorJson(trans('tabula::tabula.errors.tree_invalid_target'), 'tree_invalid_target', 422);
            }
        }

        if ($dataSource instanceof CollectionDataSource) {
            $tabRows = $dataSource->resolveTreeCollections($context)['tabScoped'];
            $assembler = new TreeAssembler($this->compiler, $this->rollupResolver);
            $byId = [];
            $rowKey = $dataSource->getKeyColumn() !== '' ? $dataSource->getKeyColumn() : $config->getRowKey();

            foreach ($tabRows as $item) {
                $byId[(string) TreeAssembler::extractNodeId($item, $rowKey)] = $item;
            }

            $parentMap = $assembler->resolveEffectiveParentIds($tabRows, $byId, $treeView, $rowKey);
            $effectiveMaxDepth = $treeView->getEffectiveMaxDepth();
            $targetDepth = -1;

            if ($targetParentId !== null) {
                $cur = (string) $targetParentId;
                $visited = [$cur => true];
                $hops = 0;

                while (isset($parentMap[$cur]) && $parentMap[$cur] !== null && $hops <= $effectiveMaxDepth + 5) {
                    $pStr = (string) $parentMap[$cur];

                    if ($pStr === (string) $sourceId) {
                        return $this->errorJson(trans('tabula::tabula.errors.tree_cycle_detected'), 'tree_cycle_detected', 422);
                    }

                    if (isset($visited[$pStr])) {
                        break;
                    }

                    $visited[$pStr] = true;
                    $cur = $pStr;
                    $hops++;
                }

                $targetDepth = $hops;
            }

            // Compute source subtree height in collection
            $childrenById = [];

            foreach ($parentMap as $cid => $pid) {
                if ($pid !== null) {
                    $childrenById[(string) $pid][] = $cid;
                }
            }

            $maxH = 0;
            $queue = [[(string) $sourceId, 0]];
            $seen = [(string) $sourceId => true];
            $idx = 0;

            while ($idx < count($queue)) {
                [$curId, $h] = $queue[$idx];
                $idx++;
                $maxH = max($maxH, $h);

                if ($h >= $effectiveMaxDepth + 1) {
                    continue;
                }

                foreach ($childrenById[$curId] ?? [] as $childId) {
                    if (! isset($seen[$childId])) {
                        $seen[$childId] = true;
                        $queue[] = [$childId, $h + 1];
                    }
                }
            }

            if (($targetDepth + 1) + $maxH > $effectiveMaxDepth) {
                return $this->errorJson(
                    trans('tabula::tabula.errors.tree_max_depth_exceeded', ['max' => $effectiveMaxDepth]),
                    'tree_max_depth_exceeded',
                    422,
                );
            }
        }

        if ($this->isPrecognition($request)) {
            return $this->precognitionSuccessResponse();
        }

        $result = $treeView->executeReparent(
            $sourceRow,
            $targetRow,
            ['placement' => $position, 'sibling' => $siblingRow],
            $request,
        );

        TableQueryEngine::markFreshWriteSession($request, $table, $config);

        $serializedUndo = null;
        $customUndo = $result->getUndo();

        if ($customUndo !== null) {
            $serializedUndo = $this->undoStore->issue(
                actorId: $this->actorResolver->resolve($request),
                tableName: $table->name(),
                actionKey: 'tree:reparent',
                columnKey: null,
                handler: $customUndo['handler'],
                payload: $customUndo['payload'],
                label: $customUndo['label'],
                ttlSeconds: $customUndo['ttl_seconds'],
            );
        }

        $this->dispatchEvent(new TableRowReparented(
            tableClass: $table::class,
            tableName: $table->name(),
            rowKey: $rowKeyEncoded,
            oldParentKey: null,
            targetParentKey: $targetParentEncoded,
            position: $position,
            user: $request->user(),
            ip: $request->ip(),
        ));

        $updatedRow = $result->getRow() !== null
            ? $this->serializer->serializeRow($table, $config, $result->getRow(), $request, $context)
            : null;

        return response()->json([
            'ok' => true,
            'status' => $result->getStatus(),
            'message' => $result->getMessage(),
            'refresh' => $result->getRefresh(),
            'row' => $updatedRow,
            'affected_rows' => [],
            'undo' => $serializedUndo,
            'meta' => $result->getMeta(),
        ]);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return EloquentBuilder<Model>
     */
    private function buildBaseScopedQuery(AbstractTable $table, TableConfig $config, TableQueryContext $context): EloquentBuilder
    {
        $query = $table->query();
        $table->beforeQuery($query, $context);

        return $query;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function buildSetContext(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        Request $request,
    ): TableQueryContext {
        $visibleColumns = array_values(array_filter(
            $builder->columns(),
            static fn (Column $col): bool => $col->isVisible($request),
        ));

        return new TableQueryContext(
            table: $table,
            config: $config,
            state: new TableQueryState(
                now: CarbonImmutable::now('UTC')->toIso8601ZuluString(),
                timezone: $config->resolveTimezone($request),
                mode: 'tree',
            ),
            request: $request,
            visibleColumns: $visibleColumns,
            visibleFilters: [],
            endpoint: 'set',
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function loadScopedModel(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        mixed $decodedId,
        Request $request,
    ): ?Model {
        $map = $this->loadScopedModelsById($table, $config, $builder, [$decodedId], $request);

        return $map[(string) $decodedId] ?? null;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<string|int>  $decodedIds
     * @return array<string, Model>
     */
    private function loadScopedModelsById(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        array $decodedIds,
        Request $request,
    ): array {
        if ($decodedIds === []) {
            return [];
        }

        $query = $table->query();
        $visibleColumns = [];

        foreach ($builder->columns() as $column) {
            if (! $column->isVisible($request)) {
                continue;
            }

            $visibleColumns[] = $column;

            if ($column->isRelationAggregate()) {
                $column->applyAggregate($query);
            }
        }

        ExportValueExtractor::applyColumnEagerLoads($query, $visibleColumns, autoLoadDotRelations: true);

        $rowKey = $config->getRowKey();

        if ($query->getQuery()->columns !== null) {
            $treeView = self::resolveAuthorizedTreeView($builder, $request);

            if ($treeView !== null) {
                $model = $query->getModel();
                $extraCols = [$rowKey];

                if ($treeView->getOrderColumn() !== null) {
                    $extraCols[] = $treeView->getOrderColumn();
                }

                if ($treeView->getStorage() === TreeStorage::NestedSet) {
                    $extraCols[] = $treeView->getLeftColumn();
                    $extraCols[] = $treeView->getRightColumn();
                } elseif ($treeView->getStorage() === TreeStorage::MaterializedPath) {
                    $extraCols[] = $treeView->getPathColumn();
                } else {
                    $extraCols[] = $treeView->getParentColumn();
                }

                $query->addSelect(array_map(
                    static fn (string $c): string => $model->qualifyColumn($c),
                    array_values(array_unique($extraCols)),
                ));
            }
        }

        $qualifiedKey = $query->getModel()->qualifyColumn($rowKey);
        $models = $query->whereIn($qualifiedKey, array_values(array_unique($decodedIds, SORT_REGULAR)))->get();
        $map = [];

        foreach ($models as $model) {
            $map[(string) $model->getAttribute($rowKey)] = $model;
        }

        return $map;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function checkLocks(
        AbstractTable $table,
        TableConfig $config,
        mixed $sourceId,
        Model $sourceModel,
        mixed $targetParentId,
        ?Model $targetParentModel,
        Request $request,
    ): ?JsonResponse {
        if (! $config->usesLockOnEdit() || ! $config->shouldBlockOtherEditors() || $request->user() === null) {
            return null;
        }

        $manager = $this->resolveRowLockManager();
        $holder = $manager->otherHolder($table->name(), $sourceId, $request);

        if ($holder !== null) {
            return response()->json([
                'message' => trans('tabula::tabula.errors.row_locked', ['name' => $holder['name']]),
                'code' => 'row_locked',
                'locked_by' => $holder,
                'row' => $this->serializer->serializeRow($table, $config, $sourceModel, $request),
            ], 409);
        }

        if ($targetParentId !== null && $targetParentModel instanceof Model) {
            $targetHolder = $manager->otherHolder($table->name(), $targetParentId, $request);

            if ($targetHolder !== null) {
                return response()->json([
                    'message' => trans('tabula::tabula.errors.row_locked', ['name' => $targetHolder['name']]),
                    'code' => 'row_locked',
                    'locked_by' => $targetHolder,
                    'row' => $this->serializer->serializeRow($table, $config, $targetParentModel, $request),
                ], 409);
            }
        }

        return null;
    }

    private function resolveRowLockManager(): RowLockManager
    {
        if ($this->rowLocks !== null) {
            return $this->rowLocks;
        }

        $container = Container::getInstance();

        return $container->bound(RowLockManager::class)
            ? $container->make(RowLockManager::class)
            : new RowLockManager($this->actorResolver);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<string|int>  $ids
     * @param  array<string, mixed>  $values
     */
    private function scopedUpdateByIds(AbstractTable $table, string $rowKey, array $ids, array $values): void
    {
        if ($ids === [] || $values === []) {
            return;
        }

        foreach (array_chunk($ids, 400) as $chunk) {
            $query = $table->query();
            $query->whereIn($query->getModel()->qualifyColumn($rowKey), $chunk)->update($values);
        }
    }

    private function modelHasColumn(Model $model, string $column): bool
    {
        if (array_key_exists($column, $model->getAttributes())) {
            return true;
        }

        try {
            return $model->getConnection()->getSchemaBuilder()->hasColumn($model->getTable(), $column);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Resolve the deterministic sorted list of primary keys to lock inside a reparent/undo transaction.
     *
     * - NestedSet: all scoped rows ordered by $rowKey (since _lft/_rgt intervals shift across the scoped tree).
     * - MaterializedPath: source subtree + source upward ancestor chain + targetParent + target upward ancestor chain + sibling.
     * - AdjacencyList: source + source upward ancestor chain + targetParent + target upward ancestor chain + sibling.
     *
     * @param  EloquentBuilder<Model>  $baseScoped
     * @return list<string|int>
     */
    public function resolveLockTargetIds(
        EloquentBuilder $baseScoped,
        TreeGridView $treeView,
        string $rowKey,
        string|int $sourceId,
        string|int|null $targetParentId,
        string|int|null $siblingId = null,
    ): array {
        $storage = $treeView->getStorage();
        $hopCap = max($treeView->getEffectiveMaxDepth() + 2, ContainerConfig::int('tabula.tree.max_depth_limit', 20, 1) + 5);

        if ($storage === TreeStorage::NestedSet) {
            $scoped = $this->compiler->compileScopedNodesSubquery($baseScoped, [$rowKey]);
            $wId = $baseScoped->getConnection()->getQueryGrammar()->wrap($rowKey);
            $rows = $baseScoped->getConnection()->select(
                "SELECT s.{$wId} AS id FROM ({$scoped['sql']}) AS s ORDER BY s.{$wId} ASC",
                $scoped['bindings'],
            );

            $allIds = [];

            foreach ($rows as $row) {
                if (is_int($row->id) || is_string($row->id)) {
                    $allIds[] = $row->id;
                }
            }

            return $this->sortUniqueLockIds($allIds);
        }

        $lockIds = [$sourceId];

        if ($storage === TreeStorage::MaterializedPath) {
            foreach ($this->compiler->resolveMaterializedPathSubtreeIds($baseScoped, $treeView, $sourceId, $rowKey) as $subId) {
                $lockIds[] = $subId;
            }
        }

        $sourceAncestors = $this->compiler->resolveNodeDepthAndAncestors($baseScoped, $treeView, $sourceId, $rowKey, $hopCap);

        if ($sourceAncestors !== null) {
            foreach ($sourceAncestors['ancestor_ids'] as $ancId) {
                $lockIds[] = $ancId;
            }
        }

        if ($targetParentId !== null) {
            $lockIds[] = $targetParentId;
            $targetAncestors = $this->compiler->resolveNodeDepthAndAncestors($baseScoped, $treeView, $targetParentId, $rowKey, $hopCap);

            if ($targetAncestors !== null) {
                foreach ($targetAncestors['ancestor_ids'] as $ancId) {
                    $lockIds[] = $ancId;
                }
            }
        }

        if ($siblingId !== null) {
            $lockIds[] = $siblingId;
        }

        return $this->sortUniqueLockIds($lockIds);
    }

    /**
     * Acquire deterministic primary-key-ordered FOR UPDATE locks on mysql/mariadb/pgsql before validation/reads.
     *
     * @param  EloquentBuilder<Model>  $baseScoped
     */
    private function acquireReparentLocks(
        AbstractTable $table,
        EloquentBuilder $baseScoped,
        TreeGridView $treeView,
        string $rowKey,
        string $driver,
        string|int $sourceId,
        string|int|null $targetParentId,
        string|int|null $siblingId,
    ): void {
        if (! in_array($driver, ['mysql', 'mariadb', 'pgsql'], true)) {
            return;
        }

        if ($treeView->getStorage() === TreeStorage::NestedSet) {
            $lockQuery = (clone $baseScoped)->setEagerLoads([]);
            $qualKey = $lockQuery->getModel()->qualifyColumn($rowKey);
            $rawBase = $lockQuery->toBase();

            if (empty($rawBase->groups) && empty($rawBase->havings) && ! $rawBase->distinct && empty($rawBase->unions)) {
                $lockQuery->reorder($qualKey, 'asc')
                    ->lockForUpdate()
                    ->get([$qualKey]);

                return;
            }
        }

        $lockIds = $this->resolveLockTargetIds(
            baseScoped: $baseScoped,
            treeView: $treeView,
            rowKey: $rowKey,
            sourceId: $sourceId,
            targetParentId: $targetParentId,
            siblingId: $siblingId,
        );

        $this->lockIdsInOrder($table, $baseScoped, $rowKey, $lockIds);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  EloquentBuilder<Model>  $baseScoped
     * @param  list<string|int>  $lockIds
     */
    private function lockIdsInOrder(AbstractTable $table, EloquentBuilder $baseScoped, string $rowKey, array $lockIds): void
    {
        if ($lockIds === []) {
            return;
        }

        $rawBase = (clone $baseScoped)->toBase();
        $canLockScoped = empty($rawBase->groups) && empty($rawBase->havings) && ! $rawBase->distinct && empty($rawBase->unions);

        foreach (array_chunk($lockIds, 500) as $chunk) {
            $lockQuery = $canLockScoped ? (clone $baseScoped)->setEagerLoads([]) : $table->query();
            $qualKey = $lockQuery->getModel()->qualifyColumn($rowKey);
            $lockQuery->whereIn($qualKey, $chunk)
                ->reorder($qualKey, 'asc')
                ->lockForUpdate()
                ->get([$qualKey]);
        }
    }

    /**
     * @param  list<string|int>  $ids
     * @return list<string|int>
     */
    private function sortUniqueLockIds(array $ids): array
    {
        $unique = [];

        foreach ($ids as $id) {
            $unique[(string) $id] = $id;
        }

        $list = array_values($unique);

        usort($list, static function (string|int $a, string|int $b): int {
            if (is_int($a) && is_int($b)) {
                return $a <=> $b;
            }

            return strcmp((string) $a, (string) $b);
        });

        return $list;
    }

    private function errorJson(string $message, string $code, int $status): JsonResponse
    {
        return response()->json([
            'message' => $message,
            'code' => $code,
        ], $status);
    }
}
