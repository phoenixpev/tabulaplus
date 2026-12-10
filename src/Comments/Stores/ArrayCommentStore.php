<?php

declare(strict_types=1);

namespace Tabula\Comments\Stores;

use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use PHPUnit\Framework\Assert;
use Tabula\Comments\CommentStoreSupport;
use Tabula\Comments\DTO\CommentData;
use Tabula\Comments\DTO\CommentThreadPage;
use Tabula\Comments\DTO\CreateCommentInput;
use Tabula\Comments\DTO\RowCommentsSummary;
use Tabula\Comments\DTO\UpdateCommentInput;
use Tabula\Contracts\CommentStore;

/**
 * In-memory CommentStore supporting full threading, mentions, unread tracking, filtering, and PHPUnit assertions.
 */
final class ArrayCommentStore implements CommentStore
{
    /** @var array<string, array{data: CommentData, deleted_at: ?CarbonImmutable}> */
    private array $comments = [];

    /**
     * Read watermarks indexed by "{tenantScope}|{tableName}|{subjectType}|{subjectId}|{actorId}".
     *
     * @var array<string, CarbonImmutable>
     */
    private array $reads = [];

    public function isEnabled(): bool
    {
        return true;
    }

    public function reset(): void
    {
        $this->comments = [];
        $this->reads = [];
    }

    public function summarizeForRows(
        string $tableName,
        string $subjectType,
        array $subjectIds,
        ?string $tenantScope,
        ?string $viewerActorId,
        ?array $allowedCellColumns,
        bool $trackUnread,
    ): array {
        $ids = array_values(array_unique(array_map('strval', $subjectIds)));

        if ($ids === []) {
            return [];
        }

        $idMap = array_flip($ids);
        $dbScope = CommentStoreSupport::normalizeTenantScope($tenantScope);
        $allowedMap = CommentStoreSupport::normalizeAllowedCellMap($allowedCellColumns);
        $checkUnread = $trackUnread && $viewerActorId !== null && $viewerActorId !== '';

        /** @var array<string, array{subject_id: string, column_key: ?string, total: int, unresolved: int, resolved: int, unread: bool}> $buckets */
        $buckets = [];

        foreach ($this->comments as $entry) {
            if ($entry['deleted_at'] !== null) {
                continue;
            }

            $c = $entry['data'];

            if (
                $c->tenantScope !== $dbScope
                || $c->tableName !== $tableName
                || $c->subjectType !== $subjectType
                || ! isset($idMap[$c->subjectId])
                || ! CommentStoreSupport::isColumnVisible($c->columnKey, $allowedMap)
            ) {
                continue;
            }

            $colBucketKey = $c->columnKey ?? '';
            $bucketId = $c->subjectId."\0".$colBucketKey;

            $buckets[$bucketId] ??= [
                'subject_id' => $c->subjectId,
                'column_key' => $c->columnKey,
                'total' => 0,
                'unresolved' => 0,
                'resolved' => 0,
                'unread' => false,
            ];

            $buckets[$bucketId]['total']++;

            if ($c->parentId === null) {
                if ($c->isResolved) {
                    $buckets[$bucketId]['resolved']++;
                } else {
                    $buckets[$bucketId]['unresolved']++;
                }
            }

            if ($checkUnread && ! $buckets[$bucketId]['unread'] && $this->isCommentUnread($c, $dbScope, (string) $viewerActorId)) {
                $buckets[$bucketId]['unread'] = true;
            }
        }

        return RowCommentsSummary::buildFromBuckets($buckets);
    }

