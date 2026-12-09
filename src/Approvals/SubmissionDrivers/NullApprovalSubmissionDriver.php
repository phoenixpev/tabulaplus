<?php

declare(strict_types=1);

namespace Tabula\Approvals\SubmissionDrivers;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Tabula\Approvals\ApprovalChain;
use Tabula\Approvals\ApprovalSubmissionContext;
use Tabula\Approvals\ApprovalSubmissionResult;
use Tabula\Contracts\ApprovalSubmissionDriver;
use Tabula\Exceptions\ApprovalSubmissionException;

/**
 * Safe no-op submission driver returning skipped results without mutating records.
 */
final class NullApprovalSubmissionDriver implements ApprovalSubmissionDriver
{
    public function isTransactional(): bool
    {
        return true;
    }

    public function supportsWithdraw(): bool
    {
        return false;
    }

    public function canSubmit(Model $model, Request $request, ?ApprovalChain $chain = null): bool
    {
        return true;
    }

    public function submit(ApprovalSubmissionContext $context): ApprovalSubmissionResult
    {
        return ApprovalSubmissionResult::skipped(
            message: 'Approval submission is disabled.',
            driverName: 'null',
        );
    }

    public function withdraw(ApprovalSubmissionContext $context): ApprovalSubmissionResult
    {
        throw ApprovalSubmissionException::failed('Null submission driver does not support withdrawal.');
    }
}
