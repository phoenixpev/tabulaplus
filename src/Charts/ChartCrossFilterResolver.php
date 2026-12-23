<?php

declare(strict_types=1);

namespace Tabula\Charts;

use Illuminate\Http\Request;
use InvalidArgumentException;
use Tabula\Enums\DateBucket;
use Tabula\Filters\BooleanFilter;
use Tabula\Filters\DateRangeFilter;
use Tabula\Filters\Filter;
use Tabula\Filters\SelectFilter;
use Tabula\Query\TableQueryEngine;
use Tabula\Support\JsonPathSql;

/**
 * Resolves fail-closed, allowlisted cross-filter bindings for ChartSeries and PivotDimension drill-through.
 */
final class ChartCrossFilterResolver
{
    /** @var list<string> */
    private const array POINT_FILTER_TYPES = ['select', 'multi_select', 'boolean', 'date_range'];

    /** @var list<string> */
    private const array SERIES_FILTER_TYPES = ['select', 'multi_select', 'boolean'];

    /**
     * @param  list<Filter>  $visibleFilters
     * @param  array<string, true>  $sensitiveAttributes
     * @return array{
     *     enabled: true,
     *     filter_key: string,
     *     filter_type: 'select'|'multi_select'|'boolean'|'date_range',
     *     date_bucket?: string,
     *     multi?: true,
     *     has_transform?: true,
     * }|null
     */
    public static function resolveMeta(
        ChartSeries $series,
        array $visibleFilters,
        bool $stripSensitiveForEmbed = false,
        array $sensitiveAttributes = [],
    ): ?array {
        if (! $series->isCrossFilterable()) {
            return null;
        }

        $hasTransform = $series->getFilterTransform() !== null;
        $binding = self::resolveBindingForTarget(
            column: $series->getGroupColumn() ?? '',
            jsonPath: $series->getJsonPath(),
            dateBucket: $series->getDateBucket(),
            explicitFilterKey: $series->getFilterKey(),
            visibleFilters: $visibleFilters,
            stripSensitiveForEmbed: $stripSensitiveForEmbed,
            sensitiveAttributes: $sensitiveAttributes,
            allowDateRangeWithoutBucket: $hasTransform,
        );

        if ($binding === null) {
            return null;
        }

        $meta = [
            'enabled' => true,
            'filter_key' => $binding['filter_key'],
            'filter_type' => $binding['filter_type'],
        ];

        if (isset($binding['date_bucket'])) {
            $meta['date_bucket'] = $binding['date_bucket'];
        }

        if ($binding['filter_type'] === 'multi_select') {
            $meta['multi'] = true;
        }

        if ($hasTransform) {
            $meta['has_transform'] = true;
        }

        return $meta;
    }

    /**
     * @param  list<Filter>  $visibleFilters
     * @param  array<string, true>  $sensitiveAttributes
     * @return array{
     *     enabled: true,
     *     filter_key: string,
     *     filter_type: 'select'|'multi_select'|'boolean',
     *     series_value: string,
     * }|null
     */
    public static function resolveSeriesMeta(
        string $seriesColumn,
        ?string $seriesJsonPath,
        string $seriesValue,
        array $visibleFilters,
        bool $stripSensitiveForEmbed = false,
        array $sensitiveAttributes = [],
    ): ?array {
        if ($seriesValue === '') {
            return null;
        }

        if ($seriesColumn === '' && ($seriesJsonPath === null || $seriesJsonPath === '')) {
            return null;
        }

        $binding = self::resolveBindingForTarget(
            column: $seriesColumn,
            jsonPath: $seriesJsonPath,
            dateBucket: null,
            explicitFilterKey: null,
            visibleFilters: $visibleFilters,
            stripSensitiveForEmbed: $stripSensitiveForEmbed,
            sensitiveAttributes: $sensitiveAttributes,
            allowedTypes: self::SERIES_FILTER_TYPES,
        );

        if ($binding === null || ! in_array($binding['filter_type'], self::SERIES_FILTER_TYPES, true)) {
            return null;
        }

        /** @var 'select'|'multi_select'|'boolean' $filterType */
        $filterType = $binding['filter_type'];

        return [
            'enabled' => true,
            'filter_key' => $binding['filter_key'],
            'filter_type' => $filterType,
            'series_value' => $seriesValue,
        ];
    }

    public static function resolvePointFilterValue(ChartSeries $series, mixed $rawKey, Request $request): mixed
    {
        $transform = $series->getFilterTransform();

        if ($transform === null) {
            return null;
        }

        return $transform($rawKey, $request);
    }

