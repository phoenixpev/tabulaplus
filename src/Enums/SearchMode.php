<?php

declare(strict_types=1);

namespace Tabula\Enums;

enum SearchMode: string
{
    case Contains = 'contains';
    case StartsWith = 'starts_with';
    case Exact = 'exact';
    case Custom = 'custom';
}
