<?php

declare(strict_types=1);

namespace Tabula\Exports\Pdf;

/**
 * Immutable document payload consumed by PdfRenderer implementations.
 */
final readonly class PdfDocument
{
    /**
     * @param  list<string>  $headers
     * @param  iterable<list<scalar|null>>  $rows
     * @param  list<array{label: string, value: string}>  $activeFilters
     * @param  list<array{label: string, value: string}>  $summaries
     * @param  array<string, string>  $metadata
     */
    public function __construct(
        public string $title,
        public array $headers,
        public iterable $rows,
        public PdfBrandConfig $brand,
        public array $activeFilters = [],
        public array $summaries = [],
        public ?string $watermark = null,
        public ?string $generatedAt = null,
        public array $metadata = [],
        public ?string $subtitle = null,
        public ?string $emptyMessage = null,
    ) {}

    public function effectiveOrientation(): string
    {
        return $this->brand->resolveEffectiveOrientation(count($this->headers));
    }

    public function effectiveTitle(): string
    {
        return $this->brand->getTitle() ?? $this->title;
    }

    public function effectiveSubtitle(): ?string
    {
        return $this->subtitle ?? $this->brand->getSubtitle();
    }

    public function effectiveWatermark(): ?string
    {
        return $this->watermark ?? $this->brand->getWatermark();
    }

    public function effectiveEmptyMessage(): string
    {
        return $this->emptyMessage ?? $this->brand->getEmptyMessage() ?? 'No records match the current filters.';
    }

    /**
     * @return array<string, string>
     */
    public function effectiveMetadata(): array
    {
        return array_merge($this->brand->getMetadata(), $this->metadata);
    }
}
