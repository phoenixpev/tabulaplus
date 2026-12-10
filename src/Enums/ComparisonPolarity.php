<?php

declare(strict_types=1);

namespace Tabula\Enums;

/**
 * Directional sentiment interpretation for period-over-period variance.
 */
enum ComparisonPolarity: string
{
    case HigherIsBetter = 'higher_is_better';
    case LowerIsBetter = 'lower_is_better';
    case Neutral = 'neutral';
}
