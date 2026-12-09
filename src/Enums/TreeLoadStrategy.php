<?php

declare(strict_types=1);

namespace Tabula\Enums;

/**
 * Data loading strategy for TreeGridView hierarchies.
 */
enum TreeLoadStrategy: string
{
    case Lazy = 'lazy';
    case Eager = 'eager';
}
