<?php

declare(strict_types=1);

namespace Tabula\Enums;

/**
 * Macro-free XLSX serialization layout strategy for multi-select and one-to-many columns.
 */
enum XlsxMultiSelectMode: string
{
    case Delimited = 'delimited';
    case Slots = 'slots';
    case ChildSheet = 'child_sheet';
    case Matrix = 'matrix';
}
