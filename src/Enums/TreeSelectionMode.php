<?php

declare(strict_types=1);

namespace Tabula\Enums;

/**
 * Row selection propagation mode in TreeGridView.
 */
enum TreeSelectionMode: string
{
    case Independent = 'independent';
    case CascadeDescendants = 'cascade_descendants';
}
