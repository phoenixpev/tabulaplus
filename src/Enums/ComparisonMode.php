<?php

declare(strict_types=1);

namespace Tabula\Enums;

/**
 * Supported comparison period modes for the optional period-over-period overlay.
 */
enum ComparisonMode: string
{
    case Off = 'off';
    case PreviousPeriod = 'previous_period';
    case MonthOverMonth = 'mom';
    case QuarterOverQuarter = 'qoq';
    case YearOverYear = 'yoy';
    case Custom = 'custom';
}
