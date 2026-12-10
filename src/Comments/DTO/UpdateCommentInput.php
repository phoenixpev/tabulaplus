<?php

declare(strict_types=1);

namespace Tabula\Comments\DTO;

use Carbon\CarbonImmutable;

/**
 * Validated payload passed to CommentStore::update().
 */
final readonly class UpdateCommentInput
{
    /**
     * @param  list<CommentMentionData>  $mentions
     */
    public function __construct(
        public string $commentId,
        public string $tableName,
        public string $subjectType,
        public string $subjectId,
        public string $tenantScope,
        public string $body,
        public array $mentions,
        public CarbonImmutable $editedAt,
    ) {}
}