    public function listThreadsForRow(
        string $tableName,
        string $subjectType,
        string $subjectId,
        ?string $tenantScope,
        ?string $viewerActorId,
        ?array $allowedCellColumns,
        ?string $columnKey = null,
        string $status = 'all',
        ?string $cursor = null,
        int $limit = 25,
        bool $trackUnread = true,
    ): CommentThreadPage {
        $limit = max(1, min(50, $limit));
        $dbScope = CommentStoreSupport::normalizeTenantScope($tenantScope);
        $allowedMap = CommentStoreSupport::normalizeAllowedCellMap($allowedCellColumns);
        $decodedCursor = CommentStoreSupport::decodeCursor($cursor);

        $roots = [];
        $repliesByParent = [];

        foreach ($this->comments as $entry) {
            if ($entry['deleted_at'] !== null) {
                continue;
            }

            $c = $entry['data'];

            if (
                $c->tenantScope !== $dbScope
                || $c->tableName !== $tableName
                || $c->subjectType !== $subjectType
                || $c->subjectId !== $subjectId
            ) {
                continue;
            }

            if ($c->parentId !== null) {
                $repliesByParent[$c->parentId][] = $c;

                continue;
            }

            if (! CommentStoreSupport::isColumnVisible($c->columnKey, $allowedMap)) {
                continue;
            }

            if ($columnKey === '__row__' && $c->columnKey !== null) {
                continue;
            }

            if ($columnKey !== null && $columnKey !== '' && $columnKey !== '__row__' && $c->columnKey !== $columnKey) {
                continue;
            }

            if ($status === 'unresolved' && $c->isResolved) {
                continue;
            }

            if ($status === 'resolved' && ! $c->isResolved) {
                continue;
            }

            if ($decodedCursor !== null) {
                $cTs = $c->createdAt->utc()->format('Y-m-d H:i:s');

                if ($cTs < $decodedCursor['t'] || ($cTs === $decodedCursor['t'] && $c->id <= $decodedCursor['id'])) {
                    continue;
                }
            }

            $roots[] = $c;
        }

        usort($roots, static fn (CommentData $a, CommentData $b): int => [$a->createdAt->utc()->format('Y-m-d H:i:s'), $a->id]
            <=> [$b->createdAt->utc()->format('Y-m-d H:i:s'), $b->id]);

        $hasMore = count($roots) > $limit;
        $pageRoots = array_slice($roots, 0, $limit);
        $nextCursor = null;

        if ($hasMore && $pageRoots !== []) {
            $last = end($pageRoots);
            $nextCursor = CommentStoreSupport::encodeCursor($last->createdAt, $last->id);
        }

        $hydrated = [];

        foreach ($pageRoots as $root) {
            $replies = $repliesByParent[$root->id] ?? [];
            usort($replies, static fn (CommentData $a, CommentData $b): int => [$a->createdAt->utc()->format('Y-m-d H:i:s'), $a->id]
                <=> [$b->createdAt->utc()->format('Y-m-d H:i:s'), $b->id]);
            $hydrated[] = $root->withReplies($replies);
        }

        return new CommentThreadPage($hydrated, $nextCursor, $hasMore);
    }

    public function findComment(
        string $commentId,
        string $tableName,
        string $subjectType,
        string $subjectId,
        ?string $tenantScope,
    ): ?CommentData {
        $entry = $this->comments[$commentId] ?? null;

        if ($entry === null || $entry['deleted_at'] !== null) {
            return null;
        }

        $c = $entry['data'];
        $dbScope = CommentStoreSupport::normalizeTenantScope($tenantScope);

        if (
            $c->tenantScope !== $dbScope
            || $c->tableName !== $tableName
            || $c->subjectType !== $subjectType
            || $c->subjectId !== $subjectId
        ) {
            return null;
        }

        return $this->hydrateWithReplies($c);
    }

    public function countRowComments(
        string $tableName,
        string $subjectType,
        string $subjectId,
        ?string $tenantScope,
    ): int {
        $dbScope = CommentStoreSupport::normalizeTenantScope($tenantScope);
        $count = 0;

        foreach ($this->comments as $entry) {
            if ($entry['deleted_at'] !== null) {
                continue;
            }

            $c = $entry['data'];

            if (
                $c->tenantScope === $dbScope
                && $c->tableName === $tableName
                && $c->subjectType === $subjectType
                && $c->subjectId === $subjectId
            ) {
                $count++;
            }
        }

        return $count;
    }

