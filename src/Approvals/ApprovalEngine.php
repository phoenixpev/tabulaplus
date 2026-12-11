<?php

declare(strict_types=1);

namespace Tabula\Approvals;

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tabula\Actions\Merge\MergeRecordsExecutor;
use Tabula\Approvals\Stores\DatabaseApprovalStore;
use Tabula\Approvals\Stores\JsonColumnApprovalStore;
use Tabula\Contracts\ApprovalStore;
use Tabula\Events\ApprovalBreakGlassUsed;
use Tabula\Events\ApprovalChainCompleted;
use Tabula\Events\ApprovalRequestStarted;
use Tabula\Events\ApprovalStageApproved;
use Tabula\Events\ApprovalStageRejected;
use Tabula\Events\ApprovalStageReturned;
use Tabula\Events\ApprovalStageSkipped;
use Tabula\Events\ApprovalSubmitted;
use Tabula\Events\ApprovalWithdrawn;
use Tabula\Exceptions\ApprovalConflictException;
use Tabula\Exceptions\ApprovalSubmissionException;
use Tabula\Exceptions\MakerCheckerViolationException;
use Tabula\Exceptions\MergeConflictException;
use Tabula\Security\ActorResolver;
use Tabula\Security\UnauthorizedMessageResolver;
use Tabula\Support\ContainerConfig;
use Tabula\Support\ScalarNormalizer;
use WeakMap;

/**
 * Stateless, Octane-safe transactional orchestrator for multi-stage approval chains, delegation, SLA, and queries.
 */
final class ApprovalEngine
{
    /** @var WeakMap<Request, array<string, ?ApprovalRequestData>>|null */
    private ?WeakMap $requestCache = null;

    /** @var WeakMap<Request, array<string, bool>>|null */
    private ?WeakMap $otherTenantCache = null;

    /** @var WeakMap<Request, array<string, ?DelegationResolution>>|null */
    private ?WeakMap $delegationCache = null;

    /** @var WeakMap<Request, array<string, mixed>>|null */
    private ?WeakMap $delegatorUserCache = null;

    /** @var WeakMap<Request, array<string, list<string|int>>>|null */
    private ?WeakMap $pendingIdsCache = null;

    /** @var array<string, ApprovalChain> */
    private array $registeredChains = [];

    public function __construct(
        private readonly ?ApprovalManager $approvalManager = null,
        private readonly ?ActorResolver $actorResolver = null,
    ) {}

    public static function resolveInstance(): self
    {
        $container = Container::getInstance();

        return $container->bound(self::class)
            ? $container->make(self::class)
            : new self;
    }

    public function registerChain(ApprovalChain $chain): void
    {
        $this->registeredChains[$chain->getKey()] = $chain;
    }

    /**
     * @return array<string, ApprovalChain>
     */
    public function registeredChains(): array
    {
        return $this->registeredChains;
    }

    public function resolveStore(ApprovalChain $chain): ApprovalStore
    {
        return $this->resolveApprovalManager()->resolveForChain($chain);
    }

    public function resolveTenantScope(Request $request, ?ApprovalChain $chain = null): ?string
    {
        return $this->resolveApprovalManager()->resolveTenantScope($request, $chain);
    }

    /**
     * @param  iterable<int, mixed>  $models
     */
    public function preloadForPage(ApprovalChain $chain, iterable $models, Request $request): void
    {
        $this->requestCache ??= new WeakMap;
        $this->otherTenantCache ??= new WeakMap;
        $tenantScope = $this->resolveTenantScope($request, $chain);
        $bucket = $this->requestCache[$request] ?? [];

        /** @var list<array{0: Model, 1: string}> $allModels */
        $allModels = [];
        $missingModels = [];

        foreach ($models as $model) {
            if (! $model instanceof Model) {
                continue;
            }

            $key = $this->cacheKey($chain, $model, $tenantScope);

            if ($key === null) {
                continue;
            }

            $allModels[] = [$model, $key];

            if (! array_key_exists($key, $bucket)) {
                $missingModels[] = $model;
            }
        }

        if ($allModels === []) {
            return;
        }

        $store = $this->resolveStore($chain);

        if ($missingModels !== []) {
            $loaded = $store->findManyForModels($chain, $missingModels, $tenantScope);

            foreach ($missingModels as $model) {
                $id = ScalarNormalizer::toNullableString($model->getKey(), allowBool: false);
                $key = $this->cacheKey($chain, $model, $tenantScope);

                if ($id !== null && $key !== null) {
                    $bucket[$key] = $loaded[$id] ?? null;
                }
            }

            $this->requestCache[$request] = $bucket;
        }

        if (! ($store instanceof DatabaseApprovalStore || $store instanceof JsonColumnApprovalStore)) {
            return;
        }

        $otherBucket = $this->otherTenantCache[$request] ?? [];
        $pendingStatus = $chain->getPendingStatus();
        $statusColumn = $chain->getStatusColumn();
        $otherMissing = [];

        foreach ($allModels as [$model, $key]) {
            if (($bucket[$key] ?? null) !== null || array_key_exists($key, $otherBucket)) {
                continue;
            }

            if (ScalarNormalizer::toString(data_get($model, $statusColumn), allowBool: false) === $pendingStatus) {
                $otherMissing[] = [$model, $key];
            }
        }

        if ($otherMissing === []) {
            return;
        }

        if ($store instanceof DatabaseApprovalStore) {
            $otherIds = $store->findOtherTenantSubjectIds(
                $chain,
                array_column($otherMissing, 0),
                $tenantScope,
            );

            foreach ($otherMissing as [$model, $key]) {
                $id = ScalarNormalizer::toNullableString($model->getKey(), allowBool: false);

                if ($id !== null) {
                    $otherBucket[$key] = $otherIds[$id] ?? false;
                }
            }
        } else {
            foreach ($otherMissing as [$model, $key]) {
                $otherBucket[$key] = $store->hasOtherTenantRequest($chain, $model, $tenantScope);
            }
        }

        $this->otherTenantCache[$request] = $otherBucket;
    }

    public function findRequest(ApprovalChain $chain, Model $model, Request $request): ?ApprovalRequestData
    {
        $this->requestCache ??= new WeakMap;
        $tenantScope = $this->resolveTenantScope($request, $chain);
        $key = $this->cacheKey($chain, $model, $tenantScope);
        $bucket = $this->requestCache[$request] ?? [];

        if ($key !== null && array_key_exists($key, $bucket)) {
            return $bucket[$key];
        }

        $found = $this->resolveStore($chain)->findForModel($chain, $model, $tenantScope, lockForUpdate: false);

        if ($key !== null) {
            $bucket[$key] = $found;
            $this->requestCache[$request] = $bucket;
        }

        return $found;
    }

    /**
     * @return list<ApprovalStepData>
     */
    public function listSteps(ApprovalChain $chain, Model $model, Request $request): array
    {
        $cached = $this->findRequest($chain, $model, $request);

        if ($cached !== null && $cached->steps !== null) {
            return $cached->steps;
        }

        $tenantScope = $this->resolveTenantScope($request, $chain);
        $steps = $this->resolveStore($chain)->listSteps($chain, $model, $tenantScope);

        if ($cached !== null) {
            $this->requestCache ??= new WeakMap;
            $key = $this->cacheKey($chain, $model, $tenantScope);

            if ($key !== null) {
                $bucket = $this->requestCache[$request] ?? [];
                $bucket[$key] = $cached->with(['steps' => $steps]);
                $this->requestCache[$request] = $bucket;
            }
        }

        return $steps;
    }

    public function evaluateMakerChecker(
        ApprovalChain $chain,
        mixed $row,
        Request $request,
        ?ApprovalRequestData $requestData = null,
        ?MakerCheckerGuard $extraGuard = null,
    ): MakerCheckerResult {
        $chainGuard = $chain->getMakerChecker();
        $guards = [];

        if ($chainGuard !== null) {
            $guards[] = $chainGuard;
        }

        if ($extraGuard !== null && $extraGuard !== $chainGuard) {
            $guards[] = $extraGuard;
        }

        if ($guards === []) {
            return new MakerCheckerResult(allowed: true);
        }

        $extraMakers = [];

        if ($requestData !== null) {
            if ($requestData->makerId !== null) {
                $extraMakers[] = [
                    'column' => 'maker_id',
                    'id' => $requestData->makerId,
                    'type' => $requestData->makerType,
                ];
            }

            if ($requestData->submittedById !== null) {
                $extraMakers[] = [
                    'column' => 'submitted_by',
                    'id' => $requestData->submittedById,
                    'type' => $requestData->submittedByType,
                ];
            }
        }

        $violatedResults = [];
        $firstAllowed = null;

        foreach ($guards as $guard) {
            $result = $guard->evaluate($request, $row, $extraMakers);

            if (! $result->allowed) {
                $violatedResults[] = $result;
            } elseif ($firstAllowed === null) {
                $firstAllowed = $result;
            }
        }

        if ($violatedResults === []) {
            return $firstAllowed ?? new MakerCheckerResult(allowed: true);
        }

        if (count($violatedResults) === 1) {
            return $violatedResults[0];
        }

        $violatedColumns = [];
        $matchedMakerIds = [];
        $canBreakGlass = true;
        $requireReason = false;
        $minLength = 1;
        $reason = null;

        foreach ($violatedResults as $res) {
            $violatedColumns = array_values(array_unique(array_merge($violatedColumns, $res->violatedColumns)));
            $matchedMakerIds = array_values(array_unique(array_merge($matchedMakerIds, $res->matchedMakerIds)));
            $canBreakGlass = $canBreakGlass && $res->canBreakGlass;
            $requireReason = $requireReason || $res->requireBreakGlassReason;
            $minLength = max($minLength, $res->minBreakGlassReasonLength);
            $reason ??= $res->reason;
        }

        return new MakerCheckerResult(
            allowed: false,
            violatedColumns: $violatedColumns,
            reason: $reason,
            canBreakGlass: $canBreakGlass,
            requireBreakGlassReason: $requireReason,
            minBreakGlassReasonLength: $minLength,
            actorId: $violatedResults[0]->actorId,
            matchedMakerIds: $matchedMakerIds,
        );
    }

    /**
     * @return array{authorized: bool, delegation: ?DelegationResolution}
     */
    public function resolveStageAuthorization(
        ApprovalChain $chain,
        ApprovalStage $stage,
        mixed $row,
        Request $request,
    ): array {
        if ($stage->isUserAuthorized($request, $row, null)) {
            return ['authorized' => true, 'delegation' => null];
        }

        $delegation = $this->resolveDelegation($chain, $stage, $row, $request);

        if ($delegation === null) {
            return ['authorized' => false, 'delegation' => null];
        }

        if ($stage->authorizeAcceptsDelegationParameter()) {
            return [
                'authorized' => $stage->isUserAuthorized($request, $row, $delegation),
                'delegation' => $delegation,
            ];
        }

        $delegatorUser = $this->resolveDelegatorUser($request, $delegation);
        $delegatorRequest = $this->cloneRequestWithUser($request, $delegatorUser);

        return [
            'authorized' => $stage->isUserAuthorized($delegatorRequest, $row, $delegation),
            'delegation' => $delegation,
        ];
    }

