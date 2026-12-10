<?php

declare(strict_types=1);

namespace Tabula\Comments;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Tabula\Comments\DTO\MentionCandidate;
use Tabula\Comments\DTO\MentionContext;
use Tabula\Contracts\MentionCandidateResolver;
use Tabula\Support\ScalarNormalizer;

/**
 * Closure adapter implementing MentionCandidateResolver with normalization and server-side ID resolution.
 */
final class ClosureMentionCandidateResolver implements MentionCandidateResolver
{
    public function __construct(
        private readonly Closure $searchCallback,
        private readonly ?Closure $resolveByIdsCallback = null,
    ) {}

    public function search(string $query, MentionContext $context, int $limit = 10): array
    {
        $limit = max(1, min(20, $limit));
        $raw = ($this->searchCallback)($query, $context, $limit);

        if (! is_iterable($raw)) {
            return [];
        }

        $candidates = [];

        foreach ($raw as $item) {
            $normalized = $this->normalizeCandidate($item);

            if ($normalized !== null) {
                $candidates[] = $normalized;
            }

            if (count($candidates) >= $limit) {
                break;
            }
        }

        return $candidates;
    }

    public function resolveByIds(array $actorIds, MentionContext $context): array
    {
        $wanted = array_values(array_unique(array_filter(
            array_map(static fn (mixed $id): string => (string) $id, $actorIds),
            static fn (string $id): bool => $id !== '',
        )));

        if ($wanted === []) {
            return [];
        }

        $wantedMap = array_flip($wanted);

        if ($this->resolveByIdsCallback !== null) {
            $raw = ($this->resolveByIdsCallback)($wanted, $context);
        } else {
            $raw = ($this->searchCallback)('', $context, max(1000, count($wanted)));
        }

        if (! is_iterable($raw)) {
            return [];
        }

        $resolved = [];

        foreach ($raw as $item) {
            $candidate = $this->normalizeCandidate($item);

            if ($candidate !== null && isset($wantedMap[$candidate->id])) {
                $resolved[$candidate->id] = $candidate;
            }
        }

        return $resolved;
    }

    private function normalizeCandidate(mixed $item): ?MentionCandidate
    {
        if ($item instanceof MentionCandidate) {
            return $item;
        }

        if ($item instanceof Model) {
            $id = ScalarNormalizer::toNullableString($item->getKey(), allowBool: false);

            if ($id === null || $id === '') {
                return null;
            }

            $label = ScalarNormalizer::toNullableString($item->getAttribute('label') ?? $item->getAttribute('name') ?? $item->getAttribute('email'), allowBool: false) ?? $id;
            $handle = ScalarNormalizer::toNullableString($item->getAttribute('handle') ?? $item->getAttribute('username'), allowBool: false) ?? $id;
            $avatarUrl = ScalarNormalizer::toNullableString($item->getAttribute('avatar_url'), allowBool: false);
            $subtitle = ScalarNormalizer::toNullableString($item->getAttribute('subtitle') ?? $item->getAttribute('role'), allowBool: false);

            return new MentionCandidate($id, $label, $handle, $avatarUrl, $subtitle);
        }

        if (is_array($item)) {
            $id = ScalarNormalizer::toNullableString($item['id'] ?? null, allowBool: false);

            if ($id === null || $id === '') {
                return null;
            }

            $label = ScalarNormalizer::toNullableString($item['label'] ?? $item['name'] ?? null, allowBool: false) ?? $id;
            $handle = ScalarNormalizer::toNullableString($item['handle'] ?? $item['username'] ?? null, allowBool: false) ?? $id;
            $avatarUrl = ScalarNormalizer::toNullableString($item['avatar_url'] ?? $item['avatarUrl'] ?? null, allowBool: false);
            $subtitle = ScalarNormalizer::toNullableString($item['subtitle'] ?? null, allowBool: false);

            return new MentionCandidate($id, $label, $handle, $avatarUrl, $subtitle);
        }

        return null;
    }
}
