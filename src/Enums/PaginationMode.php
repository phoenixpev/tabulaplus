<?php

declare(strict_types=1);

namespace Tabula\Enums;

enum PaginationMode: string
{
    case Offset = 'offset';
    case Simple = 'simple';
    case Cursor = 'cursor';
    case LoadMore = 'load_more';
    case None = 'none';
}
