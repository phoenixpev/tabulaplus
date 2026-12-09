<?php

declare(strict_types=1);

namespace Tabula\Enums;

enum RedactionStrategy: string
{
    case Allow = 'allow';
    case Mask = 'mask';
    case PartialMask = 'partial_mask';
    case Hash = 'hash';
    case Omit = 'omit';
    case StaticPlaceholder = 'static';
}
