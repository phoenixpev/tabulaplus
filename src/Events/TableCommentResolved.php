<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;
use Tabula\Comments\DTO\CommentData;

/**
 * Dispatched when a root comment thread is marked resolved or reopened.
 */
final class TableCommentResolved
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
        public readonly CommentData $comment,
        public readonly bool $resolved,
        public readonly mixed $actor = null,
        public readonly ?string $tenantScope = null,
    ) {}
}
