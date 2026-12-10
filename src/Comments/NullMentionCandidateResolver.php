<?php

declare(strict_types=1);

namespace Tabula\Comments;

use Tabula\Comments\DTO\MentionContext;
use Tabula\Contracts\MentionCandidateResolver;

/**
 * Default disabled mention resolver returning empty candidate sets.
 */
final class NullMentionCandidateResolver implements MentionCandidateResolver
{
    public function search(string $query, MentionContext $context, int $limit = 10): array
    {
        return [];
    }

    public function resolveByIds(array $actorIds, MentionContext $context): array
    {
        return [];
    }
}