    /**
     * Evaluate full current-user eligibility/authorization for a row against an approval chain.
     *
     * @return array{
     *     request: ?ApprovalRequestData,
     *     active_stage: ?ApprovalStage,
     *     stage_index: int,
     *     total_stages: int,
     *     can_act: bool,
     *     maker_blocked: bool,
     *     can_break_glass: bool,
     *     already_voted: bool,
     *     stage_authorized: bool,
     *     delegation: ?DelegationResolution,
     *     maker_result: ?MakerCheckerResult,
     * }
     */
    public function evaluateActorState(
        ApprovalChain $chain,
        Model $model,
        Request $request,
        ?ApprovalRequestData $requestData = null,
        ?MakerCheckerGuard $extraGuard = null,
    ): array {
        $requestData ??= $this->findRequest($chain, $model, $request);
        $stages = $chain->getStages();

        if ($requestData === null) {
            $statusVal = ScalarNormalizer::toString(data_get($model, $chain->getStatusColumn()), allowBool: false);
            $tenantScope = $this->resolveTenantScope($request, $chain);
            $ownedByOtherTenant = false;

            if ($statusVal === $chain->getPendingStatus()) {
                $store = $this->resolveStore($chain);

                if ($store instanceof DatabaseApprovalStore || $store instanceof JsonColumnApprovalStore) {
                    $this->otherTenantCache ??= new WeakMap;
                    $otherKey = $this->cacheKey($chain, $model, $tenantScope);
                    $otherBucket = $this->otherTenantCache[$request] ?? [];

                    if ($otherKey !== null && array_key_exists($otherKey, $otherBucket)) {
                        $ownedByOtherTenant = $otherBucket[$otherKey];
                    } else {
                        $ownedByOtherTenant = $store->hasOtherTenantRequest($chain, $model, $tenantScope);

                        if ($otherKey !== null) {
                            $otherBucket[$otherKey] = $ownedByOtherTenant;
                            $this->otherTenantCache[$request] = $otherBucket;
                        }
                    }
                }
            }

            if ($statusVal !== $chain->getPendingStatus() || $ownedByOtherTenant) {
                return [
                    'request' => null,
                    'active_stage' => null,
                    'stage_index' => 0,
                    'total_stages' => count($stages),
                    'can_act' => false,
                    'maker_blocked' => false,
                    'can_break_glass' => false,
                    'already_voted' => false,
                    'stage_authorized' => false,
                    'delegation' => null,
                    'maker_result' => null,
                ];
            }

            $resolved = $this->resolveFirstApplicableStage($chain, $model, $request);
            $activeStage = $resolved['stage'];
            $requestData = new ApprovalRequestData(
                id: '',
                chainKey: $chain->getKey(),
                subjectType: $model->getMorphClass(),
                subjectId: (string) $model->getKey(),
                tenantScope: $tenantScope,
                status: ApprovalStatus::Pending,
                submissionAttempt: 1,
                currentStageKey: $activeStage?->getKey(),
                stageAttempt: 1,
                quorumCurrent: 0,
                quorumRequired: $activeStage?->getMinApprovals() ?? 1,
            );
        }

        if ($requestData->status !== ApprovalStatus::Pending || $requestData->currentStageKey === null) {
            return [
                'request' => $requestData,
                'active_stage' => null,
                'stage_index' => count($stages),
                'total_stages' => count($stages),
                'can_act' => false,
                'maker_blocked' => false,
                'can_break_glass' => false,
                'already_voted' => false,
                'stage_authorized' => false,
                'delegation' => null,
                'maker_result' => null,
            ];
        }

        $activeStage = $chain->getStage($requestData->currentStageKey);

        if ($activeStage === null) {
            return [
                'request' => $requestData,
                'active_stage' => null,
                'stage_index' => 0,
                'total_stages' => count($stages),
                'can_act' => false,
                'maker_blocked' => false,
                'can_break_glass' => false,
                'already_voted' => false,
                'stage_authorized' => false,
                'delegation' => null,
                'maker_result' => null,
            ];
        }

        $stageIndex = ($chain->getStageIndex($activeStage->getKey()) ?? 0) + 1;
        $actorId = $this->resolveActorId($request);
        $actorType = $this->resolveActorType($request);

        $alreadyVoted = false;

        if ($actorId !== null && $requestData->id !== '') {
            $steps = $this->listSteps($chain, $model, $request);
            $alreadyVoted = $this->hasActorAlreadyApprovedCurrentAttempt($steps, $requestData, $actorId, $actorType);
        }

        $auth = $this->resolveStageAuthorization($chain, $activeStage, $model, $request);
        $stageAuthorized = $auth['authorized'];
        $delegation = $auth['delegation'];

        $makerResult = $this->evaluateMakerChecker($chain, $model, $request, $requestData, $extraGuard);
        $makerBlocked = ! $makerResult->allowed;
        $canBreakGlass = $makerBlocked && $makerResult->canBreakGlass;

        $canAct = $actorId !== null
            && ! $alreadyVoted
            && $stageAuthorized
            && ($makerResult->allowed || $canBreakGlass);

        return [
            'request' => $requestData,
            'active_stage' => $activeStage,
            'stage_index' => $stageIndex,
            'total_stages' => count($stages),
            'can_act' => $canAct,
            'maker_blocked' => $makerBlocked,
            'can_break_glass' => $canBreakGlass,
            'already_voted' => $alreadyVoted,
            'stage_authorized' => $stageAuthorized,
            'delegation' => $delegation,
            'maker_result' => $makerResult,
        ];
    }

    /**
     * Submit or re-submit a record into a multi-stage ApprovalChain inside a locked DB transaction.
     */
    public function submit(ApprovalSubmissionContext $context): ApprovalSubmissionResult
    {
        $chain = $context->chain;

        if ($chain === null) {
            throw ApprovalSubmissionException::failed('Chain submission driver requires an ApprovalChain.');
        }

        $model = $context->model;
        $request = $context->request;
        $connectionName = $model->getConnectionName();
        $locksHeldByCaller = (bool) ($context->config['pending_merge_locks_held'] ?? false);
        $metaConfig = is_array($context->config['meta'] ?? null) ? $context->config['meta'] : [];
        $pendingSubmitMerge = ! $locksHeldByCaller ? $this->extractUnexecutedPendingMerge($metaConfig) : null;
        $mergeExecutor = null;
        $outerMergeLock = null;

        if ($pendingSubmitMerge !== null && $request->user() !== null && class_exists(MergeRecordsExecutor::class)) {
            $mergeExecutor = Container::getInstance()->make(MergeRecordsExecutor::class);
            $outerMergeLock = $mergeExecutor->acquireOuterLocksForPendingMerge($pendingSubmitMerge, $request);
        }

        try {
            return DB::connection($connectionName)->transaction(function () use ($chain, $model, $request, $context, $locksHeldByCaller, $mergeExecutor, $outerMergeLock): ApprovalSubmissionResult {
                if ($outerMergeLock !== null && $mergeExecutor !== null) {
                    $lockedModel = $mergeExecutor->lockPendingMergeParticipantsAscending($outerMergeLock, $model, $request);

                    if ($lockedModel === null) {
                        throw MergeConflictException::recordMissing([$outerMergeLock['master_row_key']]);
                    }
                } else {
                    $lockedModel = $this->lockModelRow($model);

                    if ($lockedModel === null) {
                        throw ApprovalConflictException::stateConflict(null);
                    }
                }

                $store = $this->resolveStore($chain);
                $tenantScope = $context->tenantScope ?? $this->resolveTenantScope($request, $chain);
                $existing = $store->findForModel($chain, $lockedModel, $tenantScope, lockForUpdate: true);

                if ($existing !== null && $existing->status === ApprovalStatus::Pending) {
                    throw ApprovalSubmissionException::alreadySubmitted();
                }

                $fromStates = $this->normalizeStateList($context->config['from_states'] ?? []);
                $currentModelStatus = ScalarNormalizer::toString(data_get($lockedModel, $chain->getStatusColumn()), allowBool: false);

                if ($currentModelStatus === $chain->getPendingStatus() && $existing !== null && $existing->status === ApprovalStatus::Pending) {
                    throw ApprovalSubmissionException::alreadySubmitted();
                }

                if (! ($context->config['skip_from_state_check'] ?? false) && $fromStates !== [] && ! in_array($currentModelStatus, $fromStates, true)) {
                    if ($currentModelStatus === $chain->getPendingStatus()) {
                        throw ApprovalSubmissionException::alreadySubmitted();
                    }

                    throw ApprovalSubmissionException::ineligible();
                }

                $allowResubmit = (bool) ($context->config['allow_resubmit'] ?? ContainerConfig::bool('tabula.approvals.submission_drivers.chain.allow_resubmit', true));
                $isResubmit = $existing !== null;

                if ($isResubmit && ! $allowResubmit) {
                    throw ApprovalSubmissionException::ineligible('Re-submission is not allowed for this approval chain.');
                }

                $now = CarbonImmutable::now('UTC');
                $submissionAttempt = $existing !== null ? $existing->submissionAttempt + 1 : 1;
                $actor = $context->actor ?? $request->user();
                $actorType = $this->resolveUserType($actor);
                $actorId = $this->resolveUserId($actor);
                $actorLabel = $chain->resolveActorLabel($actor);
                $note = isset($context->input['note']) && is_string($context->input['note']) && trim($context->input['note']) !== ''
                    ? trim($context->input['note'])
                    : null;

                [$makerType, $makerId] = $this->resolveMakerIdentity($chain, $lockedModel, $actorType, $actorId);

                $resolvedStages = $this->resolveFirstApplicableStage($chain, $lockedModel, $request);
                $initialStage = $resolvedStages['stage'];
                $skippedStages = $resolvedStages['skipped'];

                $externalDriver = is_string($context->config['external_driver'] ?? null) ? $context->config['external_driver'] : null;
                $externalId = is_string($context->config['external_reference_id'] ?? null) ? $context->config['external_reference_id'] : null;
                $externalUrl = is_string($context->config['external_reference_url'] ?? null) ? $context->config['external_reference_url'] : null;

                if ($initialStage !== null) {
                    $dueAt = $initialStage->resolveDueAt($now, $lockedModel, $request);
                    $baseStatus = ApprovalStatus::Pending;
                    $currentStageKey = $initialStage->getKey();
                    $quorumRequired = $initialStage->getMinApprovals();
                    $stageStartedAt = $now;
                    $completedAt = null;
                } else {
                    $dueAt = null;
                    $baseStatus = ApprovalStatus::Approved;
                    $currentStageKey = null;
                    $quorumRequired = 1;
                    $stageStartedAt = null;
                    $completedAt = $now;
                }

                $requestData = new ApprovalRequestData(
                    id: $existing?->id ?? (string) Str::ulid(),
                    chainKey: $chain->getKey(),
                    subjectType: $lockedModel->getMorphClass(),
                    subjectId: (string) $lockedModel->getKey(),
                    tenantScope: $tenantScope,
                    status: $baseStatus,
                    submissionAttempt: $submissionAttempt,
                    currentStageKey: $currentStageKey,
                    stageAttempt: 1,
                    quorumCurrent: 0,
                    quorumRequired: $quorumRequired,
                    makerType: $makerType,
                    makerId: $makerId,
                    submittedByType: $actorType,
                    submittedById: $actorId,
                    submittedByLabel: $actorLabel,
                    submittedAt: $now,
                    submissionNote: $note,
                    externalDriver: $externalDriver,
                    externalReferenceId: $externalId,
                    externalReferenceUrl: $externalUrl,
                    stageStartedAt: $stageStartedAt,
                    stageDueAt: $dueAt,
                    overdueNotifiedAt: null,
                    completedAt: $completedAt,
                    version: $existing !== null ? $existing->version + 1 : 1,
                    meta: is_array($context->config['meta'] ?? null) ? $context->config['meta'] : [],
                );

                $skipModelStatusUpdate = (bool) ($context->config['skip_model_status_update'] ?? false)
                    || (bool) ($requestData->meta['pending_merge']['skip_model_status_update'] ?? false);

                if ($existing === null) {
                    $requestData = $store->createRequest($chain, $lockedModel, $requestData, $tenantScope);
                    $requestData = $requestData->with(['version' => $requestData->version + 1]);
                }

                $submitStep = new ApprovalStepData(
                    id: (string) Str::ulid(),
                    approvalRequestId: $requestData->id,
                    submissionAttempt: $submissionAttempt,
                    stageKey: '_submission',
                    stageLabel: 'Submission',
                    stageAttempt: 1,
                    decision: ApprovalDecision::Submit,
                    actorType: $actorType,
                    actorId: $actorId,
                    actorLabel: $actorLabel,
                    comment: $note,
                    ipAddress: $request->ip(),
                    decidedAt: $now,
                );

                if ($initialStage === null) {
                    $mergeOutcome = $this->executePendingMergeIfPresent(
                        $requestData,
                        $request,
                        $chain,
                        $lockedModel,
                        locksAlreadyHeld: $locksHeldByCaller || $outerMergeLock !== null,
                    );

                    if ($mergeOutcome !== null) {
                        $requestData = $requestData->with([
                            'meta' => $this->mergeExecutedMeta($requestData->meta, $mergeOutcome),
                        ]);
                    }
                }

                $requestData = $store->recordStepAndUpdateRequest($chain, $lockedModel, $requestData, $submitStep, $tenantScope);

                $skippedSteps = [];

                foreach ($skippedStages as $skippedStage) {
                    $requestData = $requestData->with(['version' => $requestData->version + 1]);
                    $skipStep = new ApprovalStepData(
                        id: (string) Str::ulid(),
                        approvalRequestId: $requestData->id,
                        submissionAttempt: $submissionAttempt,
                        stageKey: $skippedStage->getKey(),
                        stageLabel: $skippedStage->getLabel(),
                        stageAttempt: 1,
                        decision: ApprovalDecision::Skip,
                        actorLabel: 'System',
                        decidedAt: $now,
                    );
                    $requestData = $store->recordStepAndUpdateRequest($chain, $lockedModel, $requestData, $skipStep, $tenantScope);
                    $skippedSteps[] = ['stage' => $skippedStage, 'step' => $skipStep];
                }

                if (! $skipModelStatusUpdate) {
                    $targetModelStatus = $initialStage !== null ? $chain->getPendingStatus() : $chain->getApprovedStatus();
                    $updates = self::collectSubmissionColumnUpdates(
                        model: $lockedModel,
                        config: $context->config,
                        actorId: $actorId,
                        now: $now,
                        note: $note,
                        externalDriver: $externalDriver,
                        externalId: $externalId,
                        externalUrl: $externalUrl,
                        statusColumn: $chain->getStatusColumn(),
                        targetStatus: $targetModelStatus,
                    );

                    $lockedModel->forceFill($updates);
                    $lockedModel->save();
                }

                $model->setRawAttributes($lockedModel->getAttributes(), true);
                $this->cacheRequest($chain, $lockedModel, $tenantScope, $request, $requestData);

                self::dispatchSubmissionEvent(
                    model: $lockedModel,
                    driver: $externalDriver ?? 'chain',
                    submissionAttempt: $submissionAttempt,
                    actor: $actor,
                    externalId: $externalId,
                    externalUrl: $externalUrl,
                    note: $note,
                    approvalRequest: $requestData,
                    tenantScope: $tenantScope,
                );

                foreach ($skippedSteps as $entry) {
                    $this->dispatchObservabilityEvent(new ApprovalStageSkipped(
                        model: $lockedModel,
                        approvalRequest: $requestData,
                        stageKey: $entry['stage']->getKey(),
                        stageLabel: $entry['stage']->getLabel(),
                        step: $entry['step'],
                    ));
                }

                if ($initialStage !== null) {
                    $this->dispatchObservabilityEvent(new ApprovalRequestStarted(
                        model: $lockedModel,
                        approvalRequest: $requestData,
                        initialStage: $initialStage,
                        actor: $actor,
                    ));
                } else {
                    $this->dispatchObservabilityEvent(new ApprovalChainCompleted(
                        model: $lockedModel,
                        approvalRequest: $requestData,
                        finalStep: $submitStep,
                    ));
                }

                $msg = $isResubmit
                    ? "Re-submitted for approval (Attempt #{$submissionAttempt})."
                    : 'Submitted for approval.';

                return $isResubmit
                    ? ApprovalSubmissionResult::resubmitted(
                        message: $msg,
                        driverName: $externalDriver ?? 'chain',
                        submissionAttempt: $submissionAttempt,
                        externalId: $externalId,
                        externalUrl: $externalUrl,
                        approvalRequest: $requestData,
                    )
                    : ApprovalSubmissionResult::submitted(
                        message: $msg,
                        driverName: $externalDriver ?? 'chain',
                        submissionAttempt: $submissionAttempt,
                        externalId: $externalId,
                        externalUrl: $externalUrl,
                        approvalRequest: $requestData,
                    );
            });
        } catch (ApprovalConflictException $e) {
            $this->invalidateCache($chain, $model, $request);

            throw $e;
        } finally {
            if ($outerMergeLock !== null && $mergeExecutor !== null) {
                $mergeExecutor->releaseOuterLocksForPendingMerge($outerMergeLock, $request);
            }
        }
    }

