<?php

declare(strict_types=1);

namespace Tabula\Enums;

enum ExpandMode: string
{
    case Lazy = 'lazy';
    case Eager = 'eager';
}
