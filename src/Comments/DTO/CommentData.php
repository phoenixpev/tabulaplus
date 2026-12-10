<?php

declare(strict_types=1);

namespace Tabula\Comments\DTO;

use Carbon\CarbonImmutable;

/**
 * Immutable representation of a persisted row or cell comment (with optional depth-1 replies).
 */
final readonly class CommentData
{
    public ?string $authorAvatarUrl;

    /**
     * @param  list<CommentMentionData>  $mentions
     * @param  list<CommentData>  $replies
     */
    public function __construct(
        public string $id,
        public string $tableName,
        public string $subjectType,
        public string $subjectId,
        public string $tenantScope,
        public ?string $columnKey,
        public ?string $parentId,
        public ?string $authorType,
        public string $authorId,
        public string $authorLabel,
        public ?string $authorHandle,
        ?string $authorAvatarUrl,
        public string $body,
        public array $mentions,
        public bool $isResolved,
        public ?CarbonImmutable $resolvedAt,
        public ?string $resolvedById,
        public ?string $resolvedByLabel,
        public ?CarbonImmutable $editedAt,
        public CarbonImmutable $createdAt,
        public CarbonImmutable $updatedAt,
        public array $replies = [],
    ) {
        $this->authorAvatarUrl = MentionCandidate::sanitizeAvatarUrl($authorAvatarUrl);
    }

    /**
     * @param  list<CommentData>  $replies
     */
    public function withReplies(array $replies): self
    {
        return new self(
            id: $this->id,
            tableName: $this->tableName,
            subjectType: $this->subjectType,
            subjectId: $this->subjectId,
            tenantScope: $this->tenantScope,
            columnKey: $this->columnKey,
            parentId: $this->parentId,
            authorType: $this->authorType,
            authorId: $this->authorId,
            authorLabel: $this->authorLabel,
            authorHandle: $this->authorHandle,
            authorAvatarUrl: $this->authorAvatarUrl,
            body: $this->body,
            mentions: $this->mentions,
            isResolved: $this->isResolved,
            resolvedAt: $this->resolvedAt,
            resolvedById: $this->resolvedById,
            resolvedByLabel: $this->resolvedByLabel,
            editedAt: $this->editedAt,
            createdAt: $this->createdAt,
            updatedAt: $this->updatedAt,
            replies: $replies,
        );
    }

    /**
     * @param  list<array<string, mixed>>  $serializedReplies
     * @return array<string, mixed>
     */
    public function toWireArray(
        ?string $columnLabel,
        bool $canEdit,
        bool $canDelete,
        bool $canResolve,
        array $serializedReplies = [],
    ): array {
        return [
            'id' => $this->id,
            'column_key' => $this->columnKey,
            'column_label' => $this->columnKey !== null ? $columnLabel : null,
            'parent_id' => $this->parentId,
            'author' => [
                'id' => $this->authorId,
                'label' => $this->authorLabel,
                'handle' => $this->authorHandle,
                'avatar_url' => $this->authorAvatarUrl,
            ],
            'body' => $this->body,
            'mentions' => array_map(
                static fn (CommentMentionData $mention): array => $mention->toWireArray(),
                $this->mentions,
            ),
            'is_resolved' => $this->isResolved,
            'resolved_at' => $this->resolvedAt?->utc()->toIso8601ZuluString(),
            'resolved_by' => $this->resolvedById !== null
                ? [
                    'id' => $this->resolvedById,
                    'label' => $this->resolvedByLabel ?? $this->resolvedById,
                ]
                : null,
            'edited_at' => $this->editedAt?->utc()->toIso8601ZuluString(),
            'created_at' => $this->createdAt->utc()->toIso8601ZuluString(),
            'can_edit' => $canEdit,
            'can_delete' => $canDelete,
            'can_resolve' => $canResolve,
            'replies' => $serializedReplies,
        ];
    }
}