    /**
     * Withdraw/cancel a pending approval submission inside a locked DB transaction.
     */
    public function withdraw(ApprovalSubmissionContext $context): ApprovalSubmissionResult
    {
        $chain = $context->chain;

        if ($chain === null) {
            throw ApprovalSubmissionException::failed('Chain withdrawal requires an ApprovalChain.');
        }

        $model = $context->model;
        $request = $context->request;

        try {
            return DB::connection($model->getConnectionName())->transaction(function () use ($chain, $model, $request, $context): ApprovalSubmissionResult {
                $lockedModel = $this->lockModelRow($model);

                if ($lockedModel === null) {
                    throw ApprovalConflictException::stateConflict(null);
                }

                $store = $this->resolveStore($chain);
                $tenantScope = $context->tenantScope ?? $this->resolveTenantScope($request, $chain);
                $existing = $store->findForModel($chain, $lockedModel, $tenantScope, lockForUpdate: true);

                if ($existing === null || $existing->status !== ApprovalStatus::Pending) {
                    throw ApprovalSubmissionException::ineligible(trans('tabula::tabula.approvals.cannot_withdraw'));
                }

                $now = CarbonImmutable::now('UTC');
                $actor = $context->actor ?? $request->user();
                $actorType = $this->resolveUserType($actor);
                $actorId = $this->resolveUserId($actor);
                $actorLabel = $chain->resolveActorLabel($actor);
                $reason = isset($context->input['reason']) && is_string($context->input['reason']) && trim($context->input['reason']) !== ''
                    ? trim($context->input['reason'])
                    : null;

                $updatedRequest = $existing->with([
                    'status' => ApprovalStatus::Cancelled,
                    'currentStageKey' => null,
                    'stageDueAt' => null,
                    'completedAt' => $now,
                    'version' => $existing->version + 1,
                ]);

                $step = new ApprovalStepData(
                    id: (string) Str::ulid(),
                    approvalRequestId: $existing->id,
                    submissionAttempt: $existing->submissionAttempt,
                    stageKey: $existing->currentStageKey ?? '_submission',
                    stageLabel: ($existing->currentStageKey !== null ? $chain->getStage($existing->currentStageKey)?->getLabel() : null) ?? 'Withdrawal',
                    stageAttempt: $existing->stageAttempt,
                    decision: ApprovalDecision::Withdraw,
                    actorType: $actorType,
                    actorId: $actorId,
                    actorLabel: $actorLabel,
                    comment: $reason,
                    ipAddress: $request->ip(),
                    decidedAt: $now,
                );

                $updatedRequest = $store->recordStepAndUpdateRequest($chain, $lockedModel, $updatedRequest, $step, $tenantScope);

                $skipModelStatusUpdate = (bool) ($context->config['skip_model_status_update'] ?? false)
                    || (bool) ($existing->meta['pending_merge']['skip_model_status_update'] ?? false);

                if (! $skipModelStatusUpdate) {
                    $withdrawTo = is_string($context->config['withdraw_to_status'] ?? null) && $context->config['withdraw_to_status'] !== ''
                        ? $context->config['withdraw_to_status']
                        : ContainerConfig::string('tabula.approvals.submission_drivers.chain.withdraw_to_status', 'draft');

                    $lockedModel->forceFill([$chain->getStatusColumn() => $withdrawTo]);
                    $lockedModel->save();
                }

                $model->setRawAttributes($lockedModel->getAttributes(), true);
                $this->cacheRequest($chain, $lockedModel, $tenantScope, $request, $updatedRequest);

                self::dispatchWithdrawnEvent(
                    model: $lockedModel,
                    driver: $existing->externalDriver ?? 'chain',
                    submissionAttempt: $existing->submissionAttempt,
                    actor: $actor,
                    reason: $reason,
                    approvalRequest: $updatedRequest,
                    tenantScope: $tenantScope,
                );

                return ApprovalSubmissionResult::withdrawn(
                    message: 'Submission withdrawn.',
                    driverName: $existing->externalDriver ?? 'chain',
                    submissionAttempt: $existing->submissionAttempt,
                    approvalRequest: $updatedRequest,
                );
            });
        } catch (ApprovalConflictException $e) {
            $this->invalidateCache($chain, $model, $request);

            throw $e;
        }
    }

