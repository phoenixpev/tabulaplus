<?php

declare(strict_types=1);

namespace Tabula\Actions\Merge;

/**
 * Per-field value resolution strategies supported by MergeRecordsAction.
 */
enum MergeFieldStrategy: string
{
    case Pick = 'pick';
    case ConcatUnique = 'concat_unique';
    case Max = 'max';
    case Min = 'min';
    case Custom = 'custom';
}
