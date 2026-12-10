<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Tabula\Comments\DTO\CommentData;
use Tabula\Comments\DTO\CommentThreadPage;
use Tabula\Comments\DTO\CreateCommentInput;
use Tabula\Comments\DTO\RowCommentsSummary;
use Tabula\Comments\DTO\UpdateCommentInput;

/**
 * Swappable persistence contract for contextual row and cell comments.
 */
interface CommentStore
{
    /**
     * Returns false for NullCommentStore so tables skip all queries, routes, and UI seamlessly.
     */
    public function isEnabled(): bool;

    /**
     * Batched 1-query summary loader for an entire page of rows.
     *
     * @param  list<string>  $subjectIds
     * @param  list<string>|null  $allowedCellColumns  null = row-only mode (ignore cell comments); list = visible allowed column keys
     * @return array<string, RowCommentsSummary> Keyed by subjectId; rows with 0 visible comments are omitted.
     */
    public function summarizeForRows(
        string $tableName,
        string $subjectType,
        array $subjectIds,
        ?string $tenantScope,
        ?string $viewerActorId,
        ?array $allowedCellColumns,
        bool $trackUnread,
    ): array;

    /**
     * Lists root threads (with inline depth-1 replies) for a single row (or specific cell when $columnKey !== null).
     *
     * @param  list<string>|null  $allowedCellColumns
     */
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
    ): CommentThreadPage;

    public function findComment(
        string $commentId,
        string $tableName,
        string $subjectType,
        string $subjectId,
        ?string $tenantScope,
    ): ?CommentData;

    public function countRowComments(
        string $tableName,
        string $subjectType,
        string $subjectId,
        ?string $tenantScope,
    ): int;

    public function countThreadReplies(
        string $parentId,
        ?string $tenantScope,
    ): int;

    public function create(CreateCommentInput $input): CommentData;

    public function update(UpdateCommentInput $input): CommentData;

    /**
     * Soft-deletes the comment (and cascades soft-delete to replies if root) and removes associated mention rows.
     * Returns number of affected comments.
     */
    public function delete(
        string $commentId,
        string $tableName,
        string $subjectType,
        string $subjectId,
        ?string $tenantScope,
    ): int;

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
    ): CommentData;

    public function markRowRead(
        string $tableName,
        string $subjectType,
        string $subjectId,
        ?string $tenantScope,
        string $actorId,
        CarbonImmutable $readAt,
    ): void;

    /**
     * Applies SQL EXISTS pushdown (or whereIn fallback for ArrayCommentStore) for CommentsFilter.
     * Returns false if unsupported (e.g., NullCommentStore).
     *
     * @param  Builder<Model>|QueryBuilder  $query
     * @param  list<string>|null  $allowedCellColumns
     */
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
    ): bool;

    /**
     * Permanently purges soft-deleted comments older than $cutoff (used by tabula:prune).
     */
    public function pruneDeletedBefore(CarbonImmutable $cutoff): int;
}
