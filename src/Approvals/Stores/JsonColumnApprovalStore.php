<?php

declare(strict_types=1);

namespace Tabula\Approvals\Stores;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Tabula\Approvals\ApprovalChain;
use Tabula\Approvals\ApprovalDecision;
use Tabula\Approvals\ApprovalRequestData;
use Tabula\Approvals\ApprovalStatus;
use Tabula\Approvals\ApprovalStepData;
use Tabula\Contracts\ApprovalStore;
use Tabula\Exceptions\ApprovalConflictException;
use Tabula\Support\JsonPathSql;
use Tabula\Support\ScalarNormalizer;

/**
 * Single-column JSON persistence store on the host Eloquent model with CAS versioning and JsonPathSql filtering.
 */
final class JsonColumnApprovalStore implements ApprovalStore
{
    public function __construct(
        private readonly string $column = 'approval_state',
    ) {}

    public function getColumn(): string
    {
        return $this->column;
    }

    public function findForModel(
        ApprovalChain $chain,
        Model $model,
        ?string $tenantScope,
        bool $lockForUpdate = false,
    ): ?ApprovalRequestData {
        $target = $model;

        if ($lockForUpdate) {
            $fresh = $model->newQuery()
                ->where($model->getQualifiedKeyName(), $model->getKey())
                ->lockForUpdate()
                ->first();

            if ($fresh instanceof Model) {
                $target = $fresh;
                $model->setRawAttributes($fresh->getAttributes(), true);
            }
        }

        $doc = $this->readDocument($target);

        if ($doc === null) {
            return null;
        }

        if (($doc['chain_key'] ?? null) !== $chain->getKey()) {
            return null;
        }

        if (($doc['tenant_scope'] ?? null) !== $tenantScope) {
            return null;
        }

        return $this->hydrateRequest($doc, $model, $tenantScope);
    }

    public function hasOtherTenantRequest(
        ApprovalChain $chain,
        Model $model,
        ?string $tenantScope,
    ): bool {
        $doc = $this->readDocument($model);

        if ($doc === null || ($doc['chain_key'] ?? null) !== $chain->getKey()) {
            return false;
        }

        return ($doc['tenant_scope'] ?? null) !== $tenantScope;
    }

    public function findManyForModels(
        ApprovalChain $chain,
        iterable $models,
        ?string $tenantScope,
    ): array {
        $results = [];

        foreach ($models as $model) {
            if (! $model instanceof Model) {
                continue;
            }

            $key = ScalarNormalizer::toNullableString($model->getKey(), allowBool: false);

            if ($key === null) {
                continue;
            }

            $req = $this->findForModel($chain, $model, $tenantScope, lockForUpdate: false);

            if ($req !== null) {
                $results[$key] = $req;
            }
        }

        return $results;
    }

    public function createRequest(
        ApprovalChain $chain,
        Model $model,
        ApprovalRequestData $requestData,
        ?string $tenantScope,
    ): ApprovalRequestData {
        $subjectId = ScalarNormalizer::toNullableString($model->getKey(), allowBool: false) ?? $requestData->subjectId;
        $subjectType = $model->getMorphClass();
        $id = $requestData->id !== '' ? $requestData->id : (string) Str::ulid();

        $normalized = $requestData->with([
            'id' => $id,
            'chainKey' => $chain->getKey(),
            'subjectType' => $subjectType,
            'subjectId' => $subjectId,
            'tenantScope' => $tenantScope,
            'version' => 1,
            'steps' => [],
        ]);

        $doc = $this->serializeDocument($normalized, []);
        $encoded = json_encode($doc, JSON_THROW_ON_ERROR);

        $affected = $model->newQuery()
            ->where($model->getQualifiedKeyName(), $model->getKey())
            ->whereNull($model->qualifyColumn($this->column))
            ->toBase()
            ->update([$this->column => $encoded]);

        if ($affected === 0) {
            throw ApprovalConflictException::stateConflict($model->fresh());
        }

        $this->syncModelAttribute($model, $doc, $encoded);

        return $normalized;
    }

