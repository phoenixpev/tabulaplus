<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\History\DTO\ChangeHistoryEntry;

/**
 * Dispatched whenever a field-level change history entry is persisted.
 */
final readonly class TableChangeHistoryRecorded
{
    use Dispatchable;

    public function __construct(
        public string $tableName,
        public string $subjectType,
        public string $subjectId,
        public ChangeHistoryEntry $entry,
    ) {}
}
