<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Tabula\Comments\DTO\MentionCandidate;
use Tabula\Comments\DTO\MentionContext;

/**
 * Tenant-scoped mention candidate search and authoritative server-side actor resolution.
 */
interface MentionCandidateResolver
{
    /**
     * Search tenant-scoped actors matching $query for autocomplete suggestions.
     *
     * @return list<MentionCandidate>
     */
    public function search(string $query, MentionContext $context, int $limit = 10): array;

    /**
     * Authoritatively validate and resolve actor IDs submitted in a comment mutation.
     * Implementations MUST return ONLY active actors authorized within $context->tenantScope.
     *
     * @param  list<string>  $actorIds
     * @return array<string, MentionCandidate> Keyed by MentionCandidate::$id
     */
    public function resolveByIds(array $actorIds, MentionContext $context): array;
}
