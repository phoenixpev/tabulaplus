<?php

declare(strict_types=1);

namespace Tabula\Enums;

enum QuotaScope: string
{
    case Actor = 'actor';
    case Tenant = 'tenant';
}
