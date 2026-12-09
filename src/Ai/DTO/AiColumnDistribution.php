<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable zero-PII aggregate distribution statistics for a single allowlisted table column.
 */
final readonly class AiColumnDistribution
{
    public int|float|string|null $min;

    public int|float|string|null $max;

    /** @var array<string, int> */
    public array $enumCounts;

    /**
     * @param  'numeric'|'money'|'date'|'enum'|'boolean'|'string'  $kind
     * @param  'percentile_cont'|'offset_rank'|'in_memory'|'stddev_fallback'|null  $quantileMethod
     * @param  array<string, int>  $enumCounts
     * @param  array{
     *     filter_key: string,
     *     filter_type: string,
     *     filter_multiplier: int|float,
     *     in_cents: bool,
     *     currency: string|null,
     *     supports_null_filter: bool,
     * }|null  $filterMeta
     */
    public function __construct(
        public string $key,
        public string $label,
        public string $kind,
        public int $nonNullCount,
        public int $nullCount,
        public float $nullRate,
        public ?int $emptyStringCount = null,
        public ?int $zeroCount = null,
        public ?int $negativeCount = null,
        int|float|string|null $min = null,
        int|float|string|null $max = null,
        public ?float $avg = null,
        public ?float $stddev = null,
        public ?float $p05 = null,
        public ?float $p25 = null,
        public ?float $p50 = null,
        public ?float $p75 = null,
        public ?float $p95 = null,
        public ?string $quantileMethod = null,
        public ?float $upperFence = null,
        public ?float $lowerFence = null,
        public ?int $highOutlierCount = null,
        public ?int $lowOutlierCount = null,
        public ?int $futureCount = null,
        array $enumCounts = [],
        public ?array $filterMeta = null,
    ) {
        // Free-text columns never expose raw cell min/max or value counts.
        $this->min = $kind === 'string' ? null : $min;
        $this->max = $kind === 'string' ? null : $max;
        $this->enumCounts = $kind === 'string' ? [] : $enumCounts;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'kind' => $this->kind,
            'non_null_count' => $this->nonNullCount,
            'null_count' => $this->nullCount,
            'null_rate' => $this->nullRate,
            'empty_string_count' => $this->emptyStringCount,
            'zero_count' => $this->zeroCount,
            'negative_count' => $this->negativeCount,
            'min' => $this->min,
            'max' => $this->max,
            'avg' => $this->avg,
            'stddev' => $this->stddev,
            'p05' => $this->p05,
            'p25' => $this->p25,
            'p50' => $this->p50,
            'p75' => $this->p75,
            'p95' => $this->p95,
            'quantile_method' => $this->quantileMethod,
            'upper_fence' => $this->upperFence,
            'lower_fence' => $this->lowerFence,
            'high_outlier_count' => $this->highOutlierCount,
            'low_outlier_count' => $this->lowOutlierCount,
            'future_count' => $this->futureCount,
            'enum_counts' => $this->enumCounts,
            'filter_meta' => $this->filterMeta,
        ];
    }
}