    /**
     * Record an approve/reject/return decision for a pending approval chain under pessimistic row locking.
     *
     * @param  array<string, mixed>  $input
     * @param  array{reason_column?: ?string, reviewed_by_column?: ?string, reviewed_at_column?: ?string}  $actionColumns
     */
    public function recordDecision(
        ApprovalChain $chain,
        Model $model,
        ApprovalDecision $decision,
        Request $request,
        array $input = [],
        array $actionColumns = [],
        ?string $actionKey = null,
        ?MakerCheckerGuard $extraGuard = null,
    ): ApprovalActionOutcome {
        $connectionName = $model->getConnectionName();
        $store = $this->resolveStore($chain);
        $tenantScope = $this->resolveTenantScope($request, $chain);

        $mergeExecutor = null;
        $outerMergeLock = null;
        $peekedPendingSig = null;

        if ($decision === ApprovalDecision::Approve && $request->user() !== null && class_exists(MergeRecordsExecutor::class)) {
            $peeked = $store->findForModel($chain, $model, $tenantScope, lockForUpdate: false);
            $peekedPending = $peeked !== null ? $this->extractUnexecutedPendingMerge($peeked->meta) : null;

            if ($peeked !== null && $peeked->status === ApprovalStatus::Pending && $peekedPending !== null) {
                $mergeExecutor = Container::getInstance()->make(MergeRecordsExecutor::class);
                $outerMergeLock = $mergeExecutor->acquireOuterLocksForPendingMerge($peekedPending, $request);

                if ($outerMergeLock !== null) {
                    $peekedPendingSig = $this->buildPendingMergeSignature($peeked->id, $peekedPending);
                }
            }
        }

        try {
            return DB::connection($connectionName)->transaction(function () use (
                $chain,
                $store,
                $tenantScope,
                $model,
                $decision,
                $request,
                $input,
                $actionColumns,
                $actionKey,
                $extraGuard,
                $mergeExecutor,
                $outerMergeLock,
                $peekedPendingSig,
            ): ApprovalActionOutcome {
                if ($outerMergeLock !== null && $mergeExecutor !== null) {
                    $lockedModel = $mergeExecutor->lockPendingMergeParticipantsAscending($outerMergeLock, $model, $request);

                    if ($lockedModel === null) {
                        throw MergeConflictException::recordMissing([$outerMergeLock['master_row_key']]);
                    }
                } else {
                    $lockedModel = $this->lockModelRow($model);

                    if ($lockedModel === null) {
                        throw ApprovalConflictException::stateConflict(null);
                    }
                }

                $existing = $store->findForModel($chain, $lockedModel, $tenantScope, lockForUpdate: true);

                $now = CarbonImmutable::now('UTC');

                if ($existing === null) {
                    $modelStatus = ScalarNormalizer::toString(data_get($lockedModel, $chain->getStatusColumn()), allowBool: false);

                    if (
                        $modelStatus !== $chain->getPendingStatus()
                        || (($store instanceof DatabaseApprovalStore || $store instanceof JsonColumnApprovalStore)
                            && $store->hasOtherTenantRequest($chain, $lockedModel, $tenantScope))
                    ) {
                        throw ApprovalConflictException::stateConflict($lockedModel);
                    }

                    $existing = $this->initializePendingRequestUnderLock($chain, $store, $lockedModel, $request, $tenantScope, $now, $extraGuard);
                }

                if ($existing->status !== ApprovalStatus::Pending || $existing->currentStageKey === null) {
                    throw ApprovalConflictException::stateConflict($lockedModel);
                }

                if ($decision === ApprovalDecision::Approve) {
                    $livePending = $this->extractUnexecutedPendingMerge($existing->meta);

                    if ($livePending !== null) {
                        $liveSig = $this->buildPendingMergeSignature($existing->id, $livePending);

                        if ($outerMergeLock === null || $peekedPendingSig !== $liveSig) {
                            throw ApprovalConflictException::stateConflict($lockedModel);
                        }
                    }
                }

                $stage = $chain->getStage($existing->currentStageKey);

                if ($stage === null) {
                    throw ApprovalConflictException::stateConflict($lockedModel);
                }

                $currentIdx = $chain->getStageIndex($stage->getKey()) ?? 0;

                if ($decision === ApprovalDecision::Return && ! $stage->allowsReturn()) {
                    throw ValidationException::withMessages([
                        'input.decision' => ['The current stage does not allow returning to a previous stage.'],
                    ]);
                }

                $mcResult = $this->evaluateMakerChecker($chain, $lockedModel, $request, $existing, $extraGuard);
                $enforcer = $chain->getMakerChecker() ?? $extraGuard;

                if ($enforcer !== null) {
                    $breakGlass = $enforcer->enforceOrConsumeBreakGlass($input, $mcResult);
                } else {
                    if (! $mcResult->allowed) {
                        throw MakerCheckerViolationException::fromResult($mcResult);
                    }

                    $breakGlass = ['used_break_glass' => false, 'reason' => null];
                }

                $steps = $existing->steps ?? $store->listSteps($chain, $lockedModel, $tenantScope);
                $actor = $request->user();
                $actorType = $this->resolveUserType($actor);
                $actorId = $this->resolveUserId($actor);
                $actorLabel = $chain->resolveActorLabel($actor);

                if ($actorId === null) {
                    throw UnauthorizedMessageResolver::exception($request, 'approve or reject requests');
                }

                if ($decision === ApprovalDecision::Approve && $this->hasActorAlreadyApprovedCurrentAttempt($steps, $existing, $actorId, $actorType)) {
                    throw ApprovalConflictException::stateConflict(
                        $lockedModel,
                        trans('tabula::tabula.approvals.already_decided'),
                    );
                }

                $auth = $this->resolveStageAuthorization($chain, $stage, $lockedModel, $request);

                if (! $auth['authorized']) {
                    throw new AuthorizationException(trans('tabula::tabula.approvals.stage_unauthorized'));
                }

                $delegation = $auth['delegation'];
                $comment = isset($input['reason']) && is_string($input['reason']) && trim($input['reason']) !== ''
                    ? trim($input['reason'])
                    : null;

                if ($decision === ApprovalDecision::Approve && $stage->requiresCommentOnApprove() && $comment === null) {
                    throw ValidationException::withMessages([
                        'input.reason' => [trans('tabula::tabula.validation.required', ['Attribute' => 'Reason'])],
                    ]);
                }

                if (in_array($decision, [ApprovalDecision::Reject, ApprovalDecision::Return], true) && $stage->requiresCommentOnReject() && $comment === null) {
                    throw ValidationException::withMessages([
                        'input.reason' => [trans('tabula::tabula.validation.required', ['Attribute' => 'Reason'])],
                    ]);
                }

                if ($breakGlass['used_break_glass']) {
                    // Security-critical audit event is always dispatched even when observability.events is false.
                    event(new ApprovalBreakGlassUsed(
                        model: $lockedModel,
                        actor: $actor,
                        reason: $breakGlass['reason'],
                        violatedColumns: $mcResult->violatedColumns,
                        chainKey: $chain->getKey(),
                        stageKey: $stage->getKey(),
                        actionKey: $actionKey,
                        ipAddress: $request->ip(),
                        approvalRequest: $existing,
                    ));
                }

                $stepCommon = [
                    'approvalRequestId' => $existing->id,
                    'submissionAttempt' => $existing->submissionAttempt,
                    'stageKey' => $stage->getKey(),
                    'stageLabel' => $stage->getLabel(),
                    'stageAttempt' => $existing->stageAttempt,
                    'actorType' => $actorType,
                    'actorId' => $actorId,
                    'actorLabel' => $actorLabel,
                    'delegatedFromType' => $delegation?->delegatedFromType,
                    'delegatedFromId' => $delegation?->delegatedFromIdString(),
                    'delegatedFromLabel' => $delegation?->delegatedFromLabel,
                    'isBreakGlass' => $breakGlass['used_break_glass'],
                    'breakGlassReason' => $breakGlass['reason'],
                    'comment' => $comment,
                    'ipAddress' => $request->ip(),
                    'decidedAt' => $now,
                ];

                if ($decision === ApprovalDecision::Approve) {
                    return $this->handleApproveDecision(
                        chain: $chain,
                        store: $store,
                        lockedModel: $lockedModel,
                        originalModel: $model,
                        existing: $existing,
                        stage: $stage,
                        currentIdx: $currentIdx,
                        steps: $steps,
                        stepCommon: $stepCommon,
                        request: $request,
                        tenantScope: $tenantScope,
                        actionColumns: $actionColumns,
                        now: $now,
                        mergeLocksAlreadyHeld: $outerMergeLock !== null,
                    );
                }

                $returnTargetStage = null;

                if ($decision === ApprovalDecision::Return) {
                    $returnTargetStage = $this->resolveReturnTargetStage($chain, $stage, $currentIdx, $steps, $existing->submissionAttempt);

                    if ($returnTargetStage === null) {
                        throw ValidationException::withMessages([
                            'input.decision' => ['No earlier stage is available to return to.'],
                        ]);
                    }
                } elseif ($chain->getRejectionBehavior() !== RejectionBehavior::RejectRequest) {
                    $returnTargetStage = $this->resolveReturnTargetStage(
                        $chain,
                        $stage,
                        $currentIdx,
                        $steps,
                        $existing->submissionAttempt,
                        overrideTargetKey: $chain->getReturnToStageKey(),
                    );
                }

                if ($returnTargetStage !== null) {
                    $nextStageAttempt = $this->nextStageAttempt($steps, $existing->submissionAttempt, $returnTargetStage->getKey());
                    $dueAt = $returnTargetStage->resolveDueAt($now, $lockedModel, $request);

                    $step = $this->makeDecisionStep(ApprovalDecision::Return, $stepCommon);

                    $updated = $existing->with([
                        'status' => ApprovalStatus::Pending,
                        'currentStageKey' => $returnTargetStage->getKey(),
                        'stageAttempt' => $nextStageAttempt,
                        'quorumCurrent' => 0,
                        'quorumRequired' => $returnTargetStage->getMinApprovals(),
                        'stageStartedAt' => $now,
                        'stageDueAt' => $dueAt,
                        'overdueNotifiedAt' => null,
                        'completedAt' => null,
                        'version' => $existing->version + 1,
                    ]);

                    $updated = $store->recordStepAndUpdateRequest($chain, $lockedModel, $updated, $step, $tenantScope);

                    if (! (bool) ($existing->meta['pending_merge']['skip_model_status_update'] ?? false)) {
                        $lockedModel->forceFill([$chain->getStatusColumn() => $chain->getPendingStatus()]);
                        $lockedModel->save();
                    }

                    $model->setRawAttributes($lockedModel->getAttributes(), true);
                    $this->cacheRequest($chain, $lockedModel, $tenantScope, $request, $updated);

                    $this->dispatchObservabilityEvent(new ApprovalStageReturned(
                        model: $lockedModel,
                        approvalRequest: $updated,
                        step: $step,
                        fromStageKey: $stage->getKey(),
                        toStageKey: $returnTargetStage->getKey(),
                    ));

                    return new ApprovalActionOutcome(
                        outcome: 'returned',
                        model: $lockedModel,
                        request: $updated,
                        step: $step,
                        message: "Returned to {$returnTargetStage->getLabel()}.",
                        previousStageKey: $stage->getKey(),
                        nextStageKey: $returnTargetStage->getKey(),
                    );
                }

                // Hard Reject
                $step = $this->makeDecisionStep(ApprovalDecision::Reject, $stepCommon);

                $updated = $existing->with([
                    'status' => ApprovalStatus::Rejected,
                    'stageDueAt' => null,
                    'completedAt' => $now,
                    'version' => $existing->version + 1,
                ]);

                $updated = $store->recordStepAndUpdateRequest($chain, $lockedModel, $updated, $step, $tenantScope);

                if (! (bool) ($existing->meta['pending_merge']['skip_model_status_update'] ?? false)) {
                    $updates = [$chain->getStatusColumn() => $chain->getRejectedStatus()];
                    $this->applyReviewColumnUpdates($updates, $actionColumns, $actorId, $now, $comment, isRejected: true);
                    $lockedModel->forceFill($updates);
                    $lockedModel->save();
                }

                $model->setRawAttributes($lockedModel->getAttributes(), true);
                $this->cacheRequest($chain, $lockedModel, $tenantScope, $request, $updated);

                if ($chain->getAfterRejectCallback() !== null) {
                    ($chain->getAfterRejectCallback())($lockedModel, $updated, $step, $request);
                }

                $this->dispatchObservabilityEvent(new ApprovalStageRejected(
                    model: $lockedModel,
                    approvalRequest: $updated,
                    step: $step,
                ));

                return new ApprovalActionOutcome(
                    outcome: 'rejected',
                    model: $lockedModel,
                    request: $updated,
                    step: $step,
                    message: "Rejected at {$stage->getLabel()}.",
                    previousStageKey: $stage->getKey(),
                    nextStageKey: null,
                );
            });
        } catch (ApprovalConflictException $e) {
            $this->invalidateCache($chain, $model, $request);

            throw $e;
        } finally {
            if ($outerMergeLock !== null && $mergeExecutor !== null) {
                $mergeExecutor->releaseOuterLocksForPendingMerge($outerMergeLock, $request);
            }
        }
    }

    /**
     * Build the ApprovalTrailSectionData array for RowDetail::approvalTrail().
     *
     * @return array<string, mixed>
     */
    public function buildTrailSectionData(
        ApprovalChain $chain,
        Model $row,
        Request $request,
        bool $showPendingStages = true,
        bool $showSla = true,
    ): array {
        $eval = $this->evaluateActorState($chain, $row, $request);
        $requestData = $eval['request'];
        $steps = $this->listSteps($chain, $row, $request);
        $now = CarbonImmutable::now('UTC');

        $currentAttempt = $requestData?->submissionAttempt ?? 1;
        $attemptSteps = array_values(array_filter(
            $steps,
            static fn (ApprovalStepData $step): bool => $step->submissionAttempt === $currentAttempt,
        ));

        $stagesPayload = $this->buildTrailStages($chain, $requestData, $attemptSteps, $eval, $showPendingStages, $now);

        $stepsPayload = [];

        foreach ($steps as $step) {
            $stepsPayload[] = [
                'id' => $step->id,
                'submission_attempt' => $step->submissionAttempt,
                'stage_key' => $step->stageKey,
                'stage_label' => $step->stageLabel,
                'stage_attempt' => $step->stageAttempt,
                'decision' => $step->decision->value,
                'actor_label' => $step->actorLabel ?? 'System',
                'delegated_from_label' => $step->delegatedFromLabel,
                'is_break_glass' => $step->isBreakGlass,
                'break_glass_reason' => $step->breakGlassReason,
                'comment' => $step->comment,
                'decided_at' => $step->decidedAt->utc()->toIso8601ZuluString(),
            ];
        }

        $makerCheckerPayload = null;

        if ($requestData !== null && $requestData->status === ApprovalStatus::Pending && $eval['maker_blocked']) {
            $makerCheckerPayload = [
                'blocked' => true,
                'can_break_glass' => $eval['can_break_glass'],
                'reason' => $eval['maker_result']?->reason,
            ];
        }

        return [
            'chain_key' => $chain->getKey(),
            'status' => ($requestData?->status ?? ApprovalStatus::Pending)->value,
            'submission_attempt' => $requestData?->submissionAttempt ?? 0,
            'submitted_by_label' => $requestData?->submittedByLabel,
            'submitted_at' => $requestData?->submittedAt?->utc()->toIso8601ZuluString(),
            'submission_note' => $requestData?->submissionNote,
            'external_driver' => $requestData?->externalDriver,
            'external_reference_id' => $requestData?->externalReferenceId,
            'external_reference_url' => $requestData?->externalReferenceUrl,
            'current_stage_key' => $requestData?->currentStageKey,
            'show_pending_stages' => $showPendingStages,
            'show_sla' => $showSla,
            'stages' => $stagesPayload,
            'steps' => $stepsPayload,
            'maker_checker' => $makerCheckerPayload,
        ];
    }

