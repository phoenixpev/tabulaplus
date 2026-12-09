<?php

declare(strict_types=1);

namespace Tabula\Enums;

/**
 * Search and filter tree shaping mode for TreeGridView.
 */
enum TreeSearchBehavior: string
{
    case RetainAncestors = 'retain_ancestors';
    case FlatMatches = 'flat_matches';
}
