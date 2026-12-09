<?php

declare(strict_types=1);

namespace Tabula\Approvals\Stores;

use Carbon\CarbonImmutable;
use Illuminate\Container\Container;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tabula\Approvals\ApprovalChain;
use Tabula\Approvals\ApprovalDecision;
use Tabula\Approvals\ApprovalRequestData;
use Tabula\Approvals\ApprovalStatus;
use Tabula\Approvals\ApprovalStepData;
use Tabula\Contracts\ApprovalStore;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Exceptions\ApprovalConflictException;
use Tabula\Support\ScalarNormalizer;

/**
 * Normalized database store backed by tabula_approval_requests and tabula_approval_steps with row-level locking.
 */
final class DatabaseApprovalStore implements ApprovalStore
{
    private const string GLOBAL_TENANT_SCOPE = '__global__';

    public function __construct(
        private readonly ?string $connection = null,
        private readonly string $requestsTable = 'tabula_approval_requests',
        private readonly string $stepsTable = 'tabula_approval_steps',
        private readonly mixed $scopeResolver = null,
        private readonly ?PreferenceManager $preferenceManager = null,
    ) {}

    public function db(): ConnectionInterface
    {
        return DB::connection($this->connection);
    }

    public function getRequestsTable(): string
    {
        return $this->requestsTable;
    }

    public function getStepsTable(): string
    {
        return $this->stepsTable;
    }

    public function tableExists(): bool
    {
        return Schema::connection($this->connection)->hasTable($this->requestsTable);
    }

    public function resolveTenantScope(Request $request): ?string
    {
        $resolver = $this->scopeResolver;

        if ($resolver !== null) {
            if ($resolver instanceof \Closure) {
                $value = $resolver($request);
            } elseif (is_string($resolver) && $resolver !== '') {
                $instance = Container::getInstance()->make($resolver);
                $value = is_callable($instance) ? $instance($request) : null;
            } elseif (is_callable($resolver)) {
                $value = $resolver($request);
            } else {
                $value = null;
            }

            $normalized = ScalarNormalizer::toNullableString($value, allowBool: false);

            return $normalized !== null && $normalized !== '' ? $normalized : null;
        }

        if ($this->preferenceManager !== null) {
            return $this->preferenceManager->resolveTenantScope($request);
        }

        $container = Container::getInstance();

        return $container->bound(PreferenceManager::class)
            ? $container->make(PreferenceManager::class)->resolveTenantScope($request)
            : null;
    }

    public function findForModel(
        ApprovalChain $chain,
        Model $model,
        ?string $tenantScope,
        bool $lockForUpdate = false,
    ): ?ApprovalRequestData {
        $subjectId = $this->normalizeSubjectId($model);

        if ($subjectId === null) {
            return null;
        }

        $query = $this->db()->table($this->requestsTable)
            ->where('chain_key', $chain->getKey())
            ->where('subject_type', $model->getMorphClass())
            ->where('subject_id', $subjectId)
            ->where('tenant_scope', $this->normalizeScopeForDb($tenantScope));

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        $row = $query->first();

        return $row !== null ? $this->hydrateRequest($row) : null;
    }

    public function findManyForModels(
        ApprovalChain $chain,
        iterable $models,
        ?string $tenantScope,
    ): array {
        $groupedIds = [];

        foreach ($models as $model) {
            if (! $model instanceof Model) {
                continue;
            }

            $subjectId = $this->normalizeSubjectId($model);

            if ($subjectId !== null) {
                $groupedIds[$model->getMorphClass()][] = $subjectId;
            }
        }

        if ($groupedIds === []) {
            return [];
        }

        $dbScope = $this->normalizeScopeForDb($tenantScope);
        $results = [];
        $requestIds = [];

        foreach ($groupedIds as $subjectType => $ids) {
            $rows = $this->db()->table($this->requestsTable)
                ->where('chain_key', $chain->getKey())
                ->where('subject_type', $subjectType)
                ->whereIn('subject_id', array_values(array_unique($ids)))
                ->where('tenant_scope', $dbScope)
                ->get();

            foreach ($rows as $row) {
                $req = $this->hydrateRequest($row);
                $results[$req->subjectId] = $req;
                $requestIds[] = $req->id;
            }
        }

        if ($requestIds !== []) {
            $stepRows = $this->db()->table($this->stepsTable)
                ->whereIn('approval_request_id', array_values(array_unique($requestIds)))
                ->orderBy('submission_attempt')
                ->orderBy('decided_at')
                ->orderBy('id')
                ->get();

            /** @var array<string, list<ApprovalStepData>> $stepsByReqId */
            $stepsByReqId = [];

            foreach ($stepRows as $stepRow) {
                $step = $this->hydrateStep($stepRow);
                $stepsByReqId[$step->approvalRequestId][] = $step;
            }

            foreach ($results as $subjectId => $req) {
                $results[$subjectId] = $req->with(['steps' => $stepsByReqId[$req->id] ?? []]);
            }
        }

        return $results;
    }

