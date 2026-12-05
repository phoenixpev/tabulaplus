<?php

declare(strict_types=1);

namespace Tabula\Enums;

enum ExecutionMode: string
{
    case Sync = 'sync';
    case Queued = 'queued';
    case Auto = 'auto';
}
