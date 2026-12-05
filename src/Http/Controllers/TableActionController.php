<?php

declare(strict_types=1);

namespace Tabula\Http\Controllers;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tabula\Actions\ActionExecutor;
use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\Jobs\RunBulkActionJob;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\ActorResolver;
use Tabula\Security\IdempotencyStore;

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
        $config = $table->resolveConfig();

        foreach ($table->columns() as $column) {
            $column->assertValidEditableConfiguration();
        }

        return $this->idempotency->execute($request, $table->name(), 'action', function () use ($table, $config, $request): Response {
            return $this->executor->executeRequest($table, $config, $request);
        });
    }

    public function modalProps(Request $request): JsonResponse
    {
        $action = (string) $request->route('action', '');
        $mismatch = $this->registry->contractMismatchResponse($request);

        if ($mismatch !== null) {
            return $mismatch;
        }

        [, $table] = $this->registry->resolveAuthorizedTable($request);
        $config = $table->resolveConfig();

        foreach ($table->columns() as $column) {
            $column->assertValidEditableConfiguration();
        }

        $actionObj = $this->executor->findAction($table, $action, null, $request);

        if ($actionObj === null) {
            return response()->json([
                'message' => trans('tabula::tabula.errors.not_found'),
            ], 404);
        }

        $rowKey = $request->query('row_key');
        $model = null;

        if (is_string($rowKey) && $rowKey !== '') {
            try {
                $decodedId = $this->executor->decodeRowKey($table, $config, $request, $rowKey);
            } catch (InvalidRowKeyException) {
                return response()->json([
                    'message' => trans('tabula::tabula.errors.unauthorized'),
                ], 403);
            }

            $query = $table->query();

            if ($actionObj->includesTrashed() && $query->hasMacro('withTrashed')) {
                $query->withTrashed();
            }

            $qualifiedKey = $query->getModel()->qualifyColumn($config->getRowKey());
            $model = $query->where($qualifiedKey, $decodedId)->first();

            if (! $model instanceof Model) {
                return response()->json([
                    'message' => trans('tabula::tabula.errors.not_found'),
                ], 404);
            }
        }

        if (! $actionObj->isAuthorized($request, $model)) {
            throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
        }

        return response()->json($actionObj->resolveModalProps($request, $model));
    }

    public function status(Request $request): JsonResponse
    {
        $batchId = (string) $request->route('batchId', '');
        $mismatch = $this->registry->contractMismatchResponse($request);

        if ($mismatch !== null) {
            return $mismatch;
        }

        [, $table] = $this->registry->resolveAuthorizedTable($request);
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
}