    public function countThreadReplies(
        string $parentId,
        ?string $tenantScope,
    ): int {
        $dbScope = CommentStoreSupport::normalizeTenantScope($tenantScope);
        $count = 0;

        foreach ($this->comments as $entry) {
            if ($entry['deleted_at'] !== null) {
                continue;
            }

            $c = $entry['data'];

            if ($c->tenantScope === $dbScope && $c->parentId === $parentId) {
                $count++;
            }
        }

        return $count;
    }

    public function create(CreateCommentInput $input): CommentData
    {
        $dbScope = CommentStoreSupport::normalizeTenantScope($input->tenantScope);

        if ($input->parentId !== null) {
            $parentEntry = $this->comments[$input->parentId] ?? null;
            $parent = ($parentEntry !== null && $parentEntry['deleted_at'] === null)
                ? $parentEntry['data']
                : null;

            if (
                $parent === null
                || $parent->tenantScope !== $dbScope
                || $parent->tableName !== $input->tableName
                || $parent->subjectType !== $input->subjectType
                || $parent->subjectId !== $input->subjectId
            ) {
                throw new DomainException("Parent comment [{$input->parentId}] was not found.", 404);
            }

            if ($parent->parentId !== null) {
                throw new DomainException("Parent comment [{$input->parentId}] is not a root thread.", 422);
            }

            if ($parent->columnKey !== $input->columnKey) {
                throw new DomainException("Parent comment [{$input->parentId}] column does not match reply column.", 422);
            }
        }

        $comment = new CommentData(
            id: $input->id,
            tableName: $input->tableName,
            subjectType: $input->subjectType,
            subjectId: $input->subjectId,
            tenantScope: $dbScope,
            columnKey: $input->columnKey,
            parentId: $input->parentId,
            authorType: $input->authorType,
            authorId: $input->authorId,
            authorLabel: $input->authorLabel,
            authorHandle: $input->authorHandle,
            authorAvatarUrl: $input->authorAvatarUrl,
            body: $input->body,
            mentions: $input->mentions,
            isResolved: false,
            resolvedAt: null,
            resolvedById: null,
            resolvedByLabel: null,
            editedAt: null,
            createdAt: $input->now->utc(),
            updatedAt: $input->now->utc(),
            replies: [],
        );

        $this->comments[$comment->id] = [
            'data' => $comment,
            'deleted_at' => null,
        ];

        return $comment;
    }

    public function update(UpdateCommentInput $input): CommentData
    {
        $dbScope = CommentStoreSupport::normalizeTenantScope($input->tenantScope);
        $existing = $this->findComment(
            $input->commentId,
            $input->tableName,
            $input->subjectType,
            $input->subjectId,
            $dbScope,
        );

        if ($existing === null) {
            throw new DomainException("Comment [{$input->commentId}] was not found.", 404);
        }

        $updated = new CommentData(
            id: $existing->id,
            tableName: $existing->tableName,
            subjectType: $existing->subjectType,
            subjectId: $existing->subjectId,
            tenantScope: $existing->tenantScope,
            columnKey: $existing->columnKey,
            parentId: $existing->parentId,
            authorType: $existing->authorType,
            authorId: $existing->authorId,
            authorLabel: $existing->authorLabel,
            authorHandle: $existing->authorHandle,
            authorAvatarUrl: $existing->authorAvatarUrl,
            body: $input->body,
            mentions: $input->mentions,
            isResolved: $existing->isResolved,
            resolvedAt: $existing->resolvedAt,
            resolvedById: $existing->resolvedById,
            resolvedByLabel: $existing->resolvedByLabel,
            editedAt: $input->editedAt->utc(),
            createdAt: $existing->createdAt,
            updatedAt: $input->editedAt->utc(),
            replies: $existing->replies,
        );

        $this->comments[$updated->id] = [
            'data' => $updated,
            'deleted_at' => null,
        ];

        return $updated;
    }