    public function hasOtherTenantRequest(
        ApprovalChain $chain,
        Model $model,
        ?string $tenantScope,
    ): bool {
        $subjectId = $this->normalizeSubjectId($model);

        if ($subjectId === null) {
            return false;
        }

        return $this->db()->table($this->requestsTable)
            ->where('chain_key', $chain->getKey())
            ->where('subject_type', $model->getMorphClass())
            ->where('subject_id', $subjectId)
            ->where('tenant_scope', '!=', $this->normalizeScopeForDb($tenantScope))
            ->exists();
    }

    /**
     * Batch-checks whether any given models already have an approval request in another tenant scope.
     *
     * @param  iterable<int, mixed>  $models
     * @return array<string, bool> Keyed by normalized subject_id => true
     */
    public function findOtherTenantSubjectIds(
        ApprovalChain $chain,
        iterable $models,
        ?string $tenantScope,
    ): array {
        $groupedIds = [];

        foreach ($models as $model) {
            if (! $model instanceof Model) {
                continue;
            }

            $subjectId = $this->normalizeSubjectId($model);

            if ($subjectId !== null && $subjectId !== '') {
                $groupedIds[$model->getMorphClass()][] = $subjectId;
            }
        }

        if ($groupedIds === []) {
            return [];
        }

        $dbScope = $this->normalizeScopeForDb($tenantScope);
        $found = [];

        foreach ($groupedIds as $subjectType => $ids) {
            foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
                $rows = $this->db()->table($this->requestsTable)
                    ->select('subject_id')
                    ->distinct()
                    ->where('chain_key', $chain->getKey())
                    ->where('subject_type', $subjectType)
                    ->whereIn('subject_id', $chunk)
                    ->where('tenant_scope', '!=', $dbScope)
                    ->get();

                foreach ($rows as $row) {
                    $sid = ScalarNormalizer::toNullableString($row->subject_id ?? null, allowBool: false);

                    if ($sid !== null && $sid !== '') {
                        $found[$sid] = true;
                    }
                }
            }
        }

