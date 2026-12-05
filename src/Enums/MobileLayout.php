<?php

declare(strict_types=1);

namespace Tabula\Enums;

/**
 * Controls how tables adapt to narrow mobile viewports.
 */
enum MobileLayout: string
{
    case Scroll = 'scroll';
    case Cards = 'cards';
    case Auto = 'auto';
}
