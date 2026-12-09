<?php

declare(strict_types=1);

namespace Tabula\Enums;

/**
 * Aggregation inclusion scope for parent-node tree rollups.
 */
enum TreeRollupScope: string
{
    case DescendantsOnly = 'descendants_only';
    case SelfAndDescendants = 'self_and_descendants';
}
