<?php

declare(strict_types=1);

namespace Tabula\Actions\Merge;

use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use ReflectionFunction;
use ReflectionNamedType;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Tabula\AbstractTable;
use Tabula\Actions\Action;
use Tabula\Actions\ActionContext;
use Tabula\Actions\ActionExecutor;
use Tabula\Actions\ActionGroup;
use Tabula\Actions\ActionResult;
use Tabula\Actions\MergeRecordsAction;
use Tabula\Actions\UndoTokenStore;
use Tabula\Approvals\ApprovalChain;
use Tabula\Approvals\ApprovalEngine;
use Tabula\Approvals\ApprovalRequestData;
use Tabula\Approvals\ApprovalStatus;
use Tabula\Approvals\ApprovalSubmissionContext;
use Tabula\Approvals\Stores\JsonColumnApprovalStore;
use Tabula\Columns\Column;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Events\TableActionExecuted;
use Tabula\Events\TableRecordMergeApprovalRequested;
use Tabula\Events\TableRecordsMerged;
use Tabula\Exceptions\ApprovalConflictException;
use Tabula\Exceptions\ApprovalSubmissionException;
use Tabula\Exceptions\InvalidMergeTokenException;
use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\Exceptions\MakerCheckerViolationException;
use Tabula\Exceptions\MergeConflictException;
use Tabula\Http\Concerns\InteractsWithTableRequests;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Routing\ScopedTableResolver;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\ActorResolver;
use Tabula\Security\PolicyResolver;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\Security\RowLockManager;
use Tabula\Support\ScalarNormalizer;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\TableContext;
use Tabula\TabulaManager;
use Throwable;
use UnitEnum;

/**
 * Two-phase read-only merge preview and atomic transactional commit / FEAT-03 approval executor.
 *
 * Stateless and Octane-safe: zero per-request mutable properties are held on this singleton.
 *
 * @internal
 */
final class MergeRecordsExecutor
{
    use InteractsWithTableRequests {
        decodeRowKey as public;
    }

    /** @var list<string> */
    private const array PROTOTYPE_POLLUTION_KEYS = ['__proto__', 'constructor', 'prototype'];

    private const int LOCK_TTL_SECONDS = 30;

    public function __construct(
        private readonly RowKeyEncoderManager $rowKeyEncoders,
        private readonly TablePayloadSerializer $serializer,
        private readonly MergeTokenCodec $tokenCodec,
        private readonly RowLockManager $rowLocks,
        private readonly ActorResolver $actorResolver,
        private readonly PreferenceManager $preferenceManager,
        private readonly ?ApprovalEngine $approvalEngine = null,
        private readonly ?UndoTokenStore $undoStore = null,
        private readonly ?TabulaManager $tabula = null,
    ) {}

    /**
     * Execute strictly read-only Phase 1 merge preview and mint a scoped tb_mrg_... HMAC-SIV token.
     *
     * @param  AbstractTable<mixed>  $table
     */
    public function preview(
        AbstractTable $table,
        TableConfig $config,
        MergeRecordsAction $action,
        Request $request,
    ): JsonResponse {
        if (! PolicyResolver::authorizeAction($action, $table, $config, $request)) {
            throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
        }

        $this->assertExplicitSelectionMode($request);

        $decoded = $this->parseAndDecodeKeys($table, $config, $action, $request);
        $orderedUniqueIds = $decoded['ordered_ids'];
        $rowKeyById = $decoded['row_key_by_id'];

        $this->assertNoPrototypePollution($request->input('row_versions'), 'row_versions');

        $rawFieldChoices = $request->input('field_choices', []);

        if ($rawFieldChoices !== null && ! is_array($rawFieldChoices)) {
            throw ValidationException::withMessages([
                'field_choices' => ['The field_choices payload must be an object.'],
            ]);
        }

        $rawFieldChoices = is_array($rawFieldChoices) ? $rawFieldChoices : [];
        $this->assertNoPrototypePollution($rawFieldChoices, 'field_choices');

        $query = $this->buildTargetQuery($table, $config, $action, $request, useReadConnection: true);
        $rowKeyCol = $config->getRowKey();
        $qualifiedKey = $query->getModel()->qualifyColumn($rowKeyCol);

        /** @var EloquentCollection<int, Model> $loaded */
        $loaded = (clone $query)
            ->whereIn($qualifiedKey, $orderedUniqueIds)
            ->get();

        $orderedModels = $this->orderModelsBySelection($query, $loaded, $orderedUniqueIds, $rowKeyCol);

        if ($orderedModels->count() < count($orderedUniqueIds)) {
            return $this->notFoundResponse();
        }

        $builder = TableBuilder::resolve($table, $config, $request);
        $explicitState = new TableQueryState(timezone: $config->resolveTimezone($request));
        $queryContext = ActionExecutor::buildQueryContext($table, $config, $explicitState, $request);
        $table->afterPaginate($orderedModels, $queryContext);
        $table->authorizeMany($orderedModels, $request);

        $rowByKey = $this->indexModelsByRowKey($orderedModels, $rowKeyById, $rowKeyCol);
        $orderedRowKeys = array_keys($rowByKey);

        $this->assertSelectionEligibilityAndCohort($table, $config, $action, $orderedModels, $rowByKey, $request);

        $allowedFieldEntries = $this->filterAllowedMergeFields($builder, $orderedModels, $action, $request);
        $recommendedMaster = $this->resolveRecommendedMaster($action, $orderedModels, $allowedFieldEntries, $rowKeyCol, $rowKeyById, $request);
        $recommendedMasterKey = $this->encodeOrLookupRowKey($table, $config, $request, $recommendedMaster, $rowKeyCol, $rowKeyById);

        $submittedMasterKey = $request->input('master_key');
        $master = $recommendedMaster;
        $masterKey = $recommendedMasterKey;

        if ($submittedMasterKey !== null && $submittedMasterKey !== '') {
            if (! is_string($submittedMasterKey)) {
                throw ValidationException::withMessages([
                    'master_key' => ['The master_key must be a valid row key string.'],
                ]);
            }

            if (! isset($rowByKey[$submittedMasterKey])) {
                $this->assertValidOrMissingMasterKey($table, $config, $request, $submittedMasterKey, 'master_key');
            }

            $master = $rowByKey[$submittedMasterKey];
            $masterKey = $submittedMasterKey;
        }

        $split = $this->splitMasterAndDuplicates($query, $orderedModels, $rowKeyCol, $master);
        $duplicates = $split['duplicates'];
        $duplicateKeys = [];
        $duplicateRowKeysById = [];

        foreach ($duplicates as $duplicate) {
            $dupKey = $this->encodeOrLookupRowKey($table, $config, $request, $duplicate, $rowKeyCol, $rowKeyById);
            $duplicateKeys[] = $dupKey;
            $duplicateRowKeysById[(string) data_get($duplicate, $rowKeyCol)] = $dupKey;
        }

        $this->authorizeMergeParticipants($table, $config, $action, $request, $master, $duplicates);

        $validatedChoices = $this->validateClientFieldChoices(
            rawChoices: $rawFieldChoices,
            allowedFieldEntries: $allowedFieldEntries,
            rowByKey: $rowByKey,
            errorPrefix: 'field_choices',
        );

        $fieldPlan = $this->resolveFieldPlan(
            allowedFieldEntries: $allowedFieldEntries,
            validatedChoices: $validatedChoices,
            master: $master,
            masterKey: $masterKey,
            duplicates: $duplicates,
            rowByKey: $rowByKey,
            rowKeyById: $rowKeyById,
            rowKeyCol: $rowKeyCol,
            request: $request,
        );

        $impactEval = $this->evaluateRelationImpacts($action, $master, $duplicates, $duplicateRowKeysById, $rowKeyCol, $request);
        $conflicts = $this->evaluateConflictCheckers($action, $master, $duplicates, $fieldPlan['resolved_values'], $request, $impactEval['planned_by_relation'], $impactEval['conflicts']);

        $lockMap = $this->shouldCheckLocks($config, $action, $request)
            ? $this->rowLocks->locksForRows($table->name(), $orderedUniqueIds, $request)
            : [];

        $recordsPayload = [];
        $locksPayload = [];

        foreach ($orderedRowKeys as $rKey) {
            $model = $rowByKey[$rKey];
            $rawId = data_get($model, $rowKeyCol);
            $holder = $lockMap[(string) $rawId] ?? null;
            $label = $this->resolveDisplayLabel($action, $builder, $request, $model);

            $recordsPayload[] = [
                '_key' => $rKey,
                '_version' => $this->serializer->resolveRowVersion($config, $model),
                'display_label' => $label,
                'is_master' => $rKey === $masterKey,
                'is_recommended_master' => $rKey === $recommendedMasterKey,
                'lock_holder' => $holder,
            ];

            if ($holder !== null) {
                $locksPayload[] = [
                    'row_key' => $rKey,
                    'display_label' => $label,
                    'locked_by' => $holder,
                ];
            }
        }

        $hasBlocker = false;

        foreach ($conflicts as $conflict) {
            if ($conflict->severity === 'blocker') {
                $hasBlocker = true;

                break;
            }
        }

        $canCommit = ! $hasBlocker && $locksPayload === [] && ! $fieldPlan['has_validation_errors'];

        $requiresApproval = $this->evaluateRequiresApproval(
            action: $action,
            master: $master,
            duplicates: $duplicates,
            resolvedFields: $fieldPlan['resolved_values'],
            plannedImpacts: $impactEval['planned_by_relation'],
            request: $request,
        );
        $approvalChain = $requiresApproval ? $action->getMergeApprovalChain() : null;

        $masterRawId = (string) data_get($master, $rowKeyCol);
        $keysHash = $this->computeKeysHash($orderedUniqueIds);
        $choicesHash = $this->computeFieldChoicesHash($fieldPlan['canonical_choices']);
        $stateHash = $this->computeStateHash(
            config: $config,
            orderedModels: $orderedModels,
            rowKeyCol: $rowKeyCol,
            allowedFieldEntries: $allowedFieldEntries,
            plannedImpactsByRelation: $impactEval['planned_by_relation'],
            duplicates: $duplicates,
            excludedAttributes: $this->resolveExcludedStateAttributes($action),
        );

        $ttl = $action->getPreviewTtlSeconds();
        $expiresAt = CarbonImmutable::now('UTC')->addSeconds($ttl)->toIso8601String();
        $scopeMeta = $this->resolveTokenScope($table, $request);

        $mergeToken = $this->tokenCodec->encode(
            actorId: $scopeMeta['actor_id'],
            tenantScope: $scopeMeta['tenant_scope'],
            tableName: $scopeMeta['table_name'],
            routeScope: $scopeMeta['route_scope'],
            actionKey: $action->getKey(),
            keysHash: $keysHash,
            masterId: $masterRawId,
            fieldChoicesHash: $choicesHash,
            stateHash: $stateHash,
            canCommit: $canCommit,
            requiresApproval: $requiresApproval,
            ttlSeconds: $ttl,
        );

        $masterLabel = $this->resolveDisplayLabel($action, $builder, $request, $master);
        $dispositionMode = $action->getDisposition()->value;
        $dangerPhrase = $action->getDangerConfirmPhrase();

        return response()->json([
            'ok' => true,
            'kind' => 'record_merge',
            'action' => $action->getKey(),
            'merge_token' => $mergeToken,
            'expires_at' => $expiresAt,
            'recommended_master_key' => $recommendedMasterKey,
            'master_key' => $masterKey,
            'duplicate_keys' => $duplicateKeys,
            'records' => $recordsPayload,
            'fields' => $fieldPlan['fields_payload'],
            'relation_impacts' => $impactEval['impacts_list'],
            'disposition' => [
                'mode' => $dispositionMode,
                'summary' => trans("tabula::tabula.merge.disposition_{$dispositionMode}", [
                    'count' => count($duplicateKeys),
                ]),
            ],
            'conflicts' => array_values(array_map(
                static fn (MergeConflict $conflict): array => $conflict->toArray(),
                $conflicts,
            )),
            'locks' => $locksPayload,
            'requires_approval' => $requiresApproval,
            'approval_chain' => $approvalChain !== null ? [
                'key' => $approvalChain->getKey(),
                'stages_count' => count($approvalChain->getStages()),
                'maker_checker' => $approvalChain->getMakerChecker() !== null,
            ] : null,
            'danger_confirm' => $dangerPhrase !== null ? [
                'phrase' => $dangerPhrase,
                'title' => $action->getDangerConfirmTitle() ?? trans('tabula::tabula.merge.danger_confirm_title'),
                'message' => $action->getDangerConfirmMessage() ?? trans('tabula::tabula.merge.danger_confirm_message', [
                    'phrase' => $dangerPhrase,
                    'count' => count($duplicateKeys),
                    'master' => $masterLabel,
                ]),
            ] : null,
            'can_commit' => $canCommit,
        ]);
    }

