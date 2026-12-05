<?php

declare(strict_types=1);

namespace Tabula\Enums;

enum TransportMode: string
{
    case TanStackQuery = 'tanstack-query';
    case Inertia = 'inertia';
    case Fetch = 'fetch';
}
