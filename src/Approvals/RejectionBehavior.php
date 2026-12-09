<?php

declare(strict_types=1);

namespace Tabula\Approvals;

enum RejectionBehavior: string
{
    case RejectRequest = 'reject_request';
    case ReturnToPreviousStage = 'return_to_previous_stage';
    case ReturnToStage = 'return_to_stage';
}
