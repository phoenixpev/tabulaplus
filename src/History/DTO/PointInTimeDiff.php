<?php

declare(strict_types=1);

namespace Tabula\History\DTO;

use Carbon\CarbonImmutable;

/**
 * Reconstructed point-in-time row comparison against live state or another revision.
 */
final readonly class PointInTimeDiff
{
    /**
     * @param  list<array{
     *     field: string,
     *     label: string,
     *     snapshot_value: mixed,
     *     snapshot_display: string|null,
     *     compare_value: mixed,
     *     compare_display: string|null,
     *     changed: bool,
     *     redacted: bool,
     *     redacted_label: string|null,
     *     revertible: bool,
     *     reconstructed: bool,
     * }>  $fields
     */
    public function __construct(
        public string $targetEntryId,
        public CarbonImmutable $targetOccurredAt,
        public ?string $compareEntryId,
        public CarbonImmutable $compareOccurredAt,
        public bool $truncated,
        public int $walkedEntries,
        public array $fields,
    ) {}
}
