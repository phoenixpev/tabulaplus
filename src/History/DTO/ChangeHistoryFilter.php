<?php

declare(strict_types=1);

namespace Tabula\History\DTO;

use Carbon\CarbonImmutable;

/**
 * Immutable query criteria and cursor pagination state for listing row history entries.
 */
final readonly class ChangeHistoryFilter
{
    /**
     * @param  list<string>|null  $allowedFields
     */
    public function __construct(
        public ?string $column = null,
        public ?string $actorId = null,
        public ?string $actorQuery = null,
        public ?string $event = null,
        public ?CarbonImmutable $from = null,
        public ?CarbonImmutable $to = null,
        public ?string $cursor = null,
        public int $perPage = 20,
        public ?array $allowedFields = null,
    ) {}
}
