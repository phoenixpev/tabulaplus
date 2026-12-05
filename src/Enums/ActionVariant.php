<?php

declare(strict_types=1);

namespace Tabula\Enums;

enum ActionVariant: string
{
    case Default = 'default';
    case Primary = 'primary';
    case Secondary = 'secondary';
    case Danger = 'danger';
}
