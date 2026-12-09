<?php

declare(strict_types=1);

namespace Tabula\Enums;

/**
 * Resolution strategy when multiple conditional formatting rules match the same row or cell target.
 */
enum FormattingMergeStrategy: string
{
    case FirstMatch = 'first_match';
    case Merge = 'merge';
}
