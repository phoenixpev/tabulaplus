<?php

declare(strict_types=1);

namespace Tabula\Enums;

enum RowTriggerActionType: string
{
    case AssignColumn = 'assign_column';
    case RunAction = 'run_action';
    case EscalateApproval = 'escalate_approval';
    case Deliver = 'deliver';
}
