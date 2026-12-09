<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable server-computed chart aggregation preview returned alongside AI chart proposals.
 */
final readonly class AiChartPreviewResult
{
    /**
     * @param  array<string, mixed>|null  $series
     * @param  list<array<string, mixed>>  $multiSeries
     * @param  'not_applicable'|'single'|'split'|'blocked'|'per_bucket'  $currencyStatus
     */
    public function __construct(
        public ?array $series,
        public array $multiSeries = [],
        public string $currencyStatus = 'not_applicable',
        public ?AiCurrencyWarning $currencyWarning = null,
        public bool $truncated = false,
        public int $bucketCount = 0,
        public ?int $basedOnRowCount = null,
    ) {}

    /**
     * @return array{
     *     series: array<string, mixed>|null,
     *     multi_series: list<array<string, mixed>>,
     *     currency_status: 'not_applicable'|'single'|'split'|'blocked'|'per_bucket',
     *     currency_warning: array<string, mixed>|null,
     *     truncated: bool,
     *     bucket_count: int,
     *     based_on_row_count: int|null,
     * }
     */
    public function toArray(): array
    {
        return [
            'series' => $this->series,
            'multi_series' => $this->multiSeries,
            'currency_status' => $this->currencyStatus,
            'currency_warning' => $this->currencyWarning?->toArray(),
            'truncated' => $this->truncated,
            'bucket_count' => $this->bucketCount,
            'based_on_row_count' => $this->basedOnRowCount,
        ];
    }
}
