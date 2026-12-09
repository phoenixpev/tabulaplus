<?php

declare(strict_types=1);

namespace Tabula\Actions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Tabula\AbstractTable;
use Tabula\Ai\AiActionResolver;
use Tabula\Ai\AiActionTokenCodec;
use Tabula\Ai\AiConfig;
use Tabula\Components\ComponentInteractionResult;
use Tabula\Components\ExpandableRow;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Enums\ActionType;
use Tabula\Enums\ExecutionMode;
use Tabula\Events\TableActionExecuted;
use Tabula\Exceptions\AiProposalException;
use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\Exceptions\InvalidUndoTokenException;
use Tabula\Filters\Filter;
use Tabula\Http\Concerns\InteractsWithTableRequests;
use Tabula\Jobs\RunBulkActionJob;
use Tabula\Query\TableExecutionContext;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Query\TableRequestValidator;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\ActorResolver;
use Tabula\Security\PolicyResolver;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\Security\RowLockManager;
use Tabula\TableBuilder;
use Tabula\TableConfig;

/**
 * Orchestrates validation, authorization, cohort/TOCTOU enforcement, sync/queued execution, downloads, and undo for actions.
 */
final class ActionExecutor
{
    use InteractsWithTableRequests {
        decodeRowKey as public;
    }

    public function __construct(
        private readonly RowKeyEncoderManager $rowKeyEncoders,
        private readonly TableRequestValidator $validator,
        private readonly TableQueryEngine $engine,
        private readonly TablePayloadSerializer $serializer,
        private readonly TableRouteRegistry $routeRegistry,
        private readonly UndoTokenStore $undoStore,
        private readonly ActorResolver $actorResolver,
        private readonly ?AiActionTokenCodec $aiActionTokenCodec = null,
        private readonly ?AiActionResolver $aiActionResolver = null,
        private readonly ?RowLockManager $rowLockManager = null,
        private readonly ?PreferenceManager $preferenceManager = null,
    ) {}

    public function executeRequest(AbstractTable $table, TableConfig $config, Request $request): Response
    {
        $scope = $request->input('scope');

        if (! is_string($scope) || $scope === '') {
            throw ValidationException::withMessages([
                'scope' => ['Please choose a valid action scope.'],
            ]);
        }

        return match ($scope) {
            'table' => $this->executeTableAction($table, $config, $request),
            'row', 'detail' => $this->executeRowAction($table, $config, $request, $scope),
            'bulk' => $this->executeBulkAction($table, $config, $request),
            'undo' => $this->executeUndo($table, $config, $request),
            default => throw ValidationException::withMessages([
                'scope' => ['Please choose a valid action scope.'],
            ]),
        };
    }

