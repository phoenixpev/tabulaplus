<?php

declare(strict_types=1);

namespace Tabula\Comments\DTO;

/**
 * Validated, tenant-scoped mention autocomplete candidate.
 */
final readonly class MentionCandidate
{
    public ?string $avatarUrl;

    public function __construct(
        public string $id,
        public string $label,
        public string $handle,
        ?string $avatarUrl = null,
        public ?string $subtitle = null,
    ) {
        $this->avatarUrl = self::sanitizeAvatarUrl($avatarUrl);
    }

    /**
     * Allow only http(s) URLs or single-slash relative paths; coerce unsafe schemes to null.
     */
    public static function sanitizeAvatarUrl(?string $url): ?string
    {
        if ($url === null) {
            return null;
        }

        $clean = preg_replace('/[\x00-\x1F\x7F]+/', '', $url);

        if (! is_string($clean)) {
            return null;
        }

        $clean = trim($clean);

        if ($clean === '' || strlen($clean) > 2048) {
            return null;
        }

        if (str_starts_with($clean, '/') && ! str_starts_with($clean, '//') && ! str_starts_with($clean, '/\\')) {
            return $clean;
        }

        if (preg_match('~^https?://[^\s/$.?#].[^\s]*$~i', $clean) === 1) {
            return $clean;
        }

        return null;
    }

    /**
     * @return array{id: string, label: string, handle: string, avatar_url: ?string, subtitle: ?string}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'label' => $this->label,
            'handle' => $this->handle,
            'avatar_url' => $this->avatarUrl,
            'subtitle' => $this->subtitle,
        ];
    }
}