    /**
     * Build the ApprovalStatusCellValue array for ApprovalStatusCell::rowProps().
     *
     * @return array<string, mixed>
     */
    public function buildCellValue(ApprovalChain $chain, mixed $row, Request $request): array
    {
        if (! $row instanceof Model) {
            return [];
        }

        $eval = $this->evaluateActorState($chain, $row, $request);
        $requestData = $eval['request'];

        if ($requestData === null) {
            return [];
        }

        $activeStage = $eval['active_stage'];
        $now = CarbonImmutable::now('UTC');
        $isOverdue = $requestData->isOverdue($now);
        $overdueSeconds = $requestData->overdueSeconds($now);

        $tone = match ($requestData->status) {
            ApprovalStatus::Approved => 'success',
            ApprovalStatus::Rejected => 'danger',
            ApprovalStatus::Cancelled => 'neutral',
            ApprovalStatus::Pending => $isOverdue ? 'danger' : ($eval['can_act'] ? 'warning' : 'info'),
        };

        $totalStages = $eval['total_stages'];
        $stageIndex = $requestData->status === ApprovalStatus::Approved
            ? $totalStages
            : $eval['stage_index'];

        return [
            'status' => $requestData->status->value,
            'submission_attempt' => $requestData->submissionAttempt,
            'current_stage_key' => $requestData->currentStageKey,
            'current_stage_label' => $activeStage?->getLabel(),
            'stage_index' => $stageIndex,
            'total_stages' => $totalStages,
            'quorum_current' => $requestData->quorumCurrent,
            'quorum_required' => $requestData->quorumRequired,
            'due_at' => $requestData->stageDueAt?->utc()->toIso8601ZuluString(),
            'is_overdue' => $isOverdue,
            'overdue_seconds' => $overdueSeconds,
            'can_act' => $eval['can_act'],
            'maker_blocked' => $eval['maker_blocked'] && ! $eval['can_break_glass'],
            'external_driver' => $requestData->externalDriver,
            'external_reference_id' => $requestData->externalReferenceId,
            'external_reference_url' => $requestData->externalReferenceUrl,
            'tone' => $tone,
        ];
    }

    /**
     * Filter an Eloquent query to rows currently pending the authenticated user's approval.
     *
     * @param  Builder<Model>  $query
     */
    public function applyPendingMyApprovalFilter(
        Builder $query,
        ApprovalChain $chain,
        Request $request,
        bool $onlyOverdue = false,
    ): void {
        $user = $request->user();
        $actorId = $this->resolveUserId($user);

        if ($actorId === null) {
            $query->whereRaw('1 = 0');

            return;
        }

        $store = $this->resolveStore($chain);
        $tenantScope = $this->resolveTenantScope($request, $chain);
        $stages = $chain->getStages();

        $unrestrictedStages = [];
        $scopedStages = [];
        $rowDependentStages = [];
        $candidateStageKeys = [];

        foreach ($stages as $stage) {
            if ($stage->getScopeQueryCallback() !== null) {
                $scopedStages[$stage->getKey()] = $stage;
                $candidateStageKeys[] = $stage->getKey();

                continue;
            }

            if (! $stage->hasRowDependentAuthorization()) {
                $authorized = $this->resolveStageAuthorizationWithoutRow($chain, $stage, $request);

                if ($authorized) {
                    $unrestrictedStages[$stage->getKey()] = $stage;
                    $candidateStageKeys[] = $stage->getKey();
                }

                continue;
            }

            $rowDependentStages[$stage->getKey()] = $stage;
            $candidateStageKeys[] = $stage->getKey();
        }

        if ($candidateStageKeys === []) {
            $query->whereRaw('1 = 0');

            return;
        }

        $guard = $chain->getMakerChecker();
        $skipSqlActorExclusion = $guard !== null && $guard->hasCustomActorIdResolver();
        $excludeMakerCol = $guard?->getCreatorColumn();
        $excludeModifierCol = $guard?->getModifierColumn();

        $sqlSupported = $store->applyPendingFilter(
            query: $query,
            chain: $chain,
            stageKeys: $candidateStageKeys,
            tenantScope: $tenantScope,
            excludeMakerActorId: ($guard !== null && ! $skipSqlActorExclusion) ? $actorId : null,
            excludeMakerColumn: $skipSqlActorExclusion ? null : $excludeMakerCol,
            onlyOverdue: $onlyOverdue,
            excludeVotedActorId: $skipSqlActorExclusion ? null : $actorId,
        );

        if (! $sqlSupported) {
            $query->whereRaw('1 = 0');

            return;
        }

        if (! $skipSqlActorExclusion && $excludeModifierCol !== null && $excludeModifierCol !== '') {
            $qualifiedModCol = $query->getModel()->qualifyColumn($excludeModifierCol);
            $query->where(static function (Builder $nested) use ($qualifiedModCol, $actorId): void {
                $nested->whereNull($qualifiedModCol)
                    ->orWhere($qualifiedModCol, '!=', $actorId);
            });
        }

        if ($scopedStages !== []) {
            // Always apply ApprovalStage::scopeQuery callbacks at the SQL layer so row-dependent fallback never scans unscoped rows.
            $passThroughKeys = array_values(array_unique(array_merge(
                array_keys($unrestrictedStages),
                array_keys($rowDependentStages),
            )));
            $actorIds = [$actorId];

            foreach ($scopedStages as $stage) {
                $actorIds = array_values(array_unique(array_merge($actorIds, $this->resolveQueryDelegatorIds($chain, $stage, $request))));
            }

            $query->where(static function (Builder $stageGroup) use ($passThroughKeys, $scopedStages, $store, $chain, $tenantScope, $request, $actorIds): void {
                $first = true;

                if ($passThroughKeys !== []) {
                    $stageGroup->where(static function (Builder $sub) use ($store, $chain, $passThroughKeys, $tenantScope): void {
                        $store->applyPendingFilter($sub, $chain, $passThroughKeys, $tenantScope);
                    });
                    $first = false;
                }

                foreach ($scopedStages as $stage) {
                    $method = $first ? 'where' : 'orWhere';
                    $first = false;

                    $stageGroup->{$method}(static function (Builder $sub) use ($store, $chain, $stage, $tenantScope, $request, $actorIds): void {
                        $store->applyPendingFilter($sub, $chain, [$stage->getKey()], $tenantScope);
                        $cb = $stage->getScopeQueryCallback();

                        if ($cb !== null) {
                            $cb($sub, $request, $actorIds);
                        }
                    });
                }
            });
        }

        $needsPhpVerification = $rowDependentStages !== []
            || ! ($store instanceof DatabaseApprovalStore || $store instanceof JsonColumnApprovalStore)
            || ($guard !== null && ($guard->hasCustomMakerResolver() || $guard->hasCustomActorIdResolver()));

        if (! $needsPhpVerification) {
            return;
        }

        // Row verification fallback only when row-dependent stage closures, custom maker/actor resolvers, or custom stores require PHP evaluation
        $this->pendingIdsCache ??= new WeakMap;
        $modelClass = $query->getModel()::class;
        $querySig = sha1($query->toSql()."\0".json_encode($query->getBindings()));
        $cacheKey = implode("\0", [$chain->getKey(), (string) ($tenantScope ?? ''), $modelClass, $actorId, $onlyOverdue ? '1' : '0', $querySig]);
        $bucket = $this->pendingIdsCache[$request] ?? [];

        if (! array_key_exists($cacheKey, $bucket)) {
            $matchingIds = [];
            $keyCol = $query->getModel()->getKeyName();
            $qualifiedKey = $query->getModel()->getQualifiedKeyName();

            (clone $query)->reorder()->chunkById(250, function ($chunk) use ($chain, $request, &$matchingIds): void {
                $this->preloadForPage($chain, $chunk, $request);

                foreach ($chunk as $candidate) {
                    $eval = $this->evaluateActorState($chain, $candidate, $request);

                    if ($eval['can_act'] && ! $eval['maker_blocked']) {
                        $matchingIds[] = $candidate->getKey();
                    }
                }
            }, $qualifiedKey, $keyCol);

            $bucket[$cacheKey] = $matchingIds;
            $this->pendingIdsCache[$request] = $bucket;
        }

        $matchingIds = $bucket[$cacheKey];

        if ($matchingIds === []) {
            $query->whereRaw('1 = 0');

            return;
        }

        $qualifiedKey = $query->getModel()->getQualifiedKeyName();

        if (count($matchingIds) <= 500) {
            $query->whereIn($qualifiedKey, $matchingIds);
        } else {
            $query->where(static function (Builder $nested) use ($qualifiedKey, $matchingIds): void {
                foreach (array_chunk($matchingIds, 500) as $idChunk) {
                    $nested->orWhereIn($qualifiedKey, $idChunk);
                }
            });
        }
    }

    /**
     * Filter an Eloquent query by ApprovalFilter value.
     *
     * @param  Builder<Model>  $query
     */
    public function applyApprovalFilter(
        Builder $query,
        ApprovalChain $chain,
        string $value,
        Request $request,
    ): void {
        if ($value === 'pending_my_approval') {
            $this->applyPendingMyApprovalFilter($query, $chain, $request);

            return;
        }

        $store = $this->resolveStore($chain);
        $tenantScope = $this->resolveTenantScope($request, $chain);

        if ($store instanceof DatabaseApprovalStore || $store instanceof JsonColumnApprovalStore) {
            if (! $store->applyStatusFilter($query, $chain, $value, $tenantScope)) {
                $query->whereRaw('1 = 0');
            }

            return;
        }

        $query->whereRaw('1 = 0');
    }

    public function invalidateCache(ApprovalChain $chain, Model $model, Request $request): void
    {
        $hasRequestBucket = $this->requestCache !== null && isset($this->requestCache[$request]);
        $hasOtherBucket = $this->otherTenantCache !== null && isset($this->otherTenantCache[$request]);

        if ($hasRequestBucket || $hasOtherBucket) {
            $tenantScope = $this->resolveTenantScope($request, $chain);
            $key = $this->cacheKey($chain, $model, $tenantScope);

            if ($key !== null) {
                if ($hasRequestBucket) {
                    $bucket = $this->requestCache[$request];
                    unset($bucket[$key]);
                    $this->requestCache[$request] = $bucket;
                }

                if ($hasOtherBucket) {
                    $otherBucket = $this->otherTenantCache[$request];
                    unset($otherBucket[$key]);
                    $this->otherTenantCache[$request] = $otherBucket;
                }
            }
        }

        if ($this->pendingIdsCache !== null) {
            unset($this->pendingIdsCache[$request]);
        }
    }

    public function invalidateRequestCache(Request $request): void
    {
        if ($this->requestCache !== null) {
            unset($this->requestCache[$request]);
        }

        if ($this->otherTenantCache !== null) {
            unset($this->otherTenantCache[$request]);
        }

        if ($this->pendingIdsCache !== null) {
            unset($this->pendingIdsCache[$request]);
        }
    }

