<?php

declare(strict_types=1);

namespace Tabula\Contracts;

/**
 * Adapter contract for querying, resolving, and aggregating rows from Eloquent or external data sources.
 *
 * @template TRow of mixed
 */
interface DataSource
{
    public function capabilities(): DataSourceCapabilities;

    /**
     * @return DataSourceResult<TRow>
     */
    public function execute(object $context): DataSourceResult;

    /**
     * @return TRow|null
     */
    public function findRow(string $rowKey, object $context): mixed;

    /**
     * @return iterable<int|string, TRow>
     */
    public function cursor(object $context): iterable;

    /**
     * @param  array<int|string, mixed>  $summaries
     * @return array<string, mixed>
     */
    public function summarize(object $context, array $summaries): array;

    /**
     * @param  array<int|string, mixed>  $summaries
     * @return list<array<string, mixed>>
     */
    public function groupCounts(object $context, object $group, array $summaries): array;

    /**
     * @param  list<mixed>  $tabs
     * @return array<string, int>
     */
    public function tabCounts(object $context, array $tabs): array;

    /**
     * @param  list<mixed>  $charts
     * @return array<string, mixed>
     */
    public function chartSeries(object $context, array $charts): array;

    /**
     * @return list<array<string, mixed>>
     */
    public function distinctOptions(object $context, string $column, string $search, int $limit): array;
}
