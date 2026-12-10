<?php

declare(strict_types=1);

namespace Tabula\Comments\Stores;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use DomainException;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tabula\Comments\CommentStoreSupport;
use Tabula\Comments\DTO\CommentData;
use Tabula\Comments\DTO\CommentMentionData;
use Tabula\Comments\DTO\CommentThreadPage;
use Tabula\Comments\DTO\CreateCommentInput;
use Tabula\Comments\DTO\RowCommentsSummary;
use Tabula\Comments\DTO\UpdateCommentInput;
use Tabula\Contracts\CommentStore;

/**
 * Normalized SQL CommentStore backed by tabula_comments, tabula_comment_mentions, and optional tabula_comment_reads.
 */
final class DatabaseCommentStore implements CommentStore
{
    /** @var array<string, bool> */
    private static array $tableExistsCache = [];

    public function __construct(
        private readonly ?string $connection = null,
        private readonly string $commentsTable = 'tabula_comments',
        private readonly string $mentionsTable = 'tabula_comment_mentions',
        private readonly string $readsTable = 'tabula_comment_reads',
    ) {}

    public static function clearTableExistsCache(): void
    {
        self::$tableExistsCache = [];
    }

    public function db(): ConnectionInterface
    {
        return DB::connection($this->connection);
    }

    public function getConnectionName(): ?string
    {
        return $this->connection;
    }

    public function getCommentsTable(): string
    {
        return $this->commentsTable;
    }

    public function getMentionsTable(): string
    {
        return $this->mentionsTable;
    }

    public function getReadsTable(): string
    {
        return $this->readsTable;
    }

    public function isEnabled(): bool
    {
        return true;
    }

    public function commentsTableExists(): bool
    {
        return $this->cachedTableExists($this->commentsTable);
    }

    public function mentionsTableExists(): bool
    {
        return $this->cachedTableExists($this->mentionsTable);
    }