    public function delete(
        string $commentId,
        string $tableName,
        string $subjectType,
        string $subjectId,
        ?string $tenantScope,
    ): int {
        $existing = $this->findComment($commentId, $tableName, $subjectType, $subjectId, $tenantScope);

        if ($existing === null) {
            return 0;
        }

        $now = CarbonImmutable::now('UTC');
        $deletedCount = 0;

        $this->comments[$commentId] = [
            'data' => $this->clearMentions($existing),
            'deleted_at' => $now,
        ];
        $deletedCount++;

        if ($existing->parentId === null) {
            $dbScope = CommentStoreSupport::normalizeTenantScope($tenantScope);

            foreach ($this->comments as $id => $entry) {
                if ($entry['deleted_at'] !== null) {
                    continue;
                }

                $c = $entry['data'];

                if ($c->tenantScope === $dbScope && $c->parentId === $commentId) {
                    $this->comments[$id] = [
                        'data' => $this->clearMentions($c),
                        'deleted_at' => $now,
                    ];
                    $deletedCount++;
                }
            }
        }

        return $deletedCount;
    }

    public function setResolved(
        string $commentId,
        string $tableName,
        string $subjectType,
        string $subjectId,
        ?string $tenantScope,
        bool $resolved,
        ?string $resolvedById,
        ?string $resolvedByLabel,
        CarbonImmutable $now,
    ): CommentData {
        $existing = $this->findComment($commentId, $tableName, $subjectType, $subjectId, $tenantScope);

        if ($existing === null) {
            throw new DomainException("Root comment thread [{$commentId}] was not found.", 404);
        }

        if ($existing->parentId !== null) {
            throw new DomainException("Comment [{$commentId}] is not a root thread.", 422);
        }

        $updated = new CommentData(
            id: $existing->id,
            tableName: $existing->tableName,
            subjectType: $existing->subjectType,
            subjectId: $existing->subjectId,
            tenantScope: $existing->tenantScope,
            columnKey: $existing->columnKey,
            parentId: null,
            authorType: $existing->authorType,
            authorId: $existing->authorId,
            authorLabel: $existing->authorLabel,
            authorHandle: $existing->authorHandle,
            authorAvatarUrl: $existing->authorAvatarUrl,
            body: $existing->body,
            mentions: $existing->mentions,
            isResolved: $resolved,
            resolvedAt: $resolved ? $now->utc() : null,
            resolvedById: $resolved ? $resolvedById : null,
            resolvedByLabel: $resolved ? $resolvedByLabel : null,
            editedAt: $existing->editedAt,
            createdAt: $existing->createdAt,
            updatedAt: $now->utc(),
            replies: $existing->replies,
        );

        $this->comments[$updated->id] = [
            'data' => $updated,
            'deleted_at' => null,
        ];

        return $updated;
    }

    public function markRowRead(
        string $tableName,
        string $subjectType,
        string $subjectId,
        ?string $tenantScope,
        string $actorId,
        CarbonImmutable $readAt,
    ): void {
        if ($actorId === '') {
            return;
        }

        $key = $this->readKey(
            CommentStoreSupport::normalizeTenantScope($tenantScope),
            $tableName,
            $subjectType,
            $subjectId,
            $actorId,
        );

        $this->reads[$key] = $readAt->utc();
    }

