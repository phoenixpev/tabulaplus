<?php

declare(strict_types=1);

namespace Tabula\Actions\Merge;

/**
 * Automatic default master-record recommendation strategies for MergeRecordsAction.
 */
enum MergeMasterStrategy: string
{
    case Oldest = 'oldest';
    case Newest = 'newest';
    case MostComplete = 'most_complete';
    case FirstSelected = 'first_selected';
}
