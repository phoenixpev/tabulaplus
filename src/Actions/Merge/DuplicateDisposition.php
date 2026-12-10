<?php

declare(strict_types=1);

namespace Tabula\Actions\Merge;

/**
 * Duplicate record disposition modes applied after merging into the surviving master record.
 */
enum DuplicateDisposition: string
{
    case SoftDelete = 'soft_delete';
    case Archive = 'archive';
    case Delete = 'delete';
    case Custom = 'custom';
}
