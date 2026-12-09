<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Tabula\Approvals\ApprovalChain;
use Tabula\Approvals\ApprovalSubmissionContext;
use Tabula\Approvals\ApprovalSubmissionResult;

/**
 * Swappable submission / external workflow handoff contract for SubmitForApprovalAction and WithdrawApprovalAction.
 */
interface ApprovalSubmissionDriver
{
    /**
     * Submit (or re-submit) a model for approval.
     */
    public function submit(ApprovalSubmissionContext $context): ApprovalSubmissionResult;

    /**
     * Optional driver-level eligibility check (e.g. preventing duplicate active submissions).
     */
    public function canSubmit(Model $model, Request $request, ?ApprovalChain $chain = null): bool;

    /**
     * Whether this driver supports recalling/withdrawing a pending submission.
     */
    public function supportsWithdraw(): bool;

    /**
     * Recall/cancel a pending submission (invoked only when supportsWithdraw() === true).
     */
    public function withdraw(ApprovalSubmissionContext $context): ApprovalSubmissionResult;

    /**
     * True for local DB drivers (run inside row-locked transaction); false for external HTTP/API drivers
     * so SubmitForApprovalAction uses the two-phase claim pattern without holding DB locks across network I/O.
     */
    public function isTransactional(): bool;
}
