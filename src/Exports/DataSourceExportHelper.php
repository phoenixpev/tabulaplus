<?php

declare(strict_types=1);

namespace Tabula\Exports;

use Generator;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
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
        if ($scope === 'selected') {
            $count = 0;

            foreach ($rawIds as $id) {
                if ($dataSource->findRow((string) $id, $queryContext) !== null) {
                    $count++;
                }
            }

            return $count;
        }

        if ($scope === 'page') {
            return $dataSource->execute($queryContext)->rows->count();
        }

        if ($excludedIds === []) {
            $result = $dataSource->execute($queryContext);

            if ($result->total !== null) {
                return $result->total;
            }
        }

        $rowKey = $config->getRowKey();
        $excludedMap = array_flip(array_map('strval', $excludedIds));
        $count = 0;

        foreach ($dataSource->cursor($queryContext) as $row) {
            if ($excludedMap !== [] && isset($excludedMap[(string) data_get($row, $rowKey)])) {
                continue;
            }

            $count++;
        }

        return $count;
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
        if ($scope === 'selected') {
            $rows = [];

            foreach ($rawIds as $id) {
                $row = $dataSource->findRow((string) $id, $queryContext);

                if ($row !== null) {
                    $rows[] = $row;
                }
            }

            yield from self::emitChunked($rows, $table, $queryContext, $exportColumns, $request, $chunkSize, $extractRow, $onChunkProcessed);

            return;
        }

        if ($scope === 'page') {
            $rows = $dataSource->execute($queryContext)->rows->all();
            yield from self::emitChunked($rows, $table, $queryContext, $exportColumns, $request, max(1, count($rows)), $extractRow, $onChunkProcessed);

            return;
        }

        $rowKey = $config->getRowKey();
        $excludedMap = array_flip(array_map('strval', $excludedIds));
        $buffer = [];
        $effectiveChunk = max(1, $chunkSize);

        foreach ($dataSource->cursor($queryContext) as $row) {
            if ($excludedMap !== [] && isset($excludedMap[(string) data_get($row, $rowKey)])) {
                continue;
            }

            $buffer[] = $row;

            if (count($buffer) >= $effectiveChunk) {
                yield from self::flushBuffer($buffer, $table, $queryContext, $exportColumns, $request, $extractRow, $onChunkProcessed);
                $buffer = [];
            }
        }

        if ($buffer !== []) {
            yield from self::flushBuffer($buffer, $table, $queryContext, $exportColumns, $request, $extractRow, $onChunkProcessed);
        }
    }

    /**
     * @param  list<mixed>  $rows
     * @param  AbstractTable<mixed>  $table
     * @param  list<Column<mixed>>  $exportColumns
     * @param  callable(mixed, list<Column<mixed>>, Request): list<scalar|null>  $extractRow
     * @param  (callable(int): void)|null  $onChunkProcessed
     * @return Generator<int, list<scalar|null>>
     */
    private static function emitChunked(
        array $rows,
        AbstractTable $table,
        TableQueryContext $queryContext,
        array $exportColumns,
        Request $request,
        int $chunkSize,
        callable $extractRow,
        ?callable $onChunkProcessed,
    ): Generator {
        if ($rows === []) {
            return;
        }

        $effectiveChunk = max(1, $chunkSize);

        foreach (array_chunk($rows, $effectiveChunk) as $chunk) {
            yield from self::flushBuffer($chunk, $table, $queryContext, $exportColumns, $request, $extractRow, $onChunkProcessed);
        }
    }

    /**
     * @param  list<mixed>  $buffer
     * @param  AbstractTable<mixed>  $table
     * @param  list<Column<mixed>>  $exportColumns
     * @param  callable(mixed, list<Column<mixed>>, Request): list<scalar|null>  $extractRow
     * @param  (callable(int): void)|null  $onChunkProcessed
     * @return Generator<int, list<scalar|null>>
     */
    private static function flushBuffer(
        array $buffer,
        AbstractTable $table,
        TableQueryContext $queryContext,
        array $exportColumns,
        Request $request,
        callable $extractRow,
        ?callable $onChunkProcessed,
    ): Generator {
        $collection = new Collection($buffer);
        $table->afterPaginate($collection, $queryContext);
        $table->authorizeMany($collection, $request);

        foreach ($collection as $row) {
            yield $extractRow($row, $exportColumns, $request);
        }

        if ($onChunkProcessed !== null) {
            $onChunkProcessed($collection->count());
        }
    }
}