    /**
     * Execute atomic Phase 2 commit after token, danger-confirm, RowLockManager, FOR UPDATE, _version, state_hash, and blocker verification.
     *
     * @param  AbstractTable<mixed>  $table
     */
    public function commit(
        AbstractTable $table,
        TableConfig $config,
        MergeRecordsAction $action,
        Request $request,
    ): Response {
        try {
            return $this->performCommit($table, $config, $action, $request);
        } catch (InvalidMergeTokenException $e) {
            return $e->render($request);
        } catch (MergeConflictException $e) {
            return $e->toResponse();
        } catch (ApprovalConflictException $e) {
            ($this->approvalEngine ?? ApprovalEngine::resolveInstance())->invalidateRequestCache($request);

            return response()->json([
                'message' => $e->getMessage(),
                'code' => $e->errorCode,
                'row' => $e->freshModel !== null
                    ? $this->serializer->serializeRow($table, $config, $e->freshModel, $request)
                    : null,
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
        }
    }

    /**
     * Resolve and acquire RowLockManager locks across sorted participant IDs BEFORE starting a DB lock sequence.
     *
     * @param  array<string, mixed>  $pending
     * @return array{
     *     table: AbstractTable<mixed>,
     *     config: TableConfig,
     *     action: MergeRecordsAction,
     *     master_raw_id: int|string,
     *     master_row_key: string,
     *     ordered_ids: list<int|string>,
     *     sorted_lock_ids: list<int|string>,
     *     row_key_by_id: array<string, string>,
     *     acquired_ids: list<int|string>,
     * }|null
     *
     * @internal
     */
    public function acquireOuterLocksForPendingMerge(array $pending, Request $request): ?array
    {
        if (is_string($pending['executed_at'] ?? null) && $pending['executed_at'] !== '') {
            return null;
        }

        $target = $this->resolvePendingMergeTarget($pending, $request);
        $participants = $this->resolvePendingMergeParticipants($target['table'], $target['config'], $pending, $request);
        $acquiredIds = $this->acquireMergeLocksOrFail(
            $target['table'],
            $target['config'],
            $target['action'],
            $request,
            $participants['sorted_lock_ids'],
            $participants['row_key_by_id'],
            [],
        );

        return [
            ...$target,
            ...$participants,
            'acquired_ids' => $acquiredIds,
        ];
    }

    /**
     * @param  array{table: AbstractTable<mixed>, acquired_ids: list<int|string>}|null  $lockContext
     *
     * @internal
     */
    public function releaseOuterLocksForPendingMerge(?array $lockContext, Request $request): void
    {
        if ($lockContext === null || $lockContext['acquired_ids'] === []) {
            return;
        }

        $this->releaseAcquiredLocks($lockContext['table'], $lockContext['acquired_ids'], $request);
    }

    /**
     * Lock all pending_merge participant rows in strict ascending primary-key order before locking approval rows.
     *
     * @param  array{
     *     table: AbstractTable<mixed>,
     *     config: TableConfig,
     *     action: MergeRecordsAction,
     *     sorted_lock_ids: list<int|string>,
     * }  $lockContext
     *
     * @internal
     */
    public function lockPendingMergeParticipantsAscending(array $lockContext, Model $model, Request $request): ?Model
    {
        $table = $lockContext['table'];
        $config = $lockContext['config'];
        $action = $lockContext['action'];
        $query = $this->buildTargetQuery($table, $config, $action, $request, useReadConnection: false);
        $rowKeyCol = $config->getRowKey();
        $qualifiedKey = $query->getModel()->qualifyColumn($rowKeyCol);

        /** @var EloquentCollection<int, Model> $lockedCollection */
        $lockedCollection = (clone $query)
            ->whereIn($qualifiedKey, $lockContext['sorted_lock_ids'])
            ->reorder()
            ->orderBy($qualifiedKey, 'asc')
            ->lockForUpdate()
            ->get();

        $targetIdStr = (string) data_get($model, $rowKeyCol);

        foreach ($lockedCollection as $candidate) {
            if ((string) data_get($candidate, $rowKeyCol) === $targetIdStr) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Execute a deferred pending merge persisted inside a completed FEAT-03 ApprovalRequestData.
     *
     * @return array{
     *     master: Model,
     *     reparented_counts: array<string, int>,
     *     merge_meta: array<string, mixed>,
     *     executed_at: string,
     * }
     */
    public function executeApprovedMergeFromApproval(
        ApprovalRequestData $approvalRequest,
        Request $request,
        ?ApprovalChain $chain = null,
        ?Model $lockedMasterModel = null,
        bool $locksAlreadyHeld = false,
    ): array {
        $pending = $approvalRequest->meta['pending_merge'] ?? null;

        if (! is_array($pending)) {
            throw MergeConflictException::planMismatch('Approval request does not contain pending merge metadata.');
        }

        $target = $this->resolvePendingMergeTarget($pending, $request);

        return $this->executeApprovedMerge(
            $target['table'],
            $target['config'],
            $target['action'],
            $approvalRequest,
            $request,
            $lockedMasterModel,
            $locksAlreadyHeld,
        );
    }

    /**
     * Atomically lock and execute an approved pending merge under FOR UPDATE + optional TOCTOU revalidation.
     *
     * @param  AbstractTable<mixed>  $table
     * @return array{
     *     master: Model,
     *     reparented_counts: array<string, int>,
     *     merge_meta: array<string, mixed>,
     *     executed_at: string,
     * }
     */
    public function executeApprovedMerge(
        AbstractTable $table,
        TableConfig $config,
        MergeRecordsAction $action,
        ApprovalRequestData $approvalRequest,
        Request $request,
        ?Model $lockedMasterModel = null,
        bool $locksAlreadyHeld = false,
    ): array {
        $pending = $approvalRequest->meta['pending_merge'] ?? null;

        if (! is_array($pending)) {
            throw MergeConflictException::planMismatch('Approval request does not contain pending merge metadata.');
        }

        if (is_string($pending['executed_at'] ?? null) && $pending['executed_at'] !== '') {
            $freshMaster = $lockedMasterModel?->fresh() ?? $lockedMasterModel;

            if (! $freshMaster instanceof Model) {
                $rowKeyCol = $config->getRowKey();
                $q = $table->query();
                $freshMaster = $q->where($q->getModel()->qualifyColumn($rowKeyCol), $pending['master_id'] ?? $approvalRequest->subjectId)->first();
            }

            if (! $freshMaster instanceof Model) {
                throw MergeConflictException::recordMissing([(string) ($pending['master_row_key'] ?? $approvalRequest->subjectId)]);
            }

            /** @var array<string, int> $existingCounts */
            $existingCounts = is_array($pending['reparented_counts'] ?? null) ? $pending['reparented_counts'] : [];

            return [
                'master' => $freshMaster,
                'reparented_counts' => $existingCounts,
                'merge_meta' => [
                    'master_key' => (string) ($pending['master_row_key'] ?? ''),
                    'absorbed_keys' => is_array($pending['absorbed_row_keys'] ?? null) ? array_values($pending['absorbed_row_keys']) : [],
                    'disposition' => (string) ($pending['disposition'] ?? $action->getDisposition()->value),
                    'reparented_counts' => $existingCounts === [] ? new stdClass : $existingCounts,
                    'approval_status' => 'approved',
                    'approval_request_id' => $approvalRequest->id,
                ],
                'executed_at' => $pending['executed_at'],
            ];
        }

        $participants = $this->resolvePendingMergeParticipants($table, $config, $pending, $request);
        $orderedUniqueIds = $participants['ordered_ids'];
        $sortedLockIds = $participants['sorted_lock_ids'];
        $rowKeyById = $participants['row_key_by_id'];
        $masterRawId = $participants['master_raw_id'];
        $masterKey = $participants['master_row_key'];

        $builder = TableBuilder::resolve($table, $config, $request);
        $acquiredByMerge = $locksAlreadyHeld
            ? []
            : $this->acquireMergeLocksOrFail($table, $config, $action, $request, $sortedLockIds, $rowKeyById, []);
        $connectionName = $this->resolveMergeConnectionName($table);

        try {
            $runInTx = function () use (
                $table,
                $config,
                $builder,
                $action,
                $approvalRequest,
                $request,
                $pending,
                $orderedUniqueIds,
                $sortedLockIds,
                $rowKeyById,
                $masterKey,
                $masterRawId,
                $lockedMasterModel,
            ): array {
                /** @var array<string, array{source: string, row_key?: string|null, row_id?: string, value?: mixed}> $storedChoices */
                $storedChoices = is_array($pending['field_choices'] ?? null) ? $pending['field_choices'] : [];
                /** @var array<string, mixed> $expectedVersionsByRawId */
                $expectedVersionsByRawId = is_array($pending['row_versions'] ?? null) ? $pending['row_versions'] : [];
                $revalidate = (bool) ($pending['revalidate_on_commit'] ?? $action->shouldRevalidateOnApprovalCommit());

                $txResult = $this->executeLockedMergePlan(
                    table: $table,
                    config: $config,
                    builder: $builder,
                    action: $action,
                    request: $request,
                    orderedUniqueIds: $orderedUniqueIds,
                    sortedLockIds: $sortedLockIds,
                    rowKeyById: $rowKeyById,
                    masterKey: $masterKey,
                    masterRawId: $masterRawId,
                    choicesResolver: fn (array $allowedFieldEntries, array $rowByKey): array => $this->rehydrateStoredChoices($storedChoices, $rowKeyById),
                    expectedVersionsByRawId: $expectedVersionsByRawId,
                    expectedStateHash: (string) ($pending['state_hash'] ?? ''),
                    expectedChoicesHash: null,
                    revalidateState: $revalidate,
                    tokenCanCommit: true,
                    enforceParticipantAuth: false,
                    allowApprovalHandoff: false,
                    excludedStateAttributes: $this->resolveExcludedStateAttributes($action),
                    approvalRequestId: $approvalRequest->id,
                );

                if ($txResult['mode'] === 'disposition_misconfigured') {
                    throw MergeConflictException::planMismatch(trans('tabula::tabula.merge.errors.disposition_misconfigured'));
                }

                if ($txResult['mode'] === 'blocked') {
                    /** @var list<MergeConflict> $blockers */
                    $blockers = $txResult['blockers'];
                    $first = $blockers[0] ?? null;

                    throw MergeConflictException::planMismatch(
                        $first?->message ?? trans('tabula::tabula.merge.errors.blocked'),
                        $first?->rowKeys ?? [],
                    );
                }

                $executedAt = CarbonImmutable::now('UTC')->toIso8601ZuluString();

                $this->dispatchRecordsMergedEvent($table, $action, $txResult, $request);
                $mergeMeta = $this->buildMergeResultMeta($action, $txResult, $approvalRequest->id);

                TableQueryEngine::markFreshWriteSession($request, $table, $config);

                /** @var Model $master */
                $master = $txResult['master'];
                $freshMaster = $master->fresh() ?? $master;

                if ($lockedMasterModel !== null && $freshMaster instanceof Model) {
                    $lockedMasterModel->setRawAttributes($freshMaster->getAttributes(), true);
                }

                return [
                    'master' => $freshMaster,
                    'reparented_counts' => $txResult['reparented_counts'],
                    'merge_meta' => $mergeMeta,
                    'executed_at' => $executedAt,
                ];
            };

            $connection = $connectionName !== null ? DB::connection($connectionName) : DB::connection();

            if ($connection->transactionLevel() > 0) {
                return $runInTx();
            }

            return $connection->transaction($runInTx);
        } finally {
            if (! $locksAlreadyHeld) {
                $this->releaseAcquiredLocks($table, $acquiredByMerge, $request);
            }
        }
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function performCommit(
        AbstractTable $table,
        TableConfig $config,
        MergeRecordsAction $action,
        Request $request,
    ): Response {
        if (! PolicyResolver::authorizeAction($action, $table, $config, $request)) {
            throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
        }

        $this->assertExplicitSelectionMode($request);

        $decoded = $this->parseAndDecodeKeys($table, $config, $action, $request);
        $orderedUniqueIds = $decoded['ordered_ids'];
        $rowKeyById = $decoded['row_key_by_id'];

        $rawInput = $this->extractInputArray($request);
        $this->assertNoPrototypePollution($rawInput['field_choices'] ?? null, 'input.field_choices');
        $this->assertNoPrototypePollution($rawInput['row_versions'] ?? null, 'input.row_versions');

        $rawToken = $rawInput['merge_token'] ?? null;

        if (! is_string($rawToken) || trim($rawToken) === '') {
            throw InvalidMergeTokenException::malformed();
        }

        $scopeMeta = $this->resolveTokenScope($table, $request);
        $tokenClaims = $this->tokenCodec->decode(
            token: trim($rawToken),
            actorId: $scopeMeta['actor_id'],
            tenantScope: $scopeMeta['tenant_scope'],
            tableName: $scopeMeta['table_name'],
            routeScope: $scopeMeta['route_scope'],
            actionKey: $action->getKey(),
        );

        $submittedMasterKey = $rawInput['master_key'] ?? null;

        if (! is_string($submittedMasterKey) || $submittedMasterKey === '') {
            throw ValidationException::withMessages([
                'input.master_key' => ['A surviving master_key is required.'],
            ]);
        }

        $masterRawId = $this->resolveSubmittedMasterIdOrFail($table, $config, $request, $submittedMasterKey, $rowKeyById);

        if (! hash_equals($tokenClaims['keys_hash'], $this->computeKeysHash($orderedUniqueIds))
            || ! hash_equals($tokenClaims['master_id'], (string) $masterRawId)
        ) {
            throw MergeConflictException::planMismatch();
        }

        if ($action->getDangerConfirmPhrase() !== null) {
            $expectedPhrase = $action->getDangerConfirmPhrase();
            $submittedPhrase = is_string($rawInput['confirm_phrase'] ?? null)
                ? trim($rawInput['confirm_phrase'])
                : '';

            if (! hash_equals($expectedPhrase, $submittedPhrase)) {
                $msg = trans('tabula::tabula.merge.errors.confirm_phrase_mismatch');

                return response()->json([
                    'message' => $msg,
                    'code' => 'confirmation_phrase_mismatch',
                    'errors' => [
                        'input.confirm_phrase' => [$msg],
                    ],
                ], 422);
            }
        }

        $rawFieldChoices = $rawInput['field_choices'] ?? [];

        if ($rawFieldChoices !== null && ! is_array($rawFieldChoices)) {
            throw ValidationException::withMessages([
                'input.field_choices' => ['The field_choices payload must be an object.'],
            ]);
        }

        $rawFieldChoices = is_array($rawFieldChoices) ? $rawFieldChoices : [];

        $rawVersions = $rawInput['row_versions'] ?? [];

        if ($rawVersions !== null && ! is_array($rawVersions)) {
            throw ValidationException::withMessages([
                'input.row_versions' => ['The row_versions payload must be an object.'],
            ]);
        }

        $rawVersions = is_array($rawVersions) ? $rawVersions : [];
        $expectedVersionsByRawId = [];
        $rawIdByRowKey = array_flip($rowKeyById);

        foreach ($rawVersions as $verRowKey => $clientVer) {
            if (is_string($verRowKey) && isset($rawIdByRowKey[$verRowKey])) {
                $expectedVersionsByRawId[(string) $rawIdByRowKey[$verRowKey]] = $clientVer;
            }
        }

        $builder = TableBuilder::resolve($table, $config, $request);
        $sortedLockIds = $this->sortIdsAscending($orderedUniqueIds);
        $labelResolverForLocks = $action->getDisplayLabelResolver() !== null
            ? static fn (Model $m): string => (string) ($action->getDisplayLabelResolver())($m, $request)
            : null;
        $acquiredByMerge = $this->acquireMergeLocksOrFail($table, $config, $action, $request, $sortedLockIds, $rowKeyById, [], $labelResolverForLocks);

        $connectionName = $this->resolveMergeConnectionName($table);
        $excludedStateAttrs = $this->resolveExcludedStateAttributes($action);
        $approvalNote = is_string($rawInput['approval_note'] ?? null)
            ? trim($rawInput['approval_note'])
            : null;

        try {
            $txResult = DB::connection($connectionName)->transaction(fn (): array => $this->executeLockedMergePlan(
                table: $table,
                config: $config,
                builder: $builder,
                action: $action,
                request: $request,
                orderedUniqueIds: $orderedUniqueIds,
                sortedLockIds: $sortedLockIds,
                rowKeyById: $rowKeyById,
                masterKey: $submittedMasterKey,
                masterRawId: $masterRawId,
                choicesResolver: fn (array $allowedFieldEntries, array $rowByKey): array => $this->validateClientFieldChoices(
                    rawChoices: $rawFieldChoices,
                    allowedFieldEntries: $allowedFieldEntries,
                    rowByKey: $rowByKey,
                    errorPrefix: 'input.field_choices',
                ),
                expectedVersionsByRawId: $expectedVersionsByRawId,
                expectedStateHash: $tokenClaims['state_hash'],
                expectedChoicesHash: $tokenClaims['field_choices_hash'],
                revalidateState: true,
                tokenCanCommit: (bool) $tokenClaims['can_commit'],
                enforceParticipantAuth: true,
                allowApprovalHandoff: true,
                excludedStateAttributes: $excludedStateAttrs,
                actorIdForApproval: $scopeMeta['actor_id'],
                approvalNote: $approvalNote,
            ));
        } finally {
            $this->releaseAcquiredLocks($table, $acquiredByMerge, $request);
        }

        if ($txResult['mode'] === 'disposition_misconfigured') {
            $msg = trans('tabula::tabula.merge.errors.disposition_misconfigured');

            return response()->json([
                'message' => $msg,
                'code' => 'disposition_misconfigured',
                'errors' => [
                    'action' => [$msg],
                ],
            ], 422);
        }

        if ($txResult['mode'] === 'blocked') {
            /** @var list<MergeConflict> $blockers */
            $blockers = $txResult['blockers'];
            $firstMessage = $blockers[0]->message ?? trans('tabula::tabula.merge.errors.blocked');

            return response()->json([
                'message' => $firstMessage,
                'code' => 'merge_blocked',
                'errors' => [
                    'merge' => [$firstMessage],
                ],
                'conflicts' => array_values(array_map(
                    static fn (MergeConflict $conflict): array => $conflict->toArray(),
                    $blockers,
                )),
            ], 422);
        }

        if ($txResult['mode'] === 'approval_pending') {
            $this->dispatchEvent(new TableRecordMergeApprovalRequested(
                tableClass: $table::class,
                tableName: $table->name(),
                actionKey: $action->getKey(),
                approvalRequestId: $txResult['approval_request_id'],
                chainKey: $txResult['chain_key'],
                masterRowKey: $txResult['master_key'],
                absorbedRowKeys: $txResult['absorbed_keys'],
                plannedImpacts: $txResult['planned_impacts'],
                user: $request->user(),
                ip: $request->ip(),
            ));

            /** @var array<string, int> $summaryCounts */
            $summaryCounts = $txResult['reparented_summary'];
            $mergeMeta = [
                'master_key' => $txResult['master_key'],
                'absorbed_keys' => $txResult['absorbed_keys'],
                'disposition' => $action->getDisposition()->value,
                'reparented_counts' => $summaryCounts === [] ? new stdClass : $summaryCounts,
                'approval_status' => 'pending',
                'approval_request_id' => $txResult['approval_request_id'],
                'chain_key' => $txResult['chain_key'],
            ];

            $this->dispatchEvent(new TableActionExecuted(
                tableClass: $table::class,
                tableName: $table->name(),
                actionKey: $action->getKey(),
                scope: 'bulk',
                affectedCount: count($orderedUniqueIds),
                affectedKeys: $txResult['ordered_row_keys'],
                changedFields: [],
                user: $request->user(),
                ip: $request->ip(),
                meta: ['merge' => $mergeMeta],
            ));

            TableQueryEngine::markFreshWriteSession($request, $table, $config);

            $result = ActionResult::info(trans('tabula::tabula.merge.approval_required_notice'))
                ->clearSelection()
                ->refreshTable()
                ->meta(['merge' => $mergeMeta]);

            return response()->json($result->toArray());
        }

        if (! ($txResult['already_dispatched_merged_event'] ?? false)) {
            $this->dispatchRecordsMergedEvent($table, $action, $txResult, $request);
        }

        $mergeMeta = $this->buildMergeResultMeta($action, $txResult);

        $this->dispatchEvent(new TableActionExecuted(
            tableClass: $table::class,
            tableName: $table->name(),
            actionKey: $action->getKey(),
            scope: 'bulk',
            affectedCount: count($orderedUniqueIds),
            affectedKeys: $txResult['ordered_row_keys'],
            changedFields: array_keys($txResult['winning_audit_fields']),
            user: $request->user(),
            ip: $request->ip(),
            meta: ['merge' => $mergeMeta],
        ));

        TableQueryEngine::markFreshWriteSession($request, $table, $config);

        /** @var array<string, int> $reparentedCounts */
        $reparentedCounts = $txResult['reparented_counts'];
        $dupCount = count($txResult['absorbed_keys']);
        $dupNoun = $dupCount === 1 ? 'duplicate record' : 'duplicate records';
        $message = "Merged {$dupCount} {$dupNoun} into {$txResult['master_label']}.";
        $totalReparented = array_sum($reparentedCounts);

        if ($totalReparented > 0) {
            $relNoun = $totalReparented === 1 ? 'related record' : 'related records';
            $message .= " Re-parented {$totalReparented} {$relNoun}.";
        }

        $customResult = $txResult['action_result'] ?? null;

        if ($customResult instanceof ActionResult) {
            $result = $customResult
                ->clearSelection()
                ->meta(['merge' => $mergeMeta]);

            if ($result->getMessage() === null) {
                $result->message($message);
            }
        } else {
            $result = ActionResult::success($message)
                ->clearSelection()
                ->refreshTable()
                ->meta(['merge' => $mergeMeta]);
        }

        $serializedUndo = null;
        $undo = $result->getUndo();

        if ($undo !== null) {
            $undoStore = $this->undoStore ?? Container::getInstance()->make(UndoTokenStore::class);
            $serializedUndo = $undoStore->issue(
                actorId: $scopeMeta['actor_id'],
                tableName: $table->name(),
                actionKey: $action->getKey(),
                columnKey: null,
                handler: $undo['handler'],
                payload: $undo['payload'],
                label: $undo['label'],
                ttlSeconds: $undo['ttl_seconds'],
            );
        }

        $serializedRow = $result->getRow() !== null
            ? $this->serializer->serializeRow($table, $config, $result->getRow(), $request)
            : null;

        return response()->json($result->toArray($serializedUndo, $serializedRow));
    }

    /**
     * Execute the shared locked transaction body for both commit() and executeApprovedMerge().
     *
     * @param  AbstractTable<mixed>  $table
     * @param  list<int|string>  $orderedUniqueIds
     * @param  list<int|string>  $sortedLockIds
     * @param  array<string, string>  $rowKeyById
     * @param  Closure(array<string, array{field: MergeField, column: Column<mixed>|null, is_masked: bool}>, array<string, Model>): array<string, array{source: 'row'|'strategy'|'custom', row_key?: string, value?: mixed}>  $choicesResolver
     * @param  array<string, mixed>|null  $expectedVersionsByRawId
     * @param  list<string>  $excludedStateAttributes
     * @return array<string, mixed>
     */
    private function executeLockedMergePlan(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        MergeRecordsAction $action,
        Request $request,
        array $orderedUniqueIds,
        array $sortedLockIds,
        array $rowKeyById,
        string $masterKey,
        string|int $masterRawId,
        Closure $choicesResolver,
        ?array $expectedVersionsByRawId,
        string $expectedStateHash,
        ?string $expectedChoicesHash,
        bool $revalidateState,
        bool $tokenCanCommit,
        bool $enforceParticipantAuth,
        bool $allowApprovalHandoff,
        array $excludedStateAttributes,
        ?string $actorIdForApproval = null,
        ?string $approvalNote = null,
        ?string $approvalRequestId = null,
    ): array {
        $query = $this->buildTargetQuery($table, $config, $action, $request, useReadConnection: false);
        $rowKeyCol = $config->getRowKey();
        $qualifiedKey = $query->getModel()->qualifyColumn($rowKeyCol);

        if ($action->getDisposition() === DuplicateDisposition::SoftDelete && ! $this->modelUsesSoftDeletes($query->getModel())) {
            return ['mode' => 'disposition_misconfigured'];
        }

        /** @var EloquentCollection<int, Model> $lockedCollection */
        $lockedCollection = (clone $query)
            ->whereIn($qualifiedKey, $sortedLockIds)
            ->reorder()
            ->orderBy($qualifiedKey, 'asc')
            ->lockForUpdate()
            ->get();

        $orderedModels = $this->orderModelsBySelection($query, $lockedCollection, $orderedUniqueIds, $rowKeyCol);

        if ($orderedModels->count() < count($orderedUniqueIds)) {
            $missingKeys = $this->collectMissingRowKeys($orderedModels, $orderedUniqueIds, $rowKeyCol, $rowKeyById);

            throw MergeConflictException::recordMissing($missingKeys);
        }

        $explicitState = new TableQueryState(timezone: $config->resolveTimezone($request));
        $queryContext = ActionExecutor::buildQueryContext($table, $config, $explicitState, $request);
        $table->afterPaginate($orderedModels, $queryContext);
        $table->authorizeMany($orderedModels, $request);

        $rowByKey = $this->indexModelsByRowKey($orderedModels, $rowKeyById, $rowKeyCol);
        $this->assertSelectionEligibilityAndCohort($table, $config, $action, $orderedModels, $rowByKey, $request);

        $master = $rowByKey[$masterKey] ?? null;

        if (! $master instanceof Model) {
            throw MergeConflictException::recordMissing([$masterKey]);
        }

        $split = $this->splitMasterAndDuplicates($query, $orderedModels, $rowKeyCol, $master);
        $duplicates = $split['duplicates'];

        if ($enforceParticipantAuth) {
            $this->authorizeMergeParticipants($table, $config, $action, $request, $master, $duplicates);
        }

        $allowedFieldEntries = $this->filterAllowedMergeFields($builder, $orderedModels, $action, $request);
        $validatedChoices = $choicesResolver($allowedFieldEntries, $rowByKey);

        $duplicateKeys = [];
        $duplicateRawIds = [];
        $duplicateRowKeysById = [];

        foreach ($duplicates as $duplicate) {
            $dRawId = data_get($duplicate, $rowKeyCol);
            $dKey = $rowKeyById[(string) $dRawId];
            $duplicateKeys[] = $dKey;
            $duplicateRawIds[] = is_int($dRawId) || is_string($dRawId) ? $dRawId : (string) $dRawId;
            $duplicateRowKeysById[(string) $dRawId] = $dKey;
        }

        $fieldPlan = $this->resolveFieldPlan(
            allowedFieldEntries: $allowedFieldEntries,
            validatedChoices: $validatedChoices,
            master: $master,
            masterKey: $masterKey,
            duplicates: $duplicates,
            rowByKey: $rowByKey,
            rowKeyById: $rowKeyById,
            rowKeyCol: $rowKeyCol,
            request: $request,
        );

        if ($expectedChoicesHash !== null) {
            $choicesHash = $this->computeFieldChoicesHash($fieldPlan['canonical_choices']);

            if (! hash_equals($expectedChoicesHash, $choicesHash)) {
                throw MergeConflictException::planMismatch();
            }
        }

        $impactEval = $this->evaluateRelationImpacts($action, $master, $duplicates, $duplicateRowKeysById, $rowKeyCol, $request);
        $liveStateHash = '';

        if ($revalidateState) {
            $versionConflictKeys = [];

            if ($expectedVersionsByRawId !== null) {
                foreach ($orderedModels as $lockedModel) {
                    $rId = (string) data_get($lockedModel, $rowKeyCol);

                    if (array_key_exists($rId, $expectedVersionsByRawId)) {
                        $liveVer = $this->serializer->resolveRowVersion($config, $lockedModel);
                        $expectedRaw = $expectedVersionsByRawId[$rId];
                        $expectedVer = $expectedRaw !== null ? ScalarNormalizer::toNullableString($expectedRaw) : null;

                        if (($liveVer === null) !== ($expectedVer === null) || ($liveVer !== null && (string) $liveVer !== (string) $expectedVer)) {
                            $versionConflictKeys[] = $rowKeyById[$rId];
                        }
                    }
                }
            }

            $liveStateHash = $this->computeStateHash(
                config: $config,
                orderedModels: $orderedModels,
                rowKeyCol: $rowKeyCol,
                allowedFieldEntries: $allowedFieldEntries,
                plannedImpactsByRelation: $impactEval['planned_by_relation'],
                duplicates: $duplicates,
                excludedAttributes: $excludedStateAttributes,
            );

            if ($versionConflictKeys !== [] || ($expectedStateHash !== '' && ! hash_equals($expectedStateHash, $liveStateHash))) {
                $freshRows = $this->serializeConflictRows($table, $config, $orderedModels, $request);

                throw MergeConflictException::versionConflict(
                    $versionConflictKeys !== [] ? $versionConflictKeys : array_keys($rowByKey),
                    $freshRows,
                );
            }
        }

        if ($fieldPlan['validation_errors'] !== []) {
            throw ValidationException::withMessages($fieldPlan['validation_errors']);
        }

        if ($revalidateState) {
            $conflicts = $this->evaluateConflictCheckers(
                $action,
                $master,
                $duplicates,
                $fieldPlan['resolved_values'],
                $request,
                $impactEval['planned_by_relation'],
                $impactEval['conflicts'],
            );

            $blockers = [];

            foreach ($conflicts as $conflict) {
                if ($conflict->severity === 'blocker') {
                    $blockers[] = $conflict;
                }
            }

            if ($blockers !== [] || ! $tokenCanCommit) {
                return [
                    'mode' => 'blocked',
                    'blockers' => $blockers,
                ];
            }
        }

        $actualMasterRawId = data_get($master, $rowKeyCol);
        $resolvedMasterId = is_int($actualMasterRawId) || is_string($actualMasterRawId) ? $actualMasterRawId : $masterRawId;
        $winningAuditFields = $this->buildRedactedWinningFields($allowedFieldEntries, $fieldPlan['resolved_values']);
        $provenance = $this->buildFieldProvenance($fieldPlan['fields_payload']);

        if ($allowApprovalHandoff) {
            $requiresApproval = $this->evaluateRequiresApproval(
                action: $action,
                master: $master,
                duplicates: $duplicates,
                resolvedFields: $fieldPlan['resolved_values'],
                plannedImpacts: $impactEval['planned_by_relation'],
                request: $request,
            );
            $approvalChain = $action->getMergeApprovalChain();

            if ($requiresApproval && $approvalChain !== null) {
                $lockedVersionsByRawId = [];

                foreach ($orderedModels as $lockedModel) {
                    $lockedVersionsByRawId[(string) data_get($lockedModel, $rowKeyCol)] = $this->serializer->resolveRowVersion($config, $lockedModel);
                }

                $pendingPlan = [
                    'version' => 1,
                    'table_class' => $table::class,
                    'table_name' => $table->name(),
                    'action_key' => $action->getKey(),
                    'connection' => $this->resolveMergeConnectionName($table),
                    'row_key_column' => $rowKeyCol,
                    'master_id' => $resolvedMasterId,
                    'duplicate_ids' => $duplicateRawIds,
                    'master_row_key' => $masterKey,
                    'absorbed_row_keys' => $duplicateKeys,
                    'field_choices' => $fieldPlan['canonical_choices'],
                    'row_versions' => $lockedVersionsByRawId,
                    'state_hash' => $liveStateHash,
                    'disposition' => $action->getDisposition()->value,
                    'revalidate_on_commit' => $action->shouldRevalidateOnApprovalCommit(),
                    'skip_model_status_update' => true,
                ];

                $engine = $this->approvalEngine ?? ApprovalEngine::resolveInstance();
                $tenantScope = $engine->resolveTenantScope($request, $approvalChain);
                $subIdemKey = hash('sha256', ($actorIdForApproval ?? '').'|'.$table->name().'|'.$action->getKey().'|'.$masterKey.'|'.$liveStateHash);

                $submission = $engine->submit(new ApprovalSubmissionContext(
                    model: $master,
                    request: $request,
                    actor: $request->user(),
                    input: $approvalNote !== null && $approvalNote !== '' ? ['note' => $approvalNote] : [],
                    chain: $approvalChain,
                    tenantScope: $tenantScope,
                    idempotencyKey: $subIdemKey,
                    config: [
                        'skip_from_state_check' => true,
                        'skip_model_status_update' => true,
                        'pending_merge_locks_held' => true,
                        'meta' => [
                            'pending_merge' => $pendingPlan,
                        ],
                    ],
                ));

                $approvalReq = $submission->approvalRequest;

                if ($approvalReq !== null && $approvalReq->status === ApprovalStatus::Approved) {
                    $executedMeta = is_array($approvalReq->meta['pending_merge']['reparented_counts'] ?? null)
                        ? $approvalReq->meta['pending_merge']['reparented_counts']
                        : [];
                    $freshMaster = $master->fresh() ?? $master;

                    return [
                        'mode' => 'immediate',
                        'master' => $freshMaster,
                        'master_label' => $this->resolveDisplayLabel($action, $builder, $request, $freshMaster),
                        'master_key' => $masterKey,
                        'master_raw_id' => $resolvedMasterId,
                        'absorbed_keys' => $duplicateKeys,
                        'absorbed_raw_ids' => $duplicateRawIds,
                        'winning_audit_fields' => $winningAuditFields,
                        'provenance' => $provenance,
                        'reparented_counts' => $executedMeta,
                        'action_result' => null,
                        'ordered_row_keys' => array_keys($rowByKey),
                        'approval_request_id' => $approvalReq->id,
                        'already_dispatched_merged_event' => true,
                    ];
                }

                $plannedSummary = [];

                foreach ($impactEval['planned_by_relation'] as $relName => $relInfo) {
                    $plannedSummary[$relName] = (int) ($relInfo['count'] ?? 0);
                }

                return [
                    'mode' => 'approval_pending',
                    'approval_request_id' => $approvalReq?->id ?? '',
                    'chain_key' => $approvalChain->getKey(),
                    'master_key' => $masterKey,
                    'absorbed_keys' => $duplicateKeys,
                    'planned_impacts' => $impactEval['planned_by_relation'],
                    'reparented_summary' => $plannedSummary,
                    'ordered_row_keys' => array_keys($rowByKey),
                ];
            }
        }

        $execution = $this->performMergeExecution(
            table: $table,
            config: $config,
            action: $action,
            master: $master,
            duplicates: $duplicates,
            allowedFieldEntries: $allowedFieldEntries,
            resolvedFields: $fieldPlan['resolved_values'],
            canonicalChoices: $fieldPlan['canonical_choices'],
            plannedImpacts: $impactEval['planned_by_relation'],
            request: $request,
        );

        $freshMaster = $master->fresh() ?? $master;

        return [
            'mode' => 'immediate',
            'master' => $freshMaster,
            'master_label' => $this->resolveDisplayLabel($action, $builder, $request, $freshMaster),
            'master_key' => $masterKey,
            'master_raw_id' => $resolvedMasterId,
            'absorbed_keys' => $duplicateKeys,
            'absorbed_raw_ids' => $duplicateRawIds,
            'winning_audit_fields' => $winningAuditFields,
            'provenance' => $provenance,
            'reparented_counts' => $execution['reparented_counts'],
            'action_result' => $execution['action_result'],
            'ordered_row_keys' => array_keys($rowByKey),
            'approval_request_id' => $approvalRequestId,
            'already_dispatched_merged_event' => false,
        ];
    }

    /**
     * @param  array<string, mixed>  $pending
     * @return array{table: AbstractTable<mixed>, config: TableConfig, action: MergeRecordsAction}
     */
    private function resolvePendingMergeTarget(array $pending, ?Request $request = null): array
    {
        $tableClass = $pending['table_class'] ?? null;
        $actionKey = $pending['action_key'] ?? null;

        if (! is_string($tableClass) || $tableClass === '' || ! class_exists($tableClass) || ! is_string($actionKey) || $actionKey === '') {
            throw MergeConflictException::planMismatch('Pending merge target table or action could not be resolved.');
        }

        $container = Container::getInstance();
        $table = null;

        if ($request !== null && $request->route() !== null) {
            $registry = $container->make(TableRouteRegistry::class);
            $routeName = $request->route()?->getName();
            $definition = $registry->findByRouteName($routeName);

            if ($request->route('scope') !== null && $definition !== null) {
                [, $candidate] = $container->make(ScopedTableResolver::class)->resolve($request);

                if ($candidate instanceof AbstractTable && $candidate::class === $tableClass) {
                    $table = $candidate;
                }
            } elseif ($request->route('scope') === null && $definition !== null && $definition->tableClass === $tableClass) {
                [, $candidate] = $registry->resolveAuthorizedTable($request);

                if ($candidate instanceof AbstractTable && $candidate::class === $tableClass) {
                    $table = $candidate;
                }
            }
        }

        if (! $table instanceof AbstractTable) {
            $table = $container->make($tableClass);

            if (! $table instanceof AbstractTable) {
                throw MergeConflictException::planMismatch('Resolved pending merge target is not an AbstractTable.');
            }

            if ($request !== null) {
                $table = $table->withContext(TableContext::fromRequest($request));
            }
        }

        $config = $table->resolveConfig();
        $builder = TableBuilder::resolve($table, $config, $request ?? Request::create('/'));
        $action = $this->resolveBulkActionIgnoringGroupAuthorization($builder->bulkActions(), $actionKey);

        if (! $action instanceof MergeRecordsAction) {
            throw MergeConflictException::planMismatch("MergeRecordsAction [{$actionKey}] is no longer configured on [{$table->name()}].");
        }

        return [
            'table' => $table,
            'config' => $config,
            'action' => $action,
        ];
    }

    /**
     * Traverse bulk action items (including nested ActionGroups) without gating on maker-level group authorization.
     *
     * @param  list<Action<mixed>|ActionGroup>  $items
     * @return Action<mixed>|null
     */
    private function resolveBulkActionIgnoringGroupAuthorization(array $items, string $actionKey): ?Action
    {
        foreach ($items as $item) {
            if ($item instanceof ActionGroup) {
                $matched = $this->resolveBulkActionIgnoringGroupAuthorization($item->getActions(), $actionKey);

                if ($matched instanceof Action) {
                    return $matched;
                }

                continue;
            }

            if ($item instanceof Action && $item->getKey() === $actionKey) {
                return $item;
            }
        }

        return null;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $pending
     * @return array{
     *     master_raw_id: int|string,
     *     master_row_key: string,
     *     ordered_ids: list<int|string>,
     *     sorted_lock_ids: list<int|string>,
     *     row_key_by_id: array<string, string>,
     * }
     */
    private function resolvePendingMergeParticipants(
        AbstractTable $table,
        TableConfig $config,
        array $pending,
        Request $request,
    ): array {
        $masterRawId = $pending['master_id'] ?? null;
        $dupRawIds = $pending['duplicate_ids'] ?? null;

        if ((! is_string($masterRawId) && ! is_int($masterRawId)) || ! is_array($dupRawIds) || $dupRawIds === []) {
            throw MergeConflictException::planMismatch('Invalid pending merge participant identifiers.');
        }

        $orderedUniqueIds = [$masterRawId, ...array_values($dupRawIds)];
        $masterRowKey = is_string($pending['master_row_key'] ?? null) && $pending['master_row_key'] !== ''
            ? $pending['master_row_key']
            : $this->encodeRawId($table, $config, $request, $masterRawId);

        $rowKeyById = [(string) $masterRawId => $masterRowKey];
        $absorbedKeysMeta = is_array($pending['absorbed_row_keys'] ?? null) ? array_values($pending['absorbed_row_keys']) : [];

        foreach ($dupRawIds as $idx => $dupId) {
            if (! is_string($dupId) && ! is_int($dupId)) {
                throw MergeConflictException::planMismatch('Invalid pending merge duplicate identifier.');
            }

            $dupKey = isset($absorbedKeysMeta[$idx]) && is_string($absorbedKeysMeta[$idx]) && $absorbedKeysMeta[$idx] !== ''
                ? $absorbedKeysMeta[$idx]
                : $this->encodeRawId($table, $config, $request, $dupId);
            $rowKeyById[(string) $dupId] = $dupKey;
        }

        return [
            'master_raw_id' => $masterRawId,
            'master_row_key' => $masterRowKey,
            'ordered_ids' => $orderedUniqueIds,
            'sorted_lock_ids' => $this->sortIdsAscending($orderedUniqueIds),
            'row_key_by_id' => $rowKeyById,
        ];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $txResult
     */
    private function dispatchRecordsMergedEvent(
        AbstractTable $table,
        MergeRecordsAction $action,
        array $txResult,
        Request $request,
    ): void {
        $this->dispatchEvent(new TableRecordsMerged(
            tableClass: $table::class,
            tableName: $table->name(),
            actionKey: $action->getKey(),
            masterRowKey: $txResult['master_key'],
            masterRecordId: $txResult['master_raw_id'],
            absorbedRowKeys: $txResult['absorbed_keys'],
            absorbedRecordIds: $txResult['absorbed_raw_ids'],
            winningFields: $txResult['winning_audit_fields'],
            fieldProvenance: $txResult['provenance'],
            reparentedCounts: $txResult['reparented_counts'],
            disposition: $action->getDisposition()->value,
            user: $request->user(),
            ip: $request->ip(),
            approvalRequestId: $txResult['approval_request_id'],
        ));
    }

    /**
     * @param  array<string, mixed>  $txResult
     * @return array<string, mixed>
     */
    private function buildMergeResultMeta(
        MergeRecordsAction $action,
        array $txResult,
        ?string $approvalRequestId = null,
    ): array {
        /** @var array<string, int> $reparentedCounts */
        $reparentedCounts = $txResult['reparented_counts'];
        $resolvedApprovalId = $approvalRequestId ?? ($txResult['approval_request_id'] ?? null);

        $meta = [
            'master_key' => $txResult['master_key'],
            'absorbed_keys' => $txResult['absorbed_keys'],
            'disposition' => $action->getDisposition()->value,
            'reparented_counts' => $reparentedCounts === [] ? new stdClass : $reparentedCounts,
            'approval_status' => $resolvedApprovalId !== null ? 'approved' : null,
        ];

        if ($resolvedApprovalId !== null) {
            $meta['approval_request_id'] = $resolvedApprovalId;
        }

        return $meta;
    }

    /**
     * @return list<string>
     */
    private function resolveExcludedStateAttributes(MergeRecordsAction $action): array
    {
        $chain = $action->getMergeApprovalChain();

        if ($chain === null) {
            return [];
        }

        $engine = $this->approvalEngine ?? ApprovalEngine::resolveInstance();
        $store = $engine->resolveStore($chain);

        if ($store instanceof JsonColumnApprovalStore) {
            return [$store->getColumn()];
        }

        return [];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  EloquentCollection<int, Model>  $duplicates
     * @param  list<array{field: MergeField, column: Column<mixed>|null, is_masked: bool}>  $allowedFieldEntries
     * @param  array<string, mixed>  $resolvedFields
     * @param  array<string, array<string, mixed>>  $canonicalChoices
     * @param  array<string, array<string, mixed>>  $plannedImpacts
     * @return array{reparented_counts: array<string, int>, action_result: ?ActionResult}
     */
    private function performMergeExecution(
        AbstractTable $table,
        TableConfig $config,
        MergeRecordsAction $action,
        Model $master,
        EloquentCollection $duplicates,
        array $allowedFieldEntries,
        array $resolvedFields,
        array $canonicalChoices,
        array $plannedImpacts,
        Request $request,
    ): array {
        $actionContext = new ActionContext($table, $config, $request, $this->rowKeyEncoders);

        $applyFields = static function () use ($master, $allowedFieldEntries, $resolvedFields): void {
            foreach ($allowedFieldEntries as $entry) {
                $field = $entry['field'];
                $fieldName = $field->getName();

                if (! array_key_exists($fieldName, $resolvedFields)) {
                    continue;
                }

                $master->setAttribute($field->getColumn(), $resolvedFields[$fieldName]);
            }

            $master->save();
        };

        $reparentCallback = null;
        $disposeCallback = null;

        $contextRef = null;

        $reparentCallback = function () use ($action, &$contextRef): array {
            /** @var MergeExecutionContext $ctx */
            $ctx = $contextRef;
            $counts = [];

            foreach ($action->getRelationImpacts() as $impact) {
                $counts[$impact->getRelation()] = MergeRelationReparenter::reparent($impact, $ctx);
            }

            return $counts;
        };

        $disposeCallback = function () use ($action, $master, $duplicates, $request, &$contextRef): int {
            /** @var MergeExecutionContext $ctx */
            $ctx = $contextRef;
            $disposition = $action->getDisposition();
            $disposed = 0;

            if ($disposition === DuplicateDisposition::Custom) {
                $customDispose = $action->getDisposeDuplicateCallback();

                if ($customDispose !== null) {
                    foreach ($duplicates as $duplicate) {
                        $customDispose($duplicate, $master, $request, $ctx);
                        $disposed++;
                    }
                }

                return $disposed;
            }

            if ($disposition === DuplicateDisposition::Archive) {
                $archiveSpec = $action->getArchiveAttributes();

                foreach ($duplicates as $duplicate) {
                    $attrs = [];

                    if ($archiveSpec instanceof Closure) {
                        $raw = $archiveSpec($duplicate, $master, $request);
                        $attrs = is_array($raw) ? $raw : [];
                    } elseif (is_array($archiveSpec)) {
                        $attrs = $archiveSpec;
                    }

                    foreach ($attrs as $attrKey => $attrVal) {
                        if (is_string($attrKey) && ! in_array($attrKey, self::PROTOTYPE_POLLUTION_KEYS, true)) {
                            $duplicate->setAttribute($attrKey, $attrVal);
                        }
                    }

                    $duplicate->save();
                    $disposed++;
                }

                return $disposed;
            }

            if ($disposition === DuplicateDisposition::Delete) {
                foreach ($duplicates as $duplicate) {
                    if ($this->modelUsesSoftDeletes($duplicate)) {
                        $duplicate->forceDelete();
                    } else {
                        $duplicate->delete();
                    }
                    $disposed++;
                }

                return $disposed;
            }

            foreach ($duplicates as $duplicate) {
                $duplicate->delete();
                $disposed++;
            }

            return $disposed;
        };

        $context = new MergeExecutionContext(
            table: $table,
            config: $config,
            request: $request,
            actionContext: $actionContext,
            master: $master,
            duplicates: $duplicates,
            resolvedFields: $resolvedFields,
            fieldChoices: $canonicalChoices,
            plannedImpacts: $plannedImpacts,
            disposition: $action->getDisposition(),
            applyFieldsCallback: $applyFields,
            reparentCallback: $reparentCallback,
            disposeCallback: $disposeCallback,
        );
        $contextRef = $context;

        $mergeHandler = $action->getMergeHandler();

        if ($mergeHandler !== null) {
            $handlerOutcome = $mergeHandler($context);

            return [
                'reparented_counts' => $context->getExecutedReparentCounts() ?? [],
                'action_result' => $handlerOutcome instanceof ActionResult ? $handlerOutcome : null,
            ];
        }

        $context->applyResolvedFieldsToMaster();
        $reparentedCounts = $context->reparentDefaultRelations();
        $context->disposeDuplicates();

        return [
            'reparented_counts' => $reparentedCounts,
            'action_result' => null,
        ];
    }

    private function assertExplicitSelectionMode(Request $request): void
    {
        if ($request->boolean('select_all_matching', false)) {
            $msg = trans('tabula::tabula.merge.errors.select_explicit_rows');

            throw ValidationException::withMessages([
                'select_all_matching' => [$msg],
            ]);
        }
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array{
     *     ordered_ids: list<int|string>,
     *     row_key_by_id: array<string, string>,
     * }
     */
    private function parseAndDecodeKeys(
        AbstractTable $table,
        TableConfig $config,
        MergeRecordsAction $action,
        Request $request,
    ): array {
        $rawKeys = $request->input('keys');

        if (! is_array($rawKeys) || $rawKeys === []) {
            throw ValidationException::withMessages([
                'keys' => [trans('tabula::tabula.selection.min_rows', ['min' => $action->getMinRows()])],
            ]);
        }

        $orderedIds = [];
        $rowKeyById = [];

        foreach ($rawKeys as $index => $token) {
            if (! is_string($token) || $token === '') {
                throw ValidationException::withMessages([
                    "keys.{$index}" => ['Each selected row key must be a non-empty string.'],
                ]);
            }

            try {
                $decoded = $this->decodeRowKey($table, $config, $request, $token);
            } catch (InvalidRowKeyException $e) {
                throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'), previous: $e);
            }

            $idStr = (string) $decoded;

            if (! isset($rowKeyById[$idStr])) {
                $rowKeyById[$idStr] = $token;
                $orderedIds[] = is_int($decoded) || is_string($decoded) ? $decoded : $idStr;
            }
        }

        $count = count($orderedIds);

        if ($count < $action->getMinRows()) {
            throw ValidationException::withMessages([
                'keys' => [trans('tabula::tabula.selection.min_rows', ['min' => $action->getMinRows()])],
            ]);
        }

        if ($count > $action->getMaxRows()) {
            throw ValidationException::withMessages([
                'keys' => ["You can merge at most {$action->getMaxRows()} rows at once."],
            ]);
        }

        return [
            'ordered_ids' => $orderedIds,
            'row_key_by_id' => $rowKeyById,
        ];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, string>  $rowKeyById
     */
    private function resolveSubmittedMasterIdOrFail(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        string $masterKey,
        array $rowKeyById,
    ): string|int {
        foreach ($rowKeyById as $rawIdStr => $knownKey) {
            if ($knownKey === $masterKey) {
                return $rawIdStr;
            }
        }

        try {
            $decodedMaster = $this->decodeRowKey($table, $config, $request, $masterKey);
        } catch (InvalidRowKeyException $e) {
            throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'), previous: $e);
        }

        if (isset($rowKeyById[(string) $decodedMaster])) {
            return (string) $decodedMaster;
        }

        throw ValidationException::withMessages([
            'input.master_key' => ['The selected master_key must belong to the selected records.'],
        ]);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function assertValidOrMissingMasterKey(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        string $masterKey,
        string $field,
    ): never {
        try {
            $this->decodeRowKey($table, $config, $request, $masterKey);
        } catch (InvalidRowKeyException $e) {
            throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'), previous: $e);
        }

        throw ValidationException::withMessages([
            $field => ['The selected master_key must belong to the selected records.'],
        ]);
    }

    private function assertNoPrototypePollution(mixed $value, string $path): void
    {
        if (! is_array($value)) {
            return;
        }

        foreach ($value as $key => $nested) {
            if (is_string($key) && in_array($key, self::PROTOTYPE_POLLUTION_KEYS, true)) {
                throw ValidationException::withMessages([
                    "{$path}.{$key}" => ["Disallowed key [{$key}]."],
                ]);
            }

            if (is_array($nested)) {
                $this->assertNoPrototypePollution($nested, "{$path}.{$key}");
            }
        }
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return Builder<Model>
     */
    private function buildTargetQuery(
        AbstractTable $table,
        TableConfig $config,
        MergeRecordsAction $action,
        Request $request,
        bool $useReadConnection,
    ): Builder {
        $query = $table->query();

        if ($action->includesTrashed() && $query->hasMacro('withTrashed')) {
            $query->withTrashed();
        }

        if ($useReadConnection) {
            TableQueryEngine::applyReadConnectionToBuilder($query, $config, $request, $table);
        }

        return $query;
    }

    /**
     * @param  Builder<Model>  $query
     * @param  EloquentCollection<int, Model>  $loaded
     * @param  list<int|string>  $orderedIds
     * @return EloquentCollection<int, Model>
     */
    private function orderModelsBySelection(Builder $query, EloquentCollection $loaded, array $orderedIds, string $rowKeyCol): EloquentCollection
    {
        $byId = [];

        foreach ($loaded as $model) {
            $byId[(string) data_get($model, $rowKeyCol)] = $model;
        }

        $ordered = [];

        foreach ($orderedIds as $id) {
            $key = (string) $id;

            if (isset($byId[$key])) {
                $ordered[] = $byId[$key];
            }
        }

        return $query->getModel()->newCollection($ordered);
    }

    /**
     * @param  EloquentCollection<int, Model>  $models
     * @param  array<string, string>  $rowKeyById
     * @return array<string, Model>
     */
    private function indexModelsByRowKey(EloquentCollection $models, array $rowKeyById, string $rowKeyCol): array
    {
        $indexed = [];

        foreach ($models as $model) {
            $idStr = (string) data_get($model, $rowKeyCol);
            $rKey = $rowKeyById[$idStr] ?? null;

            if ($rKey !== null) {
                $indexed[$rKey] = $model;
            }
        }

        return $indexed;
    }

    /**
     * @param  EloquentCollection<int, Model>  $orderedModels
     * @param  array<string, Model>  $rowByKey
     */
    private function assertSelectionEligibilityAndCohort(
        AbstractTable $table,
        TableConfig $config,
        MergeRecordsAction $action,
        EloquentCollection $orderedModels,
        array $rowByKey,
        Request $request,
    ): void {
        $selectionConfig = $config->getSelectionConfig();
        $unselectableKeys = [];
        $ineligibleKeys = [];

        foreach ($rowByKey as $rKey => $model) {
            if ($selectionConfig !== null && ! $selectionConfig->isRowSelectable($model, $request)) {
                $unselectableKeys[] = $rKey;
            }

            if (! $action->isRowEligible($model, $request)) {
                $ineligibleKeys[] = $rKey;
            }
        }

        if ($unselectableKeys !== []) {
            throw ValidationException::withMessages([
                'keys' => ['Selection contains rows that cannot be selected: '.implode(', ', $unselectableKeys)],
            ]);
        }

        if ($ineligibleKeys !== []) {
            throw ValidationException::withMessages([
                'keys' => ['Selection contains rows ineligible for merge: '.implode(', ', $ineligibleKeys)],
            ]);
        }

        $firstModel = $orderedModels->first();

        if (! $firstModel instanceof Model) {
            return;
        }

        if ($selectionConfig !== null && $selectionConfig->hasCohortConstraint()) {
            $expected = $selectionConfig->resolveCohort($firstModel);

            foreach ($orderedModels as $model) {
                if ($selectionConfig->resolveCohort($model) !== $expected) {
                    throw ValidationException::withMessages([
                        'keys' => [$selectionConfig->getMatchReason() ?? 'Selected rows must belong to the same cohort.'],
                    ]);
                }
            }
        }

        if ($action->hasCohortConstraint()) {
            $expectedActionCohort = $action->resolveCohort($firstModel);

            foreach ($orderedModels as $model) {
                if ($action->resolveCohort($model) !== $expectedActionCohort) {
                    throw ValidationException::withMessages([
                        'keys' => [$action->getMatchReason() ?? 'Selected rows must satisfy this action\'s cohort constraint.'],
                    ]);
                }
            }
        }
    }

    /**
     * Enforce per-row authorization across master (update / custom ability) and every duplicate (disposition ability / custom ability).
     *
     * @param  AbstractTable<mixed>  $table
     * @param  EloquentCollection<int, Model>  $duplicates
     */
    private function authorizeMergeParticipants(
        AbstractTable $table,
        TableConfig $config,
        MergeRecordsAction $action,
        Request $request,
        Model $master,
        EloquentCollection $duplicates,
    ): void {
        if (! $action->isAuthorized($request, $master)) {
            throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
        }

        foreach ($duplicates as $duplicate) {
            if (! $action->isAuthorized($request, $duplicate)) {
                throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
            }
        }

        if ($action->hasExplicitAuthorize() || ! $config->usesPolicy()) {
            return;
        }

        $customAbility = $action->getPolicyAbility();

        if ($customAbility !== null) {
            if (! PolicyResolver::allows($request, $config, $table, $customAbility, $master)) {
                throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
            }

            foreach ($duplicates as $duplicate) {
                if (! PolicyResolver::allows($request, $config, $table, $customAbility, $duplicate)) {
                    throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
                }
            }

            return;
        }

        if (! PolicyResolver::allows($request, $config, $table, 'update', $master)) {
            throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
        }

        $dupAbility = PolicyResolver::mergeDuplicatePolicyAbility($action);

        foreach ($duplicates as $duplicate) {
            if (! PolicyResolver::allows($request, $config, $table, $dupAbility, $duplicate)) {
                throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
            }
        }
    }

    /**
     * Filter mergeableFields against table visibility, MaskedTextCell / sensitive() DLP protection, and per-field authorize() closures.
     *
     * @param  EloquentCollection<int, Model>  $orderedModels
     * @return array<string, array{field: MergeField, column: Column<mixed>|null, is_masked: bool}>
     */
    private function filterAllowedMergeFields(
        TableBuilder $builder,
        EloquentCollection $orderedModels,
        MergeRecordsAction $action,
        Request $request,
    ): array {
        /** @var array<string, Column<mixed>> $columnsByKey */
        $columnsByKey = [];

        /** @var array<string, list<Column<mixed>>> $columnsByTarget */
        $columnsByTarget = [];

        foreach ($builder->columns() as $col) {
            if (! $col instanceof Column) {
                continue;
            }

            $colKey = $col->getKey();
            $colAttr = $col->getAttribute();
            $columnsByKey[$colKey] = $col;
            $columnsByTarget[$colKey][] = $col;
            $columnsByTarget[$colAttr][] = $col;

            if (str_contains($colAttr, '->')) {
                $columnsByTarget[str_replace('->', '.', $colAttr)][] = $col;
            }

            if ($col->getJsonPath() !== null) {
                $jsonPath = (string) $col->getJsonPath();
                $columnsByTarget[$jsonPath][] = $col;
                $columnsByTarget[str_replace('.', '->', $jsonPath)][] = $col;

                if (str_contains($jsonPath, '->')) {
                    $columnsByTarget[str_replace('->', '.', $jsonPath)][] = $col;
                }
            }
        }

        $sensitiveTargets = $this->collectSensitiveTargets($builder);
        $allowed = [];

        foreach ($action->getMergeFields() as $field) {
            $name = $field->getName();
            $columnName = $field->getColumn();
            $exactCol = $columnsByKey[$name] ?? $columnsByKey[$columnName] ?? null;

            $matchingCols = [];
            $seenColIds = [];
            $lookupTargets = [$name, $columnName];

            if (str_contains($columnName, '->')) {
                $lookupTargets[] = str_replace('->', '.', $columnName);
            } elseif (str_contains($columnName, '.')) {
                $lookupTargets[] = str_replace('.', '->', $columnName);
            }

            foreach ($lookupTargets as $target) {
                foreach ($columnsByTarget[$target] ?? [] as $candidate) {
                    $id = spl_object_id($candidate);

                    if (! isset($seenColIds[$id])) {
                        $seenColIds[$id] = true;
                        $matchingCols[] = $candidate;
                    }
                }
            }

            if ($exactCol instanceof Column) {
                if (! $exactCol->isVisible($request)) {
                    continue;
                }
            } elseif ($matchingCols !== []) {
                $anyVisible = false;

                foreach ($matchingCols as $col) {
                    if ($col->isVisible($request)) {
                        $anyVisible = true;

                        break;
                    }
                }

                if (! $anyVisible) {
                    continue;
                }
            }

            $isMasked = isset($sensitiveTargets['keys'][$name])
                || isset($sensitiveTargets['keys'][$columnName])
                || $this->matchesSensitiveTargets($name, $sensitiveTargets['attributes'])
                || $this->matchesSensitiveTargets($columnName, $sensitiveTargets['attributes']);

            if (! $isMasked) {
                foreach ($matchingCols as $col) {
                    if (
                        $col->isSensitive()
                        || isset($sensitiveTargets['keys'][$col->getKey()])
                        || $this->matchesSensitiveTargets($col->getAttribute(), $sensitiveTargets['attributes'])
                        || $this->matchesSensitiveTargets($col->getJsonPath(), $sensitiveTargets['attributes'])
                    ) {
                        $isMasked = true;

                        break;
                    }
                }
            }

            if ($isMasked && (! $field->allowsMasked() || ! $field->hasAuthorizeCallback())) {
                continue;
            }

            $authorizedAllRows = true;

            foreach ($orderedModels as $model) {
                if (! $field->isAuthorizedFor($request, $model)) {
                    $authorizedAllRows = false;

                    break;
                }
            }

            if (! $authorizedAllRows) {
                continue;
            }

            $allowed[$name] = [
                'field' => $field,
                'column' => $this->selectMatchedMergeColumn($exactCol, $matchingCols, $request),
                'is_masked' => $isMasked,
            ];
        }

        return $allowed;
    }

    /**
     * Collect keys, attributes, and jsonPaths of MaskedTextCell and Column::sensitive() columns.
     *
     * @return array{keys: array<string, true>, attributes: array<string, true>}
     */
    private function collectSensitiveTargets(TableBuilder $builder): array
    {
        $targets = TableQueryEngine::resolveSensitiveColumnTargets($builder);
        $keys = $targets['keys'];
        $attributes = $targets['attributes'];

        foreach ($builder->columns() as $col) {
            if (! $col instanceof Column || ! $col->isSensitive()) {
                continue;
            }

            $key = $col->getKey();
            $attribute = $col->getAttribute();
            $jsonPath = $col->getJsonPath();

            $keys[$key] = true;
            $attributes[$key] = true;
            $attributes[$attribute] = true;

            if (str_contains($attribute, '->')) {
                $attributes[str_replace('->', '.', $attribute)] = true;
            }

            if ($jsonPath !== null) {
                $jsonPathStr = (string) $jsonPath;
                $attributes[$jsonPathStr] = true;
                $attributes[str_replace('.', '->', $jsonPathStr)] = true;

                if (str_contains($jsonPathStr, '->')) {
                    $attributes[str_replace('->', '.', $jsonPathStr)] = true;
                }
            }
        }

        return [
            'keys' => $keys,
            'attributes' => $attributes,
        ];
    }

    /**
     * Check sensitive attribute/jsonPath targets across both dot and arrow forms.
     *
     * @param  array<string, true>  $sensitiveAttributes
     */
    private function matchesSensitiveTargets(?string $target, array $sensitiveAttributes): bool
    {
        if ($target === null || $target === '' || $sensitiveAttributes === []) {
            return false;
        }

        if (TableQueryEngine::matchesSensitiveTarget($target, $sensitiveAttributes)) {
            return true;
        }

        if (str_contains($target, '->')) {
            return TableQueryEngine::matchesSensitiveTarget(str_replace('->', '.', $target), $sensitiveAttributes);
        }

        return false;
    }

    /**
     * Select the best column metadata carrier without losing MaskedTextCell formatting when multiple columns share an attribute.
     *
     * @param  Column<mixed>|null  $exactCol
     * @param  list<Column<mixed>>  $matchingCols
     * @return Column<mixed>|null
     */
    private function selectMatchedMergeColumn(?Column $exactCol, array $matchingCols, Request $request): ?Column
    {
        if ($exactCol instanceof Column) {
            return $exactCol;
        }

        $firstMasked = null;
        $firstVisible = null;

        foreach ($matchingCols as $col) {
            $visible = $col->isVisible($request);
            $masked = $col->getComponent() instanceof MaskedTextCell;

            if ($visible && $masked) {
                return $col;
            }

            if ($masked && $firstMasked === null) {
                $firstMasked = $col;
            }

            if ($visible && $firstVisible === null) {
                $firstVisible = $col;
            }
        }

        return $firstMasked ?? $firstVisible ?? ($matchingCols[0] ?? null);
    }

    /**
     * @param  EloquentCollection<int, Model>  $orderedModels
     * @param  array<string, array{field: MergeField, column: Column<mixed>|null, is_masked: bool}>  $allowedFieldEntries
     * @param  array<string, string>  $rowKeyById
     */
    private function resolveRecommendedMaster(
        MergeRecordsAction $action,
        EloquentCollection $orderedModels,
        array $allowedFieldEntries,
        string $rowKeyCol,
        array $rowKeyById,
        Request $request,
    ): Model {
        $strategy = $action->getMasterStrategy();

        if ($strategy instanceof Closure) {
            $picked = $strategy($orderedModels, $request);

            if ($picked instanceof Model) {
                $pickedId = (string) data_get($picked, $rowKeyCol);

                foreach ($orderedModels as $candidate) {
                    if ((string) data_get($candidate, $rowKeyCol) === $pickedId) {
                        return $candidate;
                    }
                }
            } elseif (is_string($picked) || is_int($picked)) {
                foreach ($orderedModels as $candidate) {
                    $cId = (string) data_get($candidate, $rowKeyCol);

                    if ($cId === (string) $picked || ($rowKeyById[$cId] ?? null) === (string) $picked) {
                        return $candidate;
                    }
                }
            }

            return $orderedModels->first();
        }

        if ($strategy === MergeMasterStrategy::FirstSelected) {
            return $orderedModels->first();
        }

        $models = $orderedModels->all();

        if ($strategy === MergeMasterStrategy::MostComplete) {
            $bestModel = $models[0];
            $bestScore = -1;

            foreach ($models as $candidate) {
                $score = 0;

                foreach ($allowedFieldEntries as $entry) {
                    if (! $this->isEmptyMergeValue($entry['field']->extractRawValue($candidate))) {
                        $score++;
                    }
                }

                if ($score > $bestScore || ($score === $bestScore && $this->compareModelsByTimestamp($candidate, $bestModel, $rowKeyCol, oldestFirst: true) < 0)) {
                    $bestScore = $score;
                    $bestModel = $candidate;
                }
            }

            return $bestModel;
        }

        $oldestFirst = $strategy === MergeMasterStrategy::Oldest;
        $best = $models[0];

        foreach ($models as $candidate) {
            if ($this->compareModelsByTimestamp($candidate, $best, $rowKeyCol, $oldestFirst) < 0) {
                $best = $candidate;
            }
        }

        return $best;
    }

    private function compareModelsByTimestamp(Model $a, Model $b, string $rowKeyCol, bool $oldestFirst): int
    {
        $tsA = $this->parseCreatedTimestamp($a);
        $tsB = $this->parseCreatedTimestamp($b);

        if ($tsA !== null && $tsB !== null && $tsA !== $tsB) {
            return $oldestFirst ? ($tsA <=> $tsB) : ($tsB <=> $tsA);
        }

        if (($tsA === null) !== ($tsB === null)) {
            return $tsA !== null ? -1 : 1;
        }

        $pkA = data_get($a, $rowKeyCol);
        $pkB = data_get($b, $rowKeyCol);

        $cmp = (is_int($pkA) && is_int($pkB))
            ? ($pkA <=> $pkB)
            : strcmp((string) $pkA, (string) $pkB);

        return $oldestFirst ? $cmp : -$cmp;
    }

    private function parseCreatedTimestamp(Model $model): ?int
    {
        $col = $model->getCreatedAtColumn() ?? 'created_at';
        $raw = $model->getAttribute($col);

        if ($raw === null || $raw === '') {
            return null;
        }

        try {
            return $raw instanceof DateTimeInterface
                ? CarbonImmutable::instance($raw)->getTimestamp()
                : CarbonImmutable::parse((string) $raw, 'UTC')->getTimestamp();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  Builder<Model>  $query
     * @param  EloquentCollection<int, Model>  $orderedModels
     * @return array{duplicates: EloquentCollection<int, Model>}
     */
    private function splitMasterAndDuplicates(Builder $query, EloquentCollection $orderedModels, string $rowKeyCol, Model $master): array
    {
        $masterIdStr = (string) data_get($master, $rowKeyCol);
        $dups = [];

        foreach ($orderedModels as $candidate) {
            if ((string) data_get($candidate, $rowKeyCol) !== $masterIdStr) {
                $dups[] = $candidate;
            }
        }

        return [
            'duplicates' => $query->getModel()->newCollection($dups),
        ];
    }

    /**
     * @param  array<mixed>  $rawChoices
     * @param  array<string, array{field: MergeField, column: Column<mixed>|null, is_masked: bool}>  $allowedFieldEntries
     * @param  array<string, Model>  $rowByKey
     * @return array<string, array{source: 'row'|'strategy'|'custom', row_key?: string, value?: mixed}>
     */
    private function validateClientFieldChoices(
        array $rawChoices,
        array $allowedFieldEntries,
        array $rowByKey,
        string $errorPrefix,
    ): array {
        $validated = [];

        foreach ($rawChoices as $fieldKey => $choice) {
            if (! is_string($fieldKey) || $fieldKey === '' || ! isset($allowedFieldEntries[$fieldKey])) {
                throw ValidationException::withMessages([
                    "{$errorPrefix}.{$fieldKey}" => ["Field [{$fieldKey}] is not an authorized mergeable field."],
                ]);
            }

            if (! is_array($choice)) {
                throw ValidationException::withMessages([
                    "{$errorPrefix}.{$fieldKey}" => ["Choice for [{$fieldKey}] must be an object."],
                ]);
            }

            $source = $choice['source'] ?? null;

            if (! is_string($source) || ! in_array($source, ['row', 'strategy', 'custom'], true)) {
                throw ValidationException::withMessages([
                    "{$errorPrefix}.{$fieldKey}" => ["Choice source for [{$fieldKey}] must be 'row', 'strategy', or 'custom'."],
                ]);
            }

            if ($source === 'row') {
                $pickedRowKey = $choice['row_key'] ?? null;

                if (! is_string($pickedRowKey) || ! isset($rowByKey[$pickedRowKey])) {
                    throw ValidationException::withMessages([
                        "{$errorPrefix}.{$fieldKey}" => ["Selected row_key for [{$fieldKey}] must be one of the participating rows."],
                    ]);
                }

                $validated[$fieldKey] = [
                    'source' => 'row',
                    'row_key' => $pickedRowKey,
                ];

                continue;
            }

            if ($source === 'custom') {
                if (! $allowedFieldEntries[$fieldKey]['field']->allowsCustomInput()) {
                    throw ValidationException::withMessages([
                        "{$errorPrefix}.{$fieldKey}" => ["Custom input is not enabled for [{$fieldKey}]."],
                    ]);
                }

                $validated[$fieldKey] = [
                    'source' => 'custom',
                    'value' => $choice['value'] ?? null,
                ];

                continue;
            }

            $validated[$fieldKey] = ['source' => 'strategy'];
        }

        return $validated;
    }

    /**
     * @param  array<string, array{source: string, row_key?: string|null, row_id?: string, value?: mixed}>  $storedChoices
     * @param  array<string, string>  $rowKeyById
     * @return array<string, array{source: 'row'|'strategy'|'custom', row_key?: string, value?: mixed}>
     */
    private function rehydrateStoredChoices(array $storedChoices, array $rowKeyById): array
    {
        $rehydrated = [];

        foreach ($storedChoices as $fieldKey => $choice) {
            if (! is_string($fieldKey) || ! is_array($choice)) {
                continue;
            }

            $source = $choice['source'] ?? null;

            if ($source === 'row') {
                $rowId = isset($choice['row_id']) ? (string) $choice['row_id'] : null;
                $rowKey = ($rowId !== null && isset($rowKeyById[$rowId]))
                    ? $rowKeyById[$rowId]
                    : (is_string($choice['row_key'] ?? null) ? $choice['row_key'] : null);

                if ($rowKey !== null) {
                    $rehydrated[$fieldKey] = ['source' => 'row', 'row_key' => $rowKey];
                }
            } elseif ($source === 'custom') {
                $rehydrated[$fieldKey] = ['source' => 'custom', 'value' => $choice['value'] ?? null];
            } elseif ($source === 'strategy') {
                $rehydrated[$fieldKey] = ['source' => 'strategy'];
            }
        }

        return $rehydrated;
    }

    /**
     * @param  array<string, array{field: MergeField, column: Column<mixed>|null, is_masked: bool}>  $allowedFieldEntries
     * @param  array<string, array{source: 'row'|'strategy'|'custom', row_key?: string, value?: mixed}>  $validatedChoices
     * @param  EloquentCollection<int, Model>  $duplicates
     * @param  array<string, Model>  $rowByKey
     * @param  array<string, string>  $rowKeyById
     * @return array{
     *     fields_payload: list<array<string, mixed>>,
     *     resolved_values: array<string, mixed>,
     *     canonical_choices: array<string, array<string, mixed>>,
     *     validation_errors: array<string, list<string>>,
     *     has_validation_errors: bool,
     * }
     */
    private function resolveFieldPlan(
        array $allowedFieldEntries,
        array $validatedChoices,
        Model $master,
        string $masterKey,
        EloquentCollection $duplicates,
        array $rowByKey,
        array $rowKeyById,
        string $rowKeyCol,
        Request $request,
    ): array {
        $fieldsPayload = [];
        $resolvedValues = [];
        $canonicalChoices = [];
        $validationErrorsMap = [];
        $hasValidationErrors = false;

        foreach ($allowedFieldEntries as $fieldKey => $entry) {
            $field = $entry['field'];
            $column = $entry['column'];
            $isMasked = $entry['is_masked'];

            $rawByRowKey = [];
            $rawOrderedMasterFirst = [];
            $valuesByRow = [];
            $distinctNormalized = [];

            $orderedWithMasterFirst = [$masterKey => $master];

            foreach ($rowByKey as $rKey => $rowModel) {
                if ($rKey !== $masterKey) {
                    $orderedWithMasterFirst[$rKey] = $rowModel;
                }
            }

            foreach ($orderedWithMasterFirst as $rKey => $rowModel) {
                $raw = $field->extractRawValue($rowModel);
                $rawByRowKey[$rKey] = $raw;
                $rawOrderedMasterFirst[$rKey] = $raw;
                $isEmpty = $this->isEmptyMergeValue($raw);
                $distinctNormalized[json_encode($this->canonicalizeForHash($raw), JSON_THROW_ON_ERROR)] = true;

                if ($isMasked) {
                    $masked = $this->redactMaskedFieldValue($raw, $column, $rowModel, $isEmpty);
                    $wireRaw = $masked;
                    $display = is_string($masked) ? $masked : '';
                } else {
                    $wireRaw = $this->normalizeWireValue($raw);
                    $display = $this->formatFieldDisplay($raw, $column, $rowModel);
                }

                $valuesByRow[$rKey] = [
                    'raw' => $wireRaw,
                    'display' => $display,
                    'is_empty' => $isEmpty,
                ];
            }

            $orderedValuesByClientKeys = [];

            foreach ($rowByKey as $rKey => $_) {
                $orderedValuesByClientKeys[$rKey] = $valuesByRow[$rKey];
            }

            $choice = $validatedChoices[$fieldKey] ?? null;

            if ($choice === null) {
                if ($field->getStrategy() === MergeFieldStrategy::Pick) {
                    $selectedSource = 'row';
                    $selectedRowKey = $masterKey;
                    $resolvedRaw = $rawByRowKey[$masterKey];
                } else {
                    $selectedSource = 'strategy';
                    $selectedRowKey = null;
                    $resolvedRaw = $field->resolveDefaultValue($master, $duplicates, $rawOrderedMasterFirst, $request);
                }
            } elseif ($choice['source'] === 'row') {
                $selectedSource = 'row';
                $selectedRowKey = (string) ($choice['row_key'] ?? $masterKey);
                $resolvedRaw = $rawByRowKey[$selectedRowKey] ?? null;
            } elseif ($choice['source'] === 'custom') {
                $selectedSource = 'custom';
                $selectedRowKey = null;
                $resolvedRaw = $choice['value'] ?? null;
            } else {
                $selectedSource = 'strategy';
                $selectedRowKey = null;
                $resolvedRaw = $field->resolveDefaultValue($master, $duplicates, $rawOrderedMasterFirst, $request);
            }

            $resolvedValues[$fieldKey] = $resolvedRaw;

            if ($selectedSource === 'row' && $selectedRowKey !== null && isset($rowByKey[$selectedRowKey])) {
                $canonicalChoices[$fieldKey] = [
                    'source' => 'row',
                    'row_id' => (string) data_get($rowByKey[$selectedRowKey], $rowKeyCol),
                ];
            } elseif ($selectedSource === 'custom') {
                $canonicalChoices[$fieldKey] = [
                    'source' => 'custom',
                    'value' => $this->canonicalizeForHash($resolvedRaw),
                ];
            } else {
                $canonicalChoices[$fieldKey] = [
                    'source' => 'strategy',
                ];
            }

            $fieldErrors = [];
            $rules = $field->getRules();

            if ($rules !== []) {
                $validator = Validator::make(
                    [$fieldKey => $resolvedRaw],
                    [$fieldKey => $rules],
                    [],
                    [$fieldKey => $field->getLabel()],
                );

                if ($validator->fails()) {
                    $fieldErrors = array_values($validator->errors()->get($fieldKey));
                    $validationErrorsMap["input.field_choices.{$fieldKey}"] = $fieldErrors;
                    $hasValidationErrors = true;
                }
            }

            if ($isMasked) {
                $displaySourceModel = ($selectedRowKey !== null && isset($rowByKey[$selectedRowKey]))
                    ? $rowByKey[$selectedRowKey]
                    : $master;
                $maskedResolved = $this->redactMaskedFieldValue(
                    $resolvedRaw,
                    $column,
                    $displaySourceModel,
                    $this->isEmptyMergeValue($resolvedRaw),
                );
                $wireResolved = $maskedResolved;
                $resolvedDisplay = is_string($maskedResolved) ? $maskedResolved : '';
            } else {
                $wireResolved = $this->normalizeWireValue($resolvedRaw);
                $displayModel = ($selectedRowKey !== null && isset($rowByKey[$selectedRowKey]))
                    ? $rowByKey[$selectedRowKey]
                    : $master;
                $resolvedDisplay = $this->formatFieldDisplay($resolvedRaw, $column, $displayModel);
            }

            $fieldsPayload[] = [
                'key' => $fieldKey,
                'label' => $field->getLabel(),
                'strategy' => $field->getStrategy()->value,
                'allow_custom_input' => $field->allowsCustomInput(),
                'has_difference' => count($distinctNormalized) > 1,
                'values_by_row' => $orderedValuesByClientKeys,
                'resolved_value' => $wireResolved,
                'resolved_display' => $resolvedDisplay,
                'selected_source' => $selectedSource,
                'selected_row_key' => $selectedRowKey,
                'validation_errors' => $fieldErrors,
            ];
        }

        ksort($canonicalChoices);

        return [
            'fields_payload' => $fieldsPayload,
            'resolved_values' => $resolvedValues,
            'canonical_choices' => $canonicalChoices,
            'validation_errors' => $validationErrorsMap,
            'has_validation_errors' => $hasValidationErrors,
        ];
    }

    /**
     * @param  EloquentCollection<int, Model>  $duplicates
     * @param  array<string, string>  $duplicateRowKeysById
     * @return array{
     *     planned_by_relation: array<string, array<string, mixed>>,
     *     impacts_list: list<array<string, mixed>>,
     *     conflicts: list<MergeConflict>,
     * }
     */
    private function evaluateRelationImpacts(
        MergeRecordsAction $action,
        Model $master,
        EloquentCollection $duplicates,
        array $duplicateRowKeysById,
        string $rowKeyCol,
        Request $request,
    ): array {
        $plannedByRelation = [];
        $impactsList = [];
        $conflicts = [];

        $rowIdByRowKey = array_flip($duplicateRowKeysById);

        foreach ($action->getRelationImpacts() as $impact) {
            $preview = MergeRelationReparenter::preview($impact, $master, $duplicates, $duplicateRowKeysById, $request);
            $countsByRawId = [];

            foreach ($preview['counts_by_row'] as $rowKey => $cnt) {
                $rawId = $rowIdByRowKey[$rowKey] ?? $rowKey;
                $countsByRawId[(string) $rawId] = (int) $cnt;
            }

            $plannedByRelation[$impact->getRelation()] = [
                'relation' => $preview['relation'],
                'label' => $preview['label'],
                'count' => $preview['count'],
                'overlap_count' => $preview['overlap_count'],
                'description' => $preview['description'],
                'counts_by_row' => $preview['counts_by_row'],
                'counts_by_raw_id' => $countsByRawId,
            ];

            $impactsList[] = [
                'relation' => $preview['relation'],
                'label' => $preview['label'],
                'count' => $preview['count'],
                'overlap_count' => $preview['overlap_count'],
                'description' => $preview['description'],
                'counts_by_row' => $preview['counts_by_row'] === [] ? new stdClass : $preview['counts_by_row'],
            ];

            foreach ($preview['conflicts'] as $conflict) {
                $conflicts[] = $conflict;
            }
        }

        return [
            'planned_by_relation' => $plannedByRelation,
            'impacts_list' => $impactsList,
            'conflicts' => $conflicts,
        ];
    }

    /**
     * @param  EloquentCollection<int, Model>  $duplicates
     * @param  array<string, mixed>  $resolvedFields
     * @param  array<string, array<string, mixed>>  $plannedImpacts
     * @param  list<MergeConflict>  $initialConflicts
     * @return list<MergeConflict>
     */
    private function evaluateConflictCheckers(
        MergeRecordsAction $action,
        Model $master,
        EloquentCollection $duplicates,
        array $resolvedFields,
        Request $request,
        array $plannedImpacts,
        array $initialConflicts = [],
    ): array {
        $conflicts = $initialConflicts;

        foreach ($action->getConflictCheckers() as $checker) {
            $results = $checker($master, $duplicates, $resolvedFields, $request, $plannedImpacts);

            if (! is_iterable($results)) {
                continue;
            }

            foreach ($results as $item) {
                if ($item instanceof MergeConflict) {
                    $conflicts[] = $item;
                }
            }
        }

        return $conflicts;
    }

    /**
     * @param  EloquentCollection<int, Model>  $duplicates
     * @param  array<string, mixed>  $resolvedFields
     * @param  array<string, array<string, mixed>>  $plannedImpacts
     */
    private function evaluateRequiresApproval(
        MergeRecordsAction $action,
        Model $master,
        EloquentCollection $duplicates,
        array $resolvedFields,
        array $plannedImpacts,
        Request $request,
    ): bool {
        $chain = $action->getMergeApprovalChain();

        if ($chain === null) {
            return false;
        }

        $when = $action->getMergeApprovalCondition();

        if ($when === null) {
            return true;
        }

        $reflection = new ReflectionFunction($when);
        $params = $reflection->getParameters();

        if (count($params) >= 4) {
            $fourthType = $params[3]->getType();

            if ($fourthType instanceof ReflectionNamedType && $fourthType->getName() === Request::class) {
                return (bool) $when($master, $duplicates, $resolvedFields, $request, $plannedImpacts);
            }
        }

        return (bool) $when($master, $duplicates, $resolvedFields, $plannedImpacts, $request);
    }

    private function shouldCheckLocks(TableConfig $config, MergeRecordsAction $action, Request $request): bool
    {
        return $request->user() !== null && ($config->usesLockOnEdit() || $action->respectsRowLocks());
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<int|string>  $sortedLockIds
     * @param  array<string, string>  $rowKeyById
     * @param  array<string, Model>  $modelsById
     * @param  (Closure(Model): string)|null  $labelResolver
     * @return list<int|string>
     */
    private function acquireMergeLocksOrFail(
        AbstractTable $table,
        TableConfig $config,
        MergeRecordsAction $action,
        Request $request,
        array $sortedLockIds,
        array $rowKeyById,
        array $modelsById,
        ?Closure $labelResolver = null,
    ): array {
        if (! $this->shouldCheckLocks($config, $action, $request)) {
            return [];
        }

        $existingLocks = $this->rowLocks->locksForRows($table->name(), $sortedLockIds, $request);
        $conflictKeys = [];
        $locksList = [];

        foreach ($sortedLockIds as $rawId) {
            $idStr = (string) $rawId;
            $holder = $existingLocks[$idStr] ?? null;

            if ($holder !== null) {
                $rKey = $rowKeyById[$idStr] ?? $idStr;
                $conflictKeys[] = $rKey;
                $locksList[] = [
                    'row_key' => $rKey,
                    'display_label' => isset($modelsById[$idStr]) && $labelResolver !== null
                        ? $labelResolver($modelsById[$idStr])
                        : $rKey,
                    'locked_by' => $holder,
                ];
            }
        }

        if ($conflictKeys !== []) {
            throw MergeConflictException::rowLocked($conflictKeys, $locksList);
        }

        $acquired = [];

        foreach ($sortedLockIds as $rawId) {
            $res = $this->rowLocks->acquire(
                tableName: $table->name(),
                rawRowId: $rawId,
                request: $request,
                ttlSeconds: self::LOCK_TTL_SECONDS,
                blockOtherEditors: true,
            );

            if ($res['status'] === 'acquired') {
                $acquired[] = $rawId;
            } elseif ($res['status'] === 'locked') {
                $this->releaseAcquiredLocks($table, $acquired, $request);
                $idStr = (string) $rawId;
                $rKey = $rowKeyById[$idStr] ?? $idStr;

                throw MergeConflictException::rowLocked([$rKey], $res['locked_by'] !== null ? [[
                    'row_key' => $rKey,
                    'display_label' => isset($modelsById[$idStr]) && $labelResolver !== null
                        ? $labelResolver($modelsById[$idStr])
                        : $rKey,
                    'locked_by' => $res['locked_by'],
                ]] : []);
            }
        }

        return $acquired;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<int|string>  $acquiredIds
     */
    private function releaseAcquiredLocks(AbstractTable $table, array $acquiredIds, Request $request): void
    {
        foreach ($acquiredIds as $rawId) {
            try {
                $this->rowLocks->release($table->name(), $rawId, $request);
            } catch (Throwable) {
            }
        }
    }

    /**
     * @param  list<int|string>  $rawIds
     */
    private function computeKeysHash(array $rawIds): string
    {
        $sorted = array_map('strval', $rawIds);
        sort($sorted, SORT_STRING);

        return hash('sha256', (string) json_encode($sorted, JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<string, array<string, mixed>>  $canonicalChoices
     */
    private function computeFieldChoicesHash(array $canonicalChoices): string
    {
        $sorted = $this->canonicalizeForHash($canonicalChoices);

        return hash('sha256', (string) json_encode($sorted, JSON_THROW_ON_ERROR));
    }

    /**
     * @param  EloquentCollection<int, Model>  $orderedModels
     * @param  array<string, array{field: MergeField, column: Column<mixed>|null, is_masked: bool}>  $allowedFieldEntries
     * @param  array<string, array<string, mixed>>  $plannedImpactsByRelation
     * @param  EloquentCollection<int, Model>  $duplicates
     * @param  list<string>  $excludedAttributes
     */
    private function computeStateHash(
        TableConfig $config,
        EloquentCollection $orderedModels,
        string $rowKeyCol,
        array $allowedFieldEntries,
        array $plannedImpactsByRelation,
        EloquentCollection $duplicates,
        array $excludedAttributes = [],
    ): string {
        $rowsState = [];
        $excludedLookup = $excludedAttributes !== [] ? array_flip($excludedAttributes) : [];

        foreach ($orderedModels as $model) {
            $idStr = (string) data_get($model, $rowKeyCol);
            $attrs = $model->getAttributes();

            if ($excludedLookup !== []) {
                $attrs = array_diff_key($attrs, $excludedLookup);
            }

            ksort($attrs);

            $mergeAttrs = [];

            foreach ($allowedFieldEntries as $fieldKey => $entry) {
                $mergeAttrs[$fieldKey] = $this->canonicalizeForHash($entry['field']->extractRawValue($model));
            }

            $rowsState[$idStr] = [
                'ver' => $this->serializer->resolveRowVersion($config, $model),
                'attrs' => $this->canonicalizeForHash($attrs),
                'merge_attrs' => $mergeAttrs,
            ];
        }

        ksort($rowsState);

        $impactsState = [];

        foreach ($plannedImpactsByRelation as $relName => $relInfo) {
            $byId = is_array($relInfo['counts_by_raw_id'] ?? null) ? $relInfo['counts_by_raw_id'] : [];
            ksort($byId);
            $impactsState[$relName] = [
                'count' => (int) ($relInfo['count'] ?? 0),
                'overlap_count' => (int) ($relInfo['overlap_count'] ?? 0),
                'by_id' => $byId,
            ];
        }

        ksort($impactsState);

        return hash('sha256', (string) json_encode([
            'rows' => $rowsState,
            'impacts' => $impactsState,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array{actor_id: string, tenant_scope: string, table_name: string, route_scope: string}
     */
    private function resolveTokenScope(AbstractTable $table, Request $request): array
    {
        $routeParams = $table->context()->routeParameters();
        $normalizedParams = [];

        foreach ($routeParams as $key => $value) {
            $normalizedParams[(string) $key] = $value instanceof Model
                ? $value->getRouteKey()
                : ScalarNormalizer::enumValue($value);
        }

        ksort($normalizedParams);
        $paramsJson = (string) json_encode($normalizedParams, JSON_THROW_ON_ERROR);
        $scopeToken = $table->context()->scopeToken() ?? '';
        $routeScope = $scopeToken !== '' ? "{$paramsJson}|scope:{$scopeToken}" : $paramsJson;

        return [
            'actor_id' => $this->actorResolver->resolve($request),
            'tenant_scope' => $this->resolveTenantScopeForToken($request),
            'table_name' => $table->name(),
            'route_scope' => $routeScope,
        ];
    }

    private function resolveTenantScopeForToken(Request $request): string
    {
        $prefScope = $this->preferenceManager->resolveTenantScope($request);

        if ($prefScope !== null && $prefScope !== '') {
            return $prefScope;
        }

        $container = Container::getInstance();
        $tabula = $this->tabula ?? ($container->bound(TabulaManager::class) ? $container->make(TabulaManager::class) : null);
        $resolver = $tabula?->tenantResolver();

        if ($resolver === null) {
            return '';
        }

        if ($resolver instanceof Closure) {
            $value = $resolver($request);
        } elseif (is_string($resolver) && trim($resolver) !== '') {
            $instance = $container->make(trim($resolver));
            $value = is_callable($instance) ? $instance($request) : null;
        } elseif (is_callable($resolver)) {
            $value = $resolver($request);
        } else {
            $value = null;
        }

        $normalized = ScalarNormalizer::toNullableString($value, allowBool: false);

        return $normalized !== null && $normalized !== '' ? $normalized : '';
    }

    private function resolveDisplayLabel(
        MergeRecordsAction $action,
        TableBuilder $builder,
        Request $request,
        Model $model,
    ): string {
        $resolver = $action->getDisplayLabelResolver();

        if ($resolver !== null) {
            $label = trim((string) ($resolver($model, $request) ?? ''));

            if ($label !== '') {
                return $label;
            }
        }

        $sensitiveTargets = $this->collectSensitiveTargets($builder);

        foreach ($builder->columns() as $col) {
            if (! $col instanceof Column || ! $col->isVisible($request)) {
                continue;
            }

            if (
                $col->isSensitive()
                || isset($sensitiveTargets['keys'][$col->getKey()])
                || $this->matchesSensitiveTargets($col->getAttribute(), $sensitiveTargets['attributes'])
                || $this->matchesSensitiveTargets($col->getJsonPath(), $sensitiveTargets['attributes'])
            ) {
                continue;
            }

            $val = $col->extractValue($model);
            $text = $this->formatFieldDisplay($val, $col, $model);

            if ($text !== '') {
                return $text;
            }
        }

        return '#'.(string) $model->getKey();
    }

    /**
     * Redact sensitive merge values, delegating masking only to MaskedTextCell components.
     *
     * @param  Column<mixed>|null  $column
     */
    private function redactMaskedFieldValue(mixed $raw, ?Column $column, Model $model, bool $isEmpty): mixed
    {
        if ($column instanceof Column && $column->getComponent() instanceof MaskedTextCell) {
            return $column->getComponent()->serializeValue($raw, $model);
        }

        return $isEmpty ? null : '[REDACTED]';
    }

    /**
     * @param  Column<mixed>|null  $column
     */
    private function formatFieldDisplay(mixed $value, ?Column $column, Model $model): string
    {
        if ($value === null || $value === '' || $value === []) {
            return '';
        }

        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->utc()->toIso8601String();
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if ($value instanceof UnitEnum) {
            return ScalarNormalizer::toString($value);
        }

        if (is_array($value)) {
            if ($value === []) {
                return '';
            }

            if (array_is_list($value)) {
                $parts = [];

                foreach ($value as $item) {
                    $formatted = $this->formatFieldDisplay($item, null, $model);

                    if ($formatted !== '') {
                        $parts[] = $formatted;
                    }
                }

                return implode(', ', $parts);
            }

            return (string) json_encode($this->canonicalizeForHash($value), JSON_THROW_ON_ERROR);
        }

        if ($column !== null) {
            $serialized = $column->getComponent()->serializeValue($value, $model);

            if (is_string($serialized)) {
                return $serialized;
            }
        }

        return ScalarNormalizer::toString($value);
    }

    private function normalizeWireValue(mixed $value): mixed
    {
        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->utc()->toIso8601String();
        }

        if ($value instanceof UnitEnum) {
            return ScalarNormalizer::enumValue($value);
        }

        if (is_array($value)) {
            $normalized = [];

            foreach ($value as $k => $v) {
                $normalized[$k] = $this->normalizeWireValue($v);
            }

            return $normalized;
        }

        if (is_object($value)) {
            return method_exists($value, '__toString') ? (string) $value : get_debug_type($value);
        }

        return $value;
    }

    private function canonicalizeForHash(mixed $value): mixed
    {
        if (is_array($value)) {
            if (! array_is_list($value)) {
                $sorted = [];

                foreach ($value as $k => $v) {
                    $sorted[(string) $k] = $this->canonicalizeForHash($v);
                }

                ksort($sorted);

                return $sorted;
            }

            return array_map(fn (mixed $item): mixed => $this->canonicalizeForHash($item), $value);
        }

        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->utc()->toIso8601String();
        }

        if ($value instanceof UnitEnum) {
            return ScalarNormalizer::enumValue($value);
        }

        if (is_object($value)) {
            return method_exists($value, '__toString') ? (string) $value : get_debug_type($value);
        }

        return $value;
    }

    private function isEmptyMergeValue(mixed $value): bool
    {
        return $value === null || $value === '' || $value === [];
    }

    private function modelUsesSoftDeletes(Model $model): bool
    {
        return in_array(SoftDeletes::class, class_uses_recursive($model::class), true);
    }

    /**
     * @param  list<int|string>  $ids
     * @return list<int|string>
     */
    private function sortIdsAscending(array $ids): array
    {
        $sorted = $ids;

        usort($sorted, static function (int|string $a, int|string $b): int {
            if (is_int($a) && is_int($b)) {
                return $a <=> $b;
            }

            return strcmp((string) $a, (string) $b);
        });

        return $sorted;
    }

    /**
     * @param  EloquentCollection<int, Model>  $foundModels
     * @param  list<int|string>  $expectedIds
     * @param  array<string, string>  $rowKeyById
     * @return list<string>
     */
    private function collectMissingRowKeys(
        EloquentCollection $foundModels,
        array $expectedIds,
        string $rowKeyCol,
        array $rowKeyById,
    ): array {
        $present = [];

        foreach ($foundModels as $model) {
            $present[(string) data_get($model, $rowKeyCol)] = true;
        }

        $missing = [];

        foreach ($expectedIds as $id) {
            $idStr = (string) $id;

            if (! isset($present[$idStr])) {
                $missing[] = $rowKeyById[$idStr] ?? $idStr;
            }
        }

        return $missing;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  EloquentCollection<int, Model>  $models
     * @return list<array<string, mixed>>
     */
    private function serializeConflictRows(
        AbstractTable $table,
        TableConfig $config,
        EloquentCollection $models,
        Request $request,
    ): array {
        $state = new TableQueryState(timezone: $config->resolveTimezone($request));

        return $this->serializer->serializeRowModels(
            table: $table,
            config: $config,
            state: $state,
            models: $models,
            request: $request,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function encodeOrLookupRowKey(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        Model $model,
        string $rowKeyCol,
        array $rowKeyById,
    ): string {
        $rawId = data_get($model, $rowKeyCol);
        $idStr = (string) $rawId;

        if (isset($rowKeyById[$idStr])) {
            return $rowKeyById[$idStr];
        }

        return $this->encodeRawId($table, $config, $request, is_int($rawId) || is_string($rawId) ? $rawId : $idStr);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function encodeRawId(AbstractTable $table, TableConfig $config, Request $request, int|string $rawId): string
    {
        return $this->rowKeyEncoders
            ->encoder($config->getRowKeyEncoder())
            ->encode(
                $rawId,
                $this->rowKeyEncoders->tableScope($table),
                $this->rowKeyEncoders->routeScope($table),
                $this->rowKeyEncoders->actorScope($request),
            );
    }

    /**
     * @param  array<string, array{field: MergeField, column: Column<mixed>|null, is_masked: bool}>  $allowedFieldEntries
     * @param  array<string, mixed>  $resolvedValues
     * @return array<string, mixed>
     */
    private function buildRedactedWinningFields(array $allowedFieldEntries, array $resolvedValues): array
    {
        $winning = [];

        foreach ($allowedFieldEntries as $fieldKey => $entry) {
            if (! array_key_exists($fieldKey, $resolvedValues)) {
                continue;
            }

            $winning[$fieldKey] = ($entry['is_masked'] || $entry['field']->allowsMasked())
                ? '[REDACTED]'
                : $resolvedValues[$fieldKey];
        }

        return $winning;
    }

    /**
     * @param  list<array<string, mixed>>  $fieldsPayload
     * @return array<string, array{source: string, row_key?: string|null}>
     */
    private function buildFieldProvenance(array $fieldsPayload): array
    {
        $provenance = [];

        foreach ($fieldsPayload as $fieldEntry) {
            $key = (string) $fieldEntry['key'];
            $entry = ['source' => (string) $fieldEntry['selected_source']];

            if ($fieldEntry['selected_source'] === 'row') {
                $entry['row_key'] = $fieldEntry['selected_row_key'] !== null
                    ? (string) $fieldEntry['selected_row_key']
                    : null;
            }

            $provenance[$key] = $entry;
        }

        return $provenance;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function resolveMergeConnectionName(AbstractTable $table): ?string
    {
        try {
            return $table->query()->getConnection()->getName();
        } catch (Throwable) {
            return $this->resolveTransactionConnectionName($table);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function extractInputArray(Request $request): array
    {
        $input = $request->input('input', []);

        return is_array($input) ? $input : [];
    }
}
