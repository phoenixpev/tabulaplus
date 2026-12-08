<?php

declare(strict_types=1);

namespace Tabula\Exports;

use Generator;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Contracts\DataSource;
use Tabula\Query\TableQueryContext;
use Tabula\TableConfig;

/**
 * Shared row-counting and chunked extraction helper enabling sync & queued exports on non-Eloquent DataSources.
 *
 * @internal
 */
final class DataSourceExportHelper
{
    /**
     * @param  DataSource<mixed>  $dataSource
     * @param  list<string|int>  $rawIds
     * @param  list<string|int>  $excludedIds
     */
    public static function countRows(
        DataSource $dataSource,
        TableConfig $config,
        TableQueryContext $queryContext,
        string $scope,
        array $rawIds,
        array $excludedIds,
    ): int {
        return ExportRunner::countDataSourceRows($dataSource, $config, $queryContext, $scope, $rawIds, $excludedIds);
    }

    /**
     * @param  DataSource<mixed>  $dataSource
     * @param  AbstractTable<mixed>  $table
     * @param  list<string|int>  $rawIds
     * @param  list<string|int>  $excludedIds
     * @param  list<Column<mixed>>  $exportColumns
     * @param  callable(mixed, list<Column<mixed>>, Request): list<scalar|null>  $extractRow
     * @param  (callable(int): void)|null  $onChunkProcessed
     * @return Generator<int, list<scalar|null>>
     */
    public static function generateChunks(
        DataSource $dataSource,
        AbstractTable $table,
        TableConfig $config,
        TableQueryContext $queryContext,
        string $scope,
        array $rawIds,
        array $excludedIds,
        array $exportColumns,
        Request $request,
        int $chunkSize,
        callable $extractRow,
        ?callable $onChunkProcessed = null,
    ): Generator {
        return ExportRunner::streamDataSourceRows(
            $dataSource,
            $table,
            $config,
            $queryContext,
            $scope,
            $rawIds,
            $excludedIds,
            $exportColumns,
            $request,
            $chunkSize,
            $extractRow,
            $onChunkProcessed,
        );
    }
}
