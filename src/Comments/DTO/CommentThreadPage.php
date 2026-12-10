<?php

declare(strict_types=1);

namespace Tabula\Comments\DTO;

/**
 * Keyset-paginated slice of root comment threads (with inline replies).
 */
final readonly class CommentThreadPage
{
    /**
     * @param  list<CommentData>  $threads
     */
    public function __construct(
        public array $threads,
        public ?string $nextCursor = null,
        public bool $hasMore = false,
    ) {}
}