    public function findAction(AbstractTable $table, string $actionKey, ?string $scope = null, ?Request $request = null): ?Action
    {
        $config = $table->resolveConfig();
        $builder = TableBuilder::resolve($table, $config, $request ?? Request::create('/'));

        $groups = match ($scope) {
            'table' => [$builder->headerActions()],
            'row', 'detail' => [$builder->rowActions()],
            'bulk' => [$builder->bulkActions()],
            default => [$builder->headerActions(), $builder->rowActions(), $builder->bulkActions()],
        };

        foreach ($groups as $items) {
            foreach ($items as $item) {
                if ($item instanceof ActionGroup) {
                    if ($request !== null && ! $item->isAuthorized($request)) {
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
        }

        if ($scope === 'table' || $scope === null) {
            $emptyAction = $table->emptyState()?->getAction();

            if ($emptyAction instanceof Action && $emptyAction->getKey() === $actionKey) {
                return $emptyAction;
            }
        }

        return null;
    }

    private function executeTableAction(AbstractTable $table, TableConfig $config, Request $request): Response
    {
        $actionKey = $request->input('action');

        if (! is_string($actionKey) || $actionKey === '') {
            throw ValidationException::withMessages([
                'action' => ['Please choose a valid action.'],
            ]);
        }

        $action = $this->findAction($table, $actionKey, 'table', $request);

        if ($action === null) {
            return $this->notFoundResponse();
        }

        if (! PolicyResolver::authorizeAction($action, $table, $config, $request)) {
            throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
        }

        $rawInput = $this->extractInputArray($request);
        $validatedInput = $action->validateInput($rawInput, $request, $this->precognitionValidateOnly($request));

        if ($this->isPrecognition($request)) {
            return $this->precognitionSuccessResponse();
        }

        $context = new ActionContext($table, $config, $request, $this->rowKeyEncoders);
        $outcome = $this->runTransactional(
            $action->isTransactional(),
            static fn (): mixed => $action->execute(null, $validatedInput, $request, $context),
            $this->resolveTransactionConnectionName($table),
        );

        TableQueryEngine::markFreshWriteSession($request, $table, $config);

        if ($outcome instanceof Response) {
            $this->dispatchActionExecuted($table, $action->getKey(), 'table', 0, [], [], $request);

            return $outcome;
        }

        $result = $outcome instanceof ActionResult ? $outcome : ActionResult::success();
        $this->dispatchActionExecuted($table, $action->getKey(), 'table', 1, [], [], $request);

        return $this->serializeActionResult($table, $config, $action, $result, $request);
    }

    private function executeRowAction(AbstractTable $table, TableConfig $config, Request $request, string $scope): Response
    {
        if ($request->exists('ai_action_token') && $request->input('ai_action_token') !== null) {
            return $this->executeAiConfirmedRowAction($table, $config, $request, $scope);
        }

        $actionKey = $request->input('action');

        if (! is_string($actionKey) || $actionKey === '') {
            throw ValidationException::withMessages([
                'action' => ['Please choose a valid action.'],
            ]);
        }

        $rowKey = $request->input('row_key');

        if (! is_string($rowKey) || $rowKey === '') {
            throw ValidationException::withMessages([
                'row_key' => ['Row key is required.'],
            ]);
        }

        try {
            $decodedId = $this->decodeRowKey($table, $config, $request, $rowKey);
        } catch (InvalidRowKeyException) {
            return $this->unauthorizedResponse();
        }

        $action = $this->findAction($table, $actionKey, $scope, $request);

        if ($action === null && $scope !== 'detail') {
            return $this->notFoundResponse();
        }

        $query = $table->query();

        if ($action !== null && $action->includesTrashed() && $query->hasMacro('withTrashed')) {
            $query->withTrashed();
        }

        $qualifiedKey = $query->getModel()->qualifyColumn($config->getRowKey());
        $model = $query->where($qualifiedKey, $decodedId)->first();

        if (! $model instanceof Model && $action === null && $scope === 'detail' && $query->hasMacro('withTrashed')) {
            $trashedQuery = $table->query();
            $trashedQuery->withTrashed();
            $model = $trashedQuery->where($qualifiedKey, $decodedId)->first();
        }

        if (! $model instanceof Model) {
            return $this->notFoundResponse();
        }

        if ($scope === 'detail') {
            $rowComponent = $table->rowComponent();

            if (! $rowComponent instanceof ExpandableRow) {
                return $this->notFoundResponse();
            }

            if (! PolicyResolver::authorizeExpandableRow($rowComponent, $table, $config, $request, $model)) {
                throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
            }

            if ($action === null) {
                $detail = $rowComponent->buildDetail($model, $request);
                $action = $detail->findAction($actionKey);

                if ($action === null) {
                    return $this->notFoundResponse();
                }

                if ($this->isModelSoftDeleted($model) && ! $action->includesTrashed()) {
                    return $this->notFoundResponse();
                }
            }
        }

        if ($action === null) {
            return $this->notFoundResponse();
        }

        if (! PolicyResolver::authorizeAction($action, $table, $config, $request, $model)) {
            throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
        }

        $rawInput = $this->extractInputArray($request);
        $validatedInput = $action->validateInput($rawInput, $request, $this->precognitionValidateOnly($request));

        if ($this->isPrecognition($request)) {
            return $this->precognitionSuccessResponse();
        }

        $context = new ActionContext($table, $config, $request, $this->rowKeyEncoders);
        $outcome = $this->runTransactional(
            $action->isTransactional(),
            static fn (): mixed => $action->execute($model, $validatedInput, $request, $context),
            $query->getConnection()->getName(),
        );

        TableQueryEngine::markFreshWriteSession($request, $table, $config);

        if ($outcome instanceof Response) {
            $this->dispatchActionExecuted($table, $action->getKey(), $scope, 1, [$rowKey], [], $request);

            return $outcome;
        }

        $result = $outcome instanceof ActionResult ? $outcome : ActionResult::success();
        $this->dispatchActionExecuted($table, $action->getKey(), $scope, 1, [$rowKey], [], $request);

        return $this->serializeActionResult($table, $config, $action, $result, $request);
    }

    private function executeBulkAction(AbstractTable $table, TableConfig $config, Request $request): Response
    {
        if ($request->exists('ai_action_token') && $request->input('ai_action_token') !== null) {
            return $this->executeAiConfirmedBulkAction($table, $config, $request);
        }

        $actionKey = $request->input('action');

        if (! is_string($actionKey) || $actionKey === '') {
            throw ValidationException::withMessages([
                'action' => ['Please choose a valid action.'],
            ]);
        }

        $action = $this->findAction($table, $actionKey, 'bulk', $request);

        if ($action === null) {
            return $this->notFoundResponse();
        }

        if (! PolicyResolver::authorizeAction($action, $table, $config, $request)) {
            throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
        }

        $rawInput = $this->extractInputArray($request);
        $validatedInput = $action->validateInput($rawInput, $request, $this->precognitionValidateOnly($request));

        if ($this->isPrecognition($request)) {
            return $this->precognitionSuccessResponse();
        }

        $selectAllMatching = (bool) $request->boolean('select_all_matching', false);
        $selectionConfig = $config->getSelectionConfig();

        if ($selectAllMatching) {
            return $this->executeSelectAllMatchingBulk($table, $config, $selectionConfig, $action, $validatedInput, $request);
        }

        return $this->executeExplicitKeysBulk($table, $config, $selectionConfig, $action, $validatedInput, $request);
    }

    /**
     * @param  array<string, mixed>  $validatedInput
     */
    private function executeExplicitKeysBulk(
        AbstractTable $table,
        TableConfig $config,
        ?SelectionConfig $selectionConfig,
        Action $action,
        array $validatedInput,
        Request $request,
    ): Response {
        $rawKeys = $request->input('keys', []);

        if (! is_array($rawKeys) || $rawKeys === []) {
            throw ValidationException::withMessages([
                'keys' => ['At least one row must be selected.'],
            ]);
        }

        $tokens = [];

        foreach ($rawKeys as $index => $rawToken) {
            if (! is_string($rawToken) || $rawToken === '') {
                throw ValidationException::withMessages([
                    "keys.{$index}" => ['Each selected row key must be a non-empty string.'],
                ]);
            }

            $tokens[] = $rawToken;
        }

        $decodedIds = [];
        $tokenById = [];

        foreach ($tokens as $token) {
            try {
                $decodedId = $this->decodeRowKey($table, $config, $request, $token);
                $decodedIds[] = $decodedId;
                $tokenById[(string) $decodedId] ??= $token;
            } catch (InvalidRowKeyException) {
                return $this->unauthorizedResponse();
            }
        }

        $uniqueIds = array_values(array_unique($decodedIds));

        $query = $table->query();

        if ($action->includesTrashed() && $query->hasMacro('withTrashed')) {
            $query->withTrashed();
        }

        $rowKeyCol = $config->getRowKey();
        $qualifiedKey = $query->getModel()->qualifyColumn($rowKeyCol);

        /** @var EloquentCollection<int, Model> $models */
        $models = $query->whereIn($qualifiedKey, $uniqueIds)->get();

        if ($models->count() < count($uniqueIds)) {
            return $this->notFoundResponse();
        }

        $table->authorizeMany($models, $request);

        $context = new ActionContext($table, $config, $request, $this->rowKeyEncoders);
        $unselectableKeys = [];
        $ineligibleKeys = [];

        foreach ($models as $model) {
            $encoded = null;

            if ($selectionConfig !== null && ! $selectionConfig->isRowSelectable($model, $request)) {
                $encoded = $context->encodeRowKey($model);
                $unselectableKeys[] = $encoded;
            }

            if (! $action->isRowEligible($model, $request)) {
                $encoded ??= $context->encodeRowKey($model);
                $ineligibleKeys[] = $encoded;
            }

            if (! PolicyResolver::authorizeAction($action, $table, $config, $request, $model)) {
                throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
            }
        }

        if ($unselectableKeys !== []) {
            throw ValidationException::withMessages([
                'keys' => ['Selection contains rows that cannot be selected: '.implode(', ', $unselectableKeys)],
            ]);
        }

        if ($ineligibleKeys !== []) {
            throw ValidationException::withMessages([
                'keys' => ['Selection contains rows ineligible for this action: '.implode(', ', $ineligibleKeys)],
            ]);
        }

        $firstModel = $models->first();

        if ($firstModel instanceof Model) {
            if ($selectionConfig !== null && $selectionConfig->hasCohortConstraint()) {
                $expectedCohort = $selectionConfig->resolveCohort($firstModel);

                foreach ($models as $model) {
                    if ($selectionConfig->resolveCohort($model) !== $expectedCohort) {
                        throw ValidationException::withMessages([
                            'keys' => [$selectionConfig->getMatchReason() ?? 'Selected rows must belong to the same cohort.'],
                        ]);
                    }
                }
            }

            if ($action->hasCohortConstraint()) {
                $expectedActionCohort = $action->resolveCohort($firstModel);

                foreach ($models as $model) {
                    if ($action->resolveCohort($model) !== $expectedActionCohort) {
                        throw ValidationException::withMessages([
                            'keys' => [$action->getMatchReason() ?? 'Selected rows must satisfy this action\'s cohort constraint.'],
                        ]);
                    }
                }
            }
        }

        $totalRows = $models->count();

        if ($action instanceof CompareRowsAction && $totalRows < $action->getMinRows()) {
            throw ValidationException::withMessages([
                'keys' => ["Select at least {$action->getMinRows()} rows to compare."],
            ]);
        }

        if ($action instanceof CompareRowsAction && $totalRows > $action->getMaxRows()) {
            throw ValidationException::withMessages([
                'keys' => ["You can compare at most {$action->getMaxRows()} rows at once."],
            ]);
        }

        if ($totalRows > $action->getMaxRecords()) {
            throw ValidationException::withMessages([
                'keys' => ["Selected rows ({$totalRows}) exceed maximum allowed ({$action->getMaxRecords()})."],
            ]);
        }

        if ($this->shouldQueueBulk($action, $totalRows)) {
            $state = $this->validator->validateQueryStateArray($table, $config, [], $request);

            return $this->dispatchQueuedBulk(
                table: $table,
                config: $config,
                state: $state,
                action: $action,
                selectAllMatching: false,
                rawIds: $uniqueIds,
                excludedIds: [],
                cohort: null,
                validatedInput: $validatedInput,
                totalRows: $totalRows,
                request: $request,
            );
        }

        $changedFields = $action instanceof BulkEditAction
            ? $action->extractChangedAttributes($validatedInput)
            : [];

        $affectedKeys = [];

        foreach ($models as $model) {
            $rawId = data_get($model, $rowKeyCol);
            $affectedKeys[] = (is_int($rawId) || is_string($rawId)) && $rawId !== ''
                ? ($tokenById[(string) $rawId] ?? $context->encodeRowKey($model))
                : $context->encodeRowKey($model);
        }

        $connectionName = $query->getConnection()->getName();

        if ($action->getType() === ActionType::Download) {
            $outcome = $this->runTransactional(
                $action->isTransactional(),
                static fn (): mixed => $action->execute($models, $validatedInput, $request, $context),
                $connectionName,
            );

            if ($outcome instanceof Response) {
                $this->dispatchActionExecuted($table, $action->getKey(), 'bulk', $totalRows, $affectedKeys, $changedFields, $request);

                return $outcome;
            }
        }

        $outcome = $this->runTransactional(
            $action->isTransactional(),
            static fn (): mixed => $action->execute($models, $validatedInput, $request, $context),
            $connectionName,
        );
        $result = $outcome instanceof ActionResult ? $outcome : ActionResult::success();

        TableQueryEngine::markFreshWriteSession($request, $table, $config);

        $this->dispatchActionExecuted($table, $action->getKey(), 'bulk', $totalRows, $affectedKeys, $changedFields, $request);

        return $this->serializeActionResult($table, $config, $action, $result, $request);
    }

    /**
     * @param  array<string, mixed>  $validatedInput
     */
    private function executeSelectAllMatchingBulk(
        AbstractTable $table,
        TableConfig $config,
        ?SelectionConfig $selectionConfig,
        Action $action,
        array $validatedInput,
        Request $request,
    ): Response {
        $allowAllMatching = $config->allowsSelectAllMatching()
            && ($selectionConfig === null || $selectionConfig->getAllowSelectAllMatching() !== false);

        if (! $allowAllMatching) {
            throw ValidationException::withMessages([
                'select_all_matching' => ['Select-all-matching is disabled for this table.'],
            ]);
        }

        $queryInput = $request->input('query', []);

        if (! is_array($queryInput)) {
            $queryInput = [];
        }

        $state = $this->validator->validateQueryStateArray($table, $config, $queryInput, $request);

        $excludedRaw = $request->input('excluded_keys', []);
        $excludedIds = [];

        if ($excludedRaw !== null && ! is_array($excludedRaw)) {
            throw ValidationException::withMessages([
                'excluded_keys' => ['Excluded row keys must be an array.'],
            ]);
        }

        if (is_array($excludedRaw)) {
            foreach ($excludedRaw as $index => $token) {
                if (! is_string($token) || $token === '') {
                    throw ValidationException::withMessages([
                        "excluded_keys.{$index}" => ['Each excluded row key must be a non-empty string.'],
                    ]);
                }

                try {
                    $excludedIds[] = $this->decodeRowKey($table, $config, $request, $token);
                } catch (InvalidRowKeyException) {
                    return $this->unauthorizedResponse();
                }
            }
        }

        $cohort = $request->input('cohort');

        if ($cohort !== null && ! is_array($cohort)) {
            throw ValidationException::withMessages([
                'cohort' => ['The cohort must be an object.'],
            ]);
        }

        $this->assertValidCohortKeys($selectionConfig, $action, is_array($cohort) ? $cohort : null);

        $queryContext = $this->buildActionQueryContext($table, $config, $state, $request);
        $query = $this->buildBulkTargetQuery(
            table: $table,
            config: $config,
            queryContext: $queryContext,
            engine: $this->engine,
            action: $action,
            selectAllMatching: true,
            rawIds: [],
            excludedIds: array_values(array_unique($excludedIds)),
            cohort: is_array($cohort) ? $cohort : null,
        );

        $rowKey = $config->getRowKey();
        $qualifiedKey = $query->getModel()->qualifyColumn($rowKey);

        $needsRowFiltering = ($selectionConfig !== null && ($selectionConfig->hasSelectablePredicate() || $selectionConfig->hasClosureCohort()))
            || $action->hasEligiblePredicate()
            || $action->hasClosureCohort();

        $eligibleIds = null;

        if ($needsRowFiltering) {
            $eligibleIds = [];
            (clone $query)->chunkById(max(1, $action->getChunkSize()), function (EloquentCollection $chunk) use (
                $table,
                $config,
                $request,
                $selectionConfig,
                $action,
                $cohort,
                $rowKey,
                &$eligibleIds,
            ): void {
                $filtered = $this->filterEligibleChunk(
                    chunk: $chunk,
                    request: $request,
                    selectionConfig: $selectionConfig,
                    action: $action,
                    targetCohort: is_array($cohort) ? $cohort : null,
                    table: $table,
                    config: $config,
                );

                foreach ($filtered as $model) {
                    $eligibleIds[] = $model->getAttribute($rowKey);
                }
            }, $qualifiedKey, $rowKey);

            $actualCount = count($eligibleIds);
        } else {
            $actualCount = (int) (clone $query)->toBase()->getCountForPagination();
        }

        if ($request->has('expected_count') && $request->input('expected_count') !== null) {
            $rawExpected = $request->input('expected_count');

            if (! is_int($rawExpected) && (! is_string($rawExpected) || filter_var($rawExpected, FILTER_VALIDATE_INT) === false)) {
                throw ValidationException::withMessages([
                    'expected_count' => ['The expected count must be an integer.'],
                ]);
            }

            $expectedCount = (int) $rawExpected;

            if ($expectedCount !== $actualCount) {
                return response()->json([
                    'message' => trans('tabula::tabula.errors.selection_drift'),
                    'code' => 'selection_drift',
                    'expected_count' => $expectedCount,
                    'actual_count' => $actualCount,
                ], 409);
            }
        }

        if ($action instanceof CompareRowsAction && $actualCount < $action->getMinRows()) {
            throw ValidationException::withMessages([
                'action' => ["Select at least {$action->getMinRows()} rows to compare."],
            ]);
        }

        if ($action instanceof CompareRowsAction && $actualCount > $action->getMaxRows()) {
            throw ValidationException::withMessages([
                'action' => ["You can compare at most {$action->getMaxRows()} rows at once."],
            ]);
        }

        if ($actualCount > $action->getMaxRecords()) {
            throw ValidationException::withMessages([
                'action' => ["Matched rows ({$actualCount}) exceed maximum allowed ({$action->getMaxRecords()})."],
            ]);
        }

        if ($this->shouldQueueBulk($action, $actualCount)) {
            return $this->dispatchQueuedBulk(
                table: $table,
                config: $config,
                state: $state,
                action: $action,
                selectAllMatching: $eligibleIds === null,
                rawIds: $eligibleIds ?? [],
                excludedIds: array_values(array_unique($excludedIds)),
                cohort: is_array($cohort) ? $cohort : null,
                validatedInput: $validatedInput,
                totalRows: $actualCount,
                request: $request,
            );
        }

        $context = new ActionContext($table, $config, $request, $this->rowKeyEncoders);
        $changedFields = $action instanceof BulkEditAction
            ? $action->extractChangedAttributes($validatedInput)
            : [];

        $executionQuery = $eligibleIds !== null
            ? ($eligibleIds === []
                ? (clone $query)->whereRaw('1 = 0')
                : $this->buildBulkTargetQuery($table, $config, $queryContext, $this->engine, $action, false, $eligibleIds, [], null))
            : $query;

        $connectionName = $this->resolveTransactionConnectionName($table);

        if ($action->getType() === ActionType::Download) {
            /** @var EloquentCollection<int, Model> $allModels */
            $allModels = $eligibleIds === [] ? new EloquentCollection : (clone $executionQuery)->get();

            $this->authorizeBulkModels($table, $config, $queryContext, $action, $allModels, $request);

            $outcome = $this->runTransactional(
                $action->isTransactional(),
                static fn (): mixed => $action->execute($allModels, $validatedInput, $request, $context),
                $connectionName,
            );

            if ($outcome instanceof Response) {
                $keys = $allModels->map(static fn (Model $m): string => $context->encodeRowKey($m))->values()->all();
                $this->dispatchActionExecuted($table, $action->getKey(), 'bulk', $allModels->count(), $keys, $changedFields, $request);

                return $outcome;
            }
        }

        $processed = 0;
        $affectedKeys = [];
        $lastResult = ActionResult::success();

        $executionQuery->chunkById(max(1, $action->getChunkSize()), function (EloquentCollection $chunk) use (
            $table,
            $config,
            $queryContext,
            $request,
            $action,
            $validatedInput,
            $context,
            $connectionName,
            &$processed,
            &$affectedKeys,
            &$lastResult,
        ): void {
            $this->authorizeBulkModels($table, $config, $queryContext, $action, $chunk, $request);

            $outcome = $this->runTransactional(
                $action->isTransactional(),
                static fn (): mixed => $action->execute($chunk, $validatedInput, $request, $context),
                $connectionName,
            );

            if ($outcome instanceof ActionResult) {
                $lastResult = $outcome;
            }

            foreach ($chunk as $model) {
                $affectedKeys[] = $context->encodeRowKey($model);
            }

            $processed += $chunk->count();
        }, $qualifiedKey, $rowKey);

        TableQueryEngine::markFreshWriteSession($request, $table, $config);

        $finalResult = $lastResult->clearSelection()->refreshTable();
        $this->dispatchActionExecuted($table, $action->getKey(), 'bulk', $processed, $affectedKeys, $changedFields, $request);

        return $this->serializeActionResult($table, $config, $action, $finalResult, $request);
    }

    private function executeUndo(AbstractTable $table, TableConfig $config, Request $request): Response
    {
        $token = $request->input('token');

        if (! is_string($token) || trim($token) === '') {
            throw ValidationException::withMessages([
                'token' => ['The undo token is required.'],
            ]);
        }

        $actorId = $this->actorResolver->resolve($request);

        try {
            $entry = $this->undoStore->consume(trim($token), $actorId, $table->name());
        } catch (InvalidUndoTokenException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], $e->httpStatus);
        }

        $handler = $this->resolveUndoHandler($table, $entry['action_key'], $entry['column_key'], $entry['handler'], $request, $entry['payload']);

        if ($handler === null) {
            return $this->notFoundResponse();
        }

        $context = new ActionContext($table, $config, $request, $this->rowKeyEncoders);
        $outcome = $this->runTransactional(
            true,
            static fn (): mixed => $handler($entry['payload'], $request, $context),
            $this->resolveTransactionConnectionName($table),
        );

        TableQueryEngine::markFreshWriteSession($request, $table, $config);

        if ($outcome instanceof ComponentInteractionResult) {
            $result = ActionResult::success($outcome->getMessage());
            $result = match ($outcome->getRefresh()) {
                'row' => $result->refreshRow($outcome->getRow()),
                'table' => $result->refreshTable(),
                default => $result,
            };
        } elseif ($outcome instanceof ActionResult) {
            $result = $outcome;
        } else {
            $result = ActionResult::success();
        }

        $this->dispatchActionExecuted($table, $entry['action_key'], 'undo', 1, [], [], $request);

        $serializedRow = $this->serializeResultRow($table, $config, $result->getRow(), $request);

        return response()->json($result->toArray(null, $serializedRow));
    }

    /**
     * @param  array<string, mixed>  $undoPayload
     */
    private function resolveUndoHandler(
        AbstractTable $table,
        string $actionKey,
        ?string $columnKey,
        string $handlerName,
        Request $request,
        array $undoPayload = [],
    ): ?\Closure {
        if (str_starts_with($actionKey, 'interaction:')) {
            $parts = explode(':', $actionKey, 3);
            $interactionName = $parts[2] ?? '';

            if ($columnKey === null) {
                $rowComponent = $table->rowComponent();

                if ($rowComponent !== null) {
                    foreach ($rowComponent->interactions() as $interaction) {
                        if ($interaction->getName() === $interactionName) {
                            return $interaction->getUndoHandler($handlerName);
                        }
                    }
                }

                return null;
            }

            $builder = TableBuilder::resolve($table, $table->resolveConfig(), $request);

            foreach ($builder->columns() as $col) {
                if ($col->isVisible($request) && $col->getKey() === $columnKey) {
                    foreach ($col->getComponent()->interactions() as $interaction) {
                        if ($interaction->getName() === $interactionName) {
                            return $interaction->getUndoHandler($handlerName);
                        }
                    }
                }
            }

            return null;
        }

        $action = $this->findAction($table, $actionKey, null, $request);

        if ($action === null && is_string($undoPayload['row_key'] ?? null) && $undoPayload['row_key'] !== '') {
            $rowComponent = $table->rowComponent();

            if ($rowComponent instanceof ExpandableRow) {
                $config = $table->resolveConfig();

                try {
                    $decodedId = $this->decodeRowKey($table, $config, $request, $undoPayload['row_key']);
                    $query = $table->query();

                    if ($query->hasMacro('withTrashed')) {
                        $query->withTrashed();
                    }

                    $model = $query->where($query->getModel()->qualifyColumn($config->getRowKey()), $decodedId)->first();

                    if ($model instanceof Model) {
                        $action = $rowComponent->buildDetail($model, $request)->findAction($actionKey);
                    }
                } catch (InvalidRowKeyException) {
                    return null;
                }
            }
        }

        return $action?->getUndoHandler($handlerName);
    }

    private function isModelSoftDeleted(Model $model): bool
    {
        return method_exists($model, 'trashed') && (bool) $model->trashed();
    }

    /**
     * @param  list<string|int>  $rawIds
     * @param  list<string|int>  $excludedIds
     * @param  array<string, mixed>|null  $cohort
     * @param  list<string>  $hiddenColumnKeys
     * @return Builder<Model>
     */
    public function buildBulkTargetQuery(
        AbstractTable $table,
        TableConfig $config,
        TableQueryContext $queryContext,
        TableQueryEngine $engine,
        ?Action $action,
        bool $selectAllMatching,
        array $rawIds,
        array $excludedIds,
        ?array $cohort,
        array $hiddenColumnKeys = [],
    ): Builder {
        $rowKey = $config->getRowKey();

        if (! $selectAllMatching) {
            $query = $table->query();

            if ($action !== null && $action->includesTrashed() && $query->hasMacro('withTrashed')) {
                $query->withTrashed();
            }

            $qualifiedKey = $query->getModel()->qualifyColumn($rowKey);

            if ($rawIds === []) {
                return $query->whereRaw('1 = 0');
            }

            return $query->whereIn($qualifiedKey, $rawIds);
        }

        $query = $engine->buildScopedQuery($queryContext, forListing: false, hiddenColumnKeys: $hiddenColumnKeys);

        if ($action !== null && $action->includesTrashed() && $query->hasMacro('withTrashed')) {
            $query->withTrashed();
        }

        $qualifiedKey = $query->getModel()->qualifyColumn($rowKey);

        if ($excludedIds !== []) {
            $query->whereNotIn($qualifiedKey, $excludedIds);
        }

        if ($cohort !== null && $cohort !== []) {
            $selectionConfig = $config->getSelectionConfig();
            $allowedCols = array_values(array_unique(array_merge(
                $selectionConfig?->getMatchColumns() ?? [],
                $action?->getMatchColumns() ?? [],
            )));

            foreach ($allowedCols as $col) {
                if (! array_key_exists($col, $cohort)) {
                    continue;
                }

                $val = $cohort[$col];
                $qualifiedCol = $query->getModel()->qualifyColumn($col);

                if ($val === null) {
                    $query->whereNull($qualifiedCol);
                } else {
                    $query->where($qualifiedCol, $val);
                }
            }
        }

        return $query;
    }

    /**
     * @param  EloquentCollection<int, Model>  $chunk
     * @param  array<string, mixed>|null  $targetCohort
     * @param  AbstractTable<mixed>|null  $table
     * @return EloquentCollection<int, Model>
     */
    public function filterEligibleChunk(
        EloquentCollection $chunk,
        Request $request,
        ?SelectionConfig $selectionConfig,
        ?Action $action,
        ?array $targetCohort,
        ?AbstractTable $table = null,
        ?TableConfig $config = null,
    ): EloquentCollection {
        /** @var EloquentCollection<int, Model> $filtered */
        $filtered = $chunk->filter(static function (Model $model) use ($request, $selectionConfig, $action, $targetCohort, $table, $config): bool {
            if ($selectionConfig !== null && ! $selectionConfig->isRowSelectable($model, $request)) {
                return false;
            }

            if ($action !== null && ! $action->isRowEligible($model, $request)) {
                return false;
            }

            if ($action !== null) {
                $authorized = ($table !== null && $config !== null)
                    ? PolicyResolver::authorizeAction($action, $table, $config, $request, $model)
                    : $action->isAuthorized($request, $model);

                if (! $authorized) {
                    return false;
                }
            }

            if ($targetCohort !== null && $targetCohort !== [] && self::hasAnyCohortConstraint($selectionConfig, $action)) {
                $rowCohort = self::resolveCombinedRowCohort($model, $selectionConfig, $action);

                if (! self::cohortsMatch($targetCohort, $rowCohort)) {
                    return false;
                }
            }

            return true;
        })->values();

        return $filtered;
    }

    public function buildActionQueryContext(
        AbstractTable $table,
        TableConfig $config,
        TableQueryState $state,
        Request $request,
    ): TableQueryContext {
        $builder = TableBuilder::resolve($table, $config, $request);
        $visibleColumns = [];

        foreach ($builder->columns() as $col) {
            if ($col->isVisible($request)) {
                $visibleColumns[] = $col;
            }
        }

        $visibleFilters = array_values(array_filter(
            $builder->filters(),
            static fn (Filter $filter): bool => $filter->isVisible($request),
        ));

        return new TableQueryContext(
            table: $table,
            config: $config,
            state: $state,
            request: $request,
            visibleColumns: $visibleColumns,
            visibleFilters: $visibleFilters,
            endpoint: 'action',
        );
    }

    /**
     * @param  array<string, mixed>|null  $cohort
     */
    public function assertValidCohortKeys(?SelectionConfig $selectionConfig, ?Action $action, ?array $cohort): void
    {
        if ($cohort === null || $cohort === []) {
            return;
        }

        $hasClosure = ($selectionConfig !== null && $selectionConfig->hasClosureCohort())
            || ($action !== null && $action->hasClosureCohort());

        if ($hasClosure) {
            return;
        }

        $allowed = array_values(array_unique(array_merge(
            $selectionConfig?->getMatchColumns() ?? [],
            $action?->getMatchColumns() ?? [],
        )));

        foreach (array_keys($cohort) as $key) {
            if (! in_array((string) $key, $allowed, true)) {
                throw ValidationException::withMessages([
                    "cohort.{$key}" => ["Cohort column [{$key}] is not allowlisted."],
                ]);
            }
        }
    }

    public function serializeActionResult(
        AbstractTable $table,
        TableConfig $config,
        Action $action,
        ActionResult $result,
        Request $request,
        ?string $columnKey = null,
    ): JsonResponse {
        $serializedUndo = null;
        $undo = $result->getUndo();

        if ($undo !== null) {
            $serializedUndo = $this->undoStore->issue(
                actorId: $this->actorResolver->resolve($request),
                tableName: $table->name(),
                actionKey: $action->getKey(),
                columnKey: $columnKey,
                handler: $undo['handler'],
                payload: $undo['payload'],
                label: $undo['label'],
                ttlSeconds: $undo['ttl_seconds'],
            );
        }

        $serializedRow = $this->serializeResultRow($table, $config, $result->getRow(), $request);

        return response()->json($result->toArray($serializedUndo, $serializedRow));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function serializeResultRow(AbstractTable $table, TableConfig $config, mixed $row, Request $request): ?array
    {
        if ($row === null) {
            return null;
        }

        return $this->serializer->serializeRow($table, $config, $row, $request);
    }

    /**
     * @param  list<string|int>  $rawIds
     * @param  list<string|int>  $excludedIds
     * @param  array<string, mixed>|null  $cohort
     * @param  array<string, mixed>  $validatedInput
     * @param  array<string, mixed>  $actionMeta
     */
    private function dispatchQueuedBulk(
        AbstractTable $table,
        TableConfig $config,
        TableQueryState $state,
        Action $action,
        bool $selectAllMatching,
        array $rawIds,
        array $excludedIds,
        ?array $cohort,
        array $validatedInput,
        int $totalRows,
        Request $request,
        array $actionMeta = [],
    ): JsonResponse {
        $batchId = (string) Str::ulid();
        $actorId = $this->actorResolver->resolve($request);
        $executionContext = TableExecutionContext::capture($table, $config, $state, $request, $actorId);

        RunBulkActionJob::writeBatchState($batchId, [
            'batch_id' => $batchId,
            'owner_id' => $actorId,
            'table_name' => $table->name(),
            'status' => 'pending',
            'processed_rows' => 0,
            'total_rows' => $totalRows,
            'message' => null,
            'error' => null,
            'result' => null,
        ]);

        $job = new RunBulkActionJob(
            batchId: $batchId,
            executionContext: $executionContext,
            actionKey: $action->getKey(),
            selectAllMatching: $selectAllMatching,
            rawIds: $rawIds,
            excludedIds: $excludedIds,
            cohort: $cohort,
            validatedInput: $validatedInput,
            totalRows: $totalRows,
            chunkSize: $action->getChunkSize(),
            actionMeta: $actionMeta,
        );

        if ($action->getQueue() !== null) {
            $job->onQueue($action->getQueue());
        }

        if ($action->getQueueConnection() !== null) {
            $job->onConnection($action->getQueueConnection());
        }

        Container::getInstance()->make('Illuminate\Contracts\Bus\Dispatcher')->dispatch($job);

        $statusUrl = $this->routeRegistry->actionStatusUrl($table, $config, $batchId)
            ?? "/{$table->name()}/action/{$batchId}";

        return response()->json([
            'mode' => 'queued',
            'batch_id' => $batchId,
            'status' => 'pending',
            'status_url' => $statusUrl,
            'total_rows' => $totalRows,
            'poll_interval_ms' => 1500,
        ], 202);
    }

    private function shouldQueueBulk(Action $action, int $rowCount): bool
    {
        return match ($action->getExecutionMode()) {
            ExecutionMode::Queued => true,
            ExecutionMode::Auto => $rowCount > $action->getQueueThreshold(),
            ExecutionMode::Sync => false,
        };
    }

    private function runTransactional(bool $transactional, callable $callback, ?string $connectionName = null): mixed
    {
        if (! $transactional) {
            return $callback();
        }

        $connection = $connectionName !== null ? DB::connection($connectionName) : DB::connection();

        return $connection->transaction(
            $callback instanceof \Closure ? $callback : \Closure::fromCallable($callback),
        );
    }

    /**
     * Run afterPaginate(), table-level authorizeMany(), and per-row PolicyResolver checks before executing a bulk batch.
     *
     * @param  EloquentCollection<int, Model>  $models
     */
    private function authorizeBulkModels(
        AbstractTable $table,
        TableConfig $config,
        TableQueryContext $queryContext,
        Action $action,
        EloquentCollection $models,
        Request $request,
    ): void {
        $table->afterPaginate($models, $queryContext);
        $table->authorizeMany($models, $request);

        foreach ($models as $model) {
            if (! PolicyResolver::authorizeAction($action, $table, $config, $request, $model)) {
                throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
            }
        }
    }

    /**
     * @param  list<string>  $affectedKeys
     * @param  list<string>  $changedFields
     * @param  array<string, mixed>  $meta
     */
    private function dispatchActionExecuted(
        AbstractTable $table,
        string $actionKey,
        string $scope,
        int $affectedCount,
        array $affectedKeys,
        array $changedFields,
        Request $request,
        array $meta = [],
    ): void {
        $this->dispatchEvent(new TableActionExecuted(
            tableClass: $table::class,
            tableName: $table->name(),
            actionKey: $actionKey,
            scope: $scope,
            affectedCount: $affectedCount,
            affectedKeys: $affectedKeys,
            changedFields: $changedFields,
            user: $request->user(),
            ip: $request->ip(),
            meta: $meta,
        ));
    }

    /**
     * Execute a human-confirmed AI row action after strict AAD, expiry, danger ack, lock, and TOCTOU verification.
     */
    private function executeAiConfirmedRowAction(AbstractTable $table, TableConfig $config, Request $request, string $scope): Response
    {
        if ($scope !== 'row') {
            throw AiProposalException::invalidToken(reason: 'invalid_scope');
        }

        if ($table->dataSource() !== null) {
            throw AiProposalException::dataSourceUnsupported();
        }

        $actionKey = $request->input('action');

        if (! is_string($actionKey) || $actionKey === '') {
            throw ValidationException::withMessages([
                'action' => ['Please choose a valid action.'],
            ]);
        }

        $aiConfig = $config->getAiConfig();

        if (! $aiConfig instanceof AiConfig || ! $aiConfig->allowsActions()) {
            return $this->notFoundResponse();
        }

        if (! PolicyResolver::authorizeAi($aiConfig, 'actions', $table, $config, $request)) {
            throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
        }

        $action = $this->findAction($table, $actionKey, 'row', $request);

        if ($action === null || ! $action->isAiCallable() || ! PolicyResolver::authorizeAction($action, $table, $config, $request, null)) {
            throw AiProposalException::actionNotAllowed();
        }

        $rawInput = $this->extractInputArray($request);

        if ($this->isPrecognition($request)) {
            $action->validateInput($rawInput, $request, $this->precognitionValidateOnly($request));

            return $this->precognitionSuccessResponse();
        }

        $aiToken = $request->input('ai_action_token');

        if (! is_string($aiToken) || trim($aiToken) === '') {
            throw AiProposalException::invalidToken(reason: 'malformed');
        }

        $tokenPayload = $this->decodeAiActionToken($table, $action->getKey(), 'row', $aiToken, $request);
        $this->assertAiCommitTokenConstraints($action, $aiConfig, $tokenPayload, $rawInput, $request);

        $rowKey = $request->input('row_key');

        if (! is_string($rowKey) || $rowKey === '') {
            throw ValidationException::withMessages([
                'row_key' => ['Row key is required.'],
            ]);
        }

        try {
            $decodedId = $this->decodeRowKey($table, $config, $request, $rowKey);
        } catch (InvalidRowKeyException) {
            return $this->unauthorizedResponse();
        }

        $candidates = is_array($tokenPayload['row_candidates'] ?? null) ? $tokenPayload['row_candidates'] : [];
        $idDigest = hash('sha256', (string) $decodedId);

        if (! array_key_exists($idDigest, $candidates) || ! is_string($candidates[$idDigest])) {
            throw AiProposalException::invalidToken(reason: 'row_not_in_candidates');
        }

        if ($config->usesLockOnEdit() && $config->shouldBlockOtherEditors()) {
            $lockManager = $this->resolveRowLockManagerInstance();
            $holder = $lockManager?->otherHolder($table->name(), $decodedId, $request);

            if ($holder !== null) {
                throw AiProposalException::rowLocked($holder);
            }
        }

        $query = $table->query();

        if ($action->includesTrashed() && $query->hasMacro('withTrashed')) {
            $query->withTrashed();
        }

        $qualifiedKey = $query->getModel()->qualifyColumn($config->getRowKey());
        $model = $query->where($qualifiedKey, $decodedId)->first();

        if (! $model instanceof Model) {
            throw AiProposalException::selectionDrift(1, 0, 'row_mutated');
        }

        $state = $this->validator->validateQueryStateArray($table, $config, [], $request);
        $queryContext = $this->buildActionQueryContext($table, $config, $state, $request);
        $singleCollection = new EloquentCollection([$model]);
        $table->afterPaginate($singleCollection, $queryContext);
        $table->authorizeMany($singleCollection, $request);

        if (! PolicyResolver::authorizeAction($action, $table, $config, $request, $model)) {
            throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
        }

        if (! $action->isRowEligible($model, $request)) {
            throw AiProposalException::selectionDrift(1, 0, 'row_mutated');
        }

        $liveFp = $this->resolveAiActionResolverInstance()->computeRowFingerprint($model, $config);

        if (! hash_equals($candidates[$idDigest], $liveFp)) {
            throw AiProposalException::selectionDrift(1, 1, 'row_mutated');
        }

        $validatedInput = $action->validateInput($rawInput, $request);

        $context = new ActionContext($table, $config, $request, $this->rowKeyEncoders);
        $outcome = $this->runTransactional(
            $action->isTransactional(),
            static fn (): mixed => $action->execute($model, $validatedInput, $request, $context),
            $query->getConnection()->getName(),
        );

        TableQueryEngine::markFreshWriteSession($request, $table, $config);

        $aiMeta = [
            'source' => 'ai_confirmed',
            'ai_prompt_hash' => (string) ($tokenPayload['prompt_hash'] ?? ''),
            'ai_scope' => 'row',
        ];

        if ($outcome instanceof Response) {
            $this->dispatchActionExecuted($table, $action->getKey(), 'row', 1, [$rowKey], [], $request, $aiMeta);

            return $outcome;
        }

        $result = $outcome instanceof ActionResult ? $outcome : ActionResult::success();
        $this->dispatchActionExecuted($table, $action->getKey(), 'row', 1, [$rowKey], [], $request, $aiMeta);

        return $this->serializeActionResult($table, $config, $action, $result, $request);
    }

    /**
     * Execute a human-confirmed AI bulk action after strict AAD, expiry, danger ack, exclusions, lock, and TOCTOU checks.
     */
    private function executeAiConfirmedBulkAction(AbstractTable $table, TableConfig $config, Request $request): Response
    {
        if ($table->dataSource() !== null) {
            throw AiProposalException::dataSourceUnsupported();
        }

        $actionKey = $request->input('action');

        if (! is_string($actionKey) || $actionKey === '') {
            throw ValidationException::withMessages([
                'action' => ['Please choose a valid action.'],
            ]);
        }

        $aiConfig = $config->getAiConfig();

        if (! $aiConfig instanceof AiConfig || ! $aiConfig->allowsBulkActions()) {
            return $this->notFoundResponse();
        }

        if (! PolicyResolver::authorizeAi($aiConfig, 'bulk_actions', $table, $config, $request)) {
            throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
        }

        $action = $this->findAction($table, $actionKey, 'bulk', $request);

        if ($action === null || ! $action->isAiCallable() || ! PolicyResolver::authorizeAction($action, $table, $config, $request, null)) {
            throw AiProposalException::actionNotAllowed();
        }

        $rawInput = $this->extractInputArray($request);

        if ($this->isPrecognition($request)) {
            $action->validateInput($rawInput, $request, $this->precognitionValidateOnly($request));

            return $this->precognitionSuccessResponse();
        }

        $aiToken = $request->input('ai_action_token');

        if (! is_string($aiToken) || trim($aiToken) === '') {
            throw AiProposalException::invalidToken(reason: 'malformed');
        }

        $tokenPayload = $this->decodeAiActionToken($table, $action->getKey(), 'bulk', $aiToken, $request);
        $this->assertAiCommitTokenConstraints($action, $aiConfig, $tokenPayload, $rawInput, $request);

        $validatedInput = $action->validateInput($rawInput, $request);

        $excludedRaw = $request->input('excluded_keys', []);

        if ($excludedRaw !== null && ! is_array($excludedRaw)) {
            throw ValidationException::withMessages([
                'excluded_keys' => ['Excluded row keys must be an array.'],
            ]);
        }

        $userExcludedIds = [];

        if (is_array($excludedRaw)) {
            foreach ($excludedRaw as $index => $token) {
                if (! is_string($token) || $token === '') {
                    throw ValidationException::withMessages([
                        "excluded_keys.{$index}" => ['Each excluded row key must be a non-empty string.'],
                    ]);
                }

                try {
                    $userExcludedIds[] = $this->decodeRowKey($table, $config, $request, $token);
                } catch (InvalidRowKeyException) {
                    return $this->unauthorizedResponse();
                }
            }
        }

        /** @var list<string|int> $baseExcludedIds */
        $baseExcludedIds = is_array($tokenPayload['base_excluded_ids'] ?? null)
            ? array_values($tokenPayload['base_excluded_ids'])
            : [];

        $userExcludedLookup = [];

        foreach ($userExcludedIds as $id) {
            $userExcludedLookup[(string) $id] = true;
        }

        foreach ($baseExcludedIds as $baseExcludedId) {
            if (! isset($userExcludedLookup[(string) $baseExcludedId])) {
                throw AiProposalException::invalidToken(reason: 'base_exclusion_dropped');
            }
        }

        $selectionMode = (string) ($tokenPayload['selection_mode'] ?? 'matching');

        if ($selectionMode === 'keys') {
            $submittedRawKeys = $request->input('keys', []);

            if (is_array($submittedRawKeys) && $submittedRawKeys !== []) {
                $decodedSubmittedKeys = [];

                foreach ($submittedRawKeys as $index => $rawKeyToken) {
                    if (! is_string($rawKeyToken) || $rawKeyToken === '') {
                        throw ValidationException::withMessages([
                            "keys.{$index}" => ['Each selected row key must be a non-empty string.'],
                        ]);
                    }

                    try {
                        $decodedSubmittedKeys[] = $this->decodeRowKey($table, $config, $request, $rawKeyToken);
                    } catch (InvalidRowKeyException) {
                        return $this->unauthorizedResponse();
                    }
                }

                $uniqueSubmitted = array_values(array_unique($decodedSubmittedKeys, SORT_REGULAR));
                $sortedStr = array_map('strval', $uniqueSubmitted);
                sort($sortedStr, SORT_STRING);
                $submittedKeysHash = hash('sha256', json_encode($sortedStr, JSON_THROW_ON_ERROR));

                if (! hash_equals((string) ($tokenPayload['base_keys_hash'] ?? ''), $submittedKeysHash)) {
                    throw AiProposalException::invalidToken(reason: 'keys_hash_mismatch');
                }
            }
        }

        $verified = $this->resolveAiActionResolverInstance()->verifyBulkTokenStateForCommit(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            action: $action,
            tokenPayload: $tokenPayload,
            rawInput: $rawInput,
            request: $request,
        );

        $allExcludedIds = array_values(array_unique(array_merge($baseExcludedIds, $userExcludedIds), SORT_REGULAR));
        $allExcludedLookup = [];

        foreach ($allExcludedIds as $exId) {
            $allExcludedLookup[(string) $exId] = true;
        }

        $rowKeyCol = $config->getRowKey();
        $qualifiedKey = $verified['base_query']->getModel()->qualifyColumn($rowKeyCol);
        $finalIds = null;
        $finalQuery = null;

        if ($verified['used_row_scan'] && is_array($verified['eligible_ids'])) {
            $finalIds = array_values(array_filter(
                $verified['eligible_ids'],
                static fn (string|int $id): bool => ! isset($allExcludedLookup[(string) $id]),
            ));
            $finalCount = count($finalIds);
            $deselectedCount = max(0, $verified['eligible_count'] - $finalCount);
        } elseif ($verified['selection_mode'] === 'keys') {
            $finalQuery = clone $verified['base_query'];

            if ($userExcludedIds !== []) {
                $finalQuery->whereNotIn($qualifiedKey, $userExcludedIds);
            }

            $finalCount = (int) (clone $finalQuery)->toBase()->getCountForPagination();
            $deselectedCount = max(0, $verified['eligible_count'] - $finalCount);

            $sourceIds = $verified['base_ids'];

            if ($sourceIds === [] && ($tokenPayload['target_mode'] ?? null) === 'context_row') {
                $rawContextId = $tokenPayload['context_id'] ?? null;

                if (is_int($rawContextId) || (is_string($rawContextId) && $rawContextId !== '')) {
                    $sourceIds = [$rawContextId];
                }
            }

            $finalIds = array_values(array_filter(
                $sourceIds,
                static fn (string|int $id): bool => ! isset($allExcludedLookup[(string) $id]),
            ));
        } else {
            $finalQuery = clone $verified['base_query'];

            if ($userExcludedIds !== []) {
                $finalQuery->whereNotIn($qualifiedKey, $userExcludedIds);
            }

            $finalCount = (int) (clone $finalQuery)->toBase()->getCountForPagination();
            $deselectedCount = max(0, $verified['eligible_count'] - $finalCount);
        }

        $selectionConfig = $config->getSelectionConfig();
        $targetCohort = $verified['cohort'] ?? null;

        if ($finalIds !== null && $finalIds !== [] && $targetCohort === null && self::hasAnyCohortConstraint($selectionConfig, $action)) {
            $cohortQuery = $table->query();

            if ($action->includesTrashed() && $cohortQuery->hasMacro('withTrashed')) {
                $cohortQuery->withTrashed();
            }

            $cohortQuery->whereIn($qualifiedKey, $finalIds);
            $derivedIds = [];

            $cohortQuery->chunkById(max(1, $action->getChunkSize()), function (EloquentCollection $chunk) use (
                $request,
                $selectionConfig,
                $action,
                $table,
                $config,
                $rowKeyCol,
                &$targetCohort,
                &$derivedIds,
            ): void {
                $eligible = $this->filterEligibleChunk(
                    chunk: $chunk,
                    request: $request,
                    selectionConfig: $selectionConfig,
                    action: $action,
                    targetCohort: $targetCohort,
                    table: $table,
                    config: $config,
                );

                foreach ($eligible as $model) {
                    $rowCohort = self::resolveCombinedRowCohort($model, $selectionConfig, $action);

                    if ($targetCohort === null) {
                        if ($rowCohort !== []) {
                            $targetCohort = $rowCohort;
                        }
                    } elseif (! self::cohortsMatch($targetCohort, $rowCohort)) {
                        continue;
                    }

                    $derivedIds[] = $model->getAttribute($rowKeyCol) ?? $model->getKey();
                }
            }, $qualifiedKey, $rowKeyCol);

            $finalIds = $derivedIds;
            $finalCount = count($finalIds);
        }

        if ($finalCount <= 0) {
            throw AiProposalException::actionBlocked(
                trans('tabula::tabula.ai.actions.no_eligible_rows'),
                [['code' => 'no_eligible_rows', 'message' => trans('tabula::tabula.ai.actions.no_eligible_rows')]],
                'no_eligible_rows',
            );
        }

        if ($request->has('expected_count') && $request->input('expected_count') !== null) {
            $rawExpected = $request->input('expected_count');

            if (! is_int($rawExpected) && (! is_string($rawExpected) || filter_var($rawExpected, FILTER_VALIDATE_INT) === false)) {
                throw ValidationException::withMessages([
                    'expected_count' => ['The expected count must be an integer.'],
                ]);
            }

            $expectedCount = (int) $rawExpected;

            if ($expectedCount !== $finalCount) {
                throw AiProposalException::selectionDrift($expectedCount, $finalCount, 'count_changed');
            }
        }

        if ($action instanceof CompareRowsAction && $finalCount < $action->getMinRows()) {
            throw ValidationException::withMessages([
                'action' => ["Select at least {$action->getMinRows()} rows to compare."],
            ]);
        }

        if ($action instanceof CompareRowsAction && $finalCount > $action->getMaxRows()) {
            throw ValidationException::withMessages([
                'action' => ["You can compare at most {$action->getMaxRows()} rows at once."],
            ]);
        }

        if ($finalCount > $action->getMaxRecords()) {
            throw ValidationException::withMessages([
                'action' => ["Matched rows ({$finalCount}) exceed maximum allowed ({$action->getMaxRecords()})."],
            ]);
        }

        if ($config->usesLockOnEdit() && $config->shouldBlockOtherEditors() && ($lockManager = $this->resolveRowLockManagerInstance()) !== null) {
            if ($finalIds !== null) {
                foreach (array_chunk($finalIds, 200) as $idChunk) {
                    $locks = $lockManager->locksForRows($table->name(), $idChunk, $request);

                    foreach ($locks as $holder) {
                        if ($holder !== null) {
                            throw AiProposalException::rowLocked($holder);
                        }
                    }
                }
            } elseif ($finalQuery !== null) {
                (clone $finalQuery)->chunkById(200, function (EloquentCollection $chunk) use ($lockManager, $table, $request, $rowKeyCol): void {
                    $ids = [];

                    foreach ($chunk as $m) {
                        $ids[] = $m->getAttribute($rowKeyCol) ?? $m->getKey();
                    }

                    foreach ($lockManager->locksForRows($table->name(), $ids, $request) as $holder) {
                        if ($holder !== null) {
                            throw AiProposalException::rowLocked($holder);
                        }
                    }
                }, $qualifiedKey, $rowKeyCol);
            }
        }

        $aiMeta = [
            'source' => 'ai_confirmed',
            'ai_prompt_hash' => (string) ($tokenPayload['prompt_hash'] ?? ''),
            'ai_scope' => 'bulk',
            'deselected_count' => $deselectedCount,
        ];

        if ($this->shouldQueueBulk($action, $finalCount)) {
            $selectAllMatching = $finalIds === null && $verified['selection_mode'] === 'matching';

            return $this->dispatchQueuedBulk(
                table: $table,
                config: $config,
                state: $verified['target_state'],
                action: $action,
                selectAllMatching: $selectAllMatching,
                rawIds: $finalIds ?? [],
                excludedIds: $selectAllMatching ? $allExcludedIds : [],
                cohort: $targetCohort,
                validatedInput: $validatedInput,
                totalRows: $finalCount,
                request: $request,
                actionMeta: $aiMeta,
            );
        }

        $context = new ActionContext($table, $config, $request, $this->rowKeyEncoders);
        $changedFields = $action instanceof BulkEditAction
            ? $action->extractChangedAttributes($validatedInput)
            : [];
        $queryContext = $this->buildActionQueryContext($table, $config, $verified['target_state'], $request);

        $executionQuery = $finalIds !== null
            ? $this->buildBulkTargetQuery($table, $config, $queryContext, $this->engine, $action, false, $finalIds, [], null)
            : $finalQuery;

        $connectionName = $this->resolveTransactionConnectionName($table);

        if ($action->getType() === ActionType::Download) {
            /** @var EloquentCollection<int, Model> $allModels */
            $allModels = (clone $executionQuery)->get();
            $this->authorizeBulkModels($table, $config, $queryContext, $action, $allModels, $request);
            $eligibleModels = $this->filterEligibleChunk(
                chunk: $allModels,
                request: $request,
                selectionConfig: $selectionConfig,
                action: $action,
                targetCohort: $targetCohort,
                table: $table,
                config: $config,
            );

            if ($eligibleModels->isNotEmpty()) {
                $outcome = $this->runTransactional(
                    $action->isTransactional(),
                    static fn (): mixed => $action->execute($eligibleModels, $validatedInput, $request, $context),
                    $connectionName,
                );

                if ($outcome instanceof Response) {
                    $keys = $eligibleModels->map(static fn (Model $m): string => $context->encodeRowKey($m))->values()->all();
                    $this->dispatchActionExecuted($table, $action->getKey(), 'bulk', $eligibleModels->count(), $keys, $changedFields, $request, $aiMeta);

                    return $outcome;
                }
            }
        }

        $processed = 0;
        $affectedKeys = [];
        $lastResult = ActionResult::success();

        $executionQuery->chunkById(max(1, $action->getChunkSize()), function (EloquentCollection $chunk) use (
            $table,
            $config,
            $queryContext,
            $request,
            $selectionConfig,
            $action,
            $targetCohort,
            $validatedInput,
            $context,
            $connectionName,
            &$processed,
            &$affectedKeys,
            &$lastResult,
        ): void {
            $this->authorizeBulkModels($table, $config, $queryContext, $action, $chunk, $request);

            $eligible = $this->filterEligibleChunk(
                chunk: $chunk,
                request: $request,
                selectionConfig: $selectionConfig,
                action: $action,
                targetCohort: $targetCohort,
                table: $table,
                config: $config,
            );

            if ($eligible->isEmpty()) {
                return;
            }

            $outcome = $this->runTransactional(
                $action->isTransactional(),
                static fn (): mixed => $action->execute($eligible, $validatedInput, $request, $context),
                $connectionName,
            );

            if ($outcome instanceof ActionResult) {
                $lastResult = $outcome;
            }

            foreach ($eligible as $model) {
                $affectedKeys[] = $context->encodeRowKey($model);
            }

            $processed += $eligible->count();
        }, $qualifiedKey, $rowKeyCol);

        if ($processed === 0 && $finalCount > 0) {
            throw AiProposalException::selectionDrift($finalCount, 0, 'state_changed');
        }

        TableQueryEngine::markFreshWriteSession($request, $table, $config);

        $finalResult = $lastResult->clearSelection()->refreshTable();
        $this->dispatchActionExecuted($table, $action->getKey(), 'bulk', $processed, $affectedKeys, $changedFields, $request, $aiMeta);

        return $this->serializeActionResult($table, $config, $action, $finalResult, $request);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  'row'|'bulk'  $scope
     * @return array<string, mixed>
     */
    private function decodeAiActionToken(
        AbstractTable $table,
        string $actionKey,
        string $scope,
        string $token,
        Request $request,
    ): array {
        $codec = $this->aiActionTokenCodec
            ?? (Container::getInstance()->bound(AiActionTokenCodec::class)
                ? Container::getInstance()->make(AiActionTokenCodec::class)
                : new AiActionTokenCodec);

        $actorId = $this->actorResolver->resolve($request);
        $tenantScope = $this->resolvePreferenceManagerInstance()?->resolveTenantScope($request);
        $routeScope = AiActionTokenCodec::resolveTableRouteScope($table);

        return $codec->decode(
            token: $token,
            actorId: $actorId,
            tenantScope: $tenantScope,
            tableName: $table->name(),
            routeScope: $routeScope,
            scope: $scope,
            actionKey: $actionKey,
            allowRefreshGrace: false,
        );
    }

    /**
     * @param  array<string, mixed>  $tokenPayload
     * @param  array<string, mixed>  $rawInput
     */
    private function assertAiCommitTokenConstraints(
        Action $action,
        AiConfig $aiConfig,
        array $tokenPayload,
        array $rawInput,
        Request $request,
    ): void {
        if (! ($tokenPayload['can_execute'] ?? false)) {
            throw AiProposalException::actionBlocked(reason: 'blockers_active');
        }

        $requiresDangerAck = $action->requiresAiDangerConfirm($aiConfig) || (bool) ($tokenPayload['requires_danger_ack'] ?? false);

        if ($requiresDangerAck) {
            if (! $request->boolean('danger_confirmed')) {
                throw AiProposalException::actionBlocked(
                    trans('tabula::tabula.ai.actions.danger_ack_required'),
                    reason: 'danger_ack_required',
                );
            }

            $expectedPhrase = $action->getAiDangerConfirmPhrase()
                ?? (is_string($tokenPayload['danger_confirm_phrase'] ?? null) ? $tokenPayload['danger_confirm_phrase'] : null);

            if ($expectedPhrase !== null && $expectedPhrase !== '') {
                $submittedPhrase = trim((string) $request->input('danger_confirm_phrase', ''));

                if (! hash_equals($expectedPhrase, $submittedPhrase)) {
                    throw AiProposalException::actionBlocked(
                        trans('tabula::tabula.ai.actions.danger_phrase_mismatch', ['phrase' => $expectedPhrase]),
                        reason: 'danger_phrase_mismatch',
                    );
                }
            }
        }

        if ((bool) ($tokenPayload['has_input_dependent_rules'] ?? false)) {
            $currentInputHash = $this->resolveAiActionResolverInstance()->computeInputHash($action, $rawInput);
            $expectedInputHash = (string) ($tokenPayload['input_hash'] ?? '');

            if ($expectedInputHash === '' || ! hash_equals($expectedInputHash, $currentInputHash)) {
                throw AiProposalException::previewStale();
            }
        }
    }

    private function resolveAiActionResolverInstance(): AiActionResolver
    {
        return $this->aiActionResolver ?? Container::getInstance()->make(AiActionResolver::class);
    }

    private function resolveRowLockManagerInstance(): ?RowLockManager
    {
        if ($this->rowLockManager !== null) {
            return $this->rowLockManager;
        }

        $container = Container::getInstance();

        return $container->bound(RowLockManager::class) ? $container->make(RowLockManager::class) : null;
    }

    private function resolvePreferenceManagerInstance(): ?PreferenceManager
    {
        if ($this->preferenceManager !== null) {
            return $this->preferenceManager;
        }

        $container = Container::getInstance();

        return $container->bound(PreferenceManager::class) ? $container->make(PreferenceManager::class) : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function extractInputArray(Request $request): array
    {
        $input = $request->input('input', []);

        return is_array($input) ? $input : [];
    }

    /**
     * @param  Action<mixed>|null  $action
     */
    private static function hasAnyCohortConstraint(?SelectionConfig $selectionConfig, ?Action $action): bool
    {
        return ($selectionConfig !== null && $selectionConfig->hasCohortConstraint())
            || ($action !== null && $action->hasCohortConstraint());
    }

    /**
     * @param  Action<mixed>|null  $action
     * @return array<string, mixed>
     */
    private static function resolveCombinedRowCohort(Model $model, ?SelectionConfig $selectionConfig, ?Action $action): array
    {
        $cohort = ($selectionConfig !== null && $selectionConfig->hasCohortConstraint())
            ? $selectionConfig->resolveCohort($model)
            : [];

        if ($action !== null && $action->hasCohortConstraint()) {
            $cohort = array_merge($cohort, $action->resolveCohort($model));
        }

        return $cohort;
    }

    /**
     * @param  array<string, mixed>  $expected
     * @param  array<string, mixed>  $actual
     */
    private static function cohortsMatch(array $expected, array $actual): bool
    {
        if (count($expected) !== count($actual)) {
            return false;
        }

        foreach ($expected as $key => $expectedVal) {
            $strKey = (string) $key;

            if (! array_key_exists($strKey, $actual) || $actual[$strKey] !== SelectionConfig::normalizeCohortValue($expectedVal)) {
                return false;
            }
        }

        return true;
    }
}
