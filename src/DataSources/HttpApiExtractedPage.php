<?php

declare(strict_types=1);

namespace Tabula\DataSources;

/**
 * Extracted page payload returned by HttpApiDataSource::extractResponseUsing().
 */
final readonly class HttpApiExtractedPage
{
    /**
     * @param  list<mixed>  $rows
     */
    public function __construct(
        public array $rows,
        public ?int $total = null,
        public ?string $nextCursor = null,
        public ?string $prevCursor = null,
        public ?bool $hasMore = null,
        public ?bool $hasPrevious = null,
        public bool $totalIsEstimate = false,
        public bool $totalCapped = false,
    ) {}
}