    /**
     * @param  list<ApprovalStepData>  $steps
     * @param  array<string, mixed>  $stepCommon
     * @param  array{reason_column?: ?string, reviewed_by_column?: ?string, reviewed_at_column?: ?string}  $actionColumns
     */
    private function handleApproveDecision(
        ApprovalChain $chain,
        ApprovalStore $store,
        Model $lockedModel,
        Model $originalModel,
        ApprovalRequestData $existing,
        ApprovalStage $stage,
        int $currentIdx,
        array $steps,
        array $stepCommon,
        Request $request,
        ?string $tenantScope,
        array $actionColumns,
        CarbonImmutable $now,
        bool $mergeLocksAlreadyHeld = false,
    ): ApprovalActionOutcome {
        $newQuorum = $existing->quorumCurrent + 1;
        $actorId = $stepCommon['actorId'];
        $comment = $stepCommon['comment'];

        if ($newQuorum < $existing->quorumRequired) {
            $step = $this->makeDecisionStep(ApprovalDecision::Approve, $stepCommon);

            $updated = $existing->with([
                'quorumCurrent' => $newQuorum,
                'version' => $existing->version + 1,
            ]);

            $updated = $store->recordStepAndUpdateRequest($chain, $lockedModel, $updated, $step, $tenantScope);
            $this->cacheRequest($chain, $lockedModel, $tenantScope, $request, $updated);

            $this->dispatchObservabilityEvent(new ApprovalStageApproved(
                model: $lockedModel,
                approvalRequest: $updated,
                step: $step,
                stageCompleted: false,
                nextStageKey: $stage->getKey(),
            ));

            return new ApprovalActionOutcome(
                outcome: 'quorum_recorded',
                model: $lockedModel,
                request: $updated,
                step: $step,
                message: "Recorded approval ({$newQuorum}/{$existing->quorumRequired}) for {$stage->getLabel()}.",
                previousStageKey: $stage->getKey(),
                nextStageKey: $stage->getKey(),
            );
        }

        if ($chain->getBeforeAdvanceCallback() !== null) {
            ($chain->getBeforeAdvanceCallback())($lockedModel, $stage, $request, $existing);
        }

        $nextResolution = $this->resolveNextApplicableStage($chain, $lockedModel, $request, $currentIdx + 1);
        $nextStage = $nextResolution['stage'];
        $skippedStages = $nextResolution['skipped'];

        $step = $this->makeDecisionStep(ApprovalDecision::Approve, $stepCommon);
        $skipModelStatusUpdate = (bool) ($existing->meta['pending_merge']['skip_model_status_update'] ?? false);

        if ($nextStage === null && $skippedStages === []) {
            $updated = $existing->with([
                'status' => ApprovalStatus::Approved,
                'currentStageKey' => null,
                'quorumCurrent' => $newQuorum,
                'stageDueAt' => null,
                'completedAt' => $now,
                'version' => $existing->version + 1,
            ]);

            $mergeOutcome = $this->executePendingMergeIfPresent($updated, $request, $chain, $lockedModel, $mergeLocksAlreadyHeld);

            if ($mergeOutcome !== null) {
                $updated = $updated->with([
                    'meta' => $this->mergeExecutedMeta($updated->meta, $mergeOutcome),
                ]);
            }

            $updated = $store->recordStepAndUpdateRequest($chain, $lockedModel, $updated, $step, $tenantScope);

            if (! $skipModelStatusUpdate) {
                $updates = [$chain->getStatusColumn() => $chain->getApprovedStatus()];
                $this->applyReviewColumnUpdates($updates, $actionColumns, $actorId, $now, $comment, isRejected: false);
                $lockedModel->forceFill($updates);
                $lockedModel->save();
            }

            $originalModel->setRawAttributes($lockedModel->getAttributes(), true);
            $this->cacheRequest($chain, $lockedModel, $tenantScope, $request, $updated);

            if ($chain->getAfterCompleteCallback() !== null) {
                ($chain->getAfterCompleteCallback())($lockedModel, $updated, $step, $request);
            }

            $this->dispatchObservabilityEvent(new ApprovalStageApproved(
                model: $lockedModel,
                approvalRequest: $updated,
                step: $step,
                stageCompleted: true,
                nextStageKey: null,
            ));

            $this->dispatchObservabilityEvent(new ApprovalChainCompleted(
                model: $lockedModel,
                approvalRequest: $updated,
                finalStep: $step,
            ));

            return new ApprovalActionOutcome(
                outcome: 'completed',
                model: $lockedModel,
                request: $updated,
                step: $step,
                message: 'Final approval completed.',
                previousStageKey: $stage->getKey(),
                nextStageKey: null,
            );
        }

        if ($skippedStages === [] && $nextStage !== null) {
            $nextAttempt = $this->nextStageAttempt($steps, $existing->submissionAttempt, $nextStage->getKey());
            $dueAt = $nextStage->resolveDueAt($now, $lockedModel, $request);

            $updated = $existing->with([
                'status' => ApprovalStatus::Pending,
                'currentStageKey' => $nextStage->getKey(),
                'stageAttempt' => $nextAttempt,
                'quorumCurrent' => 0,
                'quorumRequired' => $nextStage->getMinApprovals(),
                'stageStartedAt' => $now,
                'stageDueAt' => $dueAt,
                'overdueNotifiedAt' => null,
                'completedAt' => null,
                'version' => $existing->version + 1,
            ]);

            $updated = $store->recordStepAndUpdateRequest($chain, $lockedModel, $updated, $step, $tenantScope);
            $this->cacheRequest($chain, $lockedModel, $tenantScope, $request, $updated);

            $this->dispatchObservabilityEvent(new ApprovalStageApproved(
                model: $lockedModel,
                approvalRequest: $updated,
                step: $step,
                stageCompleted: true,
                nextStageKey: $nextStage->getKey(),
            ));

            return new ApprovalActionOutcome(
                outcome: 'stage_advanced',
                model: $lockedModel,
                request: $updated,
                step: $step,
                message: "Advanced to {$nextStage->getLabel()}.",
                previousStageKey: $stage->getKey(),
                nextStageKey: $nextStage->getKey(),
            );
        }

        // At least 1 skipped stage after current stage
        $targetFinal = $nextStage !== null
            ? [
                'status' => ApprovalStatus::Pending,
                'currentStageKey' => $nextStage->getKey(),
                'stageAttempt' => $this->nextStageAttempt($steps, $existing->submissionAttempt, $nextStage->getKey()),
                'quorumCurrent' => 0,
                'quorumRequired' => $nextStage->getMinApprovals(),
                'stageStartedAt' => $now,
                'stageDueAt' => $nextStage->resolveDueAt($now, $lockedModel, $request),
                'overdueNotifiedAt' => null,
                'completedAt' => null,
            ]
            : [
                'status' => ApprovalStatus::Approved,
                'currentStageKey' => null,
                'quorumCurrent' => $newQuorum,
                'stageDueAt' => null,
                'overdueNotifiedAt' => null,
                'completedAt' => $now,
            ];

        $updated = $existing->with([
            ...$targetFinal,
            'version' => $existing->version + 1,
        ]);

        if ($nextStage === null) {
            $mergeOutcome = $this->executePendingMergeIfPresent($updated, $request, $chain, $lockedModel, $mergeLocksAlreadyHeld);

            if ($mergeOutcome !== null) {
                $updated = $updated->with([
                    'meta' => $this->mergeExecutedMeta($updated->meta, $mergeOutcome),
                ]);
            }
        }

        $updated = $store->recordStepAndUpdateRequest($chain, $lockedModel, $updated, $step, $tenantScope);

        $skippedEvents = [];

        foreach ($skippedStages as $skippedStage) {
            $skipAttempt = $this->nextStageAttempt($steps, $existing->submissionAttempt, $skippedStage->getKey());
            $skipStep = new ApprovalStepData(
                id: (string) Str::ulid(),
                approvalRequestId: $updated->id,
                submissionAttempt: $existing->submissionAttempt,
                stageKey: $skippedStage->getKey(),
                stageLabel: $skippedStage->getLabel(),
                stageAttempt: $skipAttempt,
                decision: ApprovalDecision::Skip,
                actorLabel: 'System',
                decidedAt: $now,
            );
            $updated = $updated->with(['version' => $updated->version + 1]);
            $updated = $store->recordStepAndUpdateRequest($chain, $lockedModel, $updated, $skipStep, $tenantScope);
            $skippedEvents[] = ['stage' => $skippedStage, 'step' => $skipStep];
        }

        if ($nextStage === null) {
            if (! $skipModelStatusUpdate) {
                $updates = [$chain->getStatusColumn() => $chain->getApprovedStatus()];
                $this->applyReviewColumnUpdates($updates, $actionColumns, $actorId, $now, $comment, isRejected: false);
                $lockedModel->forceFill($updates);
                $lockedModel->save();
            }

            $originalModel->setRawAttributes($lockedModel->getAttributes(), true);
        }

        $this->cacheRequest($chain, $lockedModel, $tenantScope, $request, $updated);

        $this->dispatchObservabilityEvent(new ApprovalStageApproved(
            model: $lockedModel,
            approvalRequest: $updated,
            step: $step,
            stageCompleted: true,
            nextStageKey: $nextStage?->getKey(),
        ));

        foreach ($skippedEvents as $entry) {
            $this->dispatchObservabilityEvent(new ApprovalStageSkipped(
                model: $lockedModel,
                approvalRequest: $updated,
                stageKey: $entry['stage']->getKey(),
                stageLabel: $entry['stage']->getLabel(),
                step: $entry['step'],
            ));
        }

        if ($nextStage === null) {
            if ($chain->getAfterCompleteCallback() !== null) {
                ($chain->getAfterCompleteCallback())($lockedModel, $updated, $step, $request);
            }

            $this->dispatchObservabilityEvent(new ApprovalChainCompleted(
                model: $lockedModel,
                approvalRequest: $updated,
                finalStep: $step,
            ));

            return new ApprovalActionOutcome(
                outcome: 'completed',
                model: $lockedModel,
                request: $updated,
                step: $step,
                message: 'Final approval completed.',
                previousStageKey: $stage->getKey(),
                nextStageKey: null,
            );
        }

        return new ApprovalActionOutcome(
            outcome: 'stage_advanced',
            model: $lockedModel,
            request: $updated,
            step: $step,
            message: "Advanced to {$nextStage->getLabel()}.",
            previousStageKey: $stage->getKey(),
            nextStageKey: $nextStage->getKey(),
        );
    }

    private function initializePendingRequestUnderLock(
        ApprovalChain $chain,
        ApprovalStore $store,
        Model $lockedModel,
        Request $request,
        ?string $tenantScope,
        CarbonImmutable $now,
        ?MakerCheckerGuard $extraGuard = null,
    ): ApprovalRequestData {
        $resolved = $this->resolveFirstApplicableStage($chain, $lockedModel, $request);
        $initialStage = $resolved['stage'];
        $skippedStages = $resolved['skipped'];

        $activeGuard = $chain->getMakerChecker() ?? $extraGuard;
        $makerCol = $activeGuard !== null ? $activeGuard->getCreatorColumn() : 'created_by';
        $rawMaker = $makerCol !== null ? data_get($lockedModel, $makerCol) : null;
        $makerId = ScalarNormalizer::toNullableString($rawMaker, allowBool: false);

        $requestData = new ApprovalRequestData(
            id: (string) Str::ulid(),
            chainKey: $chain->getKey(),
            subjectType: $lockedModel->getMorphClass(),
            subjectId: (string) $lockedModel->getKey(),
            tenantScope: $tenantScope,
            status: $initialStage !== null ? ApprovalStatus::Pending : ApprovalStatus::Approved,
            submissionAttempt: 1,
            currentStageKey: $initialStage?->getKey(),
            stageAttempt: 1,
            quorumCurrent: 0,
            quorumRequired: $initialStage?->getMinApprovals() ?? 1,
            makerId: $makerId !== '' ? $makerId : null,
            stageStartedAt: $initialStage !== null ? $now : null,
            stageDueAt: $initialStage?->resolveDueAt($now, $lockedModel, $request),
            completedAt: $initialStage === null ? $now : null,
            version: 1,
        );

        $requestData = $store->createRequest($chain, $lockedModel, $requestData, $tenantScope);

        foreach ($skippedStages as $skippedStage) {
            $requestData = $requestData->with(['version' => $requestData->version + 1]);
            $skipStep = new ApprovalStepData(
                id: (string) Str::ulid(),
                approvalRequestId: $requestData->id,
                submissionAttempt: 1,
                stageKey: $skippedStage->getKey(),
                stageLabel: $skippedStage->getLabel(),
                stageAttempt: 1,
                decision: ApprovalDecision::Skip,
                actorLabel: 'System',
                decidedAt: $now,
            );
            $requestData = $store->recordStepAndUpdateRequest($chain, $lockedModel, $requestData, $skipStep, $tenantScope);
        }

        return $requestData;
    }

    /**
     * @return array{stage: ?ApprovalStage, skipped: list<ApprovalStage>}
     */
    private function resolveFirstApplicableStage(ApprovalChain $chain, Model $model, Request $request): array
    {
        return $this->resolveNextApplicableStage($chain, $model, $request, 0);
    }

    /**
     * @return array{stage: ?ApprovalStage, skipped: list<ApprovalStage>}
     */
    private function resolveNextApplicableStage(ApprovalChain $chain, Model $model, Request $request, int $startIndex): array
    {
        $stages = $chain->getStages();
        $skipped = [];

        for ($i = $startIndex; $i < count($stages); $i++) {
            $stage = $stages[$i];

            if ($stage->isApplicable($model, $request)) {
                return ['stage' => $stage, 'skipped' => $skipped];
            }

            $skipped[] = $stage;
        }

        return ['stage' => null, 'skipped' => $skipped];
    }