    public function recordStepAndUpdateRequest(
        ApprovalChain $chain,
        Model $model,
        ApprovalRequestData $updatedRequest,
        ApprovalStepData $step,
        ?string $tenantScope,
    ): ApprovalRequestData {
        $fresh = $model->newQuery()
            ->where($model->getQualifiedKeyName(), $model->getKey())
            ->lockForUpdate()
            ->first();

        if (! $fresh instanceof Model) {
            throw ApprovalConflictException::stateConflict(null);
        }

        $currentDoc = $this->readDocument($fresh);

        if ($currentDoc === null || ($currentDoc['chain_key'] ?? null) !== $chain->getKey() || ($currentDoc['tenant_scope'] ?? null) !== $tenantScope) {
            throw ApprovalConflictException::stateConflict($fresh);
        }

        $currentVersion = (int) ($currentDoc['v'] ?? 1);
        $expectedPrevVersion = max(1, $updatedRequest->version - 1);

        if ($currentVersion !== $expectedPrevVersion) {
            throw ApprovalConflictException::stateConflict($fresh);
        }

        $existingSteps = $this->hydrateSteps($currentDoc['steps'] ?? [], $updatedRequest->id);

        if ($step->decision === ApprovalDecision::Approve) {
            foreach ($existingSteps as $existing) {
                if (
                    $existing->submissionAttempt === $step->submissionAttempt
                    && $existing->stageKey === $step->stageKey
                    && $existing->stageAttempt === $step->stageAttempt
                    && $existing->decision === ApprovalDecision::Approve
                    && $existing->actorType === $step->actorType
                    && $existing->actorId === $step->actorId
                ) {
                    throw ApprovalConflictException::stateConflict(
                        $fresh,
                        trans('tabula::tabula.approvals.already_decided'),
                    );
                }
            }
        }

        $stepWithId = new ApprovalStepData(
            id: $step->id !== '' ? $step->id : (string) Str::ulid(),
            approvalRequestId: $updatedRequest->id,
            submissionAttempt: $step->submissionAttempt,
            stageKey: $step->stageKey,
            stageLabel: $step->stageLabel,
            stageAttempt: $step->stageAttempt,
            decision: $step->decision,
            actorType: $step->actorType,
            actorId: $step->actorId,
            actorLabel: $step->actorLabel,
            delegatedFromType: $step->delegatedFromType,
            delegatedFromId: $step->delegatedFromId,
            delegatedFromLabel: $step->delegatedFromLabel,
            isBreakGlass: $step->isBreakGlass,
            breakGlassReason: $step->breakGlassReason,
            comment: $step->comment,
            ipAddress: $step->ipAddress,
            meta: $step->meta,
            decidedAt: $step->decidedAt,
        );

        $allSteps = [...$existingSteps, $stepWithId];
        $doc = $this->serializeDocument($updatedRequest, $allSteps);
        $encoded = json_encode($doc, JSON_THROW_ON_ERROR);

        $query = $model->newQuery();
        $versionExpr = JsonPathSql::expression($query, "{$this->column}->v", 'numeric');

        $affected = $query
            ->where($model->getQualifiedKeyName(), $model->getKey())
            ->where($versionExpr, '=', $expectedPrevVersion)
            ->toBase()
            ->update([$this->column => $encoded]);

        if ($affected === 0) {
            throw ApprovalConflictException::stateConflict($model->fresh());
        }

        $this->syncModelAttribute($model, $doc, $encoded);

        return $updatedRequest->with(['steps' => $allSteps]);
    }

