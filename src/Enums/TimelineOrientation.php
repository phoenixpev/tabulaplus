<?php

declare(strict_types=1);

namespace Tabula\Enums;

/**
 * Orientation modes supported by TimelineView layouts.
 */
enum TimelineOrientation: string
{
    case Horizontal = 'horizontal';
    case Vertical = 'vertical';
}
