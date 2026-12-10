<?php

declare(strict_types=1);

namespace Tabula\Comments\DTO;

/**
 * Validated structured mention attached to a comment.
 */
final readonly class CommentMentionData
{
    public ?string $avatarUrl;

    public function __construct(
        public string $actorId,
        public string $handle,
        public string $label,
        ?string $avatarUrl = null,
    ) {
        $this->avatarUrl = MentionCandidate::sanitizeAvatarUrl($avatarUrl);
    }

    /**
     * @return array{actor_id: string, handle: string, label: string}
     */
    public function toWireArray(): array
    {
        return [
            'actor_id' => $this->actorId,
            'handle' => $this->handle,
            'label' => $this->label,
        ];
    }

    /**
     * @return array{actor_id: string, handle: string, label: string, avatar_url: ?string}
     */
    public function toStorageArray(): array
    {
        return [
            'actor_id' => $this->actorId,
            'handle' => $this->handle,
            'label' => $this->label,
            'avatar_url' => $this->avatarUrl,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            actorId: is_string($data['actor_id'] ?? null) || is_int($data['actor_id'] ?? null) ? (string) $data['actor_id'] : '',
            handle: is_string($data['handle'] ?? null) ? $data['handle'] : '',
            label: is_string($data['label'] ?? null) ? $data['label'] : '',
            avatarUrl: is_string($data['avatar_url'] ?? null) ? $data['avatar_url'] : null,
        );
    }
}