    /**
     * Resolve a fail-closed allowlisted filter binding for a chart series or pivot dimension.
     *
     * @param  list<Filter>  $visibleFilters
     * @param  array<string, true>  $sensitiveAttributes
     * @param  list<string>  $allowedTypes
     * @return array{
     *     filter_key: string,
     *     filter_type: 'select'|'multi_select'|'boolean'|'date_range',
     *     date_bucket?: string,
     * }|null
     */
    public static function resolveBindingForTarget(
        string $column,
        ?string $jsonPath,
        ?DateBucket $dateBucket,
        ?string $explicitFilterKey,
        array $visibleFilters,
        bool $stripSensitiveForEmbed = false,
        array $sensitiveAttributes = [],
        array $allowedTypes = self::POINT_FILTER_TYPES,
        bool $allowDateRangeWithoutBucket = false,
    ): ?array {
        if ($stripSensitiveForEmbed && $sensitiveAttributes !== []) {
            if (TableQueryEngine::matchesSensitiveTarget($column, $sensitiveAttributes)
                || TableQueryEngine::matchesSensitiveTarget($jsonPath, $sensitiveAttributes)) {
                return null;
            }
        }

        $matchedFilter = $explicitFilterKey !== null && $explicitFilterKey !== ''
            ? self::matchExplicitFilter($explicitFilterKey, $visibleFilters, $allowedTypes)
            : self::autoMatchFilter($column, $jsonPath, $dateBucket, $visibleFilters, $allowedTypes);

        if ($matchedFilter === null) {
            return null;
        }

        if ($stripSensitiveForEmbed && $sensitiveAttributes !== []) {
            if (TableQueryEngine::matchesSensitiveTarget($matchedFilter->getKey(), $sensitiveAttributes)
                || TableQueryEngine::matchesSensitiveTarget($matchedFilter->getColumn(), $sensitiveAttributes)
                || TableQueryEngine::matchesSensitiveTarget($matchedFilter->getJsonPath(), $sensitiveAttributes)) {
                return null;
            }
        }

        /** @var 'select'|'multi_select'|'boolean'|'date_range' $filterType */
        $filterType = $matchedFilter->type();

        if ($filterType === 'date_range' && $dateBucket === null && ! $allowDateRangeWithoutBucket) {
            return null;
        }

        $binding = [
            'filter_key' => $matchedFilter->getKey(),
            'filter_type' => $filterType,
        ];

        if ($filterType === 'date_range' && $dateBucket !== null) {
            $binding['date_bucket'] = $dateBucket->value;
        }

        return $binding;
    }

    /**
     * @param  list<Filter>  $visibleFilters
     * @param  list<string>  $allowedTypes
     */
    private static function matchExplicitFilter(string $filterKey, array $visibleFilters, array $allowedTypes): ?Filter
    {
        foreach ($visibleFilters as $filter) {
            if ($filter->getKey() !== $filterKey) {
                continue;
            }

            return self::isAllowlistedFilter($filter, $allowedTypes) ? $filter : null;
        }

        return null;
    }

    /**
     * @param  list<Filter>  $visibleFilters
     * @param  list<string>  $allowedTypes
     */
    private static function autoMatchFilter(
        string $column,
        ?string $jsonPath,
        ?DateBucket $dateBucket,
        array $visibleFilters,
        array $allowedTypes,
    ): ?Filter {
        $normalizedJsonPath = self::normalizeJsonPath($jsonPath);

        if ($normalizedJsonPath === null && $column === '') {
            return null;
        }

        $matches = [];

        foreach ($visibleFilters as $filter) {
            if (! self::isAllowlistedFilter($filter, $allowedTypes)) {
                continue;
            }

            if ($dateBucket !== null) {
                if (! $filter instanceof DateRangeFilter) {
                    continue;
                }
            } elseif ($filter instanceof DateRangeFilter) {
                continue;
            }

            if ($normalizedJsonPath !== null) {
                $filterJsonPath = self::normalizeJsonPath($filter->getJsonPath());

                if ($filterJsonPath === null || $filterJsonPath !== $normalizedJsonPath) {
                    continue;
                }
            } else {
                if ($filter->getJsonPath() !== null || $filter->getColumn() !== $column) {
                    continue;
                }
            }

            $matches[] = $filter;
        }

        return count($matches) === 1 ? $matches[0] : null;
    }

    /**
     * @param  list<string>  $allowedTypes
     */
    private static function isAllowlistedFilter(Filter $filter, array $allowedTypes): bool
    {
        $isSupportedClass = $filter instanceof SelectFilter
            || $filter instanceof BooleanFilter
            || $filter instanceof DateRangeFilter;

        return $isSupportedClass && in_array($filter->type(), $allowedTypes, true);
    }

    private static function normalizeJsonPath(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        try {
            return JsonPathSql::toEloquentAttribute($path);
        } catch (InvalidArgumentException) {
            return $path;
        }
    }
}