        return $found;
    }

    public function createRequest(
        ApprovalChain $chain,
        Model $model,
        ApprovalRequestData $requestData,
        ?string $tenantScope,
    ): ApprovalRequestData {
        $subjectId = $this->normalizeSubjectId($model) ?? $requestData->subjectId;
        $subjectType = $model->getMorphClass();
        $dbScope = $this->normalizeScopeForDb($tenantScope);
        $id = $requestData->id !== '' ? $requestData->id : (string) Str::ulid();
        $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s');

        try {
            $this->db()->table($this->requestsTable)->insert([
                'id' => $id,
                'chain_key' => $chain->getKey(),
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'tenant_scope' => $dbScope,
                'status' => $requestData->status->value,
                'submission_attempt' => $requestData->submissionAttempt,
                'current_stage_key' => $requestData->currentStageKey,
                'stage_attempt' => $requestData->stageAttempt,
                'quorum_current' => $requestData->quorumCurrent,
                'quorum_required' => $requestData->quorumRequired,
                'maker_type' => $requestData->makerType,
                'maker_id' => $requestData->makerId,
                'submitted_by_type' => $requestData->submittedByType,
                'submitted_by_id' => $requestData->submittedById,
                'submitted_by_label' => $requestData->submittedByLabel,
                'submitted_at' => $this->formatTimestamp($requestData->submittedAt),
                'submission_note' => $requestData->submissionNote,
                'external_driver' => $requestData->externalDriver,
                'external_reference_id' => $requestData->externalReferenceId,
                'external_reference_url' => $requestData->externalReferenceUrl,
                'stage_started_at' => $this->formatTimestamp($requestData->stageStartedAt),
                'stage_due_at' => $this->formatTimestamp($requestData->stageDueAt),
                'overdue_notified_at' => $this->formatTimestamp($requestData->overdueNotifiedAt),
                'completed_at' => $this->formatTimestamp($requestData->completedAt),
                'version' => $requestData->version,
                'meta' => $requestData->meta !== [] ? json_encode($requestData->meta, JSON_THROW_ON_ERROR) : null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (UniqueConstraintViolationException) {
            throw ApprovalConflictException::stateConflict(null);
        } catch (QueryException $e) {
            if ($this->isUniqueViolation($e)) {
                throw ApprovalConflictException::stateConflict(null);
            }

            throw $e;
        }

        return $requestData->with([
            'id' => $id,
            'chainKey' => $chain->getKey(),
            'subjectType' => $subjectType,
            'subjectId' => $subjectId,
            'tenantScope' => $this->hydrateScopeFromDb($dbScope),
        ]);
    }

    public function recordStepAndUpdateRequest(
        ApprovalChain $chain,
        Model $model,
        ApprovalRequestData $updatedRequest,
        ApprovalStepData $step,
        ?string $tenantScope,
    ): ApprovalRequestData {
        $dbScope = $this->normalizeScopeForDb($tenantScope);
        $expectedPrevVersion = max(1, $updatedRequest->version - 1);
        $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s');

        $affected = $this->db()->table($this->requestsTable)
            ->where('id', $updatedRequest->id)
            ->where('tenant_scope', $dbScope)
            ->where('version', $expectedPrevVersion)
            ->update([
                'status' => $updatedRequest->status->value,
                'submission_attempt' => $updatedRequest->submissionAttempt,
                'current_stage_key' => $updatedRequest->currentStageKey,
                'stage_attempt' => $updatedRequest->stageAttempt,
                'quorum_current' => $updatedRequest->quorumCurrent,
                'quorum_required' => $updatedRequest->quorumRequired,
                'maker_type' => $updatedRequest->makerType,
                'maker_id' => $updatedRequest->makerId,
                'submitted_by_type' => $updatedRequest->submittedByType,
                'submitted_by_id' => $updatedRequest->submittedById,
                'submitted_by_label' => $updatedRequest->submittedByLabel,
                'submitted_at' => $this->formatTimestamp($updatedRequest->submittedAt),
                'submission_note' => $updatedRequest->submissionNote,
                'external_driver' => $updatedRequest->externalDriver,
                'external_reference_id' => $updatedRequest->externalReferenceId,
                'external_reference_url' => $updatedRequest->externalReferenceUrl,
                'stage_started_at' => $this->formatTimestamp($updatedRequest->stageStartedAt),
                'stage_due_at' => $this->formatTimestamp($updatedRequest->stageDueAt),
                'overdue_notified_at' => $this->formatTimestamp($updatedRequest->overdueNotifiedAt),
                'completed_at' => $this->formatTimestamp($updatedRequest->completedAt),
                'version' => $updatedRequest->version,
                'meta' => $updatedRequest->meta !== [] ? json_encode($updatedRequest->meta, JSON_THROW_ON_ERROR) : null,
                'updated_at' => $now,
            ]);

        if ($affected === 0) {
            throw ApprovalConflictException::stateConflict($model->fresh());
        }

        $stepId = $step->id !== '' ? $step->id : (string) Str::ulid();

        try {
            $this->db()->table($this->stepsTable)->insert([
                'id' => $stepId,
                'approval_request_id' => $updatedRequest->id,
                'submission_attempt' => $step->submissionAttempt,
                'stage_key' => $step->stageKey,
                'stage_label' => $step->stageLabel,
                'stage_attempt' => $step->stageAttempt,
                'decision' => $step->decision->value,
                'actor_type' => $step->actorType,
                'actor_id' => $step->actorId,
                'actor_label' => $step->actorLabel,
                'delegated_from_type' => $step->delegatedFromType,
                'delegated_from_id' => $step->delegatedFromId,
                'delegated_from_label' => $step->delegatedFromLabel,
                'is_break_glass' => $step->isBreakGlass,
                'break_glass_reason' => $step->breakGlassReason,
                'comment' => $step->comment,
                'ip_address' => $step->ipAddress,
                'meta' => $step->meta !== [] ? json_encode($step->meta, JSON_THROW_ON_ERROR) : null,
                'decided_at' => $step->decidedAt->utc()->format('Y-m-d H:i:s'),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (UniqueConstraintViolationException) {
            throw ApprovalConflictException::stateConflict(
                null,
                trans('tabula::tabula.approvals.already_decided'),
            );
        } catch (QueryException $e) {
            if ($this->isUniqueViolation($e)) {
                throw ApprovalConflictException::stateConflict(
                    null,
                    trans('tabula::tabula.approvals.already_decided'),
                );
            }

            throw $e;
        }

        return $updatedRequest;
    }

    public function listSteps(
        ApprovalChain $chain,
        Model $model,
        ?string $tenantScope,
    ): array {
        $requestData = $this->findForModel($chain, $model, $tenantScope, lockForUpdate: false);

        if ($requestData === null) {
            return [];
        }

        $rows = $this->db()->table($this->stepsTable)
            ->where('approval_request_id', $requestData->id)
            ->orderBy('submission_attempt')
            ->orderBy('decided_at')
            ->orderBy('id')
            ->get();

        $steps = [];

        foreach ($rows as $row) {
            $steps[] = $this->hydrateStep($row);
        }

        return $steps;
    }

    public function applyPendingFilter(
        Builder $query,
        ApprovalChain $chain,
        array $stageKeys,
        ?string $tenantScope,
        ?string $excludeMakerActorId = null,
        ?string $excludeMakerColumn = null,
        bool $onlyOverdue = false,
        ?string $excludeVotedActorId = null,
    ): bool {
        if ($stageKeys === []) {
            $query->whereRaw('1 = 0');

            return true;
        }

        $model = $query->getModel();
        $subjectType = $model->getMorphClass();
        $dbScope = $this->normalizeScopeForDb($tenantScope);
        $requestsTable = $this->requestsTable;
        $nowSql = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s');

        if ($this->usesSameConnection($query)) {
            $castSubjectSql = $this->castKeyToTextSql($query);
            $wrappedSubjectId = $query->getQuery()->getGrammar()->wrap("{$requestsTable}.subject_id");

            $query->whereExists(function (QueryBuilder $sub) use (
                $requestsTable,
                $chain,
                $subjectType,
                $dbScope,
                $stageKeys,
                $wrappedSubjectId,
                $castSubjectSql,
                $excludeMakerActorId,
                $excludeVotedActorId,
                $onlyOverdue,
                $nowSql,
            ): void {
                $sub->selectRaw('1')
                    ->from($requestsTable)
                    ->whereRaw("{$wrappedSubjectId} = {$castSubjectSql}");

                $this->applyPendingFilterConstraints(
                    sub: $sub,
                    chain: $chain,
                    subjectType: $subjectType,
                    dbScope: $dbScope,
                    stageKeys: $stageKeys,
                    excludeMakerActorId: $excludeMakerActorId,
                    onlyOverdue: $onlyOverdue,
                    excludeVotedActorId: $excludeVotedActorId,
                    nowSql: $nowSql,
                );
            });
        } else {
            if (! $this->tableExists()) {
                $query->whereRaw('1 = 0');

                return false;
            }

            $reqQuery = $this->db()->table($requestsTable)
                ->select("{$requestsTable}.subject_id")
                ->distinct();

            $this->applyPendingFilterConstraints(
                sub: $reqQuery,
                chain: $chain,
                subjectType: $subjectType,
                dbScope: $dbScope,
                stageKeys: $stageKeys,
                excludeMakerActorId: $excludeMakerActorId,
                onlyOverdue: $onlyOverdue,
                excludeVotedActorId: $excludeVotedActorId,
                nowSql: $nowSql,
            );

            $this->constrainQueryBySubjectIds($query, $reqQuery->pluck("{$requestsTable}.subject_id")->all());
        }

        if ($excludeMakerActorId !== null && $excludeMakerActorId !== '' && $excludeMakerColumn !== null && $excludeMakerColumn !== '') {
            $qualifiedMakerCol = $model->qualifyColumn($excludeMakerColumn);
            $query->where(static function (Builder $outer) use ($qualifiedMakerCol, $excludeMakerActorId): void {
                $outer->whereNull($qualifiedMakerCol)
                    ->orWhere($qualifiedMakerCol, '!=', $excludeMakerActorId);
            });
        }

        return true;
    }

    /**
     * Applies non-actor approval status filters (pending_any, overdue, approved, rejected, cancelled, stage:<key>).
     *
     * @param  Builder<Model>  $query
     */
    public function applyStatusFilter(
        Builder $query,
        ApprovalChain $chain,
        string $statusFilter,
        ?string $tenantScope,
    ): bool {
        $model = $query->getModel();
        $subjectType = $model->getMorphClass();
        $dbScope = $this->normalizeScopeForDb($tenantScope);
        $requestsTable = $this->requestsTable;
        $nowSql = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s');

        if ($this->usesSameConnection($query)) {
            $castSubjectSql = $this->castKeyToTextSql($query);
            $wrappedSubjectId = $query->getQuery()->getGrammar()->wrap("{$requestsTable}.subject_id");

            $query->whereExists(function (QueryBuilder $sub) use (
                $requestsTable,
                $chain,
                $subjectType,
                $dbScope,
                $statusFilter,
                $wrappedSubjectId,
                $castSubjectSql,
                $nowSql,
            ): void {
                $sub->selectRaw('1')
                    ->from($requestsTable)
                    ->whereRaw("{$wrappedSubjectId} = {$castSubjectSql}");

                $this->applyStatusFilterConstraints(
                    sub: $sub,
                    chain: $chain,
                    subjectType: $subjectType,
                    dbScope: $dbScope,
                    statusFilter: $statusFilter,
                    nowSql: $nowSql,
                );
            });

            return true;
        }

        if (! $this->tableExists()) {
            $query->whereRaw('1 = 0');

            return false;
        }

        $reqQuery = $this->db()->table($requestsTable)
            ->select("{$requestsTable}.subject_id")
            ->distinct();

        $this->applyStatusFilterConstraints(
            sub: $reqQuery,
            chain: $chain,
            subjectType: $subjectType,
            dbScope: $dbScope,
            statusFilter: $statusFilter,
            nowSql: $nowSql,
        );

        $this->constrainQueryBySubjectIds($query, $reqQuery->pluck("{$requestsTable}.subject_id")->all());

        return true;
    }

    /**
     * @param  list<string>  $stageKeys
     */
    private function applyPendingFilterConstraints(
        QueryBuilder $sub,
        ApprovalChain $chain,
        string $subjectType,
        string $dbScope,
        array $stageKeys,
        ?string $excludeMakerActorId,
        bool $onlyOverdue,
        ?string $excludeVotedActorId,
        string $nowSql,
    ): void {
        $requestsTable = $this->requestsTable;
        $stepsTable = $this->stepsTable;

        $sub->where("{$requestsTable}.chain_key", $chain->getKey())
            ->where("{$requestsTable}.subject_type", $subjectType)
            ->where("{$requestsTable}.tenant_scope", $dbScope)
            ->where("{$requestsTable}.status", ApprovalStatus::Pending->value)
            ->whereIn("{$requestsTable}.current_stage_key", $stageKeys);

        if ($onlyOverdue) {
            $sub->whereNotNull("{$requestsTable}.stage_due_at")
                ->where("{$requestsTable}.stage_due_at", '<=', $nowSql);
        }

        if ($excludeMakerActorId !== null && $excludeMakerActorId !== '') {
            $sub->where(static function (QueryBuilder $makerQ) use ($requestsTable, $excludeMakerActorId): void {
                $makerQ->whereNull("{$requestsTable}.maker_id")
                    ->orWhere("{$requestsTable}.maker_id", '!=', $excludeMakerActorId);
            });
            $sub->where(static function (QueryBuilder $subQ) use ($requestsTable, $excludeMakerActorId): void {
                $subQ->whereNull("{$requestsTable}.submitted_by_id")
                    ->orWhere("{$requestsTable}.submitted_by_id", '!=', $excludeMakerActorId);
            });
        }

        if ($excludeVotedActorId !== null && $excludeVotedActorId !== '') {
            $sub->whereNotExists(static function (QueryBuilder $voteQ) use ($requestsTable, $stepsTable, $excludeVotedActorId): void {
                $voteQ->selectRaw('1')
                    ->from($stepsTable)
                    ->whereColumn("{$stepsTable}.approval_request_id", "{$requestsTable}.id")
                    ->whereColumn("{$stepsTable}.submission_attempt", "{$requestsTable}.submission_attempt")
                    ->whereColumn("{$stepsTable}.stage_key", "{$requestsTable}.current_stage_key")
                    ->whereColumn("{$stepsTable}.stage_attempt", "{$requestsTable}.stage_attempt")
                    ->where("{$stepsTable}.decision", ApprovalDecision::Approve->value)
                    ->where("{$stepsTable}.actor_id", $excludeVotedActorId);
            });
        }
    }

    private function applyStatusFilterConstraints(
        QueryBuilder $sub,
        ApprovalChain $chain,
        string $subjectType,
        string $dbScope,
        string $statusFilter,
        string $nowSql,
    ): void {
        $requestsTable = $this->requestsTable;

        $sub->where("{$requestsTable}.chain_key", $chain->getKey())
            ->where("{$requestsTable}.subject_type", $subjectType)
            ->where("{$requestsTable}.tenant_scope", $dbScope);

        if ($statusFilter === 'pending_any') {
            $sub->where("{$requestsTable}.status", ApprovalStatus::Pending->value);
        } elseif ($statusFilter === 'overdue') {
            $sub->where("{$requestsTable}.status", ApprovalStatus::Pending->value)
                ->whereNotNull("{$requestsTable}.stage_due_at")
                ->where("{$requestsTable}.stage_due_at", '<=', $nowSql);
        } elseif (str_starts_with($statusFilter, 'stage:')) {
            $stageKey = substr($statusFilter, 6);
            $sub->where("{$requestsTable}.status", ApprovalStatus::Pending->value)
                ->where("{$requestsTable}.current_stage_key", $stageKey);
        } else {
            $sub->where("{$requestsTable}.status", $statusFilter);
        }
    }

    /**
     * @param  Builder<Model>  $query
     */
    private function usesSameConnection(Builder $query): bool
    {
        $queryConnection = $query->getConnection()->getName();

        if ($this->connection === null) {
            return $queryConnection === null || $queryConnection === $this->db()->getName();
        }

        return $queryConnection === $this->connection;
    }

    /**
     * @param  Builder<Model>  $query
     * @param  array<int, mixed>  $rawIds
     */
    private function constrainQueryBySubjectIds(Builder $query, array $rawIds): void
    {
        $model = $query->getModel();
        $castInt = in_array($model->getKeyType(), ['int', 'integer'], true);
        $ids = [];

        foreach ($rawIds as $rawId) {
            $str = ScalarNormalizer::toNullableString($rawId, allowBool: false);

            if ($str === null || $str === '') {
                continue;
            }

            if ($castInt && preg_match('/^-?\d+$/', $str) === 1) {
                $ids[] = (int) $str;
            } else {
                $ids[] = $str;
            }
        }

        $ids = array_values(array_unique($ids, SORT_REGULAR));

        if ($ids === []) {
            $query->whereRaw('1 = 0');

            return;
        }

        $qualifiedKey = $model->getQualifiedKeyName();

        if (count($ids) <= 500) {
            $query->whereIn($qualifiedKey, $ids);

            return;
        }

        $query->where(static function (Builder $nested) use ($qualifiedKey, $ids): void {
            foreach (array_chunk($ids, 500) as $chunk) {
                $nested->orWhereIn($qualifiedKey, $chunk);
            }
        });
    }

    /**
     * Scan overdue pending requests whose escalation has not yet been notified, claiming each atomically.
     *
     * @param  callable(ApprovalRequestData): void  $callback
     */
    public function processUnnotifiedOverdue(
        CarbonImmutable $now,
        ?string $chainKey,
        callable $callback,
        int $chunkSize = 100,
    ): int {
        if (! $this->tableExists()) {
            return 0;
        }

        $nowSql = $now->utc()->format('Y-m-d H:i:s');
        $processed = 0;

        $query = $this->db()->table($this->requestsTable)
            ->where('status', ApprovalStatus::Pending->value)
            ->whereNotNull('stage_due_at')
            ->where('stage_due_at', '<=', $nowSql)
            ->whereNull('overdue_notified_at')
            ->orderBy('id');

        if ($chainKey !== null && $chainKey !== '') {
            $query->where('chain_key', $chainKey);
        }

        $query->chunkById($chunkSize, function ($rows) use ($nowSql, $callback, &$processed): void {
            foreach ($rows as $row) {
                $claimed = $this->db()->table($this->requestsTable)
                    ->where('id', $row->id)
                    ->where('status', ApprovalStatus::Pending->value)
                    ->whereNull('overdue_notified_at')
                    ->update([
                        'overdue_notified_at' => $nowSql,
                        'updated_at' => $nowSql,
                    ]);

                if ($claimed === 1) {
                    $row->overdue_notified_at = $nowSql;
                    $callback($this->hydrateRequest($row));
                    $processed++;
                }
            }
        });

        return $processed;
    }

    public function pruneCompletedBefore(CarbonImmutable $cutoff): int
    {
        if (! $this->tableExists()) {
            return 0;
        }

        $cutoffSql = $cutoff->utc()->format('Y-m-d H:i:s');
        $deleted = 0;

        while (true) {
            $ids = $this->db()->table($this->requestsTable)
                ->whereIn('status', [
                    ApprovalStatus::Approved->value,
                    ApprovalStatus::Rejected->value,
                    ApprovalStatus::Cancelled->value,
                ])
                ->whereNotNull('completed_at')
                ->where('completed_at', '<', $cutoffSql)
                ->orderBy('id')
                ->limit(500)
                ->pluck('id')
                ->all();

            if ($ids === []) {
                break;
            }

            $deleted += $this->db()->transaction(function () use ($ids): int {
                $this->db()->table($this->stepsTable)
                    ->whereIn('approval_request_id', $ids)
                    ->delete();

                return $this->db()->table($this->requestsTable)
                    ->whereIn('id', $ids)
                    ->delete();
            });
        }

        return $deleted;
    }

    private function normalizeScopeForDb(?string $tenantScope): string
    {
        return ($tenantScope === null || $tenantScope === '') ? self::GLOBAL_TENANT_SCOPE : $tenantScope;
    }

    private function hydrateScopeFromDb(mixed $raw): ?string
    {
        if (! is_string($raw) || $raw === '' || $raw === self::GLOBAL_TENANT_SCOPE) {
            return null;
        }

        return $raw;
    }

    private function normalizeSubjectId(Model $model): ?string
    {
        $key = $model->getKey();

        return ScalarNormalizer::toNullableString($key, allowBool: false);
    }

    private function formatTimestamp(?CarbonImmutable $ts): ?string
    {
        return $ts?->utc()->format('Y-m-d H:i:s');
    }

    private function parseTimestamp(mixed $raw): ?CarbonImmutable
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        if ($raw instanceof \DateTimeInterface) {
            return CarbonImmutable::instance($raw)->utc();
        }

        return CarbonImmutable::parse((string) $raw, 'UTC')->utc();
    }

    private function hydrateRequest(object $row): ApprovalRequestData
    {
        $meta = [];

        if (is_string($row->meta ?? null) && $row->meta !== '') {
            $decoded = json_decode($row->meta, true);
            $meta = is_array($decoded) ? $decoded : [];
        } elseif (is_array($row->meta ?? null)) {
            $meta = $row->meta;
        }

        return new ApprovalRequestData(
            id: (string) $row->id,
            chainKey: (string) $row->chain_key,
            subjectType: (string) $row->subject_type,
            subjectId: (string) $row->subject_id,
            tenantScope: $this->hydrateScopeFromDb($row->tenant_scope ?? null),
            status: ApprovalStatus::from((string) $row->status),
            submissionAttempt: (int) ($row->submission_attempt ?? 1),
            currentStageKey: isset($row->current_stage_key) && $row->current_stage_key !== '' ? (string) $row->current_stage_key : null,
            stageAttempt: (int) ($row->stage_attempt ?? 1),
            quorumCurrent: (int) ($row->quorum_current ?? 0),
            quorumRequired: (int) ($row->quorum_required ?? 1),
            makerType: isset($row->maker_type) && $row->maker_type !== '' ? (string) $row->maker_type : null,
            makerId: isset($row->maker_id) && $row->maker_id !== '' ? (string) $row->maker_id : null,
            submittedByType: isset($row->submitted_by_type) && $row->submitted_by_type !== '' ? (string) $row->submitted_by_type : null,
            submittedById: isset($row->submitted_by_id) && $row->submitted_by_id !== '' ? (string) $row->submitted_by_id : null,
            submittedByLabel: isset($row->submitted_by_label) && $row->submitted_by_label !== '' ? (string) $row->submitted_by_label : null,
            submittedAt: $this->parseTimestamp($row->submitted_at ?? null),
            submissionNote: isset($row->submission_note) ? (string) $row->submission_note : null,
            externalDriver: isset($row->external_driver) && $row->external_driver !== '' ? (string) $row->external_driver : null,
            externalReferenceId: isset($row->external_reference_id) && $row->external_reference_id !== '' ? (string) $row->external_reference_id : null,
            externalReferenceUrl: isset($row->external_reference_url) && $row->external_reference_url !== '' ? (string) $row->external_reference_url : null,
            stageStartedAt: $this->parseTimestamp($row->stage_started_at ?? null),
            stageDueAt: $this->parseTimestamp($row->stage_due_at ?? null),
            overdueNotifiedAt: $this->parseTimestamp($row->overdue_notified_at ?? null),
            completedAt: $this->parseTimestamp($row->completed_at ?? null),
            version: (int) ($row->version ?? 1),
            meta: $meta,
        );
    }

    private function hydrateStep(object $row): ApprovalStepData
    {
        $meta = [];

        if (is_string($row->meta ?? null) && $row->meta !== '') {
            $decoded = json_decode($row->meta, true);
            $meta = is_array($decoded) ? $decoded : [];
        } elseif (is_array($row->meta ?? null)) {
            $meta = $row->meta;
        }

        return new ApprovalStepData(
            id: (string) $row->id,
            approvalRequestId: (string) $row->approval_request_id,
            submissionAttempt: (int) ($row->submission_attempt ?? 1),
            stageKey: (string) $row->stage_key,
            stageLabel: (string) $row->stage_label,
            stageAttempt: (int) ($row->stage_attempt ?? 1),
            decision: ApprovalDecision::from((string) $row->decision),
            actorType: isset($row->actor_type) && $row->actor_type !== '' ? (string) $row->actor_type : null,
            actorId: isset($row->actor_id) && $row->actor_id !== '' ? (string) $row->actor_id : null,
            actorLabel: isset($row->actor_label) && $row->actor_label !== '' ? (string) $row->actor_label : null,
            delegatedFromType: isset($row->delegated_from_type) && $row->delegated_from_type !== '' ? (string) $row->delegated_from_type : null,
            delegatedFromId: isset($row->delegated_from_id) && $row->delegated_from_id !== '' ? (string) $row->delegated_from_id : null,
            delegatedFromLabel: isset($row->delegated_from_label) && $row->delegated_from_label !== '' ? (string) $row->delegated_from_label : null,
            isBreakGlass: (bool) ($row->is_break_glass ?? false),
            breakGlassReason: isset($row->break_glass_reason) ? (string) $row->break_glass_reason : null,
            comment: isset($row->comment) ? (string) $row->comment : null,
            ipAddress: isset($row->ip_address) ? (string) $row->ip_address : null,
            meta: $meta,
            decidedAt: $this->parseTimestamp($row->decided_at) ?? CarbonImmutable::now('UTC'),
        );
    }

    /**
     * @param  Builder<Model>  $query
     */
    private function castKeyToTextSql(Builder $query): string
    {
        $model = $query->getModel();
        $grammar = $query->getQuery()->getGrammar();
        $wrappedKey = $grammar->wrap($model->getQualifiedKeyName());
        $driver = $query->getConnection()->getDriverName();

        return match ($driver) {
            'mysql', 'mariadb' => "CAST({$wrappedKey} AS CHAR)",
            'sqlsrv' => "CAST({$wrappedKey} AS NVARCHAR(64))",
            default => "CAST({$wrappedKey} AS TEXT)",
        };
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
        $driverCode = (int) ($e->errorInfo[1] ?? 0);

        return in_array($sqlState, ['23000', '23505'], true)
            || in_array($driverCode, [19, 1062, 2601, 2627], true);
    }
}