    /**
     * @param  list<ApprovalStepData>  $steps
     */
    private function resolveReturnTargetStage(
        ApprovalChain $chain,
        ApprovalStage $currentStage,
        int $currentIdx,
        array $steps,
        int $submissionAttempt,
        ?string $overrideTargetKey = null,
    ): ?ApprovalStage {
        $explicitKey = $currentStage->getReturnToStageKey() ?? $overrideTargetKey;

        if ($explicitKey !== null && $explicitKey !== '') {
            $targetIdx = $chain->getStageIndex($explicitKey);

            if ($targetIdx !== null && $targetIdx < $currentIdx) {
                return $chain->getStage($explicitKey);
            }
        }

        $stages = $chain->getStages();
        $skippedInAttempt = [];

        foreach ($steps as $step) {
            if ($step->submissionAttempt === $submissionAttempt && $step->decision === ApprovalDecision::Skip) {
                $skippedInAttempt[$step->stageKey] = true;
            } elseif ($step->submissionAttempt === $submissionAttempt && $step->decision === ApprovalDecision::Approve) {
                unset($skippedInAttempt[$step->stageKey]);
            }
        }

        for ($i = $currentIdx - 1; $i >= 0; $i--) {
            $candidate = $stages[$i];

            if (! isset($skippedInAttempt[$candidate->getKey()])) {
                return $candidate;
            }
        }

        return $currentIdx > 0 ? $stages[$currentIdx - 1] : null;
    }

    /**
     * @param  list<ApprovalStepData>  $steps
     */
    private function nextStageAttempt(array $steps, int $submissionAttempt, string $stageKey): int
    {
        $max = 0;

        foreach ($steps as $step) {
            if ($step->submissionAttempt === $submissionAttempt && $step->stageKey === $stageKey) {
                $max = max($max, $step->stageAttempt);
            }
        }

        return $max + 1;
    }

