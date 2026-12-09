<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

use Tabula\Enums\Aggregate;
use Tabula\Enums\ChartType;
use Tabula\Enums\DateBucket;

/**
 * Immutable validated specification for an AI-composed chart visualization.
 */
final readonly class AiChartProposal
{
    public function __construct(
        public string $key,
        public ChartType $chartType,
        public bool $pieStyle,
        public string $title,
        public string $xColumn,
        public ?DateBucket $dateBucket,
        public Aggregate $aggregate,
        public ?string $metricColumn,
        public ?string $seriesColumn,
        public int $limit,
        public bool $includeOther,
        public string $sortDirection,
        public ?string $matchedRowGroupKey = null,
    ) {}

    /**
     * @return array{
     *     key: string,
     *     chart_type: 'bar'|'line'|'area'|'donut',
     *     pie_style: bool,
     *     title: string,
     *     x_column: string,
     *     date_bucket: 'day'|'week'|'month'|'quarter'|'year'|null,
     *     aggregate: 'count'|'sum'|'avg'|'min'|'max',
     *     metric_column: string|null,
     *     series_column: string|null,
     *     limit: int,
     *     include_other: bool,
     *     sort_direction: 'asc'|'desc',
     *     matched_row_group_key: string|null,
     * }
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'chart_type' => $this->chartType->value,
            'pie_style' => $this->pieStyle,
            'title' => $this->title,
            'x_column' => $this->xColumn,
            'date_bucket' => $this->dateBucket?->value,
            'aggregate' => $this->aggregate->value,
            'metric_column' => $this->metricColumn,
            'series_column' => $this->seriesColumn,
            'limit' => $this->limit,
            'include_other' => $this->includeOther,
            'sort_direction' => $this->sortDirection,
            'matched_row_group_key' => $this->matchedRowGroupKey,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): ?self
    {
        $key = $data['key'] ?? null;
        $rawChartType = $data['chart_type'] ?? null;
        $title = $data['title'] ?? null;
        $xColumn = $data['x_column'] ?? null;
        $rawAggregate = $data['aggregate'] ?? null;

        if (! is_string($key) || $key === ''
            || ! is_string($rawChartType) || $rawChartType === ''
            || ! is_string($title)
            || ! is_string($xColumn) || $xColumn === ''
            || ! is_string($rawAggregate) || $rawAggregate === '') {
            return null;
        }

        $normalizedType = strtolower(trim($rawChartType));
        $pieStyle = (bool) ($data['pie_style'] ?? false);

        if ($normalizedType === 'pie') {
            $chartType = ChartType::Donut;
            $pieStyle = true;
        } else {
            $chartType = ChartType::tryFrom($normalizedType);
        }

        $aggregate = Aggregate::tryFrom(strtolower(trim($rawAggregate)));

        if ($chartType === null || $aggregate === null) {
            return null;
        }

        $rawBucket = $data['date_bucket'] ?? null;
        $dateBucket = null;

        if ($rawBucket !== null && $rawBucket !== '') {
            if (! is_string($rawBucket)) {
                return null;
            }

            $dateBucket = DateBucket::tryFrom(strtolower(trim($rawBucket)));

            if ($dateBucket === null) {
                return null;
            }
        }

        $metricColumn = $data['metric_column'] ?? null;

        if ($metricColumn !== null && (! is_string($metricColumn) || $metricColumn === '')) {
            return null;
        }

        $seriesColumn = $data['series_column'] ?? null;

        if ($seriesColumn !== null && (! is_string($seriesColumn) || $seriesColumn === '')) {
            return null;
        }

        $limit = is_int($data['limit'] ?? null)
            ? max(1, $data['limit'])
            : (is_numeric($data['limit'] ?? null) ? max(1, (int) $data['limit']) : 25);

        $rawSort = strtolower(trim((string) ($data['sort_direction'] ?? 'desc')));
        $sortDirection = $rawSort === 'asc' ? 'asc' : 'desc';

        $matchedGroup = $data['matched_row_group_key'] ?? null;

        if ($matchedGroup !== null && (! is_string($matchedGroup) || $matchedGroup === '')) {
            $matchedGroup = null;
        }

        return new self(
            key: $key,
            chartType: $chartType,
            pieStyle: $pieStyle,
            title: $title,
            xColumn: $xColumn,
            dateBucket: $dateBucket,
            aggregate: $aggregate,
            metricColumn: $metricColumn,
            seriesColumn: $seriesColumn,
            limit: $limit,
            includeOther: (bool) ($data['include_other'] ?? false),
            sortDirection: $sortDirection,
            matchedRowGroupKey: $matchedGroup,
        );
    }
}
