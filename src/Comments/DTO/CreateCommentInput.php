<?php

declare(strict_types=1);

namespace Tabula\Comments\DTO;

use Carbon\CarbonImmutable;
use Tabula\Comments\CommentStoreSupport;

/**
 * Validated payload passed to CommentStore::create().
 */
final readonly class CreateCommentInput
{
    public string $tenantScope;

    public ?string $authorAvatarUrl;

    /**
     * @param  list<CommentMentionData>  $mentions
     */
    public function __construct(
        public string $id,
        public string $tableName,
        public string $subjectType,
        public string $subjectId,
        ?string $tenantScope,
        public ?string $columnKey,
        public ?string $parentId,
        public ?string $authorType,
        public string $authorId,
        public string $authorLabel,
        public ?string $authorHandle,
        ?string $authorAvatarUrl,
        public string $body,
        public array $mentions,
        public CarbonImmutable $now,
    ) {
        $this->tenantScope = CommentStoreSupport::normalizeTenantScope($tenantScope);
        $this->authorAvatarUrl = MentionCandidate::sanitizeAvatarUrl($authorAvatarUrl);
    }
}