    public function applyCommentsFilter(
        Builder|QueryBuilder $query,
        string $rowKeyColumn,
        string $tableName,
        string $subjectType,
        ?string $tenantScope,
        string $mode,
        ?string $viewerActorId,
        ?array $allowedCellColumns,
        bool $trackUnread,
    ): bool {
        $dbScope = CommentStoreSupport::normalizeTenantScope($tenantScope);
        $allowedMap = CommentStoreSupport::normalizeAllowedCellMap($allowedCellColumns);

        if ($mode === 'mentioned_me' && ($viewerActorId === null || $viewerActorId === '')) {
            $query->whereRaw('1 = 0');

            return true;
        }

        if ($mode === 'unread' && (! $trackUnread || $viewerActorId === null || $viewerActorId === '')) {
            $query->whereRaw('1 = 0');

            return true;
        }

        /** @var array<string, array{any: bool, has_unresolved: bool, has_resolved: bool, mentioned: bool, unread: bool}> $perRow */
        $perRow = [];

        foreach ($this->comments as $entry) {
            if ($entry['deleted_at'] !== null) {
                continue;
            }

            $c = $entry['data'];

            if (
                $c->tenantScope !== $dbScope
                || $c->tableName !== $tableName
                || $c->subjectType !== $subjectType
                || ! CommentStoreSupport::isColumnVisible($c->columnKey, $allowedMap)
            ) {
                continue;
            }

            $perRow[$c->subjectId] ??= [
                'any' => false,
                'has_unresolved' => false,
                'has_resolved' => false,
                'mentioned' => false,
                'unread' => false,
            ];

            $perRow[$c->subjectId]['any'] = true;

            if ($c->parentId === null) {
                if ($c->isResolved) {
                    $perRow[$c->subjectId]['has_resolved'] = true;
                } else {
                    $perRow[$c->subjectId]['has_unresolved'] = true;
                }
            }

            if ($viewerActorId !== null && $viewerActorId !== '') {
                foreach ($c->mentions as $mention) {
                    if ($mention->actorId === $viewerActorId) {
                        $perRow[$c->subjectId]['mentioned'] = true;

                        break;
                    }
                }

                if ($trackUnread && $this->isCommentUnread($c, $dbScope, $viewerActorId)) {
                    $perRow[$c->subjectId]['unread'] = true;
                }
            }
        }

        if ($mode === 'none') {
            $withComments = array_keys(array_filter(
                $perRow,
                static fn (array $flags): bool => $flags['any'],
            ));
            CommentStoreSupport::constrainBySubjectIds($query, $rowKeyColumn, $withComments, negate: true);

            return true;
        }

        $matchedIds = [];

        foreach ($perRow as $subjectId => $flags) {
            $matches = match ($mode) {
                'unresolved' => $flags['has_unresolved'],
                'resolved' => $flags['has_resolved'] && ! $flags['has_unresolved'],
                'any' => $flags['any'],
                'mentioned_me' => $flags['mentioned'],
                'unread' => $flags['unread'],
                default => false,
            };

            if ($matches) {
                $matchedIds[] = $subjectId;
            }
        }

        CommentStoreSupport::constrainBySubjectIds($query, $rowKeyColumn, $matchedIds, negate: false);

        return true;
    }

    public function pruneDeletedBefore(CarbonImmutable $cutoff): int
    {
        $purged = 0;

        foreach ($this->comments as $id => $entry) {
            if ($entry['deleted_at'] !== null && $entry['deleted_at']->lt($cutoff->utc())) {
                unset($this->comments[$id]);
                $purged++;
            }
        }

        return $purged;
    }

    public function assertCommentCount(int $expected, ?string $tableName = null): void
    {
        $actual = 0;

        foreach ($this->comments as $entry) {
            if ($entry['deleted_at'] !== null) {
                continue;
            }

            if ($tableName !== null && $entry['data']->tableName !== $tableName) {
                continue;
            }

            $actual++;
        }

        Assert::assertSame($expected, $actual, "Expected {$expected} active comment(s), found {$actual}.");
    }

