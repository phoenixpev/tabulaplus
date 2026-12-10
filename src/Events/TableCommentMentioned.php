<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;
use Tabula\Comments\DTO\CommentData;
use Tabula\Comments\DTO\MentionCandidate;

/**
 * Dispatched when valid actors are mentioned in a new comment or newly added on comment edit.
 */
final class TableCommentMentioned
{
    use Dispatchable;

    /**
     * @param  class-string<AbstractTable>  $tableClass
     * @param  list<string>  $mentionedActorIds
     * @param  list<MentionCandidate>  $mentionedCandidates
     */
    public function __construct(
        public readonly string $tableClass,
        public readonly string $tableName,
        public readonly string $rowKey,
        public readonly string $subjectId,
        public readonly CommentData $comment,
        public readonly array $mentionedActorIds,
        public readonly array $mentionedCandidates,
        public readonly mixed $actor = null,
        public readonly ?string $tenantScope = null,
    ) {}
}