    public function readsTableExists(): bool
    {
        return $this->cachedTableExists($this->readsTable);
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
        $ids = array_values(array_unique(array_filter(
            array_map('strval', $subjectIds),
            static fn (string $id): bool => $id !== '',
        )));

        if ($ids === []) {
            return [];
        }

        $db = $this->db();
        $driver = $db->getDriverName();
        $falseLit = $driver === 'pgsql' ? 'FALSE' : '0';
        $trueLit = $driver === 'pgsql' ? 'TRUE' : '1';
        $dbScope = CommentStoreSupport::normalizeTenantScope($tenantScope);
        $allowedList = array_keys(CommentStoreSupport::normalizeAllowedCellMap($allowedCellColumns));
        $withUnread = $trackUnread
            && $viewerActorId !== null
            && $viewerActorId !== ''
            && $this->readsTableExists();

        $query = $db->table($this->commentsTable.' as c')
            ->select([
                'c.subject_id',
                'c.column_key',
            ])
            ->selectRaw('COUNT(*) AS total_count')
            ->selectRaw("SUM(CASE WHEN c.parent_id IS NULL AND c.is_resolved = {$falseLit} THEN 1 ELSE 0 END) AS unresolved_threads")
            ->selectRaw("SUM(CASE WHEN c.parent_id IS NULL AND c.is_resolved = {$trueLit} THEN 1 ELSE 0 END) AS resolved_threads");

        if ($withUnread) {
            $query->selectRaw(
                'MAX(CASE WHEN r.last_read_at IS NULL AND c.author_id <> ? THEN 1 WHEN r.last_read_at IS NOT NULL AND c.created_at > r.last_read_at AND c.author_id <> ? THEN 1 ELSE 0 END) AS has_unread',
                [$viewerActorId, $viewerActorId],
            );

            $query->leftJoin($this->readsTable.' as r', static function (JoinClause $join) use ($viewerActorId): void {
                $join->on('r.tenant_scope', '=', 'c.tenant_scope')
                    ->on('r.table_name', '=', 'c.table_name')
                    ->on('r.subject_type', '=', 'c.subject_type')
                    ->on('r.subject_id', '=', 'c.subject_id')
                    ->where('r.actor_id', '=', $viewerActorId);
            });
        } else {
            $query->selectRaw('0 AS has_unread');
        }

        $query->where('c.tenant_scope', $dbScope)
            ->where('c.table_name', $tableName)
            ->where('c.subject_type', $subjectType)
            ->whereNull('c.deleted_at');

        if (count($ids) <= 500) {
            $query->whereIn('c.subject_id', $ids);
        } else {
            $query->where(static function (QueryBuilder $nested) use ($ids): void {
                foreach (array_chunk($ids, 500) as $chunk) {
                    $nested->orWhereIn('c.subject_id', $chunk);
                }
            });
        }

        $this->applyVisibleColumnConstraint($query, $allowedList, 'c.column_key');
        $query->groupBy(['c.subject_id', 'c.column_key']);

        $buckets = [];

        foreach ($query->get() as $row) {
            $buckets[] = [
                'subject_id' => (string) $row->subject_id,
                'column_key' => isset($row->column_key) && $row->column_key !== '' ? (string) $row->column_key : null,
                'total' => (int) ($row->total_count ?? 0),
                'unresolved' => (int) ($row->unresolved_threads ?? 0),
                'resolved' => (int) ($row->resolved_threads ?? 0),
                'unread' => ((int) ($row->has_unread ?? 0)) > 0,
            ];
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
        $allowedList = array_keys(CommentStoreSupport::normalizeAllowedCellMap($allowedCellColumns));

        $query = $this->db()->table($this->commentsTable)
            ->where('tenant_scope', $dbScope)
            ->where('table_name', $tableName)
            ->where('subject_type', $subjectType)
            ->where('subject_id', $subjectId)
            ->whereNull('parent_id')
            ->whereNull('deleted_at');

        $this->applyVisibleColumnConstraint($query, $allowedList, 'column_key');

        if ($columnKey === '__row__') {
            $query->whereNull('column_key');
        } elseif ($columnKey !== null && $columnKey !== '') {
            $query->where('column_key', $columnKey);
        }

        if ($status === 'unresolved') {
            $query->where('is_resolved', false);
        } elseif ($status === 'resolved') {
            $query->where('is_resolved', true);
        }

        $decodedCursor = CommentStoreSupport::decodeCursor($cursor);

        if ($decodedCursor !== null) {
            $cursorTs = $decodedCursor['t'];
            $cursorId = $decodedCursor['id'];

            $query->where(static function (QueryBuilder $sub) use ($cursorTs, $cursorId): void {
                $sub->where('created_at', '>', $cursorTs)
                    ->orWhere(static function (QueryBuilder $tie) use ($cursorTs, $cursorId): void {
                        $tie->where('created_at', '=', $cursorTs)
                            ->where('id', '>', $cursorId);
                    });
            });
        }

        $rows = $query
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit($limit + 1)
            ->get()
            ->all();

        $hasMore = count($rows) > $limit;
        $pageRows = array_slice($rows, 0, $limit);
        $roots = array_map(fn (object $row): CommentData => $this->hydrateComment($row), $pageRows);

        $nextCursor = null;

        if ($hasMore && $roots !== []) {
            $last = end($roots);
            $nextCursor = CommentStoreSupport::encodeCursor($last->createdAt, $last->id);
        }

        if ($roots === []) {
            return new CommentThreadPage([], $nextCursor, $hasMore);
        }

        $rootIds = array_map(static fn (CommentData $root): string => $root->id, $roots);
        $replyRows = $this->db()->table($this->commentsTable)
            ->where('tenant_scope', $dbScope)
            ->whereIn('parent_id', $rootIds)
            ->whereNull('deleted_at')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        /** @var array<string, list<CommentData>> $repliesByParent */
        $repliesByParent = [];

        foreach ($replyRows as $replyRow) {
            $reply = $this->hydrateComment($replyRow);

            if ($reply->parentId !== null) {
                $repliesByParent[$reply->parentId][] = $reply;
            }
        }

        $hydrated = [];

        foreach ($roots as $root) {
            $hydrated[] = $root->withReplies($repliesByParent[$root->id] ?? []);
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
        $dbScope = CommentStoreSupport::normalizeTenantScope($tenantScope);

        $row = $this->db()->table($this->commentsTable)
            ->where('id', $commentId)
            ->where('tenant_scope', $dbScope)
            ->where('table_name', $tableName)
            ->where('subject_type', $subjectType)
            ->where('subject_id', $subjectId)
            ->whereNull('deleted_at')
            ->first();

        if ($row === null) {
            return null;
        }

        $comment = $this->hydrateComment($row);

        return $this->attachRepliesIfRoot($comment);
    }

    public function countRowComments(
        string $tableName,
        string $subjectType,
        string $subjectId,
        ?string $tenantScope,
    ): int {
        return $this->db()->table($this->commentsTable)
            ->where('tenant_scope', CommentStoreSupport::normalizeTenantScope($tenantScope))
            ->where('table_name', $tableName)
            ->where('subject_type', $subjectType)
            ->where('subject_id', $subjectId)
            ->whereNull('deleted_at')
            ->count();
    }

    public function countThreadReplies(
        string $parentId,
        ?string $tenantScope,
    ): int {
        return $this->db()->table($this->commentsTable)
            ->where('tenant_scope', CommentStoreSupport::normalizeTenantScope($tenantScope))
            ->where('parent_id', $parentId)
            ->whereNull('deleted_at')
            ->count();
    }

    public function create(CreateCommentInput $input): CommentData
    {
        $dbScope = CommentStoreSupport::normalizeTenantScope($input->tenantScope);
        $nowSql = $this->formatTimestamp($input->now);
        $mentionsJson = $input->mentions !== []
            ? json_encode(
                array_map(static fn (CommentMentionData $m): array => $m->toStorageArray(), $input->mentions),
                JSON_THROW_ON_ERROR,
            )
            : null;

        return $this->db()->transaction(function () use ($input, $dbScope, $nowSql, $mentionsJson): CommentData {
            if ($input->parentId !== null) {
                $parent = $this->db()->table($this->commentsTable)
                    ->select([
                        'id',
                        'tenant_scope',
                        'table_name',
                        'subject_type',
                        'subject_id',
                        'column_key',
                        'parent_id',
                        'deleted_at',
                    ])
                    ->where('id', $input->parentId)
                    ->lockForUpdate()
                    ->first();

                if (
                    $parent === null
                    || $parent->deleted_at !== null
                    || (string) ($parent->tenant_scope ?? CommentStoreSupport::GLOBAL_TENANT_SCOPE) !== $dbScope
                    || (string) $parent->table_name !== $input->tableName
                    || (string) $parent->subject_type !== $input->subjectType
                    || (string) $parent->subject_id !== $input->subjectId
                ) {
                    throw new DomainException("Parent comment [{$input->parentId}] was not found.", 404);
                }

                if ($parent->parent_id !== null) {
                    throw new DomainException("Parent comment [{$input->parentId}] is not a root thread.", 422);
                }

                $parentColumnKey = isset($parent->column_key) && $parent->column_key !== ''
                    ? (string) $parent->column_key
                    : null;

                if ($parentColumnKey !== $input->columnKey) {
                    throw new DomainException("Parent comment [{$input->parentId}] column does not match reply column.", 422);
                }
            }

            $this->db()->table($this->commentsTable)->insert([
                'id' => $input->id,
                'table_name' => $input->tableName,
                'subject_type' => $input->subjectType,
                'subject_id' => $input->subjectId,
                'tenant_scope' => $dbScope,
                'column_key' => $input->columnKey,
                'parent_id' => $input->parentId,
                'author_type' => $input->authorType,
                'author_id' => $input->authorId,
                'author_label' => $input->authorLabel,
                'author_handle' => $input->authorHandle,
                'author_avatar_url' => $input->authorAvatarUrl,
                'body' => $input->body,
                'mentions' => $mentionsJson,
                'is_resolved' => false,
                'resolved_at' => null,
                'resolved_by_id' => null,
                'resolved_by_label' => null,
                'edited_at' => null,
                'deleted_at' => null,
                'created_at' => $nowSql,
                'updated_at' => $nowSql,
            ]);

            $this->replaceMentionRows(
                commentId: $input->id,
                dbScope: $dbScope,
                tableName: $input->tableName,
                subjectType: $input->subjectType,
                subjectId: $input->subjectId,
                columnKey: $input->columnKey,
                mentions: $input->mentions,
                createdAtSql: $nowSql,
            );

            return new CommentData(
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
        });
    }

    public function update(UpdateCommentInput $input): CommentData
    {
        $dbScope = CommentStoreSupport::normalizeTenantScope($input->tenantScope);
        $nowSql = $this->formatTimestamp($input->editedAt);
        $mentionsJson = $input->mentions !== []
            ? json_encode(
                array_map(static fn (CommentMentionData $m): array => $m->toStorageArray(), $input->mentions),
                JSON_THROW_ON_ERROR,
            )
            : null;

        return $this->db()->transaction(function () use ($input, $dbScope, $nowSql, $mentionsJson): CommentData {
            $row = $this->db()->table($this->commentsTable)
                ->where('id', $input->commentId)
                ->where('tenant_scope', $dbScope)
                ->where('table_name', $input->tableName)
                ->where('subject_type', $input->subjectType)
                ->where('subject_id', $input->subjectId)
                ->whereNull('deleted_at')
                ->lockForUpdate()
                ->first();

            if ($row === null) {
                throw new DomainException("Comment [{$input->commentId}] was not found.", 404);
            }

            $existing = $this->attachRepliesIfRoot($this->hydrateComment($row));

            $affected = $this->db()->table($this->commentsTable)
                ->where('id', $input->commentId)
                ->where('tenant_scope', $dbScope)
                ->where('table_name', $input->tableName)
                ->where('subject_type', $input->subjectType)
                ->where('subject_id', $input->subjectId)
                ->whereNull('deleted_at')
                ->update([
                    'body' => $input->body,
                    'mentions' => $mentionsJson,
                    'edited_at' => $nowSql,
                    'updated_at' => $nowSql,
                ]);

            if ($affected === 0) {
                $stillActive = $this->db()->table($this->commentsTable)
                    ->where('id', $input->commentId)
                    ->where('tenant_scope', $dbScope)
                    ->where('table_name', $input->tableName)
                    ->where('subject_type', $input->subjectType)
                    ->where('subject_id', $input->subjectId)
                    ->whereNull('deleted_at')
                    ->exists();

                if (! $stillActive) {
                    throw new DomainException("Comment [{$input->commentId}] was not found.", 404);
                }
            }

            $this->db()->table($this->mentionsTable)
                ->where('comment_id', $input->commentId)
                ->delete();

            $this->replaceMentionRows(
                commentId: $existing->id,
                dbScope: $dbScope,
                tableName: $existing->tableName,
                subjectType: $existing->subjectType,
                subjectId: $existing->subjectId,
                columnKey: $existing->columnKey,
                mentions: $input->mentions,
                createdAtSql: $this->formatTimestamp($existing->createdAt),
            );

            return new CommentData(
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
        });
    }

    public function delete(
        string $commentId,
        string $tableName,
        string $subjectType,
        string $subjectId,
        ?string $tenantScope,
    ): int {
        $dbScope = CommentStoreSupport::normalizeTenantScope($tenantScope);
        $nowSql = $this->formatTimestamp(CarbonImmutable::now('UTC'));

        return $this->db()->transaction(function () use ($commentId, $tableName, $subjectType, $subjectId, $dbScope, $nowSql): int {
            $target = $this->db()->table($this->commentsTable)
                ->select(['id', 'parent_id'])
                ->where('id', $commentId)
                ->where('tenant_scope', $dbScope)
                ->where('table_name', $tableName)
                ->where('subject_type', $subjectType)
                ->where('subject_id', $subjectId)
                ->whereNull('deleted_at')
                ->lockForUpdate()
                ->first();

            if ($target === null) {
                return 0;
            }

            $affectedIds = [$commentId];

            if ($target->parent_id === null) {
                $replyIds = $this->db()->table($this->commentsTable)
                    ->where('tenant_scope', $dbScope)
                    ->where('parent_id', $commentId)
                    ->whereNull('deleted_at')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->pluck('id')
                    ->all();

                foreach ($replyIds as $replyId) {
                    $affectedIds[] = (string) $replyId;
                }
            }

            $deletedCount = 0;

            foreach (array_chunk($affectedIds, 500) as $idChunk) {
                $deletedCount += $this->db()->table($this->commentsTable)
                    ->where('tenant_scope', $dbScope)
                    ->whereIn('id', $idChunk)
                    ->whereNull('deleted_at')
                    ->update([
                        'deleted_at' => $nowSql,
                        'updated_at' => $nowSql,
                    ]);

                $this->db()->table($this->mentionsTable)
                    ->whereIn('comment_id', $idChunk)
                    ->delete();
            }

            return $deletedCount;
        });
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
        $dbScope = CommentStoreSupport::normalizeTenantScope($tenantScope);
        $nowSql = $this->formatTimestamp($now);

        return $this->db()->transaction(function () use (
            $commentId,
            $tableName,
            $subjectType,
            $subjectId,
            $dbScope,
            $resolved,
            $resolvedById,
            $resolvedByLabel,
            $nowSql,
        ): CommentData {
            $row = $this->db()->table($this->commentsTable)
                ->where('id', $commentId)
                ->where('tenant_scope', $dbScope)
                ->where('table_name', $tableName)
                ->where('subject_type', $subjectType)
                ->where('subject_id', $subjectId)
                ->whereNull('deleted_at')
                ->lockForUpdate()
                ->first();

            if ($row === null) {
                throw new DomainException("Root comment thread [{$commentId}] was not found.", 404);
            }

            if ($row->parent_id !== null) {
                throw new DomainException("Comment [{$commentId}] is not a root thread.", 422);
            }

            $this->db()->table($this->commentsTable)
                ->where('id', $commentId)
                ->where('tenant_scope', $dbScope)
                ->where('table_name', $tableName)
                ->where('subject_type', $subjectType)
                ->where('subject_id', $subjectId)
                ->whereNull('parent_id')
                ->whereNull('deleted_at')
                ->update([
                    'is_resolved' => $resolved,
                    'resolved_at' => $resolved ? $nowSql : null,
                    'resolved_by_id' => $resolved ? $resolvedById : null,
                    'resolved_by_label' => $resolved ? $resolvedByLabel : null,
                    'updated_at' => $nowSql,
                ]);

            $comment = $this->findComment($commentId, $tableName, $subjectType, $subjectId, $dbScope);

            if ($comment === null) {
                throw new DomainException("Root comment thread [{$commentId}] was not found.", 404);
            }

            return $comment;
        });
    }

    public function markRowRead(
        string $tableName,
        string $subjectType,
        string $subjectId,
        ?string $tenantScope,
        string $actorId,
        CarbonImmutable $readAt,
    ): void {
        if ($actorId === '' || ! $this->readsTableExists()) {
            return;
        }

        $this->db()->table($this->readsTable)->upsert(
            [[
                'id' => (string) Str::ulid(),
                'tenant_scope' => CommentStoreSupport::normalizeTenantScope($tenantScope),
                'table_name' => $tableName,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'actor_id' => $actorId,
                'last_read_at' => $this->formatTimestamp($readAt),
            ]],
            ['tenant_scope', 'table_name', 'subject_type', 'subject_id', 'actor_id'],
            ['last_read_at'],
        );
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
        $allowedList = array_keys(CommentStoreSupport::normalizeAllowedCellMap($allowedCellColumns));

        if ($mode === 'mentioned_me' && ($viewerActorId === null || $viewerActorId === '')) {
            $query->whereRaw('1 = 0');

            return true;
        }

        if ($mode === 'unread' && (! $trackUnread || $viewerActorId === null || $viewerActorId === '' || ! $this->readsTableExists())) {
            $query->whereRaw('1 = 0');

            return true;
        }

        if (! $this->usesSameConnection($query)) {
            $this->applyCrossConnectionFilter(
                query: $query,
                rowKeyColumn: $rowKeyColumn,
                tableName: $tableName,
                subjectType: $subjectType,
                dbScope: $dbScope,
                mode: $mode,
                viewerActorId: $viewerActorId,
                allowedList: $allowedList,
            );

            return true;
        }

        $rowKeySql = $this->castRowKeyToTextSql($query, $rowKeyColumn);

        if ($mode === 'none') {
            $query->whereNotExists(function (QueryBuilder $sub) use ($tableName, $subjectType, $dbScope, $allowedList, $rowKeySql): void {
                $this->constrainExistsCommentSubquery($sub, 'c', $tableName, $subjectType, $dbScope, $allowedList, $rowKeySql);
            });

            return true;
        }

        if ($mode === 'any') {
            $query->whereExists(function (QueryBuilder $sub) use ($tableName, $subjectType, $dbScope, $allowedList, $rowKeySql): void {
                $this->constrainExistsCommentSubquery($sub, 'c', $tableName, $subjectType, $dbScope, $allowedList, $rowKeySql);
            });

            return true;
        }

        if ($mode === 'unresolved') {
            $query->whereExists(function (QueryBuilder $sub) use ($tableName, $subjectType, $dbScope, $allowedList, $rowKeySql): void {
                $this->constrainExistsCommentSubquery($sub, 'c', $tableName, $subjectType, $dbScope, $allowedList, $rowKeySql);
                $sub->whereNull('c.parent_id')->where('c.is_resolved', false);
            });

            return true;
        }

        if ($mode === 'resolved') {
            $query
                ->whereExists(function (QueryBuilder $sub) use ($tableName, $subjectType, $dbScope, $allowedList, $rowKeySql): void {
                    $this->constrainExistsCommentSubquery($sub, 'c', $tableName, $subjectType, $dbScope, $allowedList, $rowKeySql);
                    $sub->whereNull('c.parent_id')->where('c.is_resolved', true);
                })
                ->whereNotExists(function (QueryBuilder $sub) use ($tableName, $subjectType, $dbScope, $allowedList, $rowKeySql): void {
                    $this->constrainExistsCommentSubquery($sub, 'c2', $tableName, $subjectType, $dbScope, $allowedList, $rowKeySql);
                    $sub->whereNull('c2.parent_id')->where('c2.is_resolved', false);
                });

            return true;
        }

        if ($mode === 'mentioned_me') {
            $query->whereExists(function (QueryBuilder $sub) use ($tableName, $subjectType, $dbScope, $allowedList, $rowKeySql, $viewerActorId): void {
                $sub->from($this->mentionsTable.' as m')
                    ->join($this->commentsTable.' as c', 'c.id', '=', 'm.comment_id')
                    ->selectRaw('1')
                    ->where('m.tenant_scope', $dbScope)
                    ->where('m.table_name', $tableName)
                    ->where('m.subject_type', $subjectType)
                    ->where('m.mentioned_actor_id', (string) $viewerActorId)
                    ->whereRaw($sub->getGrammar()->wrap('m.subject_id').' = '.$rowKeySql)
                    ->whereNull('c.deleted_at');

                $this->applyVisibleColumnConstraint($sub, $allowedList, 'c.column_key');
            });

            return true;
        }

        if ($mode === 'unread') {
            $query->whereExists(function (QueryBuilder $sub) use ($tableName, $subjectType, $dbScope, $allowedList, $rowKeySql, $viewerActorId): void {
                $sub->from($this->commentsTable.' as c')
                    ->selectRaw('1')
                    ->leftJoin($this->readsTable.' as r', static function (JoinClause $join) use ($viewerActorId): void {
                        $join->on('r.tenant_scope', '=', 'c.tenant_scope')
                            ->on('r.table_name', '=', 'c.table_name')
                            ->on('r.subject_type', '=', 'c.subject_type')
                            ->on('r.subject_id', '=', 'c.subject_id')
                            ->where('r.actor_id', '=', (string) $viewerActorId);
                    })
                    ->where('c.tenant_scope', $dbScope)
                    ->where('c.table_name', $tableName)
                    ->where('c.subject_type', $subjectType)
                    ->whereRaw($sub->getGrammar()->wrap('c.subject_id').' = '.$rowKeySql)
                    ->whereNull('c.deleted_at')
                    ->where('c.author_id', '<>', (string) $viewerActorId)
                    ->where(static function (QueryBuilder $readSub): void {
                        $readSub->whereNull('r.last_read_at')
                            ->orWhereColumn('c.created_at', '>', 'r.last_read_at');
                    });

                $this->applyVisibleColumnConstraint($sub, $allowedList, 'c.column_key');
            });

            return true;
        }

        $query->whereRaw('1 = 0');

        return true;
    }

    public function pruneDeletedBefore(CarbonImmutable $cutoff): int
    {
        if (! $this->commentsTableExists()) {
            return 0;
        }

        $cutoffSql = $this->formatTimestamp($cutoff);
        $hasMentionsTable = $this->mentionsTableExists();
        $deleted = 0;

        while (true) {
            $ids = $this->db()->table($this->commentsTable)
                ->whereNotNull('deleted_at')
                ->where('deleted_at', '<', $cutoffSql)
                ->orderBy('id')
                ->limit(500)
                ->pluck('id')
                ->all();

            if ($ids === []) {
                break;
            }

            $deleted += $this->db()->transaction(function () use ($ids, $hasMentionsTable): int {
                if ($hasMentionsTable) {
                    $this->db()->table($this->mentionsTable)
                        ->whereIn('comment_id', $ids)
                        ->delete();
                }

                return $this->db()->table($this->commentsTable)
                    ->whereIn('id', $ids)
                    ->delete();
            });
        }

        return $deleted;
    }

    /**
     * @param  list<string>  $allowedList
     */
    private function applyVisibleColumnConstraint(QueryBuilder $query, array $allowedList, string $columnRef): void
    {
        if ($allowedList === []) {
            $query->whereNull($columnRef);

            return;
        }

        $query->where(static function (QueryBuilder $sub) use ($columnRef, $allowedList): void {
            $sub->whereNull($columnRef)->orWhereIn($columnRef, $allowedList);
        });
    }

    /**
     * @param  list<string>  $allowedList
     */
    private function constrainExistsCommentSubquery(
        QueryBuilder $sub,
        string $alias,
        string $tableName,
        string $subjectType,
        string $dbScope,
        array $allowedList,
        string $rowKeySql,
    ): void {
        $sub->from($this->commentsTable." as {$alias}")
            ->selectRaw('1')
            ->where("{$alias}.tenant_scope", $dbScope)
            ->where("{$alias}.table_name", $tableName)
            ->where("{$alias}.subject_type", $subjectType)
            ->whereRaw($sub->getGrammar()->wrap("{$alias}.subject_id").' = '.$rowKeySql)
            ->whereNull("{$alias}.deleted_at");

        $this->applyVisibleColumnConstraint($sub, $allowedList, "{$alias}.column_key");
    }

    /**
     * @param  Builder<*>|QueryBuilder  $query
     * @param  list<string>  $allowedList
     */
    private function applyCrossConnectionFilter(
        Builder|QueryBuilder $query,
        string $rowKeyColumn,
        string $tableName,
        string $subjectType,
        string $dbScope,
        string $mode,
        ?string $viewerActorId,
        array $allowedList,
    ): void {
        if ($mode === 'none') {
            $idsWithAny = $this->db()->table($this->commentsTable)
                ->distinct()
                ->where('tenant_scope', $dbScope)
                ->where('table_name', $tableName)
                ->where('subject_type', $subjectType)
                ->whereNull('deleted_at');
            $this->applyVisibleColumnConstraint($idsWithAny, $allowedList, 'column_key');

            CommentStoreSupport::constrainBySubjectIds(
                $query,
                $rowKeyColumn,
                array_map('strval', $idsWithAny->pluck('subject_id')->all()),
                negate: true,
            );

            return;
        }

        if ($mode === 'any') {
            $sub = $this->db()->table($this->commentsTable)
                ->distinct()
                ->where('tenant_scope', $dbScope)
                ->where('table_name', $tableName)
                ->where('subject_type', $subjectType)
                ->whereNull('deleted_at');
            $this->applyVisibleColumnConstraint($sub, $allowedList, 'column_key');

            CommentStoreSupport::constrainBySubjectIds($query, $rowKeyColumn, array_map('strval', $sub->pluck('subject_id')->all()));

            return;
        }

        if ($mode === 'unresolved') {
            $sub = $this->db()->table($this->commentsTable)
                ->distinct()
                ->where('tenant_scope', $dbScope)
                ->where('table_name', $tableName)
                ->where('subject_type', $subjectType)
                ->whereNull('parent_id')
                ->where('is_resolved', false)
                ->whereNull('deleted_at');
            $this->applyVisibleColumnConstraint($sub, $allowedList, 'column_key');

            CommentStoreSupport::constrainBySubjectIds($query, $rowKeyColumn, array_map('strval', $sub->pluck('subject_id')->all()));

            return;
        }

        if ($mode === 'resolved') {
            $resolvedQ = $this->db()->table($this->commentsTable)
                ->distinct()
                ->where('tenant_scope', $dbScope)
                ->where('table_name', $tableName)
                ->where('subject_type', $subjectType)
                ->whereNull('parent_id')
                ->where('is_resolved', true)
                ->whereNull('deleted_at');
            $this->applyVisibleColumnConstraint($resolvedQ, $allowedList, 'column_key');

            $unresolvedQ = $this->db()->table($this->commentsTable)
                ->distinct()
                ->where('tenant_scope', $dbScope)
                ->where('table_name', $tableName)
                ->where('subject_type', $subjectType)
                ->whereNull('parent_id')
                ->where('is_resolved', false)
                ->whereNull('deleted_at');
            $this->applyVisibleColumnConstraint($unresolvedQ, $allowedList, 'column_key');

            $resolvedIds = array_map('strval', $resolvedQ->pluck('subject_id')->all());
            $unresolvedMap = array_flip(array_map('strval', $unresolvedQ->pluck('subject_id')->all()));
            $matched = array_values(array_filter($resolvedIds, static fn (string $id): bool => ! isset($unresolvedMap[$id])));

            CommentStoreSupport::constrainBySubjectIds($query, $rowKeyColumn, $matched);

            return;
        }

        if ($mode === 'mentioned_me') {
            $sub = $this->db()->table($this->mentionsTable.' as m')
                ->join($this->commentsTable.' as c', 'c.id', '=', 'm.comment_id')
                ->distinct()
                ->where('m.tenant_scope', $dbScope)
                ->where('m.table_name', $tableName)
                ->where('m.subject_type', $subjectType)
                ->where('m.mentioned_actor_id', (string) $viewerActorId)
                ->whereNull('c.deleted_at');
            $this->applyVisibleColumnConstraint($sub, $allowedList, 'c.column_key');

            CommentStoreSupport::constrainBySubjectIds($query, $rowKeyColumn, array_map('strval', $sub->pluck('m.subject_id')->all()));

            return;
        }

        if ($mode === 'unread') {
            $sub = $this->db()->table($this->commentsTable.' as c')
                ->distinct()
                ->leftJoin($this->readsTable.' as r', static function (JoinClause $join) use ($viewerActorId): void {
                    $join->on('r.tenant_scope', '=', 'c.tenant_scope')
                        ->on('r.table_name', '=', 'c.table_name')
                        ->on('r.subject_type', '=', 'c.subject_type')
                        ->on('r.subject_id', '=', 'c.subject_id')
                        ->where('r.actor_id', '=', (string) $viewerActorId);
                })
                ->where('c.tenant_scope', $dbScope)
                ->where('c.table_name', $tableName)
                ->where('c.subject_type', $subjectType)
                ->whereNull('c.deleted_at')
                ->where('c.author_id', '<>', (string) $viewerActorId)
                ->where(static function (QueryBuilder $readSub): void {
                    $readSub->whereNull('r.last_read_at')
                        ->orWhereColumn('c.created_at', '>', 'r.last_read_at');
                });
            $this->applyVisibleColumnConstraint($sub, $allowedList, 'c.column_key');

            CommentStoreSupport::constrainBySubjectIds($query, $rowKeyColumn, array_map('strval', $sub->pluck('c.subject_id')->all()));

            return;
        }

        $query->whereRaw('1 = 0');
    }

    /**
     * @param  list<CommentMentionData>  $mentions
     */
    private function replaceMentionRows(
        string $commentId,
        string $dbScope,
        string $tableName,
        string $subjectType,
        string $subjectId,
        ?string $columnKey,
        array $mentions,
        string $createdAtSql,
    ): void {
        if ($mentions === []) {
            return;
        }

        $rows = [];

        foreach ($mentions as $mention) {
            $rows[] = [
                'id' => (string) Str::ulid(),
                'comment_id' => $commentId,
                'tenant_scope' => $dbScope,
                'table_name' => $tableName,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'column_key' => $columnKey,
                'mentioned_actor_id' => $mention->actorId,
                'mentioned_handle' => $mention->handle,
                'mentioned_label' => $mention->label,
                'created_at' => $createdAtSql,
            ];
        }

        $this->db()->table($this->mentionsTable)->insert($rows);
    }

    private function attachRepliesIfRoot(CommentData $comment): CommentData
    {
        if ($comment->parentId !== null) {
            return $comment;
        }

        $replyRows = $this->db()->table($this->commentsTable)
            ->where('tenant_scope', $comment->tenantScope)
            ->where('parent_id', $comment->id)
            ->whereNull('deleted_at')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $replies = [];

        foreach ($replyRows as $replyRow) {
            $replies[] = $this->hydrateComment($replyRow);
        }

        return $comment->withReplies($replies);
    }

    private function hydrateComment(object $row): CommentData
    {
        $mentions = [];
        $rawMentions = $row->mentions ?? null;

        if (is_string($rawMentions) && $rawMentions !== '') {
            $decoded = json_decode($rawMentions, true);
            $rawMentions = is_array($decoded) ? $decoded : [];
        }

        if (is_array($rawMentions)) {
            foreach ($rawMentions as $item) {
                if (is_array($item)) {
                    $mention = CommentMentionData::fromArray($item);

                    if ($mention->actorId !== '') {
                        $mentions[] = $mention;
                    }
                }
            }
        }

        $now = CarbonImmutable::now('UTC');

        return new CommentData(
            id: (string) $row->id,
            tableName: (string) $row->table_name,
            subjectType: (string) $row->subject_type,
            subjectId: (string) $row->subject_id,
            tenantScope: (string) ($row->tenant_scope ?? CommentStoreSupport::GLOBAL_TENANT_SCOPE),
            columnKey: isset($row->column_key) && $row->column_key !== '' ? (string) $row->column_key : null,
            parentId: isset($row->parent_id) && $row->parent_id !== '' ? (string) $row->parent_id : null,
            authorType: isset($row->author_type) && $row->author_type !== '' ? (string) $row->author_type : null,
            authorId: (string) $row->author_id,
            authorLabel: (string) $row->author_label,
            authorHandle: isset($row->author_handle) && $row->author_handle !== '' ? (string) $row->author_handle : null,
            authorAvatarUrl: isset($row->author_avatar_url) && $row->author_avatar_url !== '' ? (string) $row->author_avatar_url : null,
            body: (string) $row->body,
            mentions: $mentions,
            isResolved: (bool) ($row->is_resolved ?? false),
            resolvedAt: $this->parseTimestamp($row->resolved_at ?? null),
            resolvedById: isset($row->resolved_by_id) && $row->resolved_by_id !== '' ? (string) $row->resolved_by_id : null,
            resolvedByLabel: isset($row->resolved_by_label) && $row->resolved_by_label !== '' ? (string) $row->resolved_by_label : null,
            editedAt: $this->parseTimestamp($row->edited_at ?? null),
            createdAt: $this->parseTimestamp($row->created_at ?? null) ?? $now,
            updatedAt: $this->parseTimestamp($row->updated_at ?? null) ?? $now,
            replies: [],
        );
    }

    private function formatTimestamp(CarbonImmutable $ts): string
    {
        return $ts->utc()->format('Y-m-d H:i:s');
    }

    private function parseTimestamp(mixed $raw): ?CarbonImmutable
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        if ($raw instanceof DateTimeInterface) {
            return CarbonImmutable::instance($raw)->utc();
        }

        return CarbonImmutable::parse((string) $raw, 'UTC')->utc();
    }

    private function cachedTableExists(string $table): bool
    {
        $connName = $this->db()->getName() ?? 'default';
        $cacheKey = "{$connName}:{$table}";

        if (array_key_exists($cacheKey, self::$tableExistsCache)) {
            return self::$tableExistsCache[$cacheKey];
        }

        return self::$tableExistsCache[$cacheKey] = Schema::connection($this->connection)->hasTable($table);
    }

    /**
     * @param  Builder<*>|QueryBuilder  $query
     */
    private function usesSameConnection(Builder|QueryBuilder $query): bool
    {
        $queryConnection = $query->getConnection()->getName();
        $storeConnection = $this->connection ?? $this->db()->getName();

        return $queryConnection === $storeConnection
            || ($this->connection === null && $queryConnection === null);
    }

    /**
     * @param  Builder<*>|QueryBuilder  $query
     */
    private function castRowKeyToTextSql(Builder|QueryBuilder $query, string $rowKeyColumn): string
    {
        $conn = $query->getConnection();
        $grammar = $conn->getQueryGrammar();
        $wrappedKey = $grammar->wrap($rowKeyColumn);
        $driver = $conn->getDriverName();

        return match ($driver) {
            'mysql', 'mariadb' => "CAST({$wrappedKey} AS CHAR)",
            'sqlsrv' => "CAST({$wrappedKey} AS NVARCHAR(64))",
            default => "CAST({$wrappedKey} AS TEXT)",
        };
    }
}
