<?php

declare(strict_types=1);

namespace Tabula\Enums;

enum SummaryScope: string
{
    case Filtered = 'filtered';
    case Page = 'page';
    case Both = 'both';
}
