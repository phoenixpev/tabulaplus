<?php

declare(strict_types=1);

namespace Tabula\Enums;

/**
 * Percentage formatting and fallback policy when the comparison baseline is zero or missing.
 */
enum ZeroBaselineBehavior: string
{
    case Na = 'na';
    case New = 'new';
    case InfinityCap = 'infinity_cap';
}