    /**
     * @param  list<ApprovalStepData>  $steps
     */
    private function hasActorAlreadyApprovedCurrentAttempt(
        array $steps,
        ApprovalRequestData $req,
        string $actorId,
        ?string $actorType,
    ): bool {
        foreach ($steps as $step) {
            if (
                $step->submissionAttempt === $req->submissionAttempt
                && $step->stageKey === $req->currentStageKey
                && $step->stageAttempt === $req->stageAttempt
                && $step->decision === ApprovalDecision::Approve
                && $step->actorId === $actorId
                && ($step->actorType === null || $actorType === null || $step->actorType === $actorType)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<ApprovalStepData>  $attemptSteps
     * @param  array<string, mixed>  $eval
     * @return list<array<string, mixed>>
     */
    private function buildTrailStages(
        ApprovalChain $chain,
        ?ApprovalRequestData $req,
        array $attemptSteps,
        array $eval,
        bool $showPendingStages,
        CarbonImmutable $now,
    ): array {
        $stages = $chain->getStages();
        $activeKey = $req?->currentStageKey;
        $activeIdx = $activeKey !== null ? $chain->getStageIndex($activeKey) : null;

        // Track last meaningful outcome per stage in current submission attempt since any return
        $stageStateFromSteps = [];
        $stageStartedAtMap = [];
        $stageCompletedAtMap = [];
        $rejectedStageKey = null;

        foreach ($attemptSteps as $step) {
            if ($step->decision === ApprovalDecision::Skip) {
                $stageStateFromSteps[$step->stageKey] = 'skipped';
                $stageCompletedAtMap[$step->stageKey] = $step->decidedAt;
            } elseif ($step->decision === ApprovalDecision::Approve) {
                $stageStateFromSteps[$step->stageKey] = 'approved';
                $stageCompletedAtMap[$step->stageKey] = $step->decidedAt;
                $stageStartedAtMap[$step->stageKey] ??= $step->decidedAt;
            } elseif ($step->decision === ApprovalDecision::Reject) {
                $stageStateFromSteps[$step->stageKey] = 'rejected';
                $stageCompletedAtMap[$step->stageKey] = $step->decidedAt;
                $rejectedStageKey = $step->stageKey;
            } elseif ($step->decision === ApprovalDecision::Return) {
                $targetIdx = $activeIdx;
                $fromIdx = $chain->getStageIndex($step->stageKey);

                if ($targetIdx !== null && $fromIdx !== null) {
                    foreach ($stages as $i => $s) {
                        if ($i >= $targetIdx) {
                            unset($stageStateFromSteps[$s->getKey()], $stageCompletedAtMap[$s->getKey()]);
                        }
                    }
                }
            }
        }

        $items = [];

        foreach ($stages as $idx => $stage) {
            $sKey = $stage->getKey();
            $quorumReq = $stage->getMinApprovals();
            $quorumCur = 0;
            $startedAt = $stageStartedAtMap[$sKey] ?? null;
            $dueAt = null;
            $completedAt = $stageCompletedAtMap[$sKey] ?? null;
            $isOverdue = false;
            $overdueSeconds = 0;
            $canAct = false;

            if ($req === null) {
                $state = 'pending';
            } elseif ($req->status === ApprovalStatus::Approved) {
                $state = ($stageStateFromSteps[$sKey] ?? null) === 'skipped' ? 'skipped' : 'approved';

                if ($state === 'approved') {
                    $quorumCur = $quorumReq;
                }
            } elseif ($req->status === ApprovalStatus::Rejected) {
                if (($stageStateFromSteps[$sKey] ?? null) === 'skipped') {
                    $state = 'skipped';
                } elseif ($rejectedStageKey === $sKey || ($activeIdx !== null && $idx === $activeIdx)) {
                    $state = 'rejected';
                    $quorumCur = $req->quorumCurrent;
                    $quorumReq = $req->quorumRequired;
                    $completedAt = $req->completedAt ?? $completedAt;
                } elseif ($activeIdx !== null && $idx < $activeIdx) {
                    $state = 'approved';
                    $quorumCur = $quorumReq;
                } else {
                    $state = 'pending';
                }
            } elseif ($req->status === ApprovalStatus::Cancelled) {
                $state = match ($stageStateFromSteps[$sKey] ?? null) {
                    'skipped' => 'skipped',
                    'approved' => 'approved',
                    default => 'pending',
                };

                if ($state === 'approved') {
                    $quorumCur = $quorumReq;
                }
            } else {
                // Pending
                if ($activeIdx !== null && $idx === $activeIdx) {
                    $state = 'active';
                    $quorumCur = $req->quorumCurrent;
                    $quorumReq = $req->quorumRequired;
                    $startedAt = $req->stageStartedAt;
                    $dueAt = $req->stageDueAt;
                    $completedAt = null;
                    $isOverdue = $req->isOverdue($now);
                    $overdueSeconds = $req->overdueSeconds($now);
                    $canAct = (bool) $eval['can_act'];
                } elseif ($activeIdx !== null && $idx < $activeIdx) {
                    $state = ($stageStateFromSteps[$sKey] ?? null) === 'skipped' ? 'skipped' : 'approved';

                    if ($state === 'approved') {
                        $quorumCur = $quorumReq;
                    }
                } else {
                    $state = 'pending';
                }
            }

            if ($state === 'pending' && ! $showPendingStages) {
                continue;
            }

            $items[] = [
                'key' => $sKey,
                'label' => $stage->getLabel(),
                'state' => $state,
                'quorum_current' => $quorumCur,
                'quorum_required' => $quorumReq,
                'started_at' => $startedAt?->utc()->toIso8601ZuluString(),
                'due_at' => $dueAt?->utc()->toIso8601ZuluString(),
                'completed_at' => $completedAt?->utc()->toIso8601ZuluString(),
                'is_overdue' => $isOverdue,
                'overdue_seconds' => $overdueSeconds,
                'can_act' => $canAct,
            ];
        }

        return $items;
    }

    private function resolveDelegation(ApprovalChain $chain, ApprovalStage $stage, mixed $row, Request $request): ?DelegationResolution
    {
        $resolver = $chain->getDelegateResolver();

        if ($resolver === null) {
            return null;
        }

        $this->delegationCache ??= new WeakMap;
        $subjectId = $row instanceof Model ? (string) ($row->getKey() ?? spl_object_id($row)) : (string) spl_object_id((object) $row);
        $cacheKey = implode("\0", [$chain->getKey(), $stage->getKey(), $row instanceof Model ? $row->getMorphClass() : 'row', $subjectId]);
        $bucket = $this->delegationCache[$request] ?? [];

        if (array_key_exists($cacheKey, $bucket)) {
            return $bucket[$cacheKey];
        }

        $resolved = $resolver($request, $row, $stage);
        $delegation = $resolved instanceof DelegationResolution ? $resolved : null;

        $bucket[$cacheKey] = $delegation;
        $this->delegationCache[$request] = $bucket;

        return $delegation;
    }

    private function resolveStageAuthorizationWithoutRow(ApprovalChain $chain, ApprovalStage $stage, Request $request): bool
    {
        if ($stage->isUserAuthorized($request, null, null)) {
            return true;
        }

        $delegatorResolver = $chain->getDelegatorsForUserResolver();

        if ($delegatorResolver === null) {
            return false;
        }

        $delegators = $delegatorResolver($request, $stage);

        if (! is_iterable($delegators)) {
            return false;
        }

        foreach ($delegators as $entry) {
            $delegation = $entry instanceof DelegationResolution
                ? $entry
                : new DelegationResolution(
                    actingUser: $request->user(),
                    delegatedFromId: is_object($entry) && method_exists($entry, 'getAuthIdentifier') ? $entry->getAuthIdentifier() : $entry,
                    delegatedFromUser: is_object($entry) ? $entry : null,
                );

            if ($stage->authorizeAcceptsDelegationParameter() && $stage->isUserAuthorized($request, null, $delegation)) {
                return true;
            }

            $delegatorUser = $this->resolveDelegatorUser($request, $delegation);

            if ($stage->isUserAuthorized($this->cloneRequestWithUser($request, $delegatorUser), null, $delegation)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function resolveQueryDelegatorIds(ApprovalChain $chain, ApprovalStage $stage, Request $request): array
    {
        $resolver = $chain->getDelegatorsForUserResolver();

        if ($resolver === null) {
            return [];
        }

        $raw = $resolver($request, $stage);

        if (! is_iterable($raw)) {
            return [];
        }

        $ids = [];

        foreach ($raw as $item) {
            if ($item instanceof DelegationResolution) {
                $ids[] = $item->delegatedFromIdString();
            } elseif ($item instanceof Model) {
                $val = ScalarNormalizer::toNullableString($item->getKey(), allowBool: false);

                if ($val !== null && $val !== '') {
                    $ids[] = $val;
                }
            } else {
                $val = ScalarNormalizer::toNullableString($item, allowBool: false);

                if ($val !== null && $val !== '') {
                    $ids[] = $val;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    private function resolveDelegatorUser(Request $request, DelegationResolution $delegation): mixed
    {
        if ($delegation->delegatedFromUser !== null) {
            return $delegation->delegatedFromUser;
        }

        $this->delegatorUserCache ??= new WeakMap;
        $bucket = $this->delegatorUserCache[$request] ?? [];

        $fromId = $delegation->delegatedFromIdString();
        $user = $request->user();
        $fromType = $delegation->delegatedFromType
            ?? ($user instanceof Model ? $user::class : null);

        $cacheKey = ($fromType ?? 'generic')."\0".$fromId;

        if (array_key_exists($cacheKey, $bucket)) {
            return $bucket[$cacheKey];
        }

        $resolved = null;

        if ($fromType !== null && class_exists($fromType) && is_subclass_of($fromType, Model::class)) {
            $resolved = $fromType::find($delegation->delegatedFromId);
        }

        if ($resolved === null) {
            $resolved = new GenericUser(['id' => $delegation->delegatedFromId, 'name' => $delegation->delegatedFromLabel]);
        }

        $bucket[$cacheKey] = $resolved;
        $this->delegatorUserCache[$request] = $bucket;

        return $resolved;
    }

    private function cloneRequestWithUser(Request $request, mixed $user): Request
    {
        $cloned = clone $request;
        $cloned->setUserResolver(static fn (): mixed => $user);

        return $cloned;
    }

    private function lockModelRow(Model $model): ?Model
    {
        return $model->newQuery()
            ->where($model->getQualifiedKeyName(), $model->getKey())
            ->lockForUpdate()
            ->first();
    }

    public static function resolveIdempotencyKey(
        Model $model,
        Request $request,
        ?string $tenantScope,
        string $operation,
        int $attempt = 1,
    ): string {
        $header = $request->header('X-Tabula-Idempotency-Key') ?? $request->header('Idempotency-Key');

        if (is_string($header) && trim($header) !== '') {
            $trimmed = trim($header);

            if ($request->input('scope') === 'bulk') {
                return hash('sha256', sprintf(
                    '%s:%s:%s:%s:%s:%d',
                    $trimmed,
                    $tenantScope ?? 'global',
                    $model->getTable(),
                    (string) $model->getKey(),
                    $operation,
                    $attempt,
                ));
            }

            return $trimmed;
        }

        return hash('sha256', sprintf(
            '%s:%s:%s:%s:%d',
            $tenantScope ?? 'global',
            $model->getTable(),
            (string) $model->getKey(),
            $operation,
            $attempt,
        ));
    }

    /**
     * Collect dirty submission and external-reference column updates for a target model.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    public static function collectSubmissionColumnUpdates(
        Model $model,
        array $config,
        ?string $actorId,
        CarbonImmutable $now,
        ?string $note,
        ?string $externalDriver,
        ?string $externalId,
        ?string $externalUrl,
        ?string $statusColumn = null,
        ?string $targetStatus = null,
        bool $includeSubmissionColumns = true,
    ): array {
        $updates = [];

        if ($includeSubmissionColumns) {
            if (is_string($statusColumn) && $statusColumn !== '' && is_string($targetStatus) && $targetStatus !== '') {
                $updates[$statusColumn] = $targetStatus;
            }

            $submittedByCol = $config['submitted_by_column'] ?? null;

            if (is_string($submittedByCol) && $submittedByCol !== '' && $actorId !== null) {
                $updates[$submittedByCol] = $actorId;
            }

            $submittedAtCol = $config['submitted_at_column'] ?? null;

            if (is_string($submittedAtCol) && $submittedAtCol !== '') {
                $updates[$submittedAtCol] = $now;
            }

            $noteCol = $config['note_column'] ?? null;

            if (is_string($noteCol) && $noteCol !== '' && $note !== null) {
                $updates[$noteCol] = $note;
            }
        }

        $extIdCol = $config['external_id_column'] ?? null;

        if (is_string($extIdCol) && $extIdCol !== '' && $externalId !== null && $model->getAttribute($extIdCol) !== $externalId) {
            $updates[$extIdCol] = $externalId;
        }

        $extUrlCol = $config['external_url_column'] ?? null;

        if (is_string($extUrlCol) && $extUrlCol !== '' && $externalUrl !== null && $model->getAttribute($extUrlCol) !== $externalUrl) {
            $updates[$extUrlCol] = $externalUrl;
        }

        $extDriverCol = $config['external_driver_column'] ?? null;

        if (is_string($extDriverCol) && $extDriverCol !== '' && $externalDriver !== null && $model->getAttribute($extDriverCol) !== $externalDriver) {
            $updates[$extDriverCol] = $externalDriver;
        }

        return $updates;
    }

    public static function dispatchSubmissionEvent(
        Model $model,
        string $driver,
        int $submissionAttempt,
        mixed $actor,
        ?string $externalId = null,
        ?string $externalUrl = null,
        ?string $note = null,
        ?ApprovalRequestData $approvalRequest = null,
        ?string $tenantScope = null,
    ): void {
        self::dispatchEventIfEnabled(new ApprovalSubmitted(
            model: $model,
            driver: $driver,
            submissionAttempt: $submissionAttempt,
            actor: $actor,
            externalId: $externalId,
            externalUrl: $externalUrl,
            note: $note,
            approvalRequest: $approvalRequest,
            tenantScope: $tenantScope,
        ));
    }

    public static function dispatchWithdrawnEvent(
        Model $model,
        string $driver,
        int $submissionAttempt,
        mixed $actor,
        ?string $reason = null,
        ?ApprovalRequestData $approvalRequest = null,
        ?string $tenantScope = null,
    ): void {
        self::dispatchEventIfEnabled(new ApprovalWithdrawn(
            model: $model,
            driver: $driver,
            submissionAttempt: $submissionAttempt,
            actor: $actor,
            reason: $reason,
            approvalRequest: $approvalRequest,
            tenantScope: $tenantScope,
        ));
    }

    /**
     * @param  array<string, mixed>  $updates
     * @param  array{reason_column?: ?string, reviewed_by_column?: ?string, reviewed_at_column?: ?string}  $actionColumns
     */
    private function applyReviewColumnUpdates(
        array &$updates,
        array $actionColumns,
        ?string $actorId,
        CarbonImmutable $now,
        ?string $comment,
        bool $isRejected,
    ): void {
        $reasonCol = $actionColumns['reason_column'] ?? null;

        if ($isRejected && is_string($reasonCol) && $reasonCol !== '' && $comment !== null) {
            $updates[$reasonCol] = $comment;
        }

        $reviewedByCol = $actionColumns['reviewed_by_column'] ?? null;

        if (is_string($reviewedByCol) && $reviewedByCol !== '' && $actorId !== null) {
            $updates[$reviewedByCol] = $actorId;
        }

        $reviewedAtCol = $actionColumns['reviewed_at_column'] ?? null;

        if (is_string($reviewedAtCol) && $reviewedAtCol !== '') {
            $updates[$reviewedAtCol] = $now;
        }
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function resolveMakerIdentity(ApprovalChain $chain, Model $model, ?string $actorType, ?string $actorId): array
    {
        $guard = $chain->getMakerChecker();
        $creatorCol = $guard !== null ? $guard->getCreatorColumn() : 'created_by';
        $rawMaker = $creatorCol !== null ? data_get($model, $creatorCol) : null;
        $makerId = ScalarNormalizer::toNullableString($rawMaker, allowBool: false);

        if ($makerId !== null && $makerId !== '') {
            return [null, $makerId];
        }

        return [$actorType, $actorId];
    }

    /**
     * @return list<string>
     */
    private function normalizeStateList(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn (mixed $v): string => ScalarNormalizer::toString($v),
            $raw,
        ), static fn (string $v): bool => $v !== ''));
    }

    private function resolveActorId(Request $request): ?string
    {
        return $this->resolveUserId($request->user());
    }

    private function resolveActorType(Request $request): ?string
    {
        return $this->resolveUserType($request->user());
    }

    private function resolveUserId(mixed $user): ?string
    {
        if ($user === null || ! method_exists($user, 'getAuthIdentifier')) {
            return null;
        }

        $id = ScalarNormalizer::toNullableString($user->getAuthIdentifier(), allowBool: false);

        return ($id !== null && $id !== '') ? $id : null;
    }

    private function resolveUserType(mixed $user): ?string
    {
        if ($user === null) {
            return null;
        }

        return $user instanceof Model ? $user->getMorphClass() : $user::class;
    }

    private function cacheRequest(
        ApprovalChain $chain,
        Model $model,
        ?string $tenantScope,
        Request $request,
        ?ApprovalRequestData $data,
    ): void {
        $this->requestCache ??= new WeakMap;
        $key = $this->cacheKey($chain, $model, $tenantScope);

        if ($key !== null) {
            $bucket = $this->requestCache[$request] ?? [];
            $bucket[$key] = $data;
            $this->requestCache[$request] = $bucket;

            if ($this->otherTenantCache !== null && isset($this->otherTenantCache[$request])) {
                $otherBucket = $this->otherTenantCache[$request];
                unset($otherBucket[$key]);
                $this->otherTenantCache[$request] = $otherBucket;
            }
        }

        if ($this->pendingIdsCache !== null) {
            unset($this->pendingIdsCache[$request]);
        }
    }

    private function cacheKey(ApprovalChain $chain, Model $model, ?string $tenantScope): ?string
    {
        $id = ScalarNormalizer::toNullableString($model->getKey(), allowBool: false);

        if ($id === null || $id === '') {
            return null;
        }

        return implode("\0", [
            $chain->getKey(),
            $tenantScope ?? '',
            $model->getMorphClass(),
            $id,
        ]);
    }

    private function resolveApprovalManager(): ApprovalManager
    {
        if ($this->approvalManager !== null) {
            return $this->approvalManager;
        }

        $container = Container::getInstance();

        return $container->bound(ApprovalManager::class)
            ? $container->make(ApprovalManager::class)
            : new ApprovalManager;
    }

    /**
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>|null
     */
    private function extractUnexecutedPendingMerge(array $meta): ?array
    {
        $pending = $meta['pending_merge'] ?? null;

        if (! is_array($pending)) {
            return null;
        }

        if (is_string($pending['executed_at'] ?? null) && $pending['executed_at'] !== '') {
            return null;
        }

        return $pending;
    }

    /**
     * @param  array<string, mixed>  $pending
     */
    private function buildPendingMergeSignature(string $requestId, array $pending): string
    {
        return hash('sha256', json_encode([
            $requestId,
            $pending['master_id'] ?? null,
            $pending['duplicate_ids'] ?? null,
            $pending['table_class'] ?? null,
            $pending['action_key'] ?? null,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Execute deferred FEAT-43 pending merge metadata inside the approval completion transaction.
     *
     * @return array{
     *     master: Model,
     *     reparented_counts: array<string, int>,
     *     merge_meta: array<string, mixed>,
     *     executed_at: string,
     * }|null
     */
    private function executePendingMergeIfPresent(
        ApprovalRequestData $approvalRequest,
        Request $request,
        ApprovalChain $chain,
        Model $lockedModel,
        bool $locksAlreadyHeld = false,
    ): ?array {
        if (! is_array($approvalRequest->meta['pending_merge'] ?? null)) {
            return null;
        }

        if (! class_exists(MergeRecordsExecutor::class)) {
            return null;
        }

        return Container::getInstance()
            ->make(MergeRecordsExecutor::class)
            ->executeApprovedMergeFromApproval($approvalRequest, $request, $chain, $lockedModel, $locksAlreadyHeld);
    }

    /**
     * @param  array<string, mixed>  $meta
     * @param  array{
     *     master: Model,
     *     reparented_counts: array<string, int>,
     *     merge_meta: array<string, mixed>,
     *     executed_at: string,
     * }  $mergeOutcome
     * @return array<string, mixed>
     */
    private function mergeExecutedMeta(array $meta, array $mergeOutcome): array
    {
        $pending = is_array($meta['pending_merge'] ?? null) ? $meta['pending_merge'] : [];
        $pending['executed_at'] = $mergeOutcome['executed_at'];
        $pending['reparented_counts'] = $mergeOutcome['reparented_counts'];
        $meta['pending_merge'] = $pending;

        return $meta;
    }

    /**
     * Build an immutable approval decision step from shared context attributes.
     *
     * @param  array<string, mixed>  $stepCommon
     */
    private function makeDecisionStep(ApprovalDecision $decision, array $stepCommon): ApprovalStepData
    {
        return new ApprovalStepData(
            id: (string) Str::ulid(),
            approvalRequestId: $stepCommon['approvalRequestId'],
            submissionAttempt: $stepCommon['submissionAttempt'],
            stageKey: $stepCommon['stageKey'],
            stageLabel: $stepCommon['stageLabel'],
            stageAttempt: $stepCommon['stageAttempt'],
            decision: $decision,
            actorType: $stepCommon['actorType'],
            actorId: $stepCommon['actorId'],
            actorLabel: $stepCommon['actorLabel'],
            delegatedFromType: $stepCommon['delegatedFromType'],
            delegatedFromId: $stepCommon['delegatedFromId'],
            delegatedFromLabel: $stepCommon['delegatedFromLabel'],
            isBreakGlass: $stepCommon['isBreakGlass'],
            breakGlassReason: $stepCommon['breakGlassReason'],
            comment: $stepCommon['comment'],
            ipAddress: $stepCommon['ipAddress'],
            decidedAt: $stepCommon['decidedAt'],
        );
    }

    private function dispatchObservabilityEvent(object $event): void
    {
        self::dispatchEventIfEnabled($event);
    }

    private static function dispatchEventIfEnabled(object $event): void
    {
        if (! ContainerConfig::bool('tabula.observability.events', true)) {
            return;
        }

        $container = Container::getInstance();

        if ($container->bound('events')) {
            $container->make('events')->dispatch($event);
        }
    }
}
