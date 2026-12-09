<?php

declare(strict_types=1);

namespace Tabula\Enums;

/**
 * Persistence storage scheme backing a TreeGridView hierarchy.
 */
enum TreeStorage: string
{
    case AdjacencyList = 'adjacency_list';
    case MaterializedPath = 'materialized_path';
    case NestedSet = 'nested_set';
}
