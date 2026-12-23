<?php

declare(strict_types=1);

namespace Tabula\Enums;

enum RowTriggerEvent: string
{
    case Created = 'created';
    case Updated = 'updated';
    case FieldChanged = 'field_changed';
    case SlaElapsed = 'sla_elapsed';
}
