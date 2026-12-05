<?php

declare(strict_types=1);

namespace Tabula\Enums;

enum CountStrategy: string
{
    case Exact = 'exact';
    case Estimated = 'estimated';
    case Capped = 'capped';
    case Cached = 'cached';
}
