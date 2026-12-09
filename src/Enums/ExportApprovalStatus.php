<?php

declare(strict_types=1);

namespace Tabula\Enums;

enum ExportApprovalStatus: string
{
    case NotRequired = 'not_required';
    case Pending = 'pending_approval';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Expired = 'expired';
}
