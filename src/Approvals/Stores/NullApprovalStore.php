<?php

declare(strict_types=1);

namespace Tabula\Approvals\Stores;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Tabula\Approvals\ApprovalChain;
use Tabula\Approvals\ApprovalRequestData;
use Tabula\Approvals\ApprovalStepData;
use Tabula\Contracts\ApprovalStore;

/**
 * Zero-overhead default store when multi-stage approval persistence is not configured.
 */
final class NullApprovalStore implements ApprovalStore
{
    public function findForModel(
        ApprovalChain $chain,
        Model $model,
        ?string $tenantScope,
        bool $lockForUpdate = false,
    ): ?ApprovalRequestData {
        return null;
    }

    public function findManyForModels(
        ApprovalChain $chain,
        iterable $models,
        ?string $tenantScope,
    ): array {
        return [];
    }

    public function createRequest(
        ApprovalChain $chain,
        Model $model,
        ApprovalRequestData $requestData,
        ?string $tenantScope,
    ): ApprovalRequestData {
        throw new LogicException(sprintf(
            'Approval chain [%s] cannot persist requests using the "null" approval store. Configure "tabula.approvals.store" as "database" or "json_column", or call ->store(...) on the ApprovalChain.',
            $chain->getKey(),
        ));
    }

    public function recordStepAndUpdateRequest(
        ApprovalChain $chain,
        Model $model,
        ApprovalRequestData $updatedRequest,
        ApprovalStepData $step,
        ?string $tenantScope,
    ): ApprovalRequestData {
        throw new LogicException(sprintf(
            'Approval chain [%s] cannot record steps using the "null" approval store. Configure "tabula.approvals.store" as "database" or "json_column", or call ->store(...) on the ApprovalChain.',
            $chain->getKey(),
        ));
    }

    public function listSteps(
        ApprovalChain $chain,
        Model $model,
        ?string $tenantScope,
    ): array {
        return [];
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
        return false;
    }

    public function pruneCompletedBefore(CarbonImmutable $cutoff): int
    {
        return 0;
    }
}
