<?php

declare(strict_types=1);

namespace Tabula\Enums;

/**
 * Display formatting strategy for variance badges.
 */
enum ComparisonFormat: string
{
    case DeltaAndPercent = 'delta_and_percent';
    case PercentOnly = 'percent_only';
    case DeltaOnly = 'delta_only';
}