    public function listSteps(
        ApprovalChain $chain,
        Model $model,
        ?string $tenantScope,
    ): array {
        $req = $this->findForModel($chain, $model, $tenantScope, lockForUpdate: false);

        return $req?->steps ?? [];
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

        $col = $this->column;
        $query->whereNotNull($query->getModel()->qualifyColumn($col))
            ->where(JsonPathSql::expression($query, "{$col}->chain_key"), '=', $chain->getKey())
            ->where(JsonPathSql::expression($query, "{$col}->status"), '=', ApprovalStatus::Pending->value)
            ->whereIn(JsonPathSql::expression($query, "{$col}->current_stage_key"), $stageKeys);

        $this->applyTenantJsonFilter($query, $tenantScope);

        if ($onlyOverdue) {
            $nowZulu = CarbonImmutable::now('UTC')->toIso8601ZuluString();
            $dueExpr = JsonPathSql::expression($query, "{$col}->stage_due_at");
            $query->whereNotNull($dueExpr)
                ->where($dueExpr, '<=', $nowZulu);
        }

        if ($excludeMakerActorId !== null && $excludeMakerActorId !== '') {
            $makerExpr = JsonPathSql::expression($query, "{$col}->maker_id");
            $query->where(static function (Builder $nested) use ($makerExpr, $excludeMakerActorId): void {
                $nested->whereNull($makerExpr)
                    ->orWhere($makerExpr, '!=', $excludeMakerActorId);
            });

            $subExpr = JsonPathSql::expression($query, "{$col}->submitted_by_id");
            $query->where(static function (Builder $nested) use ($subExpr, $excludeMakerActorId): void {
                $nested->whereNull($subExpr)
                    ->orWhere($subExpr, '!=', $excludeMakerActorId);
            });

            if ($excludeMakerColumn !== null && $excludeMakerColumn !== '') {
                $qualifiedMakerCol = $query->getModel()->qualifyColumn($excludeMakerColumn);
                $query->where(static function (Builder $outer) use ($qualifiedMakerCol, $excludeMakerActorId): void {
                    $outer->whereNull($qualifiedMakerCol)
                        ->orWhere($qualifiedMakerCol, '!=', $excludeMakerActorId);
                });
            }
        }

        if ($excludeVotedActorId !== null && $excludeVotedActorId !== '') {
            $votersExpr = JsonPathSql::expression($query, "{$col}->current_stage_voters");
            $voterPattern = '%|'.hash('sha256', $excludeVotedActorId).'|%';

            $query->where(static function (Builder $voteQ) use ($votersExpr, $voterPattern): void {
                $voteQ->whereNull($votersExpr)
                    ->orWhere($votersExpr, 'not like', $voterPattern);
            });
        }

        return true;
    }

    /**
     * Applies non-actor status filters (pending_any, overdue, approved, rejected, cancelled, stage:<key>).
     *
     * @param  Builder<Model>  $query
     */
    public function applyStatusFilter(
        Builder $query,
        ApprovalChain $chain,
        string $statusFilter,
        ?string $tenantScope,
    ): bool {
        $col = $this->column;
        $query->whereNotNull($query->getModel()->qualifyColumn($col))
            ->where(JsonPathSql::expression($query, "{$col}->chain_key"), '=', $chain->getKey());

        $this->applyTenantJsonFilter($query, $tenantScope);

        if ($statusFilter === 'pending_any') {
            $query->where(JsonPathSql::expression($query, "{$col}->status"), '=', ApprovalStatus::Pending->value);
        } elseif ($statusFilter === 'overdue') {
            $nowZulu = CarbonImmutable::now('UTC')->toIso8601ZuluString();
            $dueExpr = JsonPathSql::expression($query, "{$col}->stage_due_at");
            $query->where(JsonPathSql::expression($query, "{$col}->status"), '=', ApprovalStatus::Pending->value)
                ->whereNotNull($dueExpr)
                ->where($dueExpr, '<=', $nowZulu);
        } elseif (str_starts_with($statusFilter, 'stage:')) {
            $stageKey = substr($statusFilter, 6);
            $query->where(JsonPathSql::expression($query, "{$col}->status"), '=', ApprovalStatus::Pending->value)
                ->where(JsonPathSql::expression($query, "{$col}->current_stage_key"), '=', $stageKey);
        } else {
            $query->where(JsonPathSql::expression($query, "{$col}->status"), '=', $statusFilter);
        }

        return true;
    }

