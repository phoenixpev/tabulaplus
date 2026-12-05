<?php

declare(strict_types=1);

namespace Tabula\Enums;

enum TabCountMode: string
{
    case Auto = 'auto';
    case Grouped = 'grouped';
    case None = 'none';
}
