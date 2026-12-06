<?php

declare(strict_types=1);

namespace Tabula\Enums;

enum FullTextDisplay: string
{
    case Hover = 'hover';
    case Popover = 'popover';
    case Modal = 'modal';
}