    /**
     * Atomically stamps overdue_notified_at on a JSON-column request if not already notified.
     */
    public function claimOverdueNotification(
        ApprovalChain $chain,
        Model $model,
        ?string $tenantScope,
        CarbonImmutable $now,
    ): ?ApprovalRequestData {
        $req = $this->findForModel($chain, $model, $tenantScope, lockForUpdate: false);

        if ($req === null || ! $req->isPending() || ! $req->isOverdue($now) || $req->overdueNotifiedAt !== null) {
            return null;
        }

        $doc = $this->readDocument($model);

        if ($doc === null) {
            return null;
        }

        $steps = $req->steps ?? [];
        $updated = $req->with([
            'overdueNotifiedAt' => $now->utc(),
            'version' => $req->version + 1,
        ]);

        $newDoc = $this->serializeDocument($updated, $steps);
        $encoded = json_encode($newDoc, JSON_THROW_ON_ERROR);
        $query = $model->newQuery();
        $versionExpr = JsonPathSql::expression($query, "{$this->column}->v", 'numeric');
        $notifiedExpr = JsonPathSql::expression($query, "{$this->column}->overdue_notified_at");

        $affected = $query
            ->where($model->getQualifiedKeyName(), $model->getKey())
            ->where($versionExpr, '=', $req->version)
            ->whereNull($notifiedExpr)
            ->toBase()
            ->update([$this->column => $encoded]);

        if ($affected !== 1) {
            return null;
        }

        $this->syncModelAttribute($model, $newDoc, $encoded);

        return $updated;
    }

    public function pruneCompletedBefore(CarbonImmutable $cutoff): int
    {
        return 0;
    }