    public function assertCommentExists(string $subjectId, ?string $columnKey = null, ?string $bodyContains = null): void
    {
        $found = false;

        foreach ($this->comments as $entry) {
            if ($entry['deleted_at'] !== null) {
                continue;
            }

            $c = $entry['data'];

            if ($c->subjectId !== $subjectId) {
                continue;
            }

            if ($columnKey !== null && $c->columnKey !== $columnKey) {
                continue;
            }

            if ($bodyContains !== null && ! str_contains($c->body, $bodyContains)) {
                continue;
            }

            $found = true;

            break;
        }

        Assert::assertTrue($found, "Expected matching comment on subject [{$subjectId}].");
    }

    public function assertMentioned(string $actorId, ?string $subjectId = null): void
    {
        $found = false;

        foreach ($this->comments as $entry) {
            if ($entry['deleted_at'] !== null) {
                continue;
            }

            $c = $entry['data'];

            if ($subjectId !== null && $c->subjectId !== $subjectId) {
                continue;
            }

            foreach ($c->mentions as $mention) {
                if ($mention->actorId === $actorId) {
                    $found = true;

                    break 2;
                }
            }
        }

        Assert::assertTrue($found, "Expected actor [{$actorId}] to be mentioned.");
    }

    public function assertThreadResolved(string $commentId, bool $resolved = true): void
    {
        $entry = $this->comments[$commentId] ?? null;

        Assert::assertNotNull($entry, "Expected comment [{$commentId}] to exist.");
        Assert::assertNull($entry['deleted_at'], "Expected comment [{$commentId}] not to be deleted.");
        Assert::assertSame($resolved, $entry['data']->isResolved, "Unexpected resolved state for comment [{$commentId}].");
    }

    private function hydrateWithReplies(CommentData $comment): CommentData
    {
        if ($comment->parentId !== null) {
            return $comment;
        }

        $replies = [];

        foreach ($this->comments as $entry) {
            if ($entry['deleted_at'] !== null) {
                continue;
            }

            $c = $entry['data'];

            if ($c->tenantScope === $comment->tenantScope && $c->parentId === $comment->id) {
                $replies[] = $c;
            }
        }

        usort($replies, static fn (CommentData $a, CommentData $b): int => [$a->createdAt->utc()->format('Y-m-d H:i:s'), $a->id]
            <=> [$b->createdAt->utc()->format('Y-m-d H:i:s'), $b->id]);

        return $comment->withReplies($replies);
    }

    private function clearMentions(CommentData $comment): CommentData
    {
        return new CommentData(
            id: $comment->id,
            tableName: $comment->tableName,
            subjectType: $comment->subjectType,
            subjectId: $comment->subjectId,
            tenantScope: $comment->tenantScope,
            columnKey: $comment->columnKey,
            parentId: $comment->parentId,
            authorType: $comment->authorType,
            authorId: $comment->authorId,
            authorLabel: $comment->authorLabel,
            authorHandle: $comment->authorHandle,
            authorAvatarUrl: $comment->authorAvatarUrl,
            body: $comment->body,
            mentions: [],
            isResolved: $comment->isResolved,
            resolvedAt: $comment->resolvedAt,
            resolvedById: $comment->resolvedById,
            resolvedByLabel: $comment->resolvedByLabel,
            editedAt: $comment->editedAt,
            createdAt: $comment->createdAt,
            updatedAt: $comment->updatedAt,
            replies: [],
        );
    }

    private function isCommentUnread(CommentData $comment, string $dbScope, string $viewerActorId): bool
    {
        if ($comment->authorId === $viewerActorId) {
            return false;
        }

        $readKey = $this->readKey($dbScope, $comment->tableName, $comment->subjectType, $comment->subjectId, $viewerActorId);
        $lastReadAt = $this->reads[$readKey] ?? null;

        if ($lastReadAt === null) {
            return true;
        }

        return $comment->createdAt->utc()->gt($lastReadAt->utc());
    }

    private function readKey(
        string $dbScope,
        string $tableName,
        string $subjectType,
        string $subjectId,
        string $actorId,
    ): string {
        return "{$dbScope}\0{$tableName}\0{$subjectType}\0{$subjectId}\0{$actorId}";
    }
}
