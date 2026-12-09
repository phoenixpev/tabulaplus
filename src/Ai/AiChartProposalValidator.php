<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Illuminate\Support\Str;
use Tabula\Ai\DTO\AiChartProposal;
use Tabula\Ai\DTO\AiTableSchema;
use Tabula\Enums\Aggregate;
use Tabula\Enums\ChartType;
use Tabula\Enums\DateBucket;

/**
 * Validates untrusted chart_proposal payloads strictly against the actor-authorized AiTableSchema allowlist.
 */
final readonly class AiChartProposalValidator
{
    /** @var list<string> */
    private const array ALLOWED_KEYS = [
        'chart_type',
        'title',
        'x_column',
        'date_bucket',
        'aggregate',
        'metric_column',
        'series_column',
        'limit',
        'include_other',
        'sort_direction',
    ];

    /**
     * @param  array<string, mixed>|null  $rawProposal
     * @param  list<string>  $droppedFields
     * @param  list<string>  $ambiguities
     */
    public function validate(
        AiTableSchema $schema,
        ?array $rawProposal,
        array &$droppedFields,
        array &$ambiguities,
    ): ?AiChartProposal {
        if ($rawProposal === null) {
            return null;
        }

        if (! $schema->chartComposerEnabled) {
            if ($rawProposal !== []) {
                $droppedFields[] = 'chart_proposal';
            }

            return null;
        }

        if ($rawProposal === []) {
            return null;
        }

        $filtered = [];

        foreach ($rawProposal as $rawKey => $value) {
            $key = (string) $rawKey;

            if (self::isPrototypePollutionKey($key) || ! in_array($key, self::ALLOWED_KEYS, true)) {
                $droppedFields[] = "chart_proposal.{$key}";

                continue;
            }

            if (is_array($value) && self::hasPrototypePollutionKeys($value)) {
                $droppedFields[] = "chart_proposal.{$key}";

                continue;
            }

            $filtered[$key] = $value;
        }

        if ($filtered === []) {
            return null;
        }

        $dimensionsByKey = [];

        foreach ($schema->chartDimensions as $dim) {
            $dimensionsByKey[$dim['key']] = $dim;
        }

        $metricsByKey = [];

        foreach ($schema->chartMetrics as $metric) {
            $metricsByKey[$metric['key']] = $metric;
        }

        $allowedTypes = array_flip($schema->allowedChartTypes);

        if ($dimensionsByKey === [] || $allowedTypes === []) {
            $droppedFields[] = 'chart_proposal';

            return null;
        }

        $rawType = $filtered['chart_type'] ?? null;

        if (! is_string($rawType) || trim($rawType) === '') {
            $droppedFields[] = 'chart_proposal.chart_type';

            return null;
        }

        $normalizedType = strtolower(trim($rawType));
        $pieStyle = false;

        if ($normalizedType === 'pie') {
            if (! isset($allowedTypes[ChartType::Donut->value])) {
                $droppedFields[] = 'chart_proposal.chart_type';

                return null;
            }

            $chartType = ChartType::Donut;
            $pieStyle = true;
        } else {
            $chartType = ChartType::tryFrom($normalizedType);

            if ($chartType === null || ! isset($allowedTypes[$chartType->value])) {
                $droppedFields[] = 'chart_proposal.chart_type';

                return null;
            }
        }

        $rawX = $filtered['x_column'] ?? null;

        if (! is_string($rawX) || trim($rawX) === '' || ! isset($dimensionsByKey[$rawX])) {
            $droppedFields[] = 'chart_proposal.x_column';

            return null;
        }

        $dimension = $dimensionsByKey[$rawX];
        $isDateDim = $dimension['kind'] === 'date';
        $rawBucket = $filtered['date_bucket'] ?? null;
        $dateBucket = null;

        if ($isDateDim) {
            if ($rawBucket === null || $rawBucket === '') {
                $dateBucket = DateBucket::Month;
                $ambiguities[] = "Defaulted date granularity for '{$dimension['label']}' to monthly buckets.";
            } elseif (! is_string($rawBucket)) {
                $droppedFields[] = 'chart_proposal.date_bucket';
                $dateBucket = DateBucket::Month;
            } else {
                $parsedBucket = DateBucket::tryFrom(strtolower(trim($rawBucket)));

                if ($parsedBucket === null) {
                    $droppedFields[] = 'chart_proposal.date_bucket';
                    $dateBucket = DateBucket::Month;
                } else {
                    $dateBucket = $parsedBucket;
                }
            }
        } elseif (array_key_exists('date_bucket', $filtered) && $rawBucket !== null && $rawBucket !== '') {
            $droppedFields[] = 'chart_proposal.date_bucket';
        }

        $rawAgg = $filtered['aggregate'] ?? null;

        if (! is_string($rawAgg) || trim($rawAgg) === '') {
            $droppedFields[] = 'chart_proposal.aggregate';

            return null;
        }

        $aggregate = Aggregate::tryFrom(strtolower(trim($rawAgg)));

        if ($aggregate === null) {
            $droppedFields[] = 'chart_proposal.aggregate';

            return null;
        }

        $rawMetric = $filtered['metric_column'] ?? null;
        $metricColumn = null;

        if ($aggregate === Aggregate::Count) {
            if ($rawMetric !== null && $rawMetric !== '') {
                if (is_string($rawMetric) && isset($metricsByKey[$rawMetric])) {
                    $metricColumn = $rawMetric;
                } else {
                    $droppedFields[] = 'chart_proposal.metric_column';
                }
            }
        } else {
            if (! is_string($rawMetric) || $rawMetric === '' || ! isset($metricsByKey[$rawMetric])) {
                $droppedFields[] = 'chart_proposal.metric_column';

                return null;
            }

            $metricColumn = $rawMetric;
        }

        $rawSeries = $filtered['series_column'] ?? null;
        $seriesColumn = null;

        if (array_key_exists('series_column', $filtered) && $rawSeries !== null && $rawSeries !== '') {
            if (
                $schema->allowSeriesBreakdown
                && $chartType !== ChartType::Donut
                && is_string($rawSeries)
                && $rawSeries !== $rawX
                && isset($dimensionsByKey[$rawSeries])
                && ($dimensionsByKey[$rawSeries]['supports_series'] ?? false) === true
            ) {
                $seriesColumn = $rawSeries;
            } else {
                $droppedFields[] = 'chart_proposal.series_column';
            }
        }

        $maxBuckets = max(1, $schema->maxChartBuckets);
        $rawLimit = $filtered['limit'] ?? null;
        $limit = $maxBuckets;

        if ($rawLimit !== null && $rawLimit !== '') {
            if (is_int($rawLimit) || (is_string($rawLimit) && preg_match('/^-?\d+$/', $rawLimit) === 1)) {
                $limit = max(1, min($maxBuckets, (int) $rawLimit));
            } else {
                $droppedFields[] = 'chart_proposal.limit';
            }
        }

        $rawSort = $filtered['sort_direction'] ?? null;

        if ($dateBucket !== null) {
            $sortDirection = 'asc';
        } elseif (is_string($rawSort) && in_array(strtolower(trim($rawSort)), ['asc', 'desc'], true)) {
            $sortDirection = strtolower(trim($rawSort));
        } else {
            if (array_key_exists('sort_direction', $filtered) && $rawSort !== null && $rawSort !== '') {
                $droppedFields[] = 'chart_proposal.sort_direction';
            }

            $sortDirection = 'desc';
        }

        $canIncludeOther = $dateBucket === null
            && $seriesColumn === null
            && in_array($aggregate, [Aggregate::Sum, Aggregate::Count], true);
        $rawIncludeOther = $filtered['include_other'] ?? null;
        $includeOther = $canIncludeOther && ($rawIncludeOther === null ? true : (bool) $rawIncludeOther);

        $rawTitle = $filtered['title'] ?? null;
        $title = '';

        if (is_string($rawTitle)) {
            $title = mb_substr(trim($this->stripControlBytes($rawTitle)), 0, 120);
        } elseif ($rawTitle !== null) {
            $droppedFields[] = 'chart_proposal.title';
        }

        if ($title === '') {
            $title = $this->buildFallbackTitle(
                aggregate: $aggregate,
                metricLabel: $metricColumn !== null ? ($metricsByKey[$metricColumn]['label'] ?? Str::headline($metricColumn)) : null,
                dimensionLabel: $dimension['label'],
            );
        }

        $canonical = [
            'chart_type' => $chartType->value,
            'pie_style' => $pieStyle,
            'x_column' => $rawX,
            'date_bucket' => $dateBucket?->value,
            'aggregate' => $aggregate->value,
            'metric_column' => $metricColumn,
            'series_column' => $seriesColumn,
            'limit' => $limit,
            'include_other' => $includeOther,
            'sort_direction' => $sortDirection,
        ];
        $key = 'ai_chart_'.substr(hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR)), 0, 16);

        return new AiChartProposal(
            key: $key,
            chartType: $chartType,
            pieStyle: $pieStyle,
            title: $title,
            xColumn: $rawX,
            dateBucket: $dateBucket,
            aggregate: $aggregate,
            metricColumn: $metricColumn,
            seriesColumn: $seriesColumn,
            limit: $limit,
            includeOther: $includeOther,
            sortDirection: $sortDirection,
            matchedRowGroupKey: $dimension['matching_row_group_key'] ?? null,
        );
    }

    private function buildFallbackTitle(Aggregate $aggregate, ?string $metricLabel, string $dimensionLabel): string
    {
        $title = ($aggregate === Aggregate::Count && $metricLabel === null)
            ? "Count by {$dimensionLabel}"
            : ucfirst($aggregate->value)." of {$metricLabel} by {$dimensionLabel}";

        return mb_substr($title, 0, 120);
    }

    private function stripControlBytes(string $value): string
    {
        $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value);

        if ($cleaned === null) {
            $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value);
        }

        return (string) $cleaned;
    }

    private static function isPrototypePollutionKey(mixed $key): bool
    {
        return is_string($key) && in_array($key, ['__proto__', 'constructor', 'prototype'], true);
    }

    /**
     * @param  array<mixed>  $data
     */
    private static function hasPrototypePollutionKeys(array $data): bool
    {
        foreach ($data as $key => $value) {
            if (self::isPrototypePollutionKey($key)) {
                return true;
            }

            if (is_array($value) && self::hasPrototypePollutionKeys($value)) {
                return true;
            }
        }

        return false;
    }
}