    /**
     * @param  Builder<Model>  $query
     */
    private function applyTenantJsonFilter(Builder $query, ?string $tenantScope): void
    {
        $tenantExpr = JsonPathSql::expression($query, "{$this->column}->tenant_scope");

        if ($tenantScope === null) {
            $query->whereNull($tenantExpr);
        } else {
            $query->where($tenantExpr, '=', $tenantScope);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readDocument(Model $model): ?array
    {
        $raw = $model->getAttribute($this->column);

        if ($raw === null || $raw === '') {
            return null;
        }

        if (is_string($raw)) {
            $decoded = json_decode($raw, true);

            return is_array($decoded) ? $decoded : null;
        }

        return is_array($raw) ? $raw : null;
    }

    /**
     * @param  array<string, mixed>  $doc
     */
    private function syncModelAttribute(Model $model, array $doc, string $encoded): void
    {
        $usesArrayCast = method_exists($model, 'hasCast')
            && $model->hasCast($this->column, ['array', 'json', 'object', 'collection', 'AsArrayObject', 'AsCollection']);

        $model->setAttribute($this->column, $usesArrayCast ? $doc : $encoded);
        $model->syncOriginalAttribute($this->column);
    }

    /**
     * @param  list<ApprovalStepData>  $steps
     * @return array<string, mixed>
     */
    private function serializeDocument(ApprovalRequestData $req, array $steps): array
    {
        $serializedSteps = [];

        foreach ($steps as $step) {
            $serializedSteps[] = [
                'id' => $step->id,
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
                'meta' => $step->meta,
                'decided_at' => $step->decidedAt->utc()->toIso8601ZuluString(),
            ];
        }

        $currentStageVoters = null;

        if ($req->status === ApprovalStatus::Pending && $req->currentStageKey !== null) {
            $voterTokens = [];

            foreach ($steps as $step) {
                if (
                    $step->submissionAttempt === $req->submissionAttempt
                    && $step->stageKey === $req->currentStageKey
                    && $step->stageAttempt === $req->stageAttempt
                    && $step->decision === ApprovalDecision::Approve
                    && $step->actorId !== null
                    && $step->actorId !== ''
                ) {
                    $voterTokens[] = hash('sha256', $step->actorId);
                }
            }

            if ($voterTokens !== []) {
                $currentStageVoters = '|'.implode('|', array_values(array_unique($voterTokens))).'|';
            }
        }

        return array_filter([
            'v' => $req->version,
            'id' => $req->id,
            'chain_key' => $req->chainKey,
            'tenant_scope' => $req->tenantScope,
            'status' => $req->status->value,
            'submission_attempt' => $req->submissionAttempt,
            'current_stage_key' => $req->currentStageKey,
            'stage_attempt' => $req->stageAttempt,
            'quorum_current' => $req->quorumCurrent,
            'quorum_required' => $req->quorumRequired,
            'current_stage_voters' => $currentStageVoters,
            'maker_type' => $req->makerType,
            'maker_id' => $req->makerId,
            'submitted_by_type' => $req->submittedByType,
            'submitted_by_id' => $req->submittedById,
            'submitted_by_label' => $req->submittedByLabel,
            'submitted_at' => $req->submittedAt?->utc()->toIso8601ZuluString(),
            'submission_note' => $req->submissionNote,
            'external_driver' => $req->externalDriver,
            'external_reference_id' => $req->externalReferenceId,
            'external_reference_url' => $req->externalReferenceUrl,
            'stage_started_at' => $req->stageStartedAt?->utc()->toIso8601ZuluString(),
            'stage_due_at' => $req->stageDueAt?->utc()->toIso8601ZuluString(),
            'overdue_notified_at' => $req->overdueNotifiedAt?->utc()->toIso8601ZuluString(),
            'completed_at' => $req->completedAt?->utc()->toIso8601ZuluString(),
            'meta' => $req->meta,
            'steps' => $serializedSteps,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @param  array<string, mixed>  $doc
     */
    private function hydrateRequest(array $doc, Model $model, ?string $tenantScope): ApprovalRequestData
    {
        $id = is_string($doc['id'] ?? null) && $doc['id'] !== ''
            ? $doc['id']
            : (string) $model->getKey();
        $steps = $this->hydrateSteps($doc['steps'] ?? [], $id);

        return new ApprovalRequestData(
            id: $id,
            chainKey: (string) ($doc['chain_key'] ?? ''),
            subjectType: $model->getMorphClass(),
            subjectId: (string) $model->getKey(),
            tenantScope: $tenantScope,
            status: ApprovalStatus::from((string) ($doc['status'] ?? 'pending')),
            submissionAttempt: (int) ($doc['submission_attempt'] ?? 1),
            currentStageKey: is_string($doc['current_stage_key'] ?? null) && $doc['current_stage_key'] !== '' ? $doc['current_stage_key'] : null,
            stageAttempt: (int) ($doc['stage_attempt'] ?? 1),
            quorumCurrent: (int) ($doc['quorum_current'] ?? 0),
            quorumRequired: (int) ($doc['quorum_required'] ?? 1),
            makerType: is_string($doc['maker_type'] ?? null) && $doc['maker_type'] !== '' ? $doc['maker_type'] : null,
            makerId: is_string($doc['maker_id'] ?? null) && $doc['maker_id'] !== '' ? $doc['maker_id'] : null,
            submittedByType: is_string($doc['submitted_by_type'] ?? null) && $doc['submitted_by_type'] !== '' ? $doc['submitted_by_type'] : null,
            submittedById: is_string($doc['submitted_by_id'] ?? null) && $doc['submitted_by_id'] !== '' ? $doc['submitted_by_id'] : null,
            submittedByLabel: is_string($doc['submitted_by_label'] ?? null) && $doc['submitted_by_label'] !== '' ? $doc['submitted_by_label'] : null,
            submittedAt: $this->parseTimestamp($doc['submitted_at'] ?? null),
            submissionNote: is_string($doc['submission_note'] ?? null) ? $doc['submission_note'] : null,
            externalDriver: is_string($doc['external_driver'] ?? null) && $doc['external_driver'] !== '' ? $doc['external_driver'] : null,
            externalReferenceId: is_string($doc['external_reference_id'] ?? null) && $doc['external_reference_id'] !== '' ? $doc['external_reference_id'] : null,
            externalReferenceUrl: is_string($doc['external_reference_url'] ?? null) && $doc['external_reference_url'] !== '' ? $doc['external_reference_url'] : null,
            stageStartedAt: $this->parseTimestamp($doc['stage_started_at'] ?? null),
            stageDueAt: $this->parseTimestamp($doc['stage_due_at'] ?? null),
            overdueNotifiedAt: $this->parseTimestamp($doc['overdue_notified_at'] ?? null),
            completedAt: $this->parseTimestamp($doc['completed_at'] ?? null),
            version: (int) ($doc['v'] ?? 1),
            meta: is_array($doc['meta'] ?? null) ? $doc['meta'] : [],
            steps: $steps,
        );
    }

    /**
     * @return list<ApprovalStepData>
     */
    private function hydrateSteps(mixed $rawSteps, string $requestId): array
    {
        if (! is_array($rawSteps)) {
            return [];
        }

        $steps = [];

        foreach ($rawSteps as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $steps[] = new ApprovalStepData(
                id: is_string($entry['id'] ?? null) && $entry['id'] !== '' ? $entry['id'] : (string) Str::ulid(),
                approvalRequestId: $requestId,
                submissionAttempt: (int) ($entry['submission_attempt'] ?? 1),
                stageKey: (string) ($entry['stage_key'] ?? ''),
                stageLabel: (string) ($entry['stage_label'] ?? ($entry['stage_key'] ?? '')),
                stageAttempt: (int) ($entry['stage_attempt'] ?? 1),
                decision: ApprovalDecision::from((string) ($entry['decision'] ?? 'approve')),
                actorType: is_string($entry['actor_type'] ?? null) && $entry['actor_type'] !== '' ? $entry['actor_type'] : null,
                actorId: is_string($entry['actor_id'] ?? null) && $entry['actor_id'] !== '' ? $entry['actor_id'] : null,
                actorLabel: is_string($entry['actor_label'] ?? null) && $entry['actor_label'] !== '' ? $entry['actor_label'] : null,
                delegatedFromType: is_string($entry['delegated_from_type'] ?? null) && $entry['delegated_from_type'] !== '' ? $entry['delegated_from_type'] : null,
                delegatedFromId: is_string($entry['delegated_from_id'] ?? null) && $entry['delegated_from_id'] !== '' ? $entry['delegated_from_id'] : null,
                delegatedFromLabel: is_string($entry['delegated_from_label'] ?? null) && $entry['delegated_from_label'] !== '' ? $entry['delegated_from_label'] : null,
                isBreakGlass: (bool) ($entry['is_break_glass'] ?? false),
                breakGlassReason: is_string($entry['break_glass_reason'] ?? null) ? $entry['break_glass_reason'] : null,
                comment: is_string($entry['comment'] ?? null) ? $entry['comment'] : null,
                ipAddress: is_string($entry['ip_address'] ?? null) ? $entry['ip_address'] : null,
                meta: is_array($entry['meta'] ?? null) ? $entry['meta'] : [],
                decidedAt: $this->parseTimestamp($entry['decided_at'] ?? null) ?? CarbonImmutable::now('UTC'),
            );
        }

        return $steps;
    }

    private function parseTimestamp(mixed $raw): ?CarbonImmutable
    {
        if (! is_string($raw) || $raw === '') {
            return null;
        }

        return CarbonImmutable::parse($raw, 'UTC')->utc();
    }
}
