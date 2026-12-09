<?php

declare(strict_types=1);

namespace Tabula\Approvals\SubmissionDrivers;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Tabula\Approvals\ApprovalChain;
use Tabula\Approvals\ApprovalEngine;
use Tabula\Approvals\ApprovalSubmissionContext;
use Tabula\Approvals\ApprovalSubmissionResult;
use Tabula\Contracts\ApprovalSubmissionDriver;
use Tabula\Exceptions\ApprovalSubmissionException;
use Tabula\Support\ContainerConfig;
use Tabula\Support\ScalarNormalizer;

/**
 * Lightweight zero-migration submission driver transitioning a model's status column and stamping submitter metadata.
 */
final class StatusTransitionSubmissionDriver implements ApprovalSubmissionDriver
{
    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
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
        $statusColumn = $this->resolveStatusColumn($this->config, $chain);
        $toStatus = $this->resolveToStatus($this->config, $chain);
        $fromStates = $this->resolveFromStates($this->config);
        $current = ScalarNormalizer::toString(data_get($model, $statusColumn), allowBool: false);

        if ($current === $toStatus) {
            return false;
        }

        $allowResubmit = (bool) ($this->config['allow_resubmit'] ?? true);

        if (! $allowResubmit && in_array($current, ['rejected', 'cancelled'], true)) {
            return false;
        }

        if ($fromStates !== []) {
            return in_array($current, $fromStates, true);
        }

        return true;
    }

    public function submit(ApprovalSubmissionContext $context): ApprovalSubmissionResult
    {
        $cfg = array_merge($this->config, $context->config);
        $model = $context->model;
        $chain = $context->chain;

        $statusColumn = $this->resolveStatusColumn($cfg, $chain);
        $toStatus = $this->resolveToStatus($cfg, $chain);
        $fromStates = $this->resolveFromStates($cfg);

        $locked = $model->newQuery()
            ->where($model->getQualifiedKeyName(), $model->getKey())
            ->lockForUpdate()
            ->first() ?? $model;

        $current = ScalarNormalizer::toString(data_get($locked, $statusColumn), allowBool: false);

        if ($current === $toStatus) {
            throw ApprovalSubmissionException::alreadySubmitted();
        }

        if ($fromStates !== [] && ! in_array($current, $fromStates, true)) {
            throw ApprovalSubmissionException::ineligible();
        }

        $isResubmit = in_array($current, ['rejected', 'cancelled'], true);
        $allowResubmit = (bool) ($cfg['allow_resubmit'] ?? true);

        if ($isResubmit && ! $allowResubmit) {
            throw ApprovalSubmissionException::ineligible('Re-submission is not allowed.');
        }

        $now = CarbonImmutable::now('UTC');
        $actor = $context->actor ?? $context->request->user();
        $actorId = $actor !== null && method_exists($actor, 'getAuthIdentifier')
            ? ScalarNormalizer::toNullableString($actor->getAuthIdentifier(), allowBool: false)
            : null;
        $note = isset($context->input['note']) && is_string($context->input['note']) && trim($context->input['note']) !== ''
            ? trim($context->input['note'])
            : null;

        $cfg['submitted_by_column'] ??= ContainerConfig::nullableString('tabula.approvals.submission_drivers.status.submitted_by_column');
        $cfg['submitted_at_column'] ??= ContainerConfig::nullableString('tabula.approvals.submission_drivers.status.submitted_at_column');
        $cfg['note_column'] ??= ContainerConfig::nullableString('tabula.approvals.submission_drivers.status.note_column');

        $updates = ApprovalEngine::collectSubmissionColumnUpdates(
            model: $locked,
            config: $cfg,
            actorId: $actorId,
            now: $now,
            note: $note,
            externalDriver: null,
            externalId: null,
            externalUrl: null,
            statusColumn: $statusColumn,
            targetStatus: $toStatus,
        );

        $locked->forceFill($updates);
        $locked->save();
        $model->setRawAttributes($locked->getAttributes(), true);

        ApprovalEngine::dispatchSubmissionEvent(
            model: $locked,
            driver: 'status',
            submissionAttempt: $isResubmit ? 2 : 1,
            actor: $actor,
            note: $note,
            tenantScope: $context->tenantScope,
        );

        return $isResubmit
            ? ApprovalSubmissionResult::resubmitted(message: 'Re-submitted for approval.', driverName: 'status')
            : ApprovalSubmissionResult::submitted(message: 'Submitted for approval.', driverName: 'status');
    }

    public function withdraw(ApprovalSubmissionContext $context): ApprovalSubmissionResult
    {
        $cfg = array_merge($this->config, $context->config);
        $model = $context->model;
        $chain = $context->chain;

        $statusColumn = $this->resolveStatusColumn($cfg, $chain);
        $toStatus = $this->resolveToStatus($cfg, $chain);
        $withdrawTo = is_string($cfg['withdraw_to_status'] ?? null) && $cfg['withdraw_to_status'] !== ''
            ? $cfg['withdraw_to_status']
            : ContainerConfig::string('tabula.approvals.submission_drivers.status.withdraw_to_status', 'draft');

        $locked = $model->newQuery()
            ->where($model->getQualifiedKeyName(), $model->getKey())
            ->lockForUpdate()
            ->first() ?? $model;

        $current = ScalarNormalizer::toString(data_get($locked, $statusColumn), allowBool: false);

        if ($current !== $toStatus) {
            throw ApprovalSubmissionException::ineligible(trans('tabula::tabula.approvals.cannot_withdraw'));
        }

        $locked->forceFill([$statusColumn => $withdrawTo]);
        $locked->save();
        $model->setRawAttributes($locked->getAttributes(), true);

        $reason = isset($context->input['reason']) && is_string($context->input['reason']) && trim($context->input['reason']) !== ''
            ? trim($context->input['reason'])
            : null;

        ApprovalEngine::dispatchWithdrawnEvent(
            model: $locked,
            driver: 'status',
            submissionAttempt: 1,
            actor: $context->actor ?? $context->request->user(),
            reason: $reason,
            tenantScope: $context->tenantScope,
        );

        return ApprovalSubmissionResult::withdrawn(message: 'Submission withdrawn.', driverName: 'status');
    }

    /**
     * @param  array<string, mixed>  $cfg
     */
    private function resolveStatusColumn(array $cfg, ?ApprovalChain $chain): string
    {
        if (is_string($cfg['status_column'] ?? null) && $cfg['status_column'] !== '') {
            return $cfg['status_column'];
        }

        return $chain?->getStatusColumn() ?? 'status';
    }

    /**
     * @param  array<string, mixed>  $cfg
     */
    private function resolveToStatus(array $cfg, ?ApprovalChain $chain): string
    {
        if (is_string($cfg['to_status'] ?? null) && $cfg['to_status'] !== '') {
            return $cfg['to_status'];
        }

        if ($chain !== null) {
            return $chain->getPendingStatus();
        }

        return ContainerConfig::string('tabula.approvals.submission_drivers.status.to_status', 'pending');
    }

    /**
     * @param  array<string, mixed>  $cfg
     * @return list<string>
     */
    private function resolveFromStates(array $cfg): array
    {
        $raw = $cfg['from_states'] ?? ContainerConfig::array('tabula.approvals.submission_drivers.status.from_states', ['draft', 'rejected']);

        if (! is_array($raw)) {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn (mixed $v): string => ScalarNormalizer::toString($v),
            $raw,
        ), static fn (string $v): bool => $v !== ''));
    }
}
