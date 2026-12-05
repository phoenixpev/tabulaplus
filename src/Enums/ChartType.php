<?php

declare(strict_types=1);

namespace Tabula\Enums;

/**
 * Built-in SVG chart visualizations supported by Tabula's reactive chart strip.
 */
enum ChartType: string
{
    case Bar = 'bar';
    case Line = 'line';
    case Area = 'area';
    case Donut = 'donut';
}
