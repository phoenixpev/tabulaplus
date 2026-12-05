<?php

declare(strict_types=1);

namespace Tabula\Enums;

enum RouteDispatch: string
{
    case Inertia = 'inertia';
    case Fetch = 'fetch';
    case Browser = 'browser';
    case Download = 'download';
}
