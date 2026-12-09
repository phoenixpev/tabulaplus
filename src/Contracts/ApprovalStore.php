<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Tabula\Approvals\ApprovalChain;
use Tabula\Approvals\ApprovalRequestData;
use Tabula\Approvals\ApprovalStepData;

/**
 * Swappable persistence contract for multi-stage approval requests and audit steps.
 */
interface ApprovalStore
{
    public function findForModel(
        ApprovalChain $chain,
        Model $model,
        ?string $tenantScope,
        bool $lockForUpdate = false,
    ): ?ApprovalRequestData;

    /**
     * Batch-loads approval states for a page of models in 1 query (prevents N+1 in cells/actions).
     *
     * @param  iterable<int, Model>  $models
     * @return array<string, ApprovalRequestData> Keyed by (string) $model->getKey()
     */
    public function findManyForModels(
        ApprovalChain $chain,
        iterable $models,
        ?string $tenantScope,
    ): array;

    public function createRequest(
        ApprovalChain $chain,
        Model $model,
        ApprovalRequestData $requestData,
        ?string $tenantScope,
    ): ApprovalRequestData;

    public function recordStepAndUpdateRequest(
        ApprovalChain $chain,
        Model $model,
        ApprovalRequestData $updatedRequest,
        ApprovalStepData $step,
        ?string $tenantScope,
    ): ApprovalRequestData;

    /**
     * @return list<ApprovalStepData>
     */
    public function listSteps(
        ApprovalChain $chain,
        Model $model,
        ?string $tenantScope,
    ): array;

    /**
     * Applies a SQL filter restricting $query to rows pending approval in $stageKeys (and optionally overdue).
     * Returns false if the driver does not support SQL-level filtering (e.g. NullApprovalStore).
     *
     * @param  Builder<Model>  $query
     * @param  list<string>  $stageKeys
     */
    public function applyPendingFilter(
        Builder $query,
        ApprovalChain $chain,
        array $stageKeys,
        ?string $tenantScope,
        ?string $excludeMakerActorId = null,
        ?string $excludeMakerColumn = null,
        bool $onlyOverdue = false,
        ?string $excludeVotedActorId = null,
    ): bool;

    /**
     * Prunes terminal approval requests older than $cutoff.
     */
    public function pruneCompletedBefore(CarbonImmutable $cutoff): int;
}
