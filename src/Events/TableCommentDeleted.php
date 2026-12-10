<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;

/**
 * Dispatched when a comment (and any cascading depth-1 replies) is soft-deleted.
 */
final class TableCommentDeleted
{
    use Dispatchable;

    /**
     * @param  class-string<AbstractTable>  $tableClass
     */
    public function __construct(
        public readonly string $tableClass,
        public readonly string $tableName,
        public readonly string $rowKey,
        public readonly string $subjectId,
        public readonly string $commentId,
        public readonly ?string $parentId,
        public readonly ?string $columnKey,
        public readonly bool $deletedByModerator,
        public readonly mixed $actor = null,
        public readonly ?string $tenantScope = null,
    ) {}
}
