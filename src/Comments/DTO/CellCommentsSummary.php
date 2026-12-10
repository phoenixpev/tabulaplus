<?php

declare(strict_types=1);

namespace Tabula\Comments\DTO;

/**
 * Per-cell comment counts and unread state attached inside RowCommentsSummary::$cells.
 */
final readonly class CellCommentsSummary
{
    public function __construct(
        public int $total,
        public int $unresolved,
        public int $resolved,
        public bool $unread = false,
    ) {}

    /**
     * @return array{total: int, unresolved: int, resolved: int, unread: bool}
     */
    public function toArray(): array
    {
        return [
            'total' => $this->total,
            'unresolved' => $this->unresolved,
            'resolved' => $this->resolved,
            'unread' => $this->unread,
        ];
    }
}
