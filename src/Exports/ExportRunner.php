<?php

declare(strict_types=1);

namespace Tabula\Exports;

use Closure;
use Generator;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Contracts\DataSource;
use Tabula\Enums\PaginationMode;
use Tabula\Enums\RedactionStrategy;
use Tabula\Exports\Governance\ExportRedactionPlan;
use Tabula\Exports\Governance\ExportRedactionProfile;
use Tabula\Exports\Governance\ExportValueRedactor;
use Tabula\Filters\Filter;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\TableBuilder;
use Tabula\TableConfig;

/**
 * Unified export pipeline service consolidating column resolution, query building, zero-hydration counting, streaming, and filename normalization.
 *
 * @internal
 */
final class ExportRunner
{
    /**
     * @param  list<string>|null  $requestedKeys
     * @return list<Column<mixed>>
     */
    public static function resolveColumns(
        TableBuilder $builder,
        TableConfig $config,
        Request $request,
        ?array $requestedKeys = null,
        ?ExportConfig $exportConfig = null,
        bool $strict = false,
        ?ExportRedactionPlan $redactionPlan = null,
    ): array {
        /** @var array<string, Column<mixed>> $visibleByKey */
        $visibleByKey = [];

        foreach ($builder->columns() as $col) {
            if ($col->isVisible($request)) {
                $visibleByKey[$col->getKey()] = $col;
            }
        }

        $isColumnPermitted = static function (Column $col, string $key) use ($request, $redactionPlan): bool {
            if (! $col->isExportable()) {
                return false;
            }

            if ($redactionPlan !== null && $redactionPlan->isOmitted($key)) {
                return false;
            }

            $component = $col->getComponent();

            if ($component instanceof MaskedTextCell && ! $component->allowsExportUnmasked($request)) {
                return $redactionPlan !== null && $redactionPlan->allowsMaskedCell($key);
            }

            return true;
        };

        if (! $strict) {
            /** @var array<string, Column<mixed>> $exportableByKey */
            $exportableByKey = [];

            foreach ($visibleByKey as $key => $col) {
                if (! $isColumnPermitted($col, $key)) {
                    continue;
                }

                $exportableByKey[$key] = $col;
            }

            if ($requestedKeys === null) {
                return array_values($exportableByKey);
            }

            $selected = [];

            foreach ($requestedKeys as $key) {
                if (isset($exportableByKey[$key])) {
                    $selected[] = $exportableByKey[$key];
                }
            }

            return $selected;
        }

        $requested = $requestedKeys ?? [];

        if ($requested !== [] && $exportConfig !== null && ! $exportConfig->allowsColumnSelection()) {
            $defaultKeys = [];

            foreach ($visibleByKey as $key => $col) {
                if ($isColumnPermitted($col, $key)) {
                    $defaultKeys[] = $key;
                }
            }

            if ($requested !== $defaultKeys) {
                throw ValidationException::withMessages([
                    'columns' => ['Column selection is disabled for this export.'],
                ]);
            }
        }

        if ($requested === []) {
            $selected = [];

            foreach ($visibleByKey as $key => $col) {
                if (! $isColumnPermitted($col, $key)) {
                    continue;
                }

                $selected[] = $col;
            }

            if ($selected === []) {
                throw ValidationException::withMessages([
                    'columns' => ['No exportable columns are available.'],
                ]);
            }

            return $selected;
        }

        $selected = [];

        foreach ($requested as $key) {
            if (! isset($visibleByKey[$key])) {
                throw ValidationException::withMessages([
                    'columns' => ["Column [{$key}] is hidden or does not exist."],
                ]);
            }

            $col = $visibleByKey[$key];

            if (! $col->isExportable()) {
                throw ValidationException::withMessages([
                    'columns' => ["Column [{$key}] is not exportable."],
                ]);
            }

            if ($redactionPlan !== null && $redactionPlan->isOmitted($key)) {
                throw ValidationException::withMessages([
                    'columns' => ["Column [{$key}] is restricted by export redaction policy."],
                ]);
            }

            $component = $col->getComponent();

            if ($component instanceof MaskedTextCell && ! $component->allowsExportUnmasked($request)) {
                if ($redactionPlan === null || ! $redactionPlan->allowsMaskedCell($key)) {
                    throw ValidationException::withMessages([
                        'columns' => ["Sensitive column [{$key}] cannot be exported without unmasked opt-in."],
                    ]);
                }
            }

            $selected[] = $col;
        }

        return $selected;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public static function buildQueryContext(
        AbstractTable $table,
        TableConfig $config,
        TableQueryState $state,
        Request $request,
        TableBuilder $builder,
    ): TableQueryContext {
        $visibleColumns = array_values(array_filter(
            $builder->columns(),
            static fn (Column $c): bool => $c->isVisible($request),
        ));
        $visibleFilters = array_values(array_filter(
            $builder->filters(),
            static fn (Filter $f): bool => $f->isVisible($request),
        ));

        return new TableQueryContext(
            table: $table,
            config: $config,
            state: $state,
            request: $request,
            visibleColumns: $visibleColumns,
            visibleFilters: $visibleFilters,
            endpoint: 'export',
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<Column<mixed>>  $exportColumns
     * @param  list<string|int>  $rawIds
     * @param  list<string|int>  $excludedIds
     * @return EloquentBuilder<Model>
     */
    public static function buildEloquentExportQuery(
        AbstractTable $table,
        TableConfig $config,
        TableQueryContext $queryContext,
        TableQueryEngine $engine,
        array $exportColumns,
        string $scope,
        array $rawIds = [],
        array $excludedIds = [],
    ): EloquentBuilder {
        $rowKey = $config->getRowKey();

        if ($scope === 'selected') {
            $query = $table->query();
            TableQueryEngine::applyReadConnectionToBuilder($query, $config, $queryContext->request, $table);

            ExportValueExtractor::applyColumnEagerLoads($query, $exportColumns, autoLoadDotRelations: true);

            foreach ($exportColumns as $col) {
                if ($col->isRelationAggregate()) {
                    $col->applyAggregate($query);
                }
            }

            $table->beforeQuery($query, $queryContext);
            $qualifiedKey = $query->getModel()->qualifyColumn($rowKey);

            return $rawIds === []
                ? $query->whereRaw('1 = 0')
                : $query->whereIn($qualifiedKey, $rawIds);
        }

        $query = $engine->buildScopedQuery($queryContext, forListing: true);
        ExportValueExtractor::applyColumnEagerLoads($query, $exportColumns, autoLoadDotRelations: true);
        $qualifiedKey = $query->getModel()->qualifyColumn($rowKey);

        if ($excludedIds !== []) {
            $query->whereNotIn($qualifiedKey, $excludedIds);
        }

        return $query;
    }

    /**
     * @param  EloquentBuilder<Model>  $query
     * @param  list<Model>|null  $cachedPageModels
     */
    public static function countRows(
        EloquentBuilder $query,
        string $scope,
        int $page,
        int $perPage,
        ?array &$cachedPageModels = null,
        PaginationMode $paginationMode = PaginationMode::Offset,
        bool $preloadPage = false,
    ): int {
        $effectivePage = max(1, $page);
        $effectivePerPage = max(1, $perPage);

        if ($scope === 'page' && $paginationMode !== PaginationMode::None) {
            if ($preloadPage) {
                $models = (clone $query)
                    ->forPage($effectivePage, $effectivePerPage)
                    ->get();
                $cachedPageModels = $models->all();

                return count($cachedPageModels);
            }

            $total = (int) (clone $query)->setEagerLoads([])->toBase()->getCountForPagination();

            return min($effectivePerPage, max(0, $total - ($effectivePage - 1) * $effectivePerPage));
        }

        return (int) (clone $query)->setEagerLoads([])->toBase()->getCountForPagination();
    }

    /**
     * @param  EloquentBuilder<Model>  $query
     * @param  list<Column<mixed>>  $columns
     * @param  list<Model>|null  $preloadedPageModels
     * @param  Closure(int): void|null  $onChunk
     * @param  AbstractTable<mixed>|null  $table
     * @return Generator<int, list<scalar|null>>
     */
    public static function streamEloquentRows(
        EloquentBuilder $query,
        array $columns,
        string $scope,
        int $page,
        int $perPage,
        int $chunkSize,
        ?array $preloadedPageModels = null,
        ?Closure $onChunk = null,
        ?AbstractTable $table = null,
        ?TableConfig $config = null,
        ?TableQueryContext $queryContext = null,
        ?Request $request = null,
        PaginationMode $paginationMode = PaginationMode::Offset,
        ?ExportRedactionPlan $redactionPlan = null,
        ?ExportRedactionProfile $redactionProfile = null,
    ): Generator {
        $effectiveRequest = $request ?? $queryContext?->request ?? Request::create('/');

        if ($scope === 'page') {
            if ($preloadedPageModels !== null) {
                $pageModels = new EloquentCollection($preloadedPageModels);
            } else {
                $pageQuery = clone $query;

                if ($paginationMode !== PaginationMode::None) {
                    $pageQuery->forPage(max(1, $page), max(1, $perPage));
                }

                $pageModels = $pageQuery->get();
            }

            if ($pageModels->isEmpty()) {
                return;
            }

            if ($table !== null && $queryContext !== null) {
                $pageData = $table->afterPaginate($pageModels, $queryContext);
                $queryContext->withPageData($pageData);
                $table->authorizeMany($pageModels, $effectiveRequest);
            }

            foreach ($pageModels as $row) {
                yield self::extractRow($row, $columns, $effectiveRequest, $redactionPlan, $redactionProfile);
            }

            if ($onChunk !== null) {
                $onChunk($pageModels->count());
            }

            return;
        }

        $rowKey = $config !== null ? $config->getRowKey() : $query->getModel()->getKeyName();
        $qualifiedKey = $query->getModel()->qualifyColumn($rowKey);
        $effectiveChunkSize = max(1, $chunkSize);
        $lastId = null;

        do {
            $chunkQuery = (clone $query)->reorder();
            $results = $chunkQuery->forPageAfterId($effectiveChunkSize, $lastId, $qualifiedKey)->get();
            $count = $results->count();

            if ($count === 0) {
                break;
            }

            if ($table !== null && $queryContext !== null) {
                $pageData = $table->afterPaginate($results, $queryContext);
                $queryContext->withPageData($pageData);
                $table->authorizeMany($results, $effectiveRequest);
            }

            foreach ($results as $row) {
                yield self::extractRow($row, $columns, $effectiveRequest, $redactionPlan, $redactionProfile);
                $lastId = $row->getAttribute($rowKey);
            }

            if ($onChunk !== null) {
                $onChunk($count);
            }

            unset($results);
        } while ($count === $effectiveChunkSize);
    }

    /**
     * @param  DataSource<mixed>  $dataSource
     * @param  list<string|int>  $rawIds
     * @param  list<string|int>  $excludedIds
     */
    public static function countDataSourceRows(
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
     * @param  (callable(mixed, list<Column<mixed>>, Request): list<scalar|null>)|null  $extractRow
     * @param  (callable(int): void)|null  $onChunkProcessed
     * @return Generator<int, list<scalar|null>>
     */
    public static function streamDataSourceRows(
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
        ?callable $extractRow = null,
        ?callable $onChunkProcessed = null,
        ?ExportRedactionPlan $redactionPlan = null,
        ?ExportRedactionProfile $redactionProfile = null,
    ): Generator {
        $extractor = $extractRow ?? ($redactionPlan !== null
            ? static fn (mixed $row, array $cols, Request $req): array => self::extractRow($row, $cols, $req, $redactionPlan, $redactionProfile)
            : self::extractRow(...));

        if ($scope === 'selected') {
            $rows = [];

            foreach ($rawIds as $id) {
                $row = $dataSource->findRow((string) $id, $queryContext);

                if ($row !== null) {
                    $rows[] = $row;
                }
            }

            foreach (self::emitDataSourceChunks($rows, $table, $queryContext, $exportColumns, $request, $chunkSize, $extractor, $onChunkProcessed) as $outRow) {
                yield $outRow;
            }

            return;
        }

        if ($scope === 'page') {
            $rows = $dataSource->execute($queryContext)->rows->all();

            foreach (self::emitDataSourceChunks($rows, $table, $queryContext, $exportColumns, $request, max(1, count($rows)), $extractor, $onChunkProcessed) as $outRow) {
                yield $outRow;
            }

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
                foreach (self::flushDataSourceBuffer($buffer, $table, $queryContext, $exportColumns, $request, $extractor, $onChunkProcessed) as $outRow) {
                    yield $outRow;
                }
                $buffer = [];
            }
        }

        if ($buffer !== []) {
            foreach (self::flushDataSourceBuffer($buffer, $table, $queryContext, $exportColumns, $request, $extractor, $onChunkProcessed) as $outRow) {
                yield $outRow;
            }
        }
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<Column<mixed>>  $exportColumns
     * @param  list<list<scalar|null>>  $metadataHeader
     * @return array<string, mixed>
     */
    public static function buildXlsxDriverOptions(
        AbstractTable $table,
        ExportConfig $exportConfig,
        array $exportColumns,
        Request $request,
        array $metadataHeader = [],
        ?string $watermark = null,
        ?string $password = null,
        bool $sanitizeFormulas = true,
        bool $includeXlsxLookups = true,
        ?ExportRedactionPlan $redactionPlan = null,
    ): array {
        $options = [
            'metadata_header' => $metadataHeader,
            'watermark' => $watermark,
            'password' => $password,
            'sanitize_formulas' => $sanitizeFormulas,
        ];

        if ($includeXlsxLookups) {
            $columnKeys = array_map(static fn (Column $col): string => $col->getKey(), $exportColumns);
            $lookupAllowedKeys = $redactionPlan !== null
                ? array_values(array_filter(
                    $columnKeys,
                    static fn (string $k): bool => $redactionPlan->strategyFor($k) === RedactionStrategy::Allow->value,
                ))
                : $columnKeys;
            $lookupSheets = XlsxLookupSheet::resolveForColumns(
                columns: $exportColumns,
                explicitSheets: $exportConfig->resolveLookupSheets($request),
                request: $request,
                includeAutoLookups: $exportConfig->shouldIncludeRelationLookups(),
                allowedColumnKeys: $lookupAllowedKeys,
            );
            $headline = Str::headline($table->name());
            $options['sheet_name'] = $headline !== '' ? $headline : 'Data';
            $options['column_keys'] = $columnKeys;
            $options['header_row_index'] = $metadataHeader !== [] ? count($metadataHeader) + 2 : 1;

            if ($lookupSheets !== []) {
                $options['lookup_sheets'] = $lookupSheets;
            }
        }

        return $options;
    }

    /**
     * @param  list<Column<mixed>>  $columns
     * @return list<scalar|null>
     */
    public static function extractRow(
        mixed $row,
        array $columns,
        Request $request,
        ?ExportRedactionPlan $redactionPlan = null,
        ?ExportRedactionProfile $redactionProfile = null,
    ): array {
        $values = [];

        if ($redactionPlan === null) {
            foreach ($columns as $column) {
                $val = $column->formatForExport($row, $request);
                $values[] = is_scalar($val) || $val === null ? $val : json_encode($val, JSON_THROW_ON_ERROR);
            }

            return $values;
        }

        foreach ($columns as $column) {
            $key = $column->getKey();
            $strategy = $redactionPlan->strategyFor($key);
            $component = $column->getComponent();

            if ($strategy === RedactionStrategy::Allow->value) {
                if ($component instanceof MaskedTextCell && ! $component->allowsExportUnmasked($request) && $redactionPlan->allowsMaskedCell($key)) {
                    $val = ExportValueExtractor::normalize($column->extractValue($row));
                } else {
                    $val = $column->formatForExport($row, $request);
                }
            } elseif ($component instanceof MaskedTextCell) {
                $raw = $column->extractValue($row);
                $val = $strategy === RedactionStrategy::Mask->value
                    ? $component->serializeValue($raw, $row)
                    : ExportValueRedactor::apply($raw, $strategy, $row, $column, $request, $redactionPlan, $redactionProfile);
            } else {
                $raw = $column->formatForExport($row, $request);
                $val = ExportValueRedactor::apply($raw, $strategy, $row, $column, $request, $redactionPlan, $redactionProfile);
            }

            $values[] = is_scalar($val) || $val === null ? $val : json_encode($val, JSON_THROW_ON_ERROR);
        }

        return $values;
    }

    public static function normalizeFilename(string $filename, string $extension): string
    {
        $clean = str_replace(['"', "\r", "\n", '/', '\\'], '-', trim($filename));

        if ($clean === '') {
            $clean = 'export';
        }

        $suffix = '.'.strtolower(ltrim($extension, '.'));

        return str_ends_with(strtolower($clean), $suffix) ? $clean : "{$clean}{$suffix}";
    }

    /**
     * @param  list<mixed>  $rows
     * @param  AbstractTable<mixed>  $table
     * @param  list<Column<mixed>>  $exportColumns
     * @param  callable(mixed, list<Column<mixed>>, Request): list<scalar|null>  $extractRow
     * @param  (callable(int): void)|null  $onChunkProcessed
     * @return Generator<int, list<scalar|null>>
     */
    private static function emitDataSourceChunks(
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
            foreach (self::flushDataSourceBuffer($chunk, $table, $queryContext, $exportColumns, $request, $extractRow, $onChunkProcessed) as $outRow) {
                yield $outRow;
            }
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
    private static function flushDataSourceBuffer(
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
