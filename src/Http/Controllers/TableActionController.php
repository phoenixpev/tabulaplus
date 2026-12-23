<?php

declare(strict_types=1);

namespace Tabula\Http\Controllers;

use Illuminate\Container\Container;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tabula\AbstractTable;
use Tabula\Actions\Action;
use Tabula\Actions\ActionExecutor;
use Tabula\Actions\ActionGroup;
use Tabula\Actions\DryRun\ActionDryRunExecutor;
use Tabula\Actions\Merge\MergeRecordsExecutor;
use Tabula\Actions\MergeRecordsAction;
use Tabula\Components\ExpandableRow;
use Tabula\DataSources\EloquentDataSource;
use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\Exceptions\InvalidScopeTokenException;
use Tabula\Http\Concerns\InteractsWithTableRequests;
use Tabula\Jobs\RunBulkActionJob;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\ActorResolver;
use Tabula\Security\IdempotencyStore;
use Tabula\Security\PolicyResolver;
use Tabula\Security\UnauthorizedMessageResolver;
use Tabula\TableBuilder;

/**
 * Handles POST {uri}/action, POST {uri}/action/preview, GET {uri}/action/{action}/modal, and GET {uri}/action/{batchId}.
 */
final class TableActionController
{
    use InteractsWithTableRequests;

    public function __construct(
        private readonly TableRouteRegistry $registry,
        private readonly IdempotencyStore $idempotency,
        private readonly ActionExecutor $executor,
        private readonly ActorResolver $actorResolver,
        private readonly ?ActionDryRunExecutor $dryRunExecutor = null,
    ) {}

    public function preview(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): Response => $this->handlePreviewForTable($table, $request),
        );
    }

    /**
     * Execute a strictly read-only, idempotency-bypassing dry-run impact preview for a bulk action.
     *
     * @param  AbstractTable<mixed>  $table
     */
    public function handlePreviewForTable(AbstractTable $table, Request $request): Response
    {
        $config = $table->resolveConfig();
        TableBuilder::resolve($table, $config, $request);

        $scope = $request->input('scope');
        $actionKey = $request->input('action');

        if (($scope === null || $scope === 'bulk') && is_string($actionKey) && $actionKey !== '') {
            $action = ActionExecutor::resolveAction($table, $actionKey, 'bulk', $request);

            if ($action instanceof MergeRecordsAction) {
                $mergeExecutor = Container::getInstance()->make(MergeRecordsExecutor::class);

                return $mergeExecutor->preview($table, $config, $action, $request);
            }
        }

        $dryRunExecutor = $this->dryRunExecutor ?? Container::getInstance()->make(ActionDryRunExecutor::class);

        return $dryRunExecutor->preview($table, $config, $request);
    }

    public function store(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): Response => $this->handleStoreForTable($table, $request),
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleStoreForTable(AbstractTable $table, Request $request): Response
    {
        $config = $table->resolveConfig();
        TableBuilder::resolve($table, $config, $request);

        return $this->idempotency->execute($request, $table->name(), 'action', function () use ($table, $config, $request): Response {
            return $this->executor->executeRequest($table, $config, $request);
        });
    }

    public function modalProps(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleModalPropsForTable($table, $request),
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleModalPropsForTable(AbstractTable $table, Request $request): JsonResponse
    {
        $action = (string) $request->route('action', '');
        $config = $table->resolveConfig();
        $builder = TableBuilder::resolve($table, $config, $request);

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
                return $this->unauthorizedResponse($request, 'access this row');
            }

            $dataSource = $table->dataSource();

            if ($dataSource !== null && ! $dataSource instanceof EloquentDataSource) {
                $model = $this->findAuthorizedTableRow($table, $config, $request, $decodedId, 'action.modal');

                if ($model === null) {
                    return $this->notFoundResponse();
                }
            } else {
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
                    return $this->notFoundResponse();
                }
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
            return $this->notFoundResponse();
        }

        if (! PolicyResolver::authorizeAction($actionObj, $table, $config, $request, $model)) {
            throw UnauthorizedMessageResolver::exception($request, 'execute this action');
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

    public function status(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleStatusForTable($table, $request),
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleStatusForTable(AbstractTable $table, Request $request): JsonResponse
    {
        $batchId = (string) $request->route('batchId', '');
        $record = RunBulkActionJob::readBatchState($batchId);

        if ($record === null || ($record['table_name'] ?? null) !== $table->name()) {
            return $this->notFoundResponse();
        }

        $actorId = $this->actorResolver->resolve($request);

        if (($record['owner_id'] ?? null) !== $actorId) {
            return $this->unauthorizedResponse($request, 'execute this action');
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
