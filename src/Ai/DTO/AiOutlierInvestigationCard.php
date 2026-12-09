<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

use Tabula\Query\TableQueryState;

/**
 * Immutable validated investigative outlier card with normalized TableQueryState and preview chips.
 */
final readonly class AiOutlierInvestigationCard
{
    /**
     * @param  'numeric_outlier'|'missing_data'|'date_anomaly'|'category_skew'|'cross_column_inconsistency'  $category
     * @param  'info'|'warning'|'critical'  $severity
     * @param  list<string>  $columnKeys
     * @param  array<string, mixed>  $patch
     * @param  list<array{type: string, key: string, label: string, value_label: string}>  $appliedChips
     */
    public function __construct(
        public string $id,
        public string $category,
        public string $severity,
        public string $title,
        public string $explanation,
        public array $columnKeys,
        public ?string $metricBadge,
        public ?int $estimatedRowCount,
        public bool $estimatedRowCountIsExact,
        public float $confidence,
        public array $patch,
        public TableQueryState $validatedState,
        public array $appliedChips,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'category' => $this->category,
            'severity' => $this->severity,
            'title' => $this->title,
            'explanation' => $this->explanation,
            'column_keys' => $this->columnKeys,
            'metric_badge' => $this->metricBadge,
            'estimated_row_count' => $this->estimatedRowCount,
            'estimated_row_count_is_exact' => $this->estimatedRowCountIsExact,
            'confidence' => $this->confidence,
            'patch' => $this->patch,
            'validated_state' => $this->validatedState->toArray(),
            'applied_chips' => $this->appliedChips,
        ];
    }
}
