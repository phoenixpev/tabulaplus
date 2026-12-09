<?php

declare(strict_types=1);

namespace Tabula\Approvals\SubmissionDrivers;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Tabula\Approvals\ApprovalChain;
use Tabula\Approvals\ApprovalSubmissionContext;
use Tabula\Approvals\ApprovalSubmissionResult;
use Tabula\Contracts\ApprovalSubmissionDriver;
use Tabula\Exceptions\ApprovalSubmissionException;

/**
 * Closure-backed submission driver for custom inline workflow or external API handoffs.
 */
final class CallbackApprovalSubmissionDriver implements ApprovalSubmissionDriver
{
    public function __construct(
        private readonly Closure $submitCallback,
        private readonly ?Closure $withdrawCallback = null,
        private readonly ?Closure $canSubmitCallback = null,
        private readonly bool $transactional = true,
    ) {}

    public static function make(
        Closure $submit,
        ?Closure $withdraw = null,
        ?Closure $canSubmit = null,
        bool $transactional = true,
    ): self {
        return new self($submit, $withdraw, $canSubmit, $transactional);
    }

    public function isTransactional(): bool
    {
        return $this->transactional;
    }

    public function supportsWithdraw(): bool
    {
        return $this->withdrawCallback !== null;
    }

    public function canSubmit(Model $model, Request $request, ?ApprovalChain $chain = null): bool
    {
        if ($this->canSubmitCallback === null) {
            return true;
        }

        return (bool) ($this->canSubmitCallback)($model, $request, $chain);
    }

    public function submit(ApprovalSubmissionContext $context): ApprovalSubmissionResult
    {
        $raw = ($this->submitCallback)($context);

        if ($raw instanceof ApprovalSubmissionResult) {
            return $raw;
        }

        if (is_string($raw) && $raw !== '') {
            return ApprovalSubmissionResult::submitted(message: $raw, driverName: 'callback');
        }

        if (is_array($raw)) {
            return ApprovalSubmissionResult::submitted(
                message: is_string($raw['message'] ?? null) ? $raw['message'] : null,
                driverName: 'callback',
                externalId: is_string($raw['external_id'] ?? null) ? $raw['external_id'] : null,
                externalUrl: is_string($raw['external_url'] ?? null) ? $raw['external_url'] : null,
                meta: is_array($raw['meta'] ?? null) ? $raw['meta'] : [],
            );
        }

        return ApprovalSubmissionResult::submitted(driverName: 'callback');
    }

    public function withdraw(ApprovalSubmissionContext $context): ApprovalSubmissionResult
    {
        if ($this->withdrawCallback === null) {
            throw ApprovalSubmissionException::failed('Callback submission driver does not support withdrawal.');
        }

        $raw = ($this->withdrawCallback)($context);

        if ($raw instanceof ApprovalSubmissionResult) {
            return $raw;
        }

        return ApprovalSubmissionResult::withdrawn(
            message: is_string($raw) && $raw !== '' ? $raw : null,
            driverName: 'callback',
        );
    }
}
