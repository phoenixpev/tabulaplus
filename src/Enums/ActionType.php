<?php

declare(strict_types=1);

namespace Tabula\Enums;

enum ActionType: string
{
    case Function = 'function';
    case Route = 'route';
    case Frontend = 'frontend';
    case Modal = 'modal';
    case Download = 'download';
}
