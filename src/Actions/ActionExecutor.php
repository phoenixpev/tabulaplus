<?php

declare(strict_types=1);

namespace Tabula\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Tabula\AbstractTable;
use Tabula\Actions\DryRun\ActionDryRunExecutor;
use Tabula\Actions\DryRun\DryRunConfig;
use Tabula\Actions\DryRun\DryRunTokenCodec;
use Tabula\Actions\Merge\MergeRecordsExecutor;
use Tabula\Ai\AiActionResolver;
use Tabula\Ai\AiActionTokenCodec;
use Tabula\Ai\AiConfig;
use Tabula\Approvals\ApprovalEngine;
use Tabula\Automations\RowTriggers\RowTriggerEngine;
use Tabula\Columns\Column;
use Tabula\Components\ComponentInteractionResult;
use Tabula\Components\ExpandableRow;
use Tabula\DataSources\EloquentDataSource;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Enums\ActionType;
use Tabula\Enums\ExecutionMode;
use Tabula\Enums\RowTriggerEvent;
use Tabula\Events\TableActionExecuted;
use Tabula\Exceptions\AiProposalException;
use Tabula\Exceptions\ApprovalConflictException;
use Tabula\Exceptions\ApprovalSubmissionException;
use Tabula\Exceptions\InvalidDryRunTokenException;
use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\Exceptions\InvalidUndoTokenException;
use Tabula\Exceptions\MakerCheckerViolationException;
use Tabula\Exceptions\MergeConflictException;
use Tabula\Exports\ExportValueExtractor;
use Tabula\Filters\Filter;
use Tabula\History\ChangeHistoryConfig;
use Tabula\History\ChangeHistoryContext;
use Tabula\History\ChangeHistoryRecorder;
use Tabula\Http\Concerns\InteractsWithTableRequests;
use Tabula\Jobs\RunBulkActionJob;
use Tabula\Portals\PartnerPortalContext;
use Tabula\Portals\PartnerPortalScopeEnforcer;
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
use Tabula\Security\UnauthorizedMessageResolver;
use Tabula\Support\ScalarNormalizer;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\Tree\TreeReparentService;
use Tabula\Views\Modes\GanttView;
use Tabula\Views\Modes\TableViewMode;
use Tabula\Views\Modes\TreeGridView;
use Throwable;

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
        private readonly ?ActionDryRunExecutor $dryRunExecutor = null,
        private readonly ?AiActionTokenCodec $aiActionTokenCodec = null,
        private readonly ?AiActionResolver $aiActionResolver = null,
        private readonly ?RowLockManager $rowLockManager = null,
        private readonly ?PreferenceManager $preferenceManager = null,
        private readonly ?ChangeHistoryRecorder $changeHistoryRecorder = null,
        private readonly ?MergeRecordsExecutor $mergeExecutor = null,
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
            'undo' => PartnerPortalContext::isPortalRequest($request)
                ? $this->portalForbiddenResponse('operation_forbidden')
                : $this->executeUndo($table, $config, $request),
            default => throw ValidationException::withMessages([
                'scope' => ['Please choose a valid action scope.'],
            ]),
        };
    }

    public function findAction(AbstractTable $table, string $actionKey, ?string $scope = null, ?Request $request = null): ?Action
    {
        return self::resolveAction($table, $actionKey, $scope, $request);
    }

    public static function resolveAction(AbstractTable $table, string $actionKey, ?string $scope = null, ?Request $request = null): ?Action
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

        $portal = PartnerPortalContext::fromRequest($request);

        if ($portal !== null && ! $this->portalAllowsAction($portal, $action)) {
            return $this->portalForbiddenResponse('action_forbidden');
        }

        if (! PolicyResolver::authorizeAction($action, $table, $config, $request)) {
            throw UnauthorizedMessageResolver::exception($request, 'execute this action');
        }

        $rawInput = $this->extractInputArray($request);
        $validatedInput = $action->validateInput($rawInput, $request, $this->precognitionValidateOnly($request));

        if ($this->isPrecognition($request)) {
            return $this->precognitionSuccessResponse();
        }

        $request->attributes->set('tabula.table', $table);
        $request->attributes->set('tabula.config', $config);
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
        $portal = PartnerPortalContext::fromRequest($request);

        if ($portal !== null && $request->exists('select_all_matching') && ! in_array($request->input('select_all_matching'), [null, false, 0, '0', 'false', ''], true)) {
            return $this->portalForbiddenResponse('action_forbidden');
        }

        if ($request->exists('ai_action_token') && $request->input('ai_action_token') !== null) {
            if ($portal !== null) {
                return $this->portalForbiddenResponse('operation_forbidden');
            }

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
            return $this->unauthorizedResponse($request, 'access this row');
        }

        $action = $this->findAction($table, $actionKey, $scope, $request);

        if ($action === null && $scope !== 'detail') {
            return $this->notFoundResponse();
        }

        if ($portal !== null && $action !== null && ! $this->portalAllowsAction($portal, $action)) {
            return $this->portalForbiddenResponse('action_forbidden');
        }

        $dataSource = $table->dataSource();
        $isCustomDataSource = $dataSource !== null && ! $dataSource instanceof EloquentDataSource;
        $connName = null;

        if ($isCustomDataSource) {
            $model = $this->findAuthorizedTableRow($table, $config, $request, $decodedId, $scope);

            if ($model === null) {
                return $this->notFoundResponse();
            }
        } else {
            $query = $table->query();

            if ($portal !== null && $portal->config !== null) {
                (new PartnerPortalScopeEnforcer)->applyToQuery($query, $portal->grant, $portal->config, $request);
            }

            if ($action !== null && $action->includesTrashed() && $query->hasMacro('withTrashed')) {
                $query->withTrashed();
            }

            $qualifiedKey = $query->getModel()->qualifyColumn($config->getRowKey());
            $model = $query->where($qualifiedKey, $decodedId)->first();

            if (! $model instanceof Model && $action === null && $scope === 'detail' && $query->hasMacro('withTrashed')) {
                $trashedQuery = $table->query();

                if ($portal !== null && $portal->config !== null) {
                    (new PartnerPortalScopeEnforcer)->applyToQuery($trashedQuery, $portal->grant, $portal->config, $request);
                }

                $trashedQuery->withTrashed();
                $model = $trashedQuery->where($qualifiedKey, $decodedId)->first();
            }

            if (! $model instanceof Model) {
                return $this->notFoundResponse();
            }

            $connName = $query->getConnection()->getName();
        }

        if ($portal !== null && $portal->config !== null && ! (new PartnerPortalScopeEnforcer)->rowMatchesScope($model, $portal->grant, $portal->config)) {
            return $this->notFoundResponse();
        }

        if ($scope === 'detail') {
            $rowComponent = $table->rowComponent();

            if (! $rowComponent instanceof ExpandableRow) {
                return $this->notFoundResponse();
            }

            if (! PolicyResolver::authorizeExpandableRow($rowComponent, $table, $config, $request, $model)) {
                throw UnauthorizedMessageResolver::exception($request, 'view row details');
            }

            if ($action === null) {
                $detail = $rowComponent->buildDetail($model, $request);
                $action = $detail->findAction($actionKey);

                if ($action === null) {
                    return $this->notFoundResponse();
                }

                if ($portal !== null && ! $this->portalAllowsAction($portal, $action)) {
                    return $this->portalForbiddenResponse('action_forbidden');
                }

                if ($this->isModelSoftDeleted($model) && ! $action->includesTrashed()) {
                    return $this->notFoundResponse();
                }
            }
        }

        if ($action === null) {
            return $this->notFoundResponse();
        }

        if ($portal !== null && ! $this->portalAllowsAction($portal, $action)) {
            return $this->portalForbiddenResponse('action_forbidden');
        }

        $authCheck = PolicyResolver::inspectActionAuthorization($action, $table, $config, $request, $model);

        if (! $authCheck['allowed']) {
            $denialMessage = PolicyResolver::consumeLastDenialMessage($request) ?? $authCheck['message'];
            $failure = $action->resolveRowFailureReason($model, $request);

            if ($failure['code'] === 'maker_checker_violation') {
                return response()->json([
                    'message' => $failure['message'],
                    'code' => 'maker_checker_violation',
                ], 403);
            }

            if (
                $action instanceof ApprovalAction
                && $action->getChain() !== null
                && $failure['code'] === 'already_decided'
                && $action->isExplicitlyAuthorized($request, $model)
                && (! $config->usesPolicy() || $action->hasExplicitAuthorize() || ($ability = $action->getPolicyAbility()) === null || PolicyResolver::allows($request, $config, $table, $ability, $model))
            ) {
                ApprovalEngine::resolveInstance()->invalidateRequestCache($request);

                $freshRow = $model;

                if ($model instanceof Model) {
                    $eagerLoads = $this->resolveHistoryEagerLoads($table, TableBuilder::resolve($table, $config, $request));
                    $freshRow = ($eagerLoads !== [] ? $model->fresh($eagerLoads) : $model->fresh()) ?? $model;
                }

                return response()->json([
                    'message' => $failure['message'],
                    'code' => 'approval_state_conflict',
                    'row' => $this->serializeResultRow($table, $config, $freshRow, $request),
                ], 409);
            }

            if (
                $action instanceof SubmitForApprovalAction
                && in_array($failure['code'], ['already_submitted', 'ineligible'], true)
                && ($request->user() !== null || $action->hasExplicitAuthorize())
                && $action->isExplicitlyAuthorized($request, $model)
                && (! $config->usesPolicy() || PolicyResolver::allows($request, $config, $table, $action->getPolicyAbility() ?? 'submitForApproval', $model))
            ) {
                return response()->json([
                    'message' => $failure['message'],
                    'code' => $failure['code'],
                ], 422);
            }

            $postFailureDenial = PolicyResolver::consumeLastDenialMessage($request);
            $effectiveDenial = ($denialMessage !== null && trim($denialMessage) !== '')
                ? $denialMessage
                : $postFailureDenial;
            $denialException = ($effectiveDenial !== null && trim($effectiveDenial) !== '')
                ? new AuthorizationException($effectiveDenial)
                : null;

            throw UnauthorizedMessageResolver::exception($request, 'execute this action', $denialException);
        }

        $rawInput = $this->extractInputArray($request);
        $validatedInput = $action->validateInputForRow($rawInput, $request, $model, $this->precognitionValidateOnly($request));

        if ($this->isPrecognition($request)) {
            return $this->precognitionSuccessResponse();
        }

        $request->attributes->set('tabula.table', $table);
        $request->attributes->set('tabula.config', $config);
        $context = new ActionContext($table, $config, $request, $this->rowKeyEncoders);
        $historyPrep = $model instanceof Model
            ? $this->prepareActionHistorySnapshots($table, $config, [$model], $request)
            : null;
        $triggerSnapshots = ($model instanceof Model && $action->getType() !== ActionType::Download)
            ? $this->captureTriggerSnapshots($table, [$model])
            : [];

        try {
            $outcome = ChangeHistoryContext::suppressingObserver(
                $request,
                fn (): mixed => $this->runTransactional(
                    $action->isTransactional(),
                    static fn (): mixed => $action->execute($model, $validatedInput, $request, $context),
                    $connName,
                ),
            );
        } catch (ApprovalConflictException $e) {
            ApprovalEngine::resolveInstance()->invalidateRequestCache($request);

            $freshConflict = $e->freshModel;

            if ($freshConflict === null) {
                if ($model instanceof Model) {
                    $eagerLoads = $this->resolveHistoryEagerLoads($table, TableBuilder::resolve($table, $config, $request));
                    $freshConflict = ($eagerLoads !== [] ? $model->fresh($eagerLoads) : $model->fresh()) ?? $model;
                } else {
                    $freshConflict = $model;
                }
            }

            return response()->json([
                'message' => $e->getMessage(),
                'code' => $e->errorCode,
                'row' => $this->serializeResultRow($table, $config, $freshConflict, $request),
            ], 409);
        } catch (ApprovalSubmissionException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'code' => $e->errorCode,
            ], 422);
        } catch (MakerCheckerViolationException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'code' => $e->errorCode,
            ], 403);
        } catch (MergeConflictException $e) {
            ApprovalEngine::resolveInstance()->invalidateRequestCache($request);

            return $e->toResponse();
        }

        TableQueryEngine::markFreshWriteSession($request, $table, $config);

        if ($historyPrep !== null && $model instanceof Model) {
            $snap = $historyPrep['snapshots'][(string) $model->getKey()] ?? null;

            if ($snap !== null) {
                $this->recordExecutedModelHistory(
                    recorder: $historyPrep['recorder'],
                    table: $table,
                    config: $config,
                    builder: $historyPrep['builder'],
                    action: $action,
                    model: $model,
                    beforeSnapshot: $snap,
                    event: 'action',
                    validatedInput: $validatedInput,
                    request: $request,
                    meta: ['scope' => $scope],
                    outcome: $outcome,
                );
            }
        }

        if ($triggerSnapshots !== [] && $model instanceof Model) {
            $this->dispatchTriggerMutations($table, $config, $triggerSnapshots, [$model], $request);
        }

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
        $portal = PartnerPortalContext::fromRequest($request);

        if ($portal !== null && $request->exists('select_all_matching') && ! in_array($request->input('select_all_matching'), [null, false, 0, '0', 'false', ''], true)) {
            return $this->portalForbiddenResponse('action_forbidden');
        }

        if ($request->exists('ai_action_token') && $request->input('ai_action_token') !== null) {
            if ($portal !== null) {
                return $this->portalForbiddenResponse('operation_forbidden');
            }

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

        if ($portal !== null && (! $portal->allowsBulkActions() || ! $this->portalAllowsAction($portal, $action))) {
            return $this->portalForbiddenResponse('action_forbidden');
        }

        if (! PolicyResolver::authorizeAction($action, $table, $config, $request)) {
            throw UnauthorizedMessageResolver::exception($request, 'execute this action');
        }

        $isCustomDataSource = $this->isCustomDataSource($table);

        if ($action instanceof MergeRecordsAction) {
            if ($isCustomDataSource) {
                return $this->unsupportedDataSourceResponse();
            }

            return $this->resolveMergeExecutor()->commit($table, $config, $action, $request);
        }

        $rawInput = $this->extractInputArray($request);
        $validatedInput = $action->validateInput($rawInput, $request, $this->precognitionValidateOnly($request));

        if ($this->isPrecognition($request)) {
            return $this->precognitionSuccessResponse();
        }

        $selectAllMatching = (bool) $request->boolean('select_all_matching', false);

        if ($isCustomDataSource && $selectAllMatching) {
            return $this->unsupportedDataSourceResponse();
        }

        $selectionConfig = $config->getSelectionConfig();
        $verifiedToken = null;

        if ($action instanceof BulkAction && $action->hasDryRun()) {
            $dryRunCheck = $this->verifyDryRunTokenBeforeTarget($table, $action, $validatedInput, $request);

            if ($dryRunCheck instanceof Response) {
                return $dryRunCheck;
            }

            $verifiedToken = $dryRunCheck;
        }

        if ($selectAllMatching) {
            return $this->executeSelectAllMatchingBulk($table, $config, $selectionConfig, $action, $validatedInput, $request, $verifiedToken);
        }

        return $this->executeExplicitKeysBulk($table, $config, $selectionConfig, $action, $validatedInput, $request, $verifiedToken);
    }

    /**
     * @param  array<string, mixed>  $validatedInput
     * @param  array{
     *     v: int,
     *     iat: int,
     *     exp: int,
     *     eligible_count: int,
     *     selection_hash: string,
     *     input_hash: string,
     *     state_hash: string,
     *     can_execute: bool,
     *     is_sampled: bool,
     *     evaluation_mode: string,
     * }|null  $verifiedToken
     */
    private function executeExplicitKeysBulk(
        AbstractTable $table,
        TableConfig $config,
        ?SelectionConfig $selectionConfig,
        Action $action,
        array $validatedInput,
        Request $request,
        ?array $verifiedToken = null,
    ): Response {
        if ($this->isCustomDataSource($table)) {
            return $this->unsupportedDataSourceResponse();
        }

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
                return $this->unauthorizedResponse($request, 'access this row');
            }
        }

        $uniqueIds = array_values(array_unique($decodedIds));
        $rowKeyCol = $config->getRowKey();
        $verification = null;

        if ($verifiedToken !== null && $action instanceof BulkAction && $action->hasDryRun()) {
            $dryRunConfig = $action->getDryRunConfig();

            if ($dryRunConfig !== null) {
                $driftResponse = $this->verifyDryRunStateAndSelection(
                    table: $table,
                    config: $config,
                    action: $action,
                    dryRunConfig: $dryRunConfig,
                    request: $request,
                    validatedInput: $validatedInput,
                    selectAllMatching: false,
                    explicitIds: $uniqueIds,
                    excludedIds: [],
                    cohort: null,
                    state: null,
                    verifiedToken: $verifiedToken,
                );

                if ($driftResponse instanceof Response) {
                    return $driftResponse;
                }

                $verification = $driftResponse;
            }
        }

        $query = $table->query();
        $portal = PartnerPortalContext::fromRequest($request);

        if ($portal !== null && $portal->config !== null) {
            (new PartnerPortalScopeEnforcer)->applyToQuery($query, $portal->grant, $portal->config, $request);
        }

        if ($action->includesTrashed() && $query->hasMacro('withTrashed')) {
            $query->withTrashed();
        }

        $qualifiedKey = $query->getModel()->qualifyColumn($rowKeyCol);
        $reusedVerifiedModels = $verification !== null && $verification['models'] instanceof EloquentCollection;

        if ($reusedVerifiedModels) {
            /** @var EloquentCollection<int, Model> $models */
            $models = $verification['models'];
        } else {
            /** @var EloquentCollection<int, Model> $models */
            $models = $this->loadExplicitExecutionModels($query, $qualifiedKey, $uniqueIds, $rowKeyCol);

            if ($models->count() < count($uniqueIds)) {
                return $this->notFoundResponse();
            }
        }

        if ($portal !== null && $portal->config !== null) {
            $scopeEnforcer = new PartnerPortalScopeEnforcer;

            foreach ($models as $candidateModel) {
                if (! $scopeEnforcer->rowMatchesScope($candidateModel, $portal->grant, $portal->config)) {
                    return $this->notFoundResponse();
                }
            }
        }

        $skipsIneligible = $action instanceof BulkAction && $action->skipsIneligible();
        $allowPartial = $action->allowsPartialFailures();
        $context = new ActionContext($table, $config, $request, $this->rowKeyEncoders);

        if ($reusedVerifiedModels) {
            if ($skipsIneligible) {
                $verifiedEligibleIds = $verification['eligible_ids'] ?? [];
                $eligibleLookup = [];

                foreach ($verifiedEligibleIds as $eligibleId) {
                    $eligibleLookup['k:'.(string) $eligibleId] = true;
                }

                $eligibleModels = [];

                foreach ($models as $model) {
                    $rawId = data_get($model, $rowKeyCol);
                    $idKey = 'k:'.(is_int($rawId) || is_string($rawId) ? (string) $rawId : (string) $rawId);

                    if (isset($eligibleLookup[$idKey])) {
                        $eligibleModels[] = $model;
                    }
                }

                if ($eligibleModels === []) {
                    $noEligibleMsg = trans('tabula::tabula.dry_run.errors.no_eligible_rows');

                    return response()->json([
                        'message' => $noEligibleMsg,
                        'code' => 'no_eligible_rows',
                        'errors' => [
                            'keys' => [$noEligibleMsg],
                        ],
                    ], 422);
                }

                $models = $query->getModel()->newCollection($eligibleModels);
                $uniqueIds = array_values($verifiedEligibleIds);
            }
        } elseif ($skipsIneligible) {
            $explicitState = new TableQueryState(timezone: $config->resolveTimezone($request));
            $queryContext = self::buildQueryContext($table, $config, $explicitState, $request);
            $table->afterPaginate($models, $queryContext);
            $table->authorizeMany($models, $request);

            $dryRunExecutor = $this->resolveDryRunExecutor();
            $dryRunConfig = $action->getDryRunConfig();
            $skippedBuckets = [];
            $skippedCount = 0;
            $unauthorizedCount = 0;
            $eligibleIds = [];
            $eligibleModels = [];
            $sampleModels = [];
            $expectedSelectionCohort = null;
            $expectedActionCohort = null;

            $dryRunExecutor->classifyChunk(
                chunk: $models,
                table: $table,
                config: $config,
                selectionConfig: $selectionConfig,
                action: $action,
                dryRunConfig: $dryRunConfig,
                validatedInput: $validatedInput,
                request: $request,
                selectAllMatching: false,
                targetCohort: null,
                rowKey: $rowKeyCol,
                skippedBuckets: $skippedBuckets,
                skippedCount: $skippedCount,
                unauthorizedCount: $unauthorizedCount,
                eligibleIds: $eligibleIds,
                eligibleModels: $eligibleModels,
                sampleModels: $sampleModels,
                sampleLimit: 0,
                expectedSelectionCohort: $expectedSelectionCohort,
                expectedActionCohort: $expectedActionCohort,
                collectModels: true,
            );

            if ($eligibleModels === []) {
                if ($unauthorizedCount === $models->count()) {
                    throw UnauthorizedMessageResolver::exception($request, 'execute this action');
                }

                $noEligibleMsg = trans('tabula::tabula.dry_run.errors.no_eligible_rows');

                return response()->json([
                    'message' => $noEligibleMsg,
                    'code' => 'no_eligible_rows',
                    'errors' => [
                        'keys' => [$noEligibleMsg],
                    ],
                ], 422);
            }

            $models = $query->getModel()->newCollection($eligibleModels);
            $uniqueIds = $eligibleIds;
        } else {
            $table->authorizeMany($models, $request);

            $unselectableKeys = [];
            $ineligibleKeys = [];

            foreach ($models as $model) {
                $encoded = null;

                if ($selectionConfig !== null && ! $selectionConfig->isRowSelectable($model, $request)) {
                    $encoded = $context->encodeRowKey($model);
                    $unselectableKeys[] = $encoded;
                }

                if (! $allowPartial) {
                    if (! $action->isRowEligible($model, $request)) {
                        $encoded ??= $context->encodeRowKey($model);
                        $ineligibleKeys[] = $encoded;
                    }

                    if (! PolicyResolver::authorizeAction($action, $table, $config, $request, $model)) {
                        throw UnauthorizedMessageResolver::exception($request, 'execute this action');
                    }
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

        if ($portal === null && $this->shouldQueueBulk($action, $totalRows)) {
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

        $request->attributes->set('tabula.table', $table);
        $request->attributes->set('tabula.config', $config);
        $connectionName = $query->getConnection()->getName();
        $batchId = (string) Str::ulid();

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

        if ($allowPartial) {
            $triggerSnapshots = $this->captureTriggerSnapshots($table, $models);
            $summary = $this->executeRowsWithPartialFailures(
                table: $table,
                config: $config,
                action: $action,
                models: $models,
                validatedInput: $validatedInput,
                request: $request,
                context: $context,
                connectionName: $connectionName,
                batchId: $batchId,
            );
            $result = $this->synthesizePartialFailureResult($summary);

            TableQueryEngine::markFreshWriteSession($request, $table, $config);

            if ($triggerSnapshots !== [] && $summary['affected_keys'] !== []) {
                $succeededModels = $this->filterModelsByEncodedKeys($models, $summary['affected_keys'], $context);
                $this->dispatchTriggerMutations($table, $config, $triggerSnapshots, $succeededModels, $request);
            }

            $this->dispatchActionExecuted($table, $action->getKey(), 'bulk', $summary['succeeded'], $summary['affected_keys'], $changedFields, $request);

            return $this->serializeActionResult($table, $config, $action, $result, $request);
        }

        $historyPrep = $this->prepareActionHistorySnapshots($table, $config, $models, $request);
        $triggerSnapshots = $this->captureTriggerSnapshots($table, $models);

        try {
            $outcome = ChangeHistoryContext::suppressingObserver(
                $request,
                fn (): mixed => $this->runTransactional(
                    $action->isTransactional(),
                    static fn (): mixed => $action->execute($models, $validatedInput, $request, $context),
                    $connectionName,
                ),
            );
        } catch (MergeConflictException $e) {
            ApprovalEngine::resolveInstance()->invalidateRequestCache($request);

            return $e->toResponse();
        }
        $result = $outcome instanceof ActionResult ? $outcome : ActionResult::success();

        TableQueryEngine::markFreshWriteSession($request, $table, $config);

        if ($historyPrep !== null) {
            $this->recordExecutedBatchHistory(
                historyPrep: $historyPrep,
                table: $table,
                config: $config,
                action: $action,
                models: $models,
                event: 'bulk_action',
                validatedInput: $validatedInput,
                request: $request,
                batchId: $batchId,
                outcome: $outcome,
            );
        }

        if ($triggerSnapshots !== []) {
            $this->dispatchTriggerMutations($table, $config, $triggerSnapshots, $models, $request);
        }

        $this->dispatchActionExecuted($table, $action->getKey(), 'bulk', $totalRows, $affectedKeys, $changedFields, $request);

        return $this->serializeActionResult($table, $config, $action, $result, $request);
    }

    /**
     * @param  array<string, mixed>  $validatedInput
     * @param  array{
     *     v: int,
     *     iat: int,
     *     exp: int,
     *     eligible_count: int,
     *     selection_hash: string,
     *     input_hash: string,
     *     state_hash: string,
     *     can_execute: bool,
     *     is_sampled: bool,
     *     evaluation_mode: string,
     * }|null  $verifiedToken
     */
    private function executeSelectAllMatchingBulk(
        AbstractTable $table,
        TableConfig $config,
        ?SelectionConfig $selectionConfig,
        Action $action,
        array $validatedInput,
        Request $request,
        ?array $verifiedToken = null,
    ): Response {
        if (PartnerPortalContext::isPortalRequest($request)) {
            return $this->portalForbiddenResponse('action_forbidden');
        }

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
                    return $this->unauthorizedResponse($request, 'access this row');
                }
            }
        }

        $cohort = $request->input('cohort');

        if ($cohort !== null && ! is_array($cohort)) {
            throw ValidationException::withMessages([
                'cohort' => ['The cohort must be an object.'],
            ]);
        }

        $normalizedCohort = is_array($cohort) ? $cohort : null;
        $uniqueExcludedIds = array_values(array_unique($excludedIds));
        $this->assertValidCohortKeys($selectionConfig, $action, $normalizedCohort);

        $queryContext = $this->buildActionQueryContext($table, $config, $state, $request);
        $query = $this->buildBulkTargetQuery(
            table: $table,
            config: $config,
            queryContext: $queryContext,
            engine: $this->engine,
            action: $action,
            selectAllMatching: true,
            rawIds: [],
            excludedIds: $uniqueExcludedIds,
            cohort: $normalizedCohort,
            forceWriteConnection: true,
        );

        $rowKey = $config->getRowKey();
        $qualifiedKey = $query->getModel()->qualifyColumn($rowKey);
        $allowPartial = $action->allowsPartialFailures();
        $eligibleIds = null;
        $actualCount = null;

        if ($verifiedToken !== null && $action instanceof BulkAction && $action->hasDryRun()) {
            $dryRunConfig = $action->getDryRunConfig();

            if ($dryRunConfig !== null) {
                $verification = $this->verifyDryRunStateAndSelection(
                    table: $table,
                    config: $config,
                    action: $action,
                    dryRunConfig: $dryRunConfig,
                    request: $request,
                    validatedInput: $validatedInput,
                    selectAllMatching: true,
                    explicitIds: [],
                    excludedIds: $uniqueExcludedIds,
                    cohort: $normalizedCohort,
                    state: $state,
                    verifiedToken: $verifiedToken,
                );

                if ($verification instanceof Response) {
                    return $verification;
                }

                if (! $verification['is_sampled']) {
                    $eligibleIds = $verification['eligible_ids'];
                    $actualCount = $verification['eligible_count'];
                } else {
                    // Capped dry-run previews execute across the full uncapped matching set.
                    $eligibleIds = $this->resolveDryRunExecutor()->collectAllEligibleIds(
                        table: $table,
                        config: $config,
                        action: $action,
                        dryRunConfig: $dryRunConfig,
                        request: $request,
                        validatedInput: $validatedInput,
                        excludedIds: $uniqueExcludedIds,
                        cohort: $normalizedCohort,
                        state: $state,
                        useReadConnection: false,
                    );
                    $actualCount = count($eligibleIds);
                }
            }
        }

        if ($actualCount === null) {
            $needsRowFiltering = ($selectionConfig !== null && ($selectionConfig->hasSelectablePredicate() || $selectionConfig->hasClosureCohort()))
                || (! $allowPartial && $action->hasEligiblePredicate())
                || $action->hasClosureCohort();

            if ($needsRowFiltering) {
                $eligibleIds = [];
                (clone $query)->chunkById(max(1, $action->getChunkSize()), function (EloquentCollection $chunk) use (
                    $table,
                    $config,
                    $request,
                    $selectionConfig,
                    $action,
                    $normalizedCohort,
                    $rowKey,
                    $allowPartial,
                    &$eligibleIds,
                ): void {
                    $filtered = $this->filterEligibleChunk(
                        chunk: $chunk,
                        request: $request,
                        selectionConfig: $selectionConfig,
                        action: $action,
                        targetCohort: $normalizedCohort,
                        table: $table,
                        config: $config,
                        skipActionEligibilityAndAuth: $allowPartial,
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

        $portal = PartnerPortalContext::fromRequest($request);

        if ($portal !== null && $portal->config !== null) {
            (new PartnerPortalScopeEnforcer)->applyToQuery($executionQuery, $portal->grant, $portal->config, $request);
        }

        $request->attributes->set('tabula.table', $table);
        $request->attributes->set('tabula.config', $config);
        $connectionName = $this->resolveTransactionConnectionName($table);
        $batchId = (string) Str::ulid();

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

        if ($allowPartial) {
            $aggregate = [
                'succeeded' => 0,
                'failed' => 0,
                'total' => 0,
                'affected_keys' => [],
                'failures' => [],
                'truncated_failure_count' => 0,
            ];

            $executionQuery->chunkById(max(1, $action->getChunkSize()), function (EloquentCollection $chunk) use (
                $table,
                $config,
                $queryContext,
                $request,
                $action,
                $validatedInput,
                $context,
                $connectionName,
                $batchId,
                &$aggregate,
            ): void {
                $table->afterPaginate($chunk, $queryContext);
                $table->authorizeMany($chunk, $request);

                $triggerSnapshots = $this->captureTriggerSnapshots($table, $chunk);
                $chunkSummary = $this->executeRowsWithPartialFailures(
                    table: $table,
                    config: $config,
                    action: $action,
                    models: $chunk,
                    validatedInput: $validatedInput,
                    request: $request,
                    context: $context,
                    connectionName: $connectionName,
                    inlineFailureLimit: max(0, 100 - count($aggregate['failures'])),
                    batchId: $batchId,
                );

                if ($triggerSnapshots !== [] && $chunkSummary['affected_keys'] !== []) {
                    $succeededModels = $this->filterModelsByEncodedKeys($chunk, $chunkSummary['affected_keys'], $context);
                    $this->dispatchTriggerMutations($table, $config, $triggerSnapshots, $succeededModels, $request);
                }

                $aggregate = $this->mergePartialFailureSummaries($aggregate, $chunkSummary);
            }, $qualifiedKey, $rowKey);

            TableQueryEngine::markFreshWriteSession($request, $table, $config);

            $finalResult = $this->synthesizePartialFailureResult($aggregate);
            $this->dispatchActionExecuted($table, $action->getKey(), 'bulk', $aggregate['succeeded'], $aggregate['affected_keys'], $changedFields, $request);

            return $this->serializeActionResult($table, $config, $action, $finalResult, $request);
        }

        try {
            $executionQuery->chunkById(max(1, $action->getChunkSize()), function (EloquentCollection $chunk) use (
                $table,
                $config,
                $queryContext,
                $request,
                $action,
                $validatedInput,
                $context,
                $connectionName,
                $batchId,
                &$processed,
                &$affectedKeys,
                &$lastResult,
            ): void {
                $this->authorizeBulkModels($table, $config, $queryContext, $action, $chunk, $request);
                $historyPrep = $this->prepareActionHistorySnapshots($table, $config, $chunk, $request);
                $triggerSnapshots = $this->captureTriggerSnapshots($table, $chunk);

                $outcome = ChangeHistoryContext::suppressingObserver(
                    $request,
                    fn (): mixed => $this->runTransactional(
                        $action->isTransactional(),
                        static fn (): mixed => $action->execute($chunk, $validatedInput, $request, $context),
                        $connectionName,
                    ),
                );

                if ($outcome instanceof ActionResult) {
                    $lastResult = $outcome;
                }

                if ($historyPrep !== null) {
                    $this->recordExecutedBatchHistory(
                        historyPrep: $historyPrep,
                        table: $table,
                        config: $config,
                        action: $action,
                        models: $chunk,
                        event: 'bulk_action',
                        validatedInput: $validatedInput,
                        request: $request,
                        batchId: $batchId,
                        outcome: $outcome,
                    );
                }

                if ($triggerSnapshots !== []) {
                    $this->dispatchTriggerMutations($table, $config, $triggerSnapshots, $chunk, $request);
                }

                foreach ($chunk as $model) {
                    $affectedKeys[] = $context->encodeRowKey($model);
                }

                $processed += $chunk->count();
            }, $qualifiedKey, $rowKey);
        } catch (MergeConflictException $e) {
            ApprovalEngine::resolveInstance()->invalidateRequestCache($request);

            return $e->toResponse();
        }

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

        $undoViewMode = $this->resolveViewModeForUndo($table, $entry['action_key'], $request);
        $handler = $this->resolveUndoHandler($table, $entry['action_key'], $entry['column_key'], $entry['handler'], $request, $entry['payload'], $undoViewMode);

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

        $resultRow = $result->getRow();
        $serializationContext = null;

        if ($undoViewMode !== null) {
            if ($undoViewMode instanceof GanttView && $resultRow instanceof Model) {
                $undoViewMode->reloadModelRelations($resultRow, $config->getRowKey());
            }

            $serializationContext = $this->buildViewModeUndoSerializationContext($table, $config, $request, $undoViewMode);
        }

        $serializedRow = $this->serializeResultRow($table, $config, $resultRow, $request, $serializationContext);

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
        ?TableViewMode $resolvedViewMode = null,
    ): ?\Closure {
        if ($actionKey === 'tree:reparent') {
            if ($handlerName === 'restore_parent') {
                return fn (array $payload, Request $req, ActionContext $ctx): ComponentInteractionResult => $this->resolveTreeReparentService()
                    ->executeRestoreUndo($ctx->table, $ctx->config, $payload, $req);
            }

            $builder = TableBuilder::resolve($table, $table->resolveConfig(), $request);

            foreach ($builder->viewModes() as $viewMode) {
                if ($viewMode instanceof TreeGridView && $viewMode->isAuthorized($request)) {
                    return $viewMode->getUndoHandler($handlerName);
                }
            }

            return null;
        }

        if (str_starts_with($actionKey, 'view_mode:')) {
            $viewMode = $resolvedViewMode ?? $this->resolveViewModeForUndo($table, $actionKey, $request);

            return $viewMode?->getUndoHandler($handlerName);
        }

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

                    if ($this->isCustomDataSource($table)) {
                        $model = $this->findAuthorizedTableRow($table, $config, $request, $decodedId, 'action');
                    } else {
                        $query = $table->query();

                        if ($query->hasMacro('withTrashed')) {
                            $query->withTrashed();
                        }

                        $model = $query->where($query->getModel()->qualifyColumn($config->getRowKey()), $decodedId)->first();
                    }

                    if ($model !== null) {
                        $action = $rowComponent->buildDetail($model, $request)->findAction($actionKey);
                    }
                } catch (InvalidRowKeyException) {
                    return null;
                }
            }
        }

        return $action?->getUndoHandler($handlerName);
    }

    private function isModelSoftDeleted(mixed $model): bool
    {
        return $model instanceof Model && method_exists($model, 'trashed') && (bool) $model->trashed();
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
        bool $forceWriteConnection = false,
        array $hiddenColumnKeys = [],
    ): Builder {
        return self::buildTargetQuery(
            table: $table,
            config: $config,
            queryContext: $queryContext,
            engine: $engine,
            action: $action,
            selectAllMatching: $selectAllMatching,
            rawIds: $rawIds,
            excludedIds: $excludedIds,
            cohort: $cohort,
            forceWriteConnection: $forceWriteConnection,
            hiddenColumnKeys: $hiddenColumnKeys,
        );
    }

    /**
     * @param  list<string|int>  $rawIds
     * @param  list<string|int>  $excludedIds
     * @param  array<string, mixed>|null  $cohort
     * @param  list<string>  $hiddenColumnKeys
     * @return Builder<Model>
     */
    public static function buildTargetQuery(
        AbstractTable $table,
        TableConfig $config,
        TableQueryContext $queryContext,
        TableQueryEngine $engine,
        ?Action $action,
        bool $selectAllMatching,
        array $rawIds,
        array $excludedIds,
        ?array $cohort,
        bool $forceWriteConnection = false,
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

            if (count($rawIds) > 500 && self::allIntegers($rawIds)) {
                /** @var list<int> $intIds */
                $intIds = $rawIds;

                return $query->whereIntegerInRaw($qualifiedKey, $intIds);
            }

            return $query->whereIn($qualifiedKey, $rawIds);
        }

        $query = $engine->buildScopedQuery(
            $queryContext,
            forListing: false,
            hiddenColumnKeys: $hiddenColumnKeys,
            forceWriteConnection: $forceWriteConnection,
        );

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
        bool $skipActionEligibilityAndAuth = false,
    ): EloquentCollection {
        /** @var EloquentCollection<int, Model> $filtered */
        $filtered = $chunk->filter(static function (Model $model) use ($request, $selectionConfig, $action, $targetCohort, $table, $config, $skipActionEligibilityAndAuth): bool {
            if ($selectionConfig !== null && ! $selectionConfig->isRowSelectable($model, $request)) {
                return false;
            }

            if (! $skipActionEligibilityAndAuth && $action !== null && ! $action->isRowEligible($model, $request)) {
                return false;
            }

            if (! $skipActionEligibilityAndAuth && $action !== null) {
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

    /**
     * Execute each row inside an isolated transaction (or lock-free external flow), collecting per-row failures.
     *
     * @param  iterable<int, Model>  $models
     * @param  array<string, mixed>  $validatedInput
     * @return array{
     *     succeeded: int,
     *     failed: int,
     *     total: int,
     *     affected_keys: list<string>,
     *     failures: list<array{row_key: string, label: string, code: string, message: string}>,
     *     truncated_failure_count: int,
     * }
     */
    public function executeRowsWithPartialFailures(
        AbstractTable $table,
        TableConfig $config,
        Action $action,
        iterable $models,
        array $validatedInput,
        Request $request,
        ActionContext $context,
        ?string $connectionName,
        int $inlineFailureLimit = 100,
        ?string $batchId = null,
    ): array {
        $request->attributes->set('tabula.table', $table);
        $request->attributes->set('tabula.config', $config);
        $succeeded = 0;
        $failed = 0;
        $total = 0;
        $affectedKeys = [];
        $failures = [];
        $truncated = 0;
        $effectiveBatchId = $batchId ?? (string) Str::ulid();
        $historyConfig = $config->getChangeHistoryConfig();
        $historyRecorder = ($historyConfig instanceof ChangeHistoryConfig && $historyConfig->shouldRecordTabulaWrites())
            ? $this->resolveChangeHistoryRecorder()
            : null;
        $shouldRecordHistory = $historyRecorder !== null && $historyRecorder->shouldRecord($table, $config);
        $historyBuilder = $shouldRecordHistory ? TableBuilder::resolve($table, $config, $request) : null;

        if ($historyBuilder !== null) {
            $eagerLoads = $this->resolveHistoryEagerLoads($table, $historyBuilder);
            $this->ensureModelsHaveRelations($models, $eagerLoads);
        }

        /** @var list<array{model: Model, beforeSnapshot: array<string, mixed>, rowInput: array<string, mixed>, outcome: mixed}> $pendingHistory */
        $pendingHistory = [];

        $pushFailure = static function (string $rowKey, string $label, string $code, string $message) use (
            &$failed,
            &$failures,
            &$truncated,
            $inlineFailureLimit,
        ): void {
            $failed++;

            if (count($failures) < $inlineFailureLimit) {
                $failures[] = [
                    'row_key' => $rowKey,
                    'label' => $label,
                    'code' => $code,
                    'message' => $message,
                ];
            } else {
                $truncated++;
            }
        };

        foreach ($models as $model) {
            if (! $model instanceof Model) {
                continue;
            }

            $total++;
            $encodedKey = $context->encodeRowKey($model);
            $label = $this->resolveRowDisplayLabel($model);

            if (! $action->isRowEligible($model, $request)) {
                $reason = $action->resolveRowFailureReason($model, $request);
                $pushFailure($encodedKey, $label, $reason['code'], $reason['message']);

                continue;
            }

            $authCheck = PolicyResolver::inspectActionAuthorization($action, $table, $config, $request, $model);

            if (! $authCheck['allowed']) {
                $denialMessage = PolicyResolver::consumeLastDenialMessage($request) ?? $authCheck['message'];
                $reason = $action->resolveRowFailureReason($model, $request);
                $hasDenialMessage = $denialMessage !== null && trim($denialMessage) !== '';
                $message = ($reason['code'] === 'unauthorized' || $hasDenialMessage)
                    ? UnauthorizedMessageResolver::resolve(
                        $request,
                        'execute this action',
                        $hasDenialMessage ? new AuthorizationException($denialMessage) : null,
                    )
                    : $reason['message'];
                $pushFailure($encodedKey, $label, $hasDenialMessage ? 'unauthorized' : $reason['code'], $message);

                continue;
            }

            $beforeSnapshot = ($shouldRecordHistory && $historyConfig !== null && $historyRecorder !== null && $historyBuilder !== null)
                ? $historyRecorder->snapshotModel($table, $config, $historyConfig, $model, $request, $historyBuilder)
                : null;

            try {
                $rowInput = $action->validateInputForRow($validatedInput, $request, $model);

                $outcome = ChangeHistoryContext::suppressingObserver(
                    $request,
                    fn (): mixed => $this->runTransactional(
                        $action->isTransactional(),
                        static fn (): mixed => $action->execute($model, $rowInput, $request, $context),
                        $connectionName,
                    ),
                );

                if ($beforeSnapshot !== null) {
                    $pendingHistory[] = [
                        'model' => $model,
                        'beforeSnapshot' => $beforeSnapshot,
                        'rowInput' => $rowInput,
                        'outcome' => $outcome,
                    ];
                }

                $succeeded++;
                $affectedKeys[] = $encodedKey;
            } catch (MakerCheckerViolationException $e) {
                $pushFailure($encodedKey, $label, 'maker_checker_violation', $e->getMessage());
            } catch (ApprovalConflictException $e) {
                $pushFailure($encodedKey, $label, 'already_decided', $e->getMessage());
            } catch (ApprovalSubmissionException $e) {
                $pushFailure($encodedKey, $label, $e->errorCode, $e->getMessage());
            } catch (AuthorizationException $e) {
                $resolvedMessage = UnauthorizedMessageResolver::resolve($request, 'execute this action', $e);
                $reason = $action->resolveRowFailureReason($model, $request);
                $message = $reason['code'] === 'unauthorized'
                    ? $resolvedMessage
                    : ($e->getMessage() !== '' ? $e->getMessage() : $reason['message']);
                $pushFailure($encodedKey, $label, $reason['code'], $message);
            } catch (ValidationException $e) {
                $pushFailure($encodedKey, $label, 'ineligible', $e->getMessage());
            } catch (MergeConflictException $e) {
                ApprovalEngine::resolveInstance()->invalidateRequestCache($request);
                $pushFailure($encodedKey, $label, $e->errorCode, $e->getMessage());
            } catch (Throwable $e) {
                $code = ($action instanceof SubmitForApprovalAction || $action instanceof WithdrawApprovalAction)
                    ? 'external_driver_error'
                    : 'conflict';
                $pushFailure($encodedKey, $label, $code, $e->getMessage());
            }
        }

        if ($pendingHistory !== [] && $historyRecorder !== null && $historyBuilder !== null) {
            $reloadedById = $this->reloadModelsForHistory(
                $table,
                $historyBuilder,
                array_column($pendingHistory, 'model'),
                $request,
                $action,
            );

            foreach ($pendingHistory as $entry) {
                $idKey = (string) $entry['model']->getKey();
                $this->recordExecutedModelHistory(
                    recorder: $historyRecorder,
                    table: $table,
                    config: $config,
                    builder: $historyBuilder,
                    action: $action,
                    model: $entry['model'],
                    beforeSnapshot: $entry['beforeSnapshot'],
                    event: 'bulk_action',
                    validatedInput: $entry['rowInput'],
                    request: $request,
                    batchId: $effectiveBatchId,
                    outcome: $entry['outcome'],
                    afterModel: $reloadedById[$idKey] ?? false,
                );
            }
        }

        return [
            'succeeded' => $succeeded,
            'failed' => $failed,
            'total' => $total,
            'affected_keys' => $affectedKeys,
            'failures' => $failures,
            'truncated_failure_count' => $truncated,
        ];
    }

    /**
     * @param  array{
     *     succeeded: int,
     *     failed: int,
     *     total: int,
     *     affected_keys: list<string>,
     *     failures: list<array{row_key: string, label: string, code: string, message: string}>,
     *     truncated_failure_count: int,
     * }  $base
     * @param  array{
     *     succeeded: int,
     *     failed: int,
     *     total: int,
     *     affected_keys: list<string>,
     *     failures: list<array{row_key: string, label: string, code: string, message: string}>,
     *     truncated_failure_count: int,
     * }  $chunk
     * @return array{
     *     succeeded: int,
     *     failed: int,
     *     total: int,
     *     affected_keys: list<string>,
     *     failures: list<array{row_key: string, label: string, code: string, message: string}>,
     *     truncated_failure_count: int,
     * }
     */
    public function mergePartialFailureSummaries(array $base, array $chunk): array
    {
        $failures = $base['failures'];
        $truncated = $base['truncated_failure_count'] + $chunk['truncated_failure_count'];

        foreach ($chunk['failures'] as $item) {
            if (count($failures) < 100) {
                $failures[] = $item;
            } else {
                $truncated++;
            }
        }

        return [
            'succeeded' => $base['succeeded'] + $chunk['succeeded'],
            'failed' => $base['failed'] + $chunk['failed'],
            'total' => $base['total'] + $chunk['total'],
            'affected_keys' => array_merge($base['affected_keys'], $chunk['affected_keys']),
            'failures' => $failures,
            'truncated_failure_count' => $truncated,
        ];
    }

    /**
     * @param  array{
     *     succeeded: int,
     *     failed: int,
     *     total: int,
     *     affected_keys: list<string>,
     *     failures: list<array{row_key: string, label: string, code: string, message: string}>,
     *     truncated_failure_count: int,
     * }  $summary
     */
    public function synthesizePartialFailureResult(array $summary): ActionResult
    {
        $succeeded = $summary['succeeded'];
        $failed = $summary['failed'];
        $total = $summary['total'];

        $meta = [
            'succeeded_count' => $succeeded,
            'failed_count' => $failed,
            'total_count' => $total,
            'partial_failures' => $summary['failures'],
        ];

        if ($summary['truncated_failure_count'] > 0) {
            $meta['truncated_failure_count'] = $summary['truncated_failure_count'];
        }

        if ($failed === 0) {
            return ActionResult::success("Processed {$succeeded} record(s).")
                ->clearSelection()
                ->refreshTable()
                ->meta($meta);
        }

        if ($succeeded > 0) {
            return ActionResult::warning(trans('tabula::tabula.approvals.partial_failure_warning', [
                'succeeded' => $succeeded,
                'total' => $total,
                'failed' => $failed,
            ]))
                ->clearSelection()
                ->refreshTable()
                ->meta($meta);
        }

        return ActionResult::error(trans('tabula::tabula.approvals.partial_failure_error', [
            'failed' => $failed,
        ]))
            ->clearSelection()
            ->refreshTable()
            ->meta($meta);
    }

    private function resolveRowDisplayLabel(Model $model): string
    {
        foreach (['order_number', 'title', 'name', 'label', 'reference'] as $attr) {
            $val = $model->getAttribute($attr);

            if (is_string($val) && $val !== '') {
                return $val;
            }
        }

        return '#'.(string) $model->getKey();
    }

    public function buildActionQueryContext(
        AbstractTable $table,
        TableConfig $config,
        TableQueryState $state,
        Request $request,
    ): TableQueryContext {
        return self::buildQueryContext($table, $config, $state, $request);
    }

    public static function buildQueryContext(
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
        self::validateCohortKeys($selectionConfig, $action, $cohort);
    }

    /**
     * @param  array<string, mixed>|null  $cohort
     */
    public static function validateCohortKeys(?SelectionConfig $selectionConfig, ?Action $action, ?array $cohort): void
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

        if ($undo !== null && ! PartnerPortalContext::isPortalRequest($request)) {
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
    private function serializeResultRow(
        AbstractTable $table,
        TableConfig $config,
        mixed $row,
        Request $request,
        ?TableQueryContext $context = null,
    ): ?array {
        if ($row === null) {
            return null;
        }

        if ($row instanceof Model && ! PartnerPortalContext::isPortalRequest($request) && ($context === null || $context->state->mode === 'tree')) {
            $builder = TableBuilder::resolve($table, $config, $request);
            $treeView = TreeReparentService::resolveAuthorizedTreeView($builder, $request);

            if ($treeView !== null) {
                $serialized = $this->resolveTreeReparentService()->serializeTreeModels(
                    $table,
                    $config,
                    $builder,
                    $treeView,
                    new Collection([$row]),
                    $request,
                );

                if (isset($serialized[0])) {
                    return $serialized[0];
                }
            }
        }

        return $this->serializer->serializeRow($table, $config, $row, $request, $context);
    }

    private function resolveViewModeForUndo(AbstractTable $table, string $actionKey, Request $request): ?TableViewMode
    {
        if (! str_starts_with($actionKey, 'view_mode:')) {
            return null;
        }

        $parts = explode(':', $actionKey, 3);
        $modeKey = $parts[1] ?? '';

        if ($modeKey === '') {
            return null;
        }

        $builder = TableBuilder::resolve($table, $table->resolveConfig(), $request);

        foreach ($builder->viewModes() as $viewMode) {
            if ($viewMode->key() === $modeKey && $viewMode->isAuthorized($request)) {
                return $viewMode;
            }
        }

        return null;
    }

    private function buildViewModeUndoSerializationContext(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        TableViewMode $viewMode,
    ): TableQueryContext {
        $builder = TableBuilder::resolve($table, $config, $request);
        $visibleColumns = [];

        foreach ($builder->columns() as $col) {
            if ($col->isVisible($request)) {
                $visibleColumns[] = $col;
            }
        }

        return new TableQueryContext(
            table: $table,
            config: $config,
            state: new TableQueryState(
                mode: $viewMode->key(),
                now: CarbonImmutable::now('UTC')->toIso8601ZuluString(),
                timezone: $config->resolveTimezone($request),
            ),
            request: $request,
            visibleColumns: $visibleColumns,
            visibleFilters: [],
            endpoint: 'action',
        );
    }

    private function resolveTreeReparentService(): TreeReparentService
    {
        $container = Container::getInstance();

        return $container->bound(TreeReparentService::class)
            ? $container->make(TreeReparentService::class)
            : new TreeReparentService($this->rowKeyEncoders, $this->serializer, $this->undoStore, $this->actorResolver);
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
        if (PartnerPortalContext::isPortalRequest($request)) {
            return $this->portalForbiddenResponse('action_forbidden');
        }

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
        return self::shouldQueue($action, $rowCount);
    }

    public static function shouldQueue(Action $action, int $rowCount): bool
    {
        return match ($action->getExecutionMode()) {
            ExecutionMode::Queued => true,
            ExecutionMode::Auto => $rowCount > $action->getQueueThreshold(),
            ExecutionMode::Sync => false,
        };
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $validatedInput
     * @return array{
     *     v: int,
     *     iat: int,
     *     exp: int,
     *     eligible_count: int,
     *     selection_hash: string,
     *     input_hash: string,
     *     state_hash: string,
     *     can_execute: bool,
     *     is_sampled: bool,
     *     evaluation_mode: string,
     * }|JsonResponse|null
     */
    private function verifyDryRunTokenBeforeTarget(
        AbstractTable $table,
        BulkAction $action,
        array $validatedInput,
        Request $request,
    ): array|JsonResponse|null {
        $rawToken = $request->input('impact_token');
        $impactToken = is_string($rawToken) ? trim($rawToken) : '';

        if ($impactToken === '') {
            if ($action->getDryRunConfig()?->requiresPreview() === true) {
                $message = trans('tabula::tabula.dry_run.errors.preview_required');

                return response()->json([
                    'message' => $message,
                    'code' => 'preview_required',
                    'errors' => [
                        'impact_token' => [$message],
                    ],
                ], 422);
            }

            return null;
        }

        $dryRunExecutor = $this->resolveDryRunExecutor();
        $scopeMeta = $dryRunExecutor->resolveTokenScope($table, $request);

        try {
            $token = $dryRunExecutor->decodeImpactToken($impactToken, $scopeMeta, $action->getKey());
        } catch (InvalidDryRunTokenException $e) {
            if ($e->httpStatus === 409) {
                $expectedCount = (int) ($e->tokenPayload['eligible_count'] ?? 0);

                return response()->json([
                    'message' => $e->getMessage(),
                    'code' => 'preview_expired',
                    'expected_count' => $expectedCount,
                    'actual_count' => $expectedCount,
                    'drift_reason' => 'preview_expired',
                    'preview_required' => true,
                ], 409);
            }

            return response()->json([
                'message' => trans('tabula::tabula.dry_run.errors.invalid_impact_token'),
                'code' => 'invalid_impact_token',
            ], 403);
        }

        if ($token['can_execute'] === false) {
            $message = trans('tabula::tabula.dry_run.errors.preview_blocked');

            return response()->json([
                'message' => $message,
                'code' => 'preview_blocked',
                'errors' => [
                    'impact_token' => [$message],
                ],
            ], 422);
        }

        $currentInputHash = $dryRunExecutor->computeInputHash($validatedInput);

        if (! hash_equals($token['input_hash'], $currentInputHash)) {
            $expectedCount = (int) $token['eligible_count'];

            return response()->json([
                'message' => trans('tabula::tabula.dry_run.errors.preview_stale'),
                'code' => 'preview_stale',
                'expected_count' => $expectedCount,
                'actual_count' => $expectedCount,
                'drift_reason' => 'input_changed',
                'preview_required' => true,
            ], 409);
        }

        return $token;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $validatedInput
     * @param  list<int|string>  $explicitIds
     * @param  list<int|string>  $excludedIds
     * @param  array<string, mixed>|null  $cohort
     * @param  array{
     *     v: int,
     *     iat: int,
     *     exp: int,
     *     eligible_count: int,
     *     selection_hash: string,
     *     input_hash: string,
     *     state_hash: string,
     *     can_execute: bool,
     *     is_sampled: bool,
     *     evaluation_mode: string,
     * }  $verifiedToken
     * @return array{
     *     eligible_count: int,
     *     state_hash: string,
     *     is_sampled: bool,
     *     eligible_ids: list<int|string>|null,
     *     models: EloquentCollection<int, Model>|null,
     * }|JsonResponse
     */
    private function verifyDryRunStateAndSelection(
        AbstractTable $table,
        TableConfig $config,
        BulkAction $action,
        DryRunConfig $dryRunConfig,
        Request $request,
        array $validatedInput,
        bool $selectAllMatching,
        array $explicitIds,
        array $excludedIds,
        ?array $cohort,
        ?TableQueryState $state,
        array $verifiedToken,
    ): array|JsonResponse {
        $dryRunExecutor = $this->resolveDryRunExecutor();
        $currentSelectionHash = $dryRunExecutor->computeSelectionHash(
            actionKey: $action->getKey(),
            selectAllMatching: $selectAllMatching,
            explicitIds: $explicitIds,
            excludedIds: $excludedIds,
            cohort: $cohort,
            state: $state,
        );

        $verification = $dryRunExecutor->computeCommitVerification(
            table: $table,
            config: $config,
            action: $action,
            dryRunConfig: $dryRunConfig,
            request: $request,
            validatedInput: $validatedInput,
            selectAllMatching: $selectAllMatching,
            explicitIds: $explicitIds,
            excludedIds: $excludedIds,
            cohort: $cohort,
            state: $state,
            useReadConnection: false,
        );

        if ($verification instanceof JsonResponse) {
            return $verification;
        }

        $expectedCount = (int) $verifiedToken['eligible_count'];
        $actualCount = (int) $verification['eligible_count'];

        if (! hash_equals($verifiedToken['selection_hash'], $currentSelectionHash)) {
            return response()->json([
                'message' => trans('tabula::tabula.errors.selection_drift'),
                'code' => 'selection_drift',
                'expected_count' => $expectedCount,
                'actual_count' => $actualCount,
                'drift_reason' => 'selection_changed',
                'preview_required' => true,
            ], 409);
        }

        if ($actualCount !== $expectedCount) {
            return response()->json([
                'message' => trans('tabula::tabula.errors.selection_drift'),
                'code' => 'selection_drift',
                'expected_count' => $expectedCount,
                'actual_count' => $actualCount,
                'drift_reason' => 'count_changed',
                'preview_required' => true,
            ], 409);
        }

        if (! hash_equals($verifiedToken['state_hash'], $verification['state_hash'])) {
            return response()->json([
                'message' => trans('tabula::tabula.errors.selection_drift'),
                'code' => 'selection_drift',
                'expected_count' => $expectedCount,
                'actual_count' => $actualCount,
                'drift_reason' => 'state_changed',
                'preview_required' => true,
            ], 409);
        }

        return $verification;
    }

    /**
     * @param  Builder<Model>  $query
     * @param  list<int|string>  $uniqueIds
     * @return EloquentCollection<int, Model>
     */
    private function loadExplicitExecutionModels(Builder $query, string $qualifiedKey, array $uniqueIds, string $rowKey): EloquentCollection
    {
        return ActionDryRunExecutor::loadOrderedExplicitModels($query, $qualifiedKey, $uniqueIds, $rowKey);
    }

    /**
     * @param  list<int|string>  $values
     */
    private static function allIntegers(array $values): bool
    {
        foreach ($values as $value) {
            if (! is_int($value)) {
                return false;
            }
        }

        return true;
    }

    private function resolveDryRunExecutor(): ActionDryRunExecutor
    {
        if ($this->dryRunExecutor !== null) {
            return $this->dryRunExecutor;
        }

        $container = Container::getInstance();

        if ($container->bound(ActionDryRunExecutor::class)) {
            return $container->make(ActionDryRunExecutor::class);
        }

        return new ActionDryRunExecutor(
            rowKeyEncoders: $this->rowKeyEncoders,
            validator: $this->validator,
            engine: $this->engine,
            tokenCodec: $container->make(DryRunTokenCodec::class),
            actorResolver: $this->actorResolver,
            preferenceManager: $container->make(PreferenceManager::class),
        );
    }

    private function resolveMergeExecutor(): MergeRecordsExecutor
    {
        return $this->mergeExecutor ?? Container::getInstance()->make(MergeRecordsExecutor::class);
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
                throw UnauthorizedMessageResolver::exception($request, 'execute this action');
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
            throw UnauthorizedMessageResolver::exception($request, 'use the AI assistant');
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
            return $this->unauthorizedResponse($request, 'access this row');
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
            throw UnauthorizedMessageResolver::exception($request, 'execute this action');
        }

        if (! $action->isRowEligible($model, $request)) {
            throw AiProposalException::selectionDrift(1, 0, 'row_mutated');
        }

        $liveFp = $this->resolveAiActionResolverInstance()->computeRowFingerprint($model, $config);

        if (! hash_equals($candidates[$idDigest], $liveFp)) {
            throw AiProposalException::selectionDrift(1, 1, 'row_mutated');
        }

        $validatedInput = $action->validateInput($rawInput, $request);

        $request->attributes->set('tabula.table', $table);
        $request->attributes->set('tabula.config', $config);
        $context = new ActionContext($table, $config, $request, $this->rowKeyEncoders);
        $historyPrep = $this->prepareActionHistorySnapshots($table, $config, [$model], $request);
        $triggerSnapshots = $action->getType() !== ActionType::Download
            ? $this->captureTriggerSnapshots($table, [$model])
            : [];
        $connName = $query->getConnection()->getName();
        $outcome = ChangeHistoryContext::suppressingObserver(
            $request,
            fn (): mixed => $this->runTransactional(
                $action->isTransactional(),
                static fn (): mixed => $action->execute($model, $validatedInput, $request, $context),
                $connName,
            ),
        );

        TableQueryEngine::markFreshWriteSession($request, $table, $config);

        $aiMeta = [
            'source' => 'ai_confirmed',
            'ai_prompt_hash' => (string) ($tokenPayload['prompt_hash'] ?? ''),
            'ai_scope' => 'row',
        ];

        if ($historyPrep !== null) {
            $snap = $historyPrep['snapshots'][(string) $model->getKey()] ?? null;

            if ($snap !== null) {
                $this->recordExecutedModelHistory(
                    recorder: $historyPrep['recorder'],
                    table: $table,
                    config: $config,
                    builder: $historyPrep['builder'],
                    action: $action,
                    model: $model,
                    beforeSnapshot: $snap,
                    event: 'action',
                    validatedInput: $validatedInput,
                    request: $request,
                    meta: $aiMeta,
                    outcome: $outcome,
                );
            }
        }

        if ($triggerSnapshots !== []) {
            $this->dispatchTriggerMutations($table, $config, $triggerSnapshots, [$model], $request);
        }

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
            throw UnauthorizedMessageResolver::exception($request, 'use the AI assistant');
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
                    return $this->unauthorizedResponse($request, 'access this row');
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
                        return $this->unauthorizedResponse($request, 'access this row');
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

        $request->attributes->set('tabula.table', $table);
        $request->attributes->set('tabula.config', $config);
        $processed = 0;
        $affectedKeys = [];
        $lastResult = ActionResult::success();
        $batchId = (string) Str::ulid();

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
            $batchId,
            $aiMeta,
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

            $historyPrep = $this->prepareActionHistorySnapshots($table, $config, $eligible, $request);
            $triggerSnapshots = $this->captureTriggerSnapshots($table, $eligible);

            $outcome = ChangeHistoryContext::suppressingObserver(
                $request,
                fn (): mixed => $this->runTransactional(
                    $action->isTransactional(),
                    static fn (): mixed => $action->execute($eligible, $validatedInput, $request, $context),
                    $connectionName,
                ),
            );

            if ($outcome instanceof ActionResult) {
                $lastResult = $outcome;
            }

            if ($historyPrep !== null) {
                $this->recordExecutedBatchHistory(
                    historyPrep: $historyPrep,
                    table: $table,
                    config: $config,
                    action: $action,
                    models: $eligible,
                    event: 'bulk_action',
                    validatedInput: $validatedInput,
                    request: $request,
                    batchId: $batchId,
                    meta: $aiMeta,
                    outcome: $outcome,
                );
            }

            if ($triggerSnapshots !== []) {
                $this->dispatchTriggerMutations($table, $config, $triggerSnapshots, $eligible, $request);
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

    /**
     * @param  iterable<int, Model>  $models
     * @return array{recorder: ChangeHistoryRecorder, builder: TableBuilder, snapshots: array<string, array<string, mixed>>}|null
     */
    public function prepareActionHistorySnapshots(
        AbstractTable $table,
        TableConfig $config,
        iterable $models,
        Request $request,
    ): ?array {
        $historyConfig = $config->getChangeHistoryConfig();

        if (! $historyConfig instanceof ChangeHistoryConfig || ! $historyConfig->shouldRecordTabulaWrites()) {
            return null;
        }

        $recorder = $this->resolveChangeHistoryRecorder();

        if (! $recorder->shouldRecord($table, $config)) {
            return null;
        }

        $builder = TableBuilder::resolve($table, $config, $request);
        $this->ensureModelsHaveRelations($models, $this->resolveHistoryEagerLoads($table, $builder));
        $snapshots = [];

        foreach ($models as $model) {
            if (! $model instanceof Model) {
                continue;
            }

            $snapshots[(string) $model->getKey()] = $recorder->snapshotModel($table, $config, $historyConfig, $model, $request, $builder);
        }

        return [
            'recorder' => $recorder,
            'builder' => $builder,
            'snapshots' => $snapshots,
        ];
    }

    /**
     * Batch-reload models in bulk with table query and column eager loads for post-mutation history diffing.
     *
     * @param  iterable<int|string, mixed>  $models
     * @return array<string, Model>
     */
    public function reloadModelsForHistory(
        AbstractTable $table,
        TableBuilder $builder,
        iterable $models,
        Request $request,
        ?Action $action = null,
    ): array {
        $first = null;
        $keyValues = [];

        foreach ($models as $model) {
            if (! $model instanceof Model) {
                continue;
            }

            $first ??= $model;
            $key = $model->getKey();

            if ($key !== null && (is_string($key) || is_int($key))) {
                $keyValues[(string) $key] = $key;
            }
        }

        if ($first === null || $keyValues === []) {
            return [];
        }

        $eagerLoads = $this->resolveHistoryEagerLoads($table, $builder);
        $keyName = $first->getQualifiedKeyName();
        $reloaded = [];

        foreach (array_chunk(array_values($keyValues), 500) as $idChunk) {
            $query = $first->newQueryWithoutScopes()->useWritePdo();

            if ($eagerLoads !== []) {
                $query->with($eagerLoads);
            }

            $rows = $query->whereIn($keyName, $idChunk)->get();

            foreach ($rows as $row) {
                $reloaded[(string) $row->getKey()] = $row;
            }
        }

        return $reloaded;
    }

    /**
     * Batch-reload mutated models once with eager loads and record diffs for each snapshot.
     *
     * @param  array{recorder: ChangeHistoryRecorder, builder: TableBuilder, snapshots: array<string, array<string, mixed>>}  $historyPrep
     * @param  iterable<int, Model>  $models
     * @param  array<string, mixed>  $validatedInput
     * @param  array<string, mixed>  $meta
     */
    public function recordExecutedBatchHistory(
        array $historyPrep,
        AbstractTable $table,
        TableConfig $config,
        Action $action,
        iterable $models,
        string $event,
        array $validatedInput,
        Request $request,
        ?string $batchId = null,
        array $meta = [],
        mixed $outcome = null,
    ): void {
        $reloadedById = $this->reloadModelsForHistory($table, $historyPrep['builder'], $models, $request, $action);

        foreach ($models as $model) {
            if (! $model instanceof Model) {
                continue;
            }

            $idKey = (string) $model->getKey();
            $snap = $historyPrep['snapshots'][$idKey] ?? null;

            if ($snap !== null) {
                $this->recordExecutedModelHistory(
                    recorder: $historyPrep['recorder'],
                    table: $table,
                    config: $config,
                    builder: $historyPrep['builder'],
                    action: $action,
                    model: $model,
                    beforeSnapshot: $snap,
                    event: $event,
                    validatedInput: $validatedInput,
                    request: $request,
                    batchId: $batchId,
                    meta: $meta,
                    outcome: $outcome,
                    afterModel: $reloadedById[$idKey] ?? false,
                );
            }
        }
    }

    /**
     * @param  array<string, mixed>  $beforeSnapshot
     * @param  array<string, mixed>  $validatedInput
     * @param  array<string, mixed>  $meta
     */
    public function recordExecutedModelHistory(
        ChangeHistoryRecorder $recorder,
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        Action $action,
        Model $model,
        array $beforeSnapshot,
        string $event,
        array $validatedInput,
        Request $request,
        ?string $batchId = null,
        array $meta = [],
        mixed $outcome = null,
        Model|false|null $afterModel = null,
    ): void {
        $consumed = ChangeHistoryContext::consumeApprovalRecorded($request, $model->getMorphClass(), (string) $model->getKey());

        if ($consumed['revert_applied'] || $afterModel === false) {
            return;
        }

        if ($afterModel === null) {
            $eagerLoads = $this->resolveHistoryEagerLoads($table, $builder);
            $afterModel = $eagerLoads !== [] ? $model->fresh($eagerLoads) : $model->fresh();

            if (! $afterModel instanceof Model) {
                return;
            }
        }

        $reason = null;

        foreach (['reason', 'note'] as $reasonKey) {
            if (is_string($validatedInput[$reasonKey] ?? null) && trim($validatedInput[$reasonKey]) !== '') {
                $reason = trim($validatedInput[$reasonKey]);

                break;
            }
        }

        $ticketId = is_string($validatedInput['ticket_id'] ?? null) && trim($validatedInput['ticket_id']) !== ''
            ? trim($validatedInput['ticket_id'])
            : null;

        $approvalRequestId = $consumed['approval_request_id'];
        $approvalChainKey = $consumed['approval_chain_key'];

        if ($approvalRequestId === null && $outcome instanceof ActionResult) {
            $submissionMeta = $outcome->getMeta()['approval_submission'] ?? null;

            if (is_array($submissionMeta)) {
                $approvalRequestId = is_string($submissionMeta['request_id'] ?? null) && $submissionMeta['request_id'] !== ''
                    ? $submissionMeta['request_id']
                    : null;
                $approvalChainKey ??= is_string($submissionMeta['chain_key'] ?? null) && $submissionMeta['chain_key'] !== ''
                    ? $submissionMeta['chain_key']
                    : null;
            }
        }

        $recorder->recordDiff(
            table: $table,
            config: $config,
            event: $event,
            beforeSnapshot: $beforeSnapshot,
            afterModel: $afterModel,
            request: $request,
            meta: array_merge(['action_key' => $action->getKey()], $meta),
            reason: $reason,
            ticketId: $ticketId,
            approvalRequestId: $approvalRequestId,
            approvalChainKey: $approvalChainKey,
            batchId: $batchId,
            builder: $builder,
            skipFields: $consumed['fields'],
        );
    }

    private function resolveChangeHistoryRecorder(): ChangeHistoryRecorder
    {
        return $this->changeHistoryRecorder ?? ChangeHistoryRecorder::resolveInstance();
    }

    /**
     * @return array<int|string, mixed>
     */
    private function resolveHistoryEagerLoads(AbstractTable $table, TableBuilder $builder): array
    {
        if ($this->isCustomDataSource($table)) {
            return [];
        }

        $query = $table->query();
        $columns = array_values(array_filter(
            $builder->columns(),
            static fn (mixed $col): bool => $col instanceof Column,
        ));
        ExportValueExtractor::applyColumnEagerLoads($query, $columns, autoLoadDotRelations: true);

        return $query->getEagerLoads();
    }

    /**
     * @param  iterable<int|string, mixed>  $models
     * @param  array<int|string, mixed>  $eagerLoads
     */
    private function ensureModelsHaveRelations(iterable $models, array $eagerLoads): void
    {
        if ($eagerLoads === []) {
            return;
        }

        $items = [];

        foreach ($models as $model) {
            if ($model instanceof Model) {
                $items[] = $model;
            }
        }

        if ($items !== []) {
            (new EloquentCollection($items))->loadMissing($eagerLoads);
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

    private function isCustomDataSource(AbstractTable $table): bool
    {
        $dataSource = $table->dataSource();

        return $dataSource !== null && ! $dataSource instanceof EloquentDataSource;
    }

    private function unsupportedDataSourceResponse(): JsonResponse
    {
        return response()->json([
            'message' => trans('tabula::tabula.errors.unsupported_datasource_operation'),
            'code' => 'unsupported_datasource_operation',
        ], 422);
    }

    private function portalForbiddenResponse(string $errorKey): JsonResponse
    {
        return response()->json([
            'message' => trans("tabula::tabula.portal.errors.{$errorKey}"),
            'code' => "portal_{$errorKey}",
        ], 403);
    }

    /**
     * @param  Action<mixed>  $action
     */
    private function portalAllowsAction(PartnerPortalContext $portal, Action $action): bool
    {
        if ($portal->config === null) {
            return false;
        }

        if ($action instanceof MergeRecordsAction || $action instanceof ArtisanAction) {
            return false;
        }

        return $portal->allowsAction($action->getKey());
    }

    /**
     * @param  iterable<int|string, mixed>  $models
     * @return array<string, array<string, mixed>>
     */
    private function captureTriggerSnapshots(AbstractTable $table, iterable $models): array
    {
        if ($table->rowTriggers() === null || $this->isCustomDataSource($table)) {
            return [];
        }

        $snapshots = [];

        foreach ($models as $model) {
            if (! $model instanceof Model) {
                continue;
            }

            $key = $model->getKey();

            if (is_int($key) || (is_string($key) && $key !== '')) {
                $snapshots[(string) $key] = $model->getAttributes();
            }
        }

        return $snapshots;
    }

    /**
     * @param  iterable<int|string, mixed>  $models
     * @param  list<string>  $affectedKeys
     * @return list<Model>
     */
    private function filterModelsByEncodedKeys(iterable $models, array $affectedKeys, ActionContext $context): array
    {
        $lookup = array_fill_keys($affectedKeys, true);
        $matched = [];

        foreach ($models as $model) {
            if ($model instanceof Model && isset($lookup[$context->encodeRowKey($model)])) {
                $matched[] = $model;
            }
        }

        return $matched;
    }

    /**
     * Reload mutated rows in batches and schedule post-commit RowTriggerEngine::dispatchMutation() for changed rows.
     *
     * @param  array<string, array<string, mixed>>  $beforeSnapshots
     * @param  iterable<int|string, mixed>  $models
     */
    private function dispatchTriggerMutations(
        AbstractTable $table,
        TableConfig $config,
        array $beforeSnapshots,
        iterable $models,
        Request $request,
    ): void {
        if ($beforeSnapshots === [] || $table->rowTriggers() === null || $this->isCustomDataSource($table)) {
            return;
        }

        $first = null;
        $keyValues = [];

        foreach ($models as $model) {
            if (! $model instanceof Model) {
                continue;
            }

            $key = $model->getKey();

            if ((is_int($key) || (is_string($key) && $key !== '')) && array_key_exists((string) $key, $beforeSnapshots)) {
                $first ??= $model;
                $keyValues[(string) $key] = $key;
            }
        }

        if ($first === null || $keyValues === []) {
            return;
        }

        $engine = RowTriggerEngine::resolveInstance();
        $keyName = $first->getQualifiedKeyName();

        foreach (array_chunk(array_values($keyValues), 500) as $idChunk) {
            $reloaded = $first->newQueryWithoutScopes()->useWritePdo()->whereIn($keyName, $idChunk)->get();

            foreach ($reloaded as $freshModel) {
                $idKey = (string) $freshModel->getKey();
                $before = $beforeSnapshots[$idKey] ?? null;

                if ($before === null || ! $this->triggerAttributesDiffer($before, $freshModel->getAttributes())) {
                    continue;
                }

                $engine->dispatchMutation(
                    table: $table,
                    config: $config,
                    row: $freshModel,
                    event: RowTriggerEvent::Updated,
                    request: $request,
                    before: $before,
                );
            }
        }
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function triggerAttributesDiffer(array $before, array $after): bool
    {
        $allKeys = array_unique(array_merge(array_keys($before), array_keys($after)));

        foreach ($allKeys as $key) {
            $hasBefore = array_key_exists($key, $before);
            $hasAfter = array_key_exists($key, $after);

            if ($hasBefore !== $hasAfter) {
                return true;
            }

            $left = ScalarNormalizer::enumValue($before[$key]);
            $right = ScalarNormalizer::enumValue($after[$key]);

            if ($left instanceof \DateTimeInterface) {
                $left = CarbonImmutable::instance($left)->utc()->toIso8601ZuluString();
            }

            if ($right instanceof \DateTimeInterface) {
                $right = CarbonImmutable::instance($right)->utc()->toIso8601ZuluString();
            }

            if ($left === $right) {
                continue;
            }

            if ((is_int($left) && is_float($right)) || (is_float($left) && is_int($right))) {
                if ((float) $left === (float) $right) {
                    continue;
                }
            }

            return true;
        }

        return false;
    }
}
