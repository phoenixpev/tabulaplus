<?php

declare(strict_types=1);

namespace Tabula\Comments\Stores;

use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Tabula\Comments\DTO\CommentData;
use Tabula\Comments\DTO\CommentThreadPage;
use Tabula\Comments\DTO\CreateCommentInput;
use Tabula\Comments\DTO\UpdateCommentInput;
use Tabula\Contracts\CommentStore;

/**
 * Default disabled comment store issuing zero queries and registering zero active capabilities.
 */
final class NullCommentStore implements CommentStore
{
    public function isEnabled(): bool
    {
        return false;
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
        return [];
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
        return new CommentThreadPage([]);
    }

    public function findComment(
        string $commentId,
        string $tableName,
        string $subjectType,
        string $subjectId,
        ?string $tenantScope,
    ): ?CommentData {
        return null;
    }

    public function countRowComments(
        string $tableName,
        string $subjectType,
        string $subjectId,
        ?string $tenantScope,
    ): int {
        return 0;
    }

    public function countThreadReplies(
        string $parentId,
        ?string $tenantScope,
    ): int {
        return 0;
    }

    public function create(CreateCommentInput $input): CommentData
    {
        throw new DomainException('Comments persistence is disabled when using the null comment store.');
    }

    public function update(UpdateCommentInput $input): CommentData
    {
        throw new DomainException('Comments persistence is disabled when using the null comment store.');
    }

    public function delete(
        string $commentId,
        string $tableName,
        string $subjectType,
        string $subjectId,
        ?string $tenantScope,
    ): int {
        throw new DomainException('Comments persistence is disabled when using the null comment store.');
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
        throw new DomainException('Comments persistence is disabled when using the null comment store.');
    }

    public function markRowRead(
        string $tableName,
        string $subjectType,
        string $subjectId,
        ?string $tenantScope,
        string $actorId,
        CarbonImmutable $readAt,
    ): void {
        // Intentional no-op when disabled.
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
        return false;
    }

    public function pruneDeletedBefore(CarbonImmutable $cutoff): int
    {
        return 0;
    }
}
