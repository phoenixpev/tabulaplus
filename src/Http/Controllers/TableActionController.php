<?php

declare(strict_types=1);

namespace Tabula\Http\Controllers;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tabula\AbstractTable;
use Tabula\Actions\Action;
use Tabula\Actions\ActionExecutor;
use Tabula\Actions\ActionGroup;
use Tabula\Components\ExpandableRow;
use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\Exceptions\InvalidScopeTokenException;
use Tabula\Jobs\RunBulkActionJob;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\ActorResolver;
use Tabula\Security\IdempotencyStore;
use Tabula\Security\PolicyResolver;
use Tabula\TableBuilder;

/**
 * Handles POST {uri}/action, GET {uri}/action/{action}/modal, and GET {uri}/action/{batchId}.
 */
final class TableActionController
{
    public function __construct(
        private readonly TableRouteRegistry $registry,
        private readonly IdempotencyStore $idempotency,
        private readonly ActionExecutor $executor,
        private readonly ActorResolver $actorResolver,
    ) {}

    public function store(Request $request): Response
    {
        $mismatch = $this->registry->contractMismatchResponse($request);

        if ($mismatch !== null) {
            return $mismatch;
        }

        [, $table] = $this->registry->resolveAuthorizedTable($request);

        return $this->handleStoreForTable($table, $request);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleStoreForTable(AbstractTable $table, Request $request): Response
    {
        $config = $table->resolveConfig();
        $builder = TableBuilder::resolve($table, $config, $request);

        foreach ($builder->columns() as $column) {
            $column->assertValidEditableConfiguration();
        }

        return $this->idempotency->execute($request, $table->name(), 'action', function () use ($table, $config, $request): Response {
            return $this->executor->executeRequest($table, $config, $request);
        });
    }

    public function modalProps(Request $request): JsonResponse
    {
        $mismatch = $this->registry->contractMismatchResponse($request);

        if ($mismatch !== null) {
            return $mismatch;
        }

        [, $table] = $this->registry->resolveAuthorizedTable($request);

        return $this->handleModalPropsForTable($table, $request);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleModalPropsForTable(AbstractTable $table, Request $request): JsonResponse
    {
        $action = (string) $request->route('action', '');
        $config = $table->resolveConfig();
        $builder = TableBuilder::resolve($table, $config, $request);

        foreach ($builder->columns() as $column) {
            $column->assertValidEditableConfiguration();
        }

        $rowKey = $request->query('row_key');

        if ($request->query->has('row_key') && $rowKey !== null && ! is_string($rowKey)) {
            return response()->json([
                'message' => trans('tabula::tabula.errors.validation_failed'),
            ], 422);
        }

        $model = null;

        if (! is_string($rowKey) || $rowKey === '') {
            $actionObj = $this->findActionInItems($builder->headerActions(), $action, $request);
        } else {
            $actionObj = $this->findActionInItems($builder->rowActions(), $action, $request);

            try {
                $decodedId = $this->executor->decodeRowKey($table, $config, $request, $rowKey);
            } catch (InvalidRowKeyException) {
                return response()->json([
                    'message' => trans('tabula::tabula.errors.unauthorized'),
                ], 403);
            }

            $query = $table->query();

            if ($actionObj !== null && $actionObj->includesTrashed() && $query->hasMacro('withTrashed')) {
                $query->withTrashed();
            }

            $qualifiedKey = $query->getModel()->qualifyColumn($config->getRowKey());
            $model = $query->where($qualifiedKey, $decodedId)->first();

            if (! $model instanceof Model && $actionObj === null && $query->hasMacro('withTrashed')) {
                $trashedQuery = $table->query();
                $trashedQuery->withTrashed();
                $model = $trashedQuery->where($qualifiedKey, $decodedId)->first();
            }

            if (! $model instanceof Model) {
                return response()->json([
                    'message' => trans('tabula::tabula.errors.not_found'),
                ], 404);
            }

            if ($actionObj === null) {
                $rowComponent = $table->rowComponent();

                if ($rowComponent instanceof ExpandableRow && PolicyResolver::authorizeExpandableRow($rowComponent, $table, $config, $request, $model)) {
                    $detailAction = $this->findActionInItems(
                        $rowComponent->buildDetail($model, $request)->getActionItems(),
                        $action,
                        $request,
                    );

                    if ($detailAction !== null && (! (method_exists($model, 'trashed') && $model->trashed()) || $detailAction->includesTrashed())) {
                        $actionObj = $detailAction;
                    }
                }
            }
        }

        if ($actionObj === null) {
            return response()->json([
                'message' => trans('tabula::tabula.errors.not_found'),
            ], 404);
        }

        if (! PolicyResolver::authorizeAction($actionObj, $table, $config, $request, $model)) {
            throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
        }

        try {
            $props = $actionObj->resolveModalPropsForTable($table, $request, $model);
        } catch (InvalidScopeTokenException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 403);
        }

        return response()->json($props);
    }

    public function status(Request $request): JsonResponse
    {
        $mismatch = $this->registry->contractMismatchResponse($request);

        if ($mismatch !== null) {
            return $mismatch;
        }

        [, $table] = $this->registry->resolveAuthorizedTable($request);

        return $this->handleStatusForTable($table, $request);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleStatusForTable(AbstractTable $table, Request $request): JsonResponse
    {
        $batchId = (string) $request->route('batchId', '');
        $record = RunBulkActionJob::readBatchState($batchId);

        if ($record === null || ($record['table_name'] ?? null) !== $table->name()) {
            return response()->json([
                'message' => trans('tabula::tabula.errors.not_found'),
            ], 404);
        }

        $actorId = $this->actorResolver->resolve($request);

        if (($record['owner_id'] ?? null) !== $actorId) {
            return response()->json([
                'message' => trans('tabula::tabula.errors.unauthorized'),
            ], 403);
        }

        return response()->json([
            'batch_id' => $record['batch_id'],
            'status' => $record['status'],
            'processed_rows' => $record['processed_rows'],
            'total_rows' => $record['total_rows'],
            'message' => $record['message'],
            'error' => $record['error'],
            'result' => $record['result'],
        ]);
    }

    /**
     * @param  list<Action<mixed>|ActionGroup>  $items
     */
    private function findActionInItems(array $items, string $actionKey, Request $request): ?Action
    {
        foreach ($items as $item) {
            if ($item instanceof ActionGroup) {
                if (! $item->isAuthorized($request)) {
                    continue;
                }

                foreach ($item->getActions() as $child) {
                    if ($child->getKey() === $actionKey) {
                        return $child;
                    }
                }

                continue;
            }

            if ($item instanceof Action && $item->getKey() === $actionKey) {
                return $item;
            }
        }

        return null;
    }
}
