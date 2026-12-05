<?php

declare(strict_types=1);

namespace Tabula\Enums;

enum WrapMode: string
{
    case Truncate = 'truncate';
    case Wrap = 'wrap';
    case Nowrap = 'nowrap';
}
