<?php

declare(strict_types=1);

namespace Tabula\Approvals;

enum ApprovalDecision: string
{
    case Submit = 'submit';
    case Withdraw = 'withdraw';
    case Approve = 'approve';
    case Reject = 'reject';
    case Return = 'return';
    case Skip = 'skip';
}
