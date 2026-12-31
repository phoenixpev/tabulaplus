<?php

declare(strict_types=1);

namespace Tabula\Approvals\SubmissionDrivers;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Tabula\Approvals\ApprovalChain;
use Tabula\Approvals\ApprovalEngine;
use Tabula\Approvals\ApprovalStatus;
use Tabula\Approvals\ApprovalSubmissionContext;
use Tabula\Approvals\ApprovalSubmissionResult;
use Tabula\Contracts\ApprovalSubmissionDriver;
use Tabula\Support\ContainerConfig;
use Tabula\Support\ScalarNormalizer;

/**
 * Built-in submission driver starting or re-submitting a multi-stage ApprovalChain request in the active ApprovalStore.
 */
final class ChainApprovalSubmissionDriver implements ApprovalSubmissionDriver
{
    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private readonly ?ApprovalEngine $engine = null,
        private readonly array $config = [],
    ) {}

    public function isTransactional(): bool
    {
        return true;
    }

    public function supportsWithdraw(): bool
    {
        return true;
    }

    public function canSubmit(Model $model, Request $request, ?ApprovalChain $chain = null): bool
    {
        if ($chain === null) {
            return false;
        }

        $engine = $this->engine ?? ApprovalEngine::resolveInstance();
        $existing = $engine->findRequest($chain, $model, $request);

        if ($existing !== null) {
            if ($existing->status === ApprovalStatus::Pending) {
                return false;
            }

            if ($existing->status === ApprovalStatus::Approved) {
                return false;
            }

            $allowResubmit = (bool) ($this->config['allow_resubmit'] ?? ContainerConfig::bool('tabula.approvals.submission_drivers.chain.allow_resubmit', true));

            if (in_array($existing->status, [ApprovalStatus::Rejected, ApprovalStatus::Cancelled], true) && ! $allowResubmit) {
                return false;
            }
        }

        $statusVal = ScalarNormalizer::toString(data_get($model, $chain->getStatusColumn()), allowBool: false);

        if ($statusVal === $chain->getPendingStatus() || $statusVal === $chain->getApprovedStatus()) {
            return false;
        }

        $rawFromStates = $this->config['from_states'] ?? [];
        $fromStates = is_array($rawFromStates)
            ? array_values(array_filter(array_map(
                static fn (mixed $v): string => ScalarNormalizer::toString($v),
                $rawFromStates,
            ), static fn (string $v): bool => $v !== ''))
            : [];

        if ($fromStates !== [] && ! in_array($statusVal, $fromStates, true)) {
            return false;
        }

        return true;
    }

    public function submit(ApprovalSubmissionContext $context): ApprovalSubmissionResult
    {
        $mergedConfig = array_merge($this->config, $context->config);
        $mergedContext = new ApprovalSubmissionContext(
            model: $context->model,
            request: $context->request,
            actor: $context->actor,
            input: $context->input,
            chain: $context->chain,
            tenantScope: $context->tenantScope,
            idempotencyKey: $context->idempotencyKey,
            config: $mergedConfig,
        );

        return ($this->engine ?? ApprovalEngine::resolveInstance())->submit($mergedContext);
    }

    public function withdraw(ApprovalSubmissionContext $context): ApprovalSubmissionResult
    {
        $mergedConfig = array_merge($this->config, $context->config);
        $mergedContext = new ApprovalSubmissionContext(
            model: $context->model,
            request: $context->request,
            actor: $context->actor,
            input: $context->input,
            chain: $context->chain,
            tenantScope: $context->tenantScope,
            idempotencyKey: $context->idempotencyKey,
            config: $mergedConfig,
        );

        return ($this->engine ?? ApprovalEngine::resolveInstance())->withdraw($mergedContext);
    }
}
