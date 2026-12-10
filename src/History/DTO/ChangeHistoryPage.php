<?php

declare(strict_types=1);

namespace Tabula\History\DTO;

/**
 * Cursor-paginated change history result page with available filter facets.
 */
final readonly class ChangeHistoryPage
{
    /**
     * @param  list<ChangeHistoryEntry>  $entries
     * @param  list<array{id: string, label: string}>  $availableActors
     * @param  list<string>  $availableEvents
     */
    public function __construct(
        public array $entries,
        public ?string $nextCursor = null,
        public bool $hasMore = false,
        public ?int $totalEstimate = null,
        public array $availableActors = [],
        public array $availableEvents = [],
    ) {}
}
