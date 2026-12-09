<?php

declare(strict_types=1);

namespace Tabula\Exports;

use Closure;
use Generator;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use ReflectionFunction;
use ReflectionNamedType;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Contracts\DataSource;
use Tabula\Enums\PaginationMode;
use Tabula\Enums\XlsxMultiSelectMode;
use Tabula\Filters\Filter;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Support\ScalarNormalizer;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Throwable;
use Traversable;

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
    ): array {
        /** @var array<string, Column<mixed>> $visibleByKey */
        $visibleByKey = [];

        foreach ($builder->columns() as $col) {
            if ($col->isVisible($request)) {
                $visibleByKey[$col->getKey()] = $col;
            }
        }

        if (! $strict) {
            /** @var array<string, Column<mixed>> $exportableByKey */
            $exportableByKey = [];

            foreach ($visibleByKey as $key => $col) {
                if (! $col->isExportable()) {
                    continue;
                }

                $component = $col->getComponent();

                if ($component instanceof MaskedTextCell && ! $component->allowsExportUnmasked($request)) {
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
            $defaultKeys = array_keys(array_filter(
                $visibleByKey,
                static fn (Column $col): bool => $col->isExportable()
                    && (! ($col->getComponent() instanceof MaskedTextCell) || $col->getComponent()->allowsExportUnmasked($request)),
            ));

            if ($requested !== $defaultKeys) {
                throw ValidationException::withMessages([
                    'columns' => ['Column selection is disabled for this export.'],
                ]);
            }
        }

        if ($requested === []) {
            $selected = [];

            foreach ($visibleByKey as $col) {
                if (! $col->isExportable()) {
                    continue;
                }

                $component = $col->getComponent();

                if ($component instanceof MaskedTextCell && ! $component->allowsExportUnmasked($request)) {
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

            $component = $col->getComponent();

            if ($component instanceof MaskedTextCell && ! $component->allowsExportUnmasked($request)) {
                throw ValidationException::withMessages([
                    'columns' => ["Sensitive column [{$key}] cannot be exported without unmasked opt-in."],
                ]);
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
     * @param  list<XlsxChildSheet>  $childSheets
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
        array $childSheets = [],
        ?Request $request = null,
    ): EloquentBuilder {
        $rowKey = $config->getRowKey();

        if ($scope === 'selected') {
            $query = $table->query();
            TableQueryEngine::applyReadConnectionToBuilder($query, $config, $queryContext->request, $table);

            ExportValueExtractor::applyColumnEagerLoads($query, $exportColumns, autoLoadDotRelations: true);
            self::applyChildSheetEagerLoads($query, $childSheets, $request ?? $queryContext->request);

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
        self::applyChildSheetEagerLoads($query, $childSheets, $request ?? $queryContext->request);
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
                yield self::extractRow($row, $columns, $effectiveRequest);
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
                yield self::extractRow($row, $columns, $effectiveRequest);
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
    ): Generator {
        $extractor = $extractRow ?? self::extractRow(...);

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
     * @param  array<string, int>  $slotCounts
     * @param  list<array{sheet_name: string, sheet_index: int, headers: list<string>, rows: iterable<list<scalar|null>>}>  $companionSheets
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
        ?XlsxWorkbookPlanner $planner = null,
        array $slotCounts = [],
        array $companionSheets = [],
    ): array {
        $options = [
            'metadata_header' => $metadataHeader,
            'watermark' => $watermark,
            'password' => $password,
            'sanitize_formulas' => $sanitizeFormulas,
        ];

        if ($includeXlsxLookups) {
            $columnKeys = array_map(static fn (Column $col): string => $col->getKey(), $exportColumns);
            $headline = Str::headline($table->name());
            $options['sheet_name'] = $planner !== null
                ? $planner->getPrimarySheetName()
                : ($headline !== '' ? $headline : 'Data');
            $options['column_keys'] = $columnKeys;
            $options['header_row_index'] = $metadataHeader !== [] ? count($metadataHeader) + 2 : 1;
            $options['freeze_header_row'] = $exportConfig->shouldFreezeHeaderRow();
            $options['auto_filter'] = $exportConfig->shouldAutoFilter();

            if ($planner !== null) {
                $options['workbook_planner'] = $planner;
                $options['slot_counts'] = $slotCounts;

                if ($companionSheets !== []) {
                    $options['companion_sheets'] = $companionSheets;
                }

                if ($planner->getLookupSheets() !== []) {
                    $options['lookup_sheets'] = $planner->getLookupSheets();
                }
            } else {
                $lookupSheets = XlsxLookupSheet::resolveForColumns(
                    columns: $exportColumns,
                    explicitSheets: $exportConfig->resolveLookupSheets($request),
                    request: $request,
                    includeAutoLookups: $exportConfig->shouldIncludeRelationLookups(),
                    allowedColumnKeys: $columnKeys,
                );

                if ($lookupSheets !== []) {
                    $options['lookup_sheets'] = $lookupSheets;
                }
            }
        }

        return $options;
    }

    /**
     * Collect all active XlsxChildSheet definitions for an export request.
     *
     * @param  list<Column<mixed>>  $exportColumns
     * @return list<XlsxChildSheet>
     */
    public static function collectActiveChildSheets(
        ExportConfig $exportConfig,
        array $exportColumns,
        Request $request,
        ?XlsxMultiSelectMode $requestedLayout = null,
    ): array {
        $hasExplicitChildSheetOption = in_array(XlsxMultiSelectMode::ChildSheet, $exportConfig->getAllowedMultiSelectModes(), true);
        $skipConfigChildSheets = $requestedLayout !== null
            && $requestedLayout !== XlsxMultiSelectMode::ChildSheet
            && $hasExplicitChildSheetOption;

        $sheets = [];
        $seen = [];

        if (! $skipConfigChildSheets) {
            foreach ($exportConfig->resolveChildSheets($request) as $sheet) {
                $seen[$sheet->getKey()] = true;
                $sheets[] = $sheet;
            }
        }

        if ($requestedLayout === null || $requestedLayout === XlsxMultiSelectMode::ChildSheet) {
            foreach ($exportColumns as $col) {
                $colChild = $col->getExportChildSheet();

                if ($colChild !== null && ! isset($seen[$colChild->getKey()])) {
                    $seen[$colChild->getKey()] = true;
                    $sheets[] = $colChild;
                }
            }
        }

        return $sheets;
    }

    /**
     * Check CSV fallback semantics and throw HTTP 422 if csvChildSheetFallback is 'reject'.
     *
     * @param  list<Column<mixed>>  $exportColumns
     */
    public static function resolveCsvFallbackHeader(
        ExportConfig $exportConfig,
        array $exportColumns,
        Request $request,
        ?XlsxMultiSelectMode $requestedLayout = null,
    ): ?string {
        $activeChildSheets = self::collectActiveChildSheets($exportConfig, $exportColumns, $request, $requestedLayout);
        $hasMatrix = $requestedLayout === XlsxMultiSelectMode::Matrix
            || ($requestedLayout === null && $exportConfig->getMultiSelectMode() === XlsxMultiSelectMode::Matrix);

        if (! $hasMatrix && $requestedLayout === null) {
            foreach ($exportColumns as $col) {
                if ($col->getExportMatrixConfig() !== null) {
                    $hasMatrix = true;

                    break;
                }
            }
        }

        $hasChildMode = $activeChildSheets !== []
            || $requestedLayout === XlsxMultiSelectMode::ChildSheet
            || ($requestedLayout === null && $exportConfig->getMultiSelectMode() === XlsxMultiSelectMode::ChildSheet);

        if ($hasChildMode && $exportConfig->getCsvChildSheetFallback() === 'reject') {
            throw ValidationException::withMessages([
                'format' => ['CSV export does not support multi-sheet child exports. Please select Excel (.xlsx).'],
            ]);
        }

        if (($hasChildMode || $hasMatrix) && $exportConfig->getCsvChildSheetFallback() === 'delimited') {
            return 'delimited';
        }

        return null;
    }

    /**
     * Prepare headers, streaming row iterable, driver options, and disk spools for sync or queued exports.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  list<Column<mixed>>  $exportColumns
     * @param  list<string|int>  $rawIds
     * @param  list<string|int>  $excludedIds
     * @param  EloquentBuilder<Model>|null  $query
     * @param  list<Model>|null  $preloadedPageModels
     * @param  list<list<scalar|null>>  $metadataHeader
     * @param  Closure(int): void|null  $onChunkProcessed
     * @return array{
     *     headers: list<string>,
     *     rows: iterable<list<scalar|null>>,
     *     driver_options: array<string, mixed>,
     *     spools: list<XlsxSpoolBuffer>,
     *     csv_fallback: string|null,
     * }
     */
    public static function prepareWorkbookExport(
        AbstractTable $table,
        TableConfig $config,
        ExportConfig $exportConfig,
        TableQueryContext $queryContext,
        array $exportColumns,
        Request $request,
        string $format,
        string $scope,
        array $rawIds,
        array $excludedIds,
        ?EloquentBuilder $query,
        ?array $preloadedPageModels,
        int $chunkSize,
        ?XlsxMultiSelectMode $requestedLayout = null,
        array $metadataHeader = [],
        ?string $watermark = null,
        ?string $password = null,
        bool $sanitizeFormulas = true,
        ?Closure $onChunkProcessed = null,
    ): array {
        $normalizedFormat = strtolower($format);
        $csvFallback = null;

        if ($normalizedFormat === 'csv') {
            $csvFallback = self::resolveCsvFallbackHeader($exportConfig, $exportColumns, $request, $requestedLayout);

            if ($exportConfig->getCsvChildSheetFallback() === 'delimited') {
                $existingKeys = [];

                foreach ($exportColumns as $col) {
                    $existingKeys[$col->getKey()] = true;
                }

                foreach ($exportConfig->resolveChildSheets($request) as $childSheet) {
                    if ($childSheet->isSimpleValuesSheet() && ! isset($existingKeys[$childSheet->getKey()])) {
                        $attr = $childSheet->getRelation().'.*.'.$childSheet->getSimpleValueAttribute();
                        $exportColumns[] = Column::make($childSheet->getKey(), $childSheet->getLabel())->attribute($attr);
                        $existingKeys[$childSheet->getKey()] = true;

                        if ($query !== null) {
                            self::applyChildSheetEagerLoads($query, [$childSheet], $request);
                        }
                    }
                }
            }
        }

        $planner = XlsxWorkbookPlanner::planExport(
            table: $table,
            tableConfig: $config,
            exportConfig: $exportConfig,
            exportColumns: $exportColumns,
            request: $request,
            requestedLayout: $requestedLayout,
            format: $normalizedFormat,
        );

        $customDataSource = $table->dataSource();

        if (! $planner->hasSlotColumns() && ! $planner->hasCompanionSheets()) {
            $headers = array_map(static fn (Column $col): string => $col->getLabel(), $exportColumns);
            $rows = $customDataSource !== null
                ? self::streamDataSourceRows(
                    dataSource: $customDataSource,
                    table: $table,
                    config: $config,
                    queryContext: $queryContext,
                    scope: $scope,
                    rawIds: $rawIds,
                    excludedIds: $excludedIds,
                    exportColumns: $exportColumns,
                    request: $request,
                    chunkSize: $chunkSize,
                    onChunkProcessed: $onChunkProcessed,
                )
                : self::streamEloquentRows(
                    query: $query,
                    columns: $exportColumns,
                    scope: $scope,
                    page: $queryContext->state->page,
                    perPage: $queryContext->state->perPage,
                    chunkSize: $chunkSize,
                    preloadedPageModels: $preloadedPageModels,
                    onChunk: $onChunkProcessed,
                    table: $table,
                    config: $config,
                    queryContext: $queryContext,
                    request: $request,
                    paginationMode: $config->getPaginationMode(),
                );

            $driverOptions = self::buildXlsxDriverOptions(
                table: $table,
                exportConfig: $exportConfig,
                exportColumns: $exportColumns,
                request: $request,
                metadataHeader: $metadataHeader,
                watermark: $watermark,
                password: $password,
                sanitizeFormulas: $sanitizeFormulas,
                includeXlsxLookups: $normalizedFormat === 'xlsx',
                planner: $normalizedFormat === 'xlsx' ? $planner : null,
            );

            return [
                'headers' => $headers,
                'rows' => $rows,
                'driver_options' => $driverOptions,
                'spools' => [],
                'csv_fallback' => $csvFallback,
            ];
        }

        /** @var list<XlsxSpoolBuffer> $allSpools */
        $allSpools = [];
        /** @var array<int, XlsxSpoolBuffer> $childSpools */
        $childSpools = [];
        /** @var array<int, XlsxSpoolBuffer> $matrixSpools */
        $matrixSpools = [];

        try {
            foreach ($planner->getChildSheetPlans() as $plan) {
                $spool = new XlsxSpoolBuffer;
                $childSpools[$plan['sheet_index']] = $spool;
                $allSpools[] = $spool;
            }

            foreach ($planner->getMatrixSheetPlans() as $plan) {
                $spool = new XlsxSpoolBuffer;
                $matrixSpools[$plan['sheet_index']] = $spool;
                $allSpools[] = $spool;
            }

            $needsPrimarySpool = $planner->hasAutoExpandSlots() || self::hasOverflowErrorSlot($planner);
            $primaryColumnsByKey = [];

            foreach ($exportColumns as $col) {
                $primaryColumnsByKey[$col->getKey()] = $col;
            }

            if ($needsPrimarySpool) {
                $primarySpool = new XlsxSpoolBuffer;
                $allSpools[] = $primarySpool;
                /** @var array<string, int> $observedMaxSlots */
                $observedMaxSlots = [];

                $chunkStream = $customDataSource !== null
                    ? self::streamDataSourceModelChunks($customDataSource, $table, $config, $queryContext, $scope, $rawIds, $excludedIds, $chunkSize)
                    : self::streamEloquentModelChunks($query, $scope, $queryContext->state->page, $queryContext->state->perPage, $chunkSize, $preloadedPageModels, $table, $config, $queryContext, $request, $config->getPaginationMode());

                foreach ($chunkStream as $chunkModels) {
                    $prefetchedChildLookups = self::prefetchChildSheetLookupsForChunk($chunkModels, $planner->getChildSheetPlans(), $request);

                    foreach ($chunkModels as $row) {
                        $extracted = self::extractWorkbookPrimaryRow($row, $planner, $request, $observedMaxSlots);
                        $primarySpool->append($extracted);

                        self::appendCompanionRowsForParent(
                            row: $row,
                            planner: $planner,
                            primaryColumnsByKey: $primaryColumnsByKey,
                            childSpools: $childSpools,
                            matrixSpools: $matrixSpools,
                            prefetchedChildLookups: $prefetchedChildLookups,
                            request: $request,
                        );
                    }

                    if ($onChunkProcessed !== null) {
                        $onChunkProcessed(count($chunkModels));
                    }
                }

                $slotCounts = $planner->resolveFinalSlotCounts($observedMaxSlots);

                foreach ($planner->getPrimaryEntries() as $entry) {
                    if ($entry['mode'] === XlsxMultiSelectMode::Slots && $entry['slot_config']?->overflow === 'error') {
                        $colKey = $entry['key'];
                        $observed = $observedMaxSlots[$colKey] ?? 0;
                        $limit = $slotCounts[$colKey] ?? 1;

                        if ($observed > $limit) {
                            throw ValidationException::withMessages([
                                $colKey => ["Column [{$entry['label']}] has {$observed} values, exceeding maximum {$limit} slots."],
                            ]);
                        }
                    }
                }

                $headers = $planner->buildPrimaryHeaders($slotCounts);
                $rows = (static function () use ($primarySpool, $planner, $slotCounts): Generator {
                    foreach ($primarySpool->iterate() as $rawRow) {
                        yield $planner->expandPrimaryRow($rawRow, $slotCounts);
                    }
                })();
            } else {
                $slotCounts = $planner->resolveFinalSlotCounts([]);
                $headers = $planner->buildPrimaryHeaders($slotCounts);

                $rows = (static function () use (
                    $customDataSource,
                    $table,
                    $config,
                    $queryContext,
                    $scope,
                    $rawIds,
                    $excludedIds,
                    $chunkSize,
                    $query,
                    $preloadedPageModels,
                    $request,
                    $planner,
                    $slotCounts,
                    $primaryColumnsByKey,
                    $childSpools,
                    $matrixSpools,
                    $onChunkProcessed,
                ): Generator {
                    $chunkStream = $customDataSource !== null
                        ? self::streamDataSourceModelChunks($customDataSource, $table, $config, $queryContext, $scope, $rawIds, $excludedIds, $chunkSize)
                        : self::streamEloquentModelChunks($query, $scope, $queryContext->state->page, $queryContext->state->perPage, $chunkSize, $preloadedPageModels, $table, $config, $queryContext, $request, $config->getPaginationMode());

                    foreach ($chunkStream as $chunkModels) {
                        $prefetchedChildLookups = self::prefetchChildSheetLookupsForChunk($chunkModels, $planner->getChildSheetPlans(), $request);

                        foreach ($chunkModels as $row) {
                            $dummyMax = [];
                            $extracted = self::extractWorkbookPrimaryRow($row, $planner, $request, $dummyMax);
                            self::appendCompanionRowsForParent(
                                row: $row,
                                planner: $planner,
                                primaryColumnsByKey: $primaryColumnsByKey,
                                childSpools: $childSpools,
                                matrixSpools: $matrixSpools,
                                prefetchedChildLookups: $prefetchedChildLookups,
                                request: $request,
                            );

                            yield $planner->expandPrimaryRow($extracted, $slotCounts);
                        }

                        if ($onChunkProcessed !== null) {
                            $onChunkProcessed(count($chunkModels));
                        }
                    }
                })();
            }

            $companionSheetsOption = [];

            foreach ($planner->getChildSheetPlans() as $plan) {
                $sheetIndex = $plan['sheet_index'];
                $companionSheetsOption[] = [
                    'sheet_name' => $plan['child_sheet']->getSheetName(),
                    'sheet_index' => $sheetIndex,
                    'headers' => $plan['headers'],
                    'rows' => $childSpools[$sheetIndex]->iterate(),
                ];
            }

            foreach ($planner->getMatrixSheetPlans() as $plan) {
                $sheetIndex = $plan['sheet_index'];
                $companionSheetsOption[] = [
                    'sheet_name' => $plan['matrix_config']->sheetName,
                    'sheet_index' => $sheetIndex,
                    'headers' => $plan['headers'],
                    'rows' => $matrixSpools[$sheetIndex]->iterate(),
                ];
            }

            usort($companionSheetsOption, static fn (array $a, array $b): int => $a['sheet_index'] <=> $b['sheet_index']);

            $driverOptions = self::buildXlsxDriverOptions(
                table: $table,
                exportConfig: $exportConfig,
                exportColumns: $exportColumns,
                request: $request,
                metadataHeader: $metadataHeader,
                watermark: $watermark,
                password: $password,
                sanitizeFormulas: $sanitizeFormulas,
                includeXlsxLookups: $normalizedFormat === 'xlsx',
                planner: $normalizedFormat === 'xlsx' ? $planner : null,
                slotCounts: $slotCounts,
                companionSheets: $companionSheetsOption,
            );

            return [
                'headers' => $headers,
                'rows' => $rows,
                'driver_options' => $driverOptions,
                'spools' => $allSpools,
                'csv_fallback' => $csvFallback,
            ];
        } catch (Throwable $e) {
            foreach ($allSpools as $spool) {
                $spool->cleanup();
            }

            throw $e;
        }
    }

    /**
     * @param  EloquentBuilder<Model>  $query
     * @param  list<XlsxChildSheet>  $childSheets
     */
    private static function applyChildSheetEagerLoads(EloquentBuilder $query, array $childSheets, Request $request): void
    {
        if ($childSheets === []) {
            return;
        }

        $rootModel = $query->getModel();
        $existing = $query->getEagerLoads();
        $toAdd = [];

        foreach ($childSheets as $sheet) {
            $relation = $sheet->getRelation();

            if ($relation === '' || isset($existing[$relation]) || ! Column::isSafeRelationMethod($rootModel, $relation)) {
                continue;
            }

            $scope = $sheet->getExportQuery();

            if ($scope !== null) {
                $toAdd[$relation] = static function (Relation $rel) use ($scope, $request): void {
                    $scope($rel->getQuery(), $request);
                };
            } else {
                $toAdd[] = $relation;
            }
        }

        if ($toAdd !== []) {
            $query->with($toAdd);
        }
    }

    private static function hasOverflowErrorSlot(XlsxWorkbookPlanner $planner): bool
    {
        foreach ($planner->getPrimaryEntries() as $entry) {
            if ($entry['mode'] === XlsxMultiSelectMode::Slots && $entry['slot_config']?->overflow === 'error') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  EloquentBuilder<Model>  $query
     * @param  list<Model>|null  $preloadedPageModels
     * @param  AbstractTable<mixed>|null  $table
     * @return Generator<int, list<Model>>
     */
    private static function streamEloquentModelChunks(
        EloquentBuilder $query,
        string $scope,
        int $page,
        int $perPage,
        int $chunkSize,
        ?array $preloadedPageModels,
        ?AbstractTable $table,
        ?TableConfig $config,
        ?TableQueryContext $queryContext,
        Request $request,
        PaginationMode $paginationMode,
    ): Generator {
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
                $table->authorizeMany($pageModels, $request);
            }

            yield $pageModels->all();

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
                $table->authorizeMany($results, $request);
            }

            foreach ($results as $model) {
                $lastId = $model->getAttribute($rowKey);
            }

            yield $results->all();

            unset($results);
        } while ($count === $effectiveChunkSize);
    }

    /**
     * @param  DataSource<mixed>  $dataSource
     * @param  AbstractTable<mixed>  $table
     * @param  list<string|int>  $rawIds
     * @param  list<string|int>  $excludedIds
     * @return Generator<int, list<mixed>>
     */
    private static function streamDataSourceModelChunks(
        DataSource $dataSource,
        AbstractTable $table,
        TableConfig $config,
        TableQueryContext $queryContext,
        string $scope,
        array $rawIds,
        array $excludedIds,
        int $chunkSize,
    ): Generator {
        $request = $queryContext->request;

        if ($scope === 'selected') {
            $rows = [];

            foreach ($rawIds as $id) {
                $row = $dataSource->findRow((string) $id, $queryContext);

                if ($row !== null) {
                    $rows[] = $row;
                }
            }

            foreach (array_chunk($rows, max(1, $chunkSize)) as $chunk) {
                $collection = new Collection($chunk);
                $table->afterPaginate($collection, $queryContext);
                $table->authorizeMany($collection, $request);
                yield $collection->all();
            }

            return;
        }

        if ($scope === 'page') {
            $rows = $dataSource->execute($queryContext)->rows->all();

            if ($rows !== []) {
                $collection = new Collection($rows);
                $table->afterPaginate($collection, $queryContext);
                $table->authorizeMany($collection, $request);
                yield $collection->all();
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
                $collection = new Collection($buffer);
                $table->afterPaginate($collection, $queryContext);
                $table->authorizeMany($collection, $request);
                yield $collection->all();
                $buffer = [];
            }
        }

        if ($buffer !== []) {
            $collection = new Collection($buffer);
            $table->afterPaginate($collection, $queryContext);
            $table->authorizeMany($collection, $request);
            yield $collection->all();
        }
    }

    /**
     * @param  array<string, int>  $observedMaxSlots
     * @return list<mixed>
     */
    private static function extractWorkbookPrimaryRow(
        mixed $row,
        XlsxWorkbookPlanner $planner,
        Request $request,
        array &$observedMaxSlots,
    ): array {
        $extracted = [];

        foreach ($planner->getPrimaryEntries() as $entry) {
            /** @var Column<mixed> $column */
            $column = $entry['column'];

            if ($entry['mode'] === XlsxMultiSelectMode::Slots && $entry['slot_config'] !== null) {
                $vals = $column->extractExportValues($row, $request);

                if (! $entry['slot_config']->allowDuplicates) {
                    $vals = array_values(array_unique($vals));
                }

                $colKey = $entry['key'];
                $observedMaxSlots[$colKey] = max($observedMaxSlots[$colKey] ?? 0, count($vals));
                $extracted[] = $vals;

                continue;
            }

            $val = $column->formatForExport($row, $request);
            $extracted[] = is_scalar($val) || $val === null ? $val : json_encode($val, JSON_THROW_ON_ERROR);
        }

        return $extracted;
    }

    /**
     * @param  list<mixed>  $parentRows
     * @param  list<array{sheet_index: int, child_sheet: XlsxChildSheet, parent_key_column: string, parent_key_header: string, headers: list<string>, column_lookups: array<int, XlsxLookupSheet>}>  $childSheetPlans
     * @return array<int, array<string, array<string, scalar|null>>>
     */
    private static function prefetchChildSheetLookupsForChunk(
        array $parentRows,
        array $childSheetPlans,
        Request $request,
    ): array {
        if ($parentRows === [] || $childSheetPlans === []) {
            return [];
        }

        $prefetched = [];

        foreach ($childSheetPlans as $plan) {
            $sheetIdx = $plan['sheet_index'];
            $childSheet = $plan['child_sheet'];
            $relation = $childSheet->getRelation();

            /** @var list<Model> $childModels */
            $childModels = [];

            foreach ($parentRows as $parent) {
                $children = self::readParentRelationChildren($parent, $relation);

                foreach ($children as $child) {
                    if ($child instanceof Model) {
                        $childModels[] = $child;
                    }
                }
            }

            if ($childModels === []) {
                continue;
            }

            $childProto = $childModels[0];

            foreach ($childSheet->getColumns() as $childCol) {
                $spec = $childCol->getBelongsToSpec();

                if ($spec === null) {
                    continue;
                }

                $fkCol = $childCol->resolveBelongsToForeignKey($childProto);

                if ($fkCol === null) {
                    continue;
                }

                $fkValues = [];

                foreach ($childModels as $child) {
                    $rawFk = $child->getAttribute($fkCol);
                    $norm = ScalarNormalizer::toNullableString($rawFk);

                    if ($norm !== null) {
                        $fkValues[$norm] = $rawFk;
                    }
                }

                if ($fkValues === []) {
                    continue;
                }

                /** @var class-string<Model> $targetClass */
                $targetClass = $spec->modelClass;
                $targetProto = new $targetClass;
                $ownerKey = $targetProto->getKeyName();
                $colAttr = $childCol->getAttribute();
                $prefetched[$sheetIdx][$colAttr] = [];

                foreach (array_chunk(array_values($fkValues), 500) as $batch) {
                    $q = $targetClass::query();

                    if ($spec->scope !== null) {
                        self::invokeRelationScope($spec->scope, $q, $request);
                    }

                    $records = $q->whereIn($targetProto->qualifyColumn($ownerKey), $batch)
                        ->select([
                            $targetProto->qualifyColumn($ownerKey),
                            $targetProto->qualifyColumn($spec->lookupColumn),
                        ])
                        ->get();

                    foreach ($records as $rec) {
                        $idNorm = ScalarNormalizer::toNullableString($rec->getAttribute($ownerKey));

                        if ($idNorm !== null) {
                            $val = ScalarNormalizer::enumValue($rec->getAttribute($spec->lookupColumn));
                            $prefetched[$sheetIdx][$colAttr][$idNorm] = is_scalar($val) ? $val : null;
                        }
                    }
                }
            }
        }

        return $prefetched;
    }

    /**
     * @param  array<string, Column<mixed>>  $primaryColumnsByKey
     * @param  array<int, XlsxSpoolBuffer>  $childSpools
     * @param  array<int, XlsxSpoolBuffer>  $matrixSpools
     * @param  array<int, array<string, array<string, scalar|null>>>  $prefetchedChildLookups
     */
    private static function appendCompanionRowsForParent(
        mixed $row,
        XlsxWorkbookPlanner $planner,
        array $primaryColumnsByKey,
        array $childSpools,
        array $matrixSpools,
        array $prefetchedChildLookups,
        Request $request,
    ): void {
        foreach ($planner->getChildSheetPlans() as $plan) {
            $sheetIdx = $plan['sheet_index'];
            $childSheet = $plan['child_sheet'];
            $parentKeyVal = self::extractParentKeyValue($row, $plan['parent_key_column'], $primaryColumnsByKey, $request);
            $children = self::readParentRelationChildren($row, $childSheet->getRelation());

            if ($children === []) {
                continue;
            }

            $childCols = $childSheet->getColumns();
            $firstChild = $children[0];
            $resolvedFks = [];

            if ($firstChild instanceof Model) {
                foreach ($childCols as $cCol) {
                    $resolvedFks[$cCol->getAttribute()] = $cCol->resolveBelongsToForeignKey($firstChild);
                }
            }

            foreach ($children as $child) {
                $rowOut = [$parentKeyVal];

                foreach ($childCols as $cCol) {
                    $attr = $cCol->getAttribute();
                    $val = $cCol->extractExportValue(
                        child: $child,
                        parent: $row,
                        request: $request,
                        prefetchedLookupByFk: $prefetchedChildLookups[$sheetIdx][$attr] ?? null,
                        resolvedForeignKey: $resolvedFks[$attr] ?? null,
                    );
                    $rowOut[] = is_scalar($val) || $val === null ? $val : json_encode($val, JSON_THROW_ON_ERROR);
                }

                $childSpools[$sheetIdx]->append($rowOut);
            }
        }

        foreach ($planner->getMatrixSheetPlans() as $plan) {
            $sheetIdx = $plan['sheet_index'];
            /** @var XlsxMatrixConfig $matrixCfg */
            $matrixCfg = $plan['matrix_config'];
            /** @var Column<mixed> $column */
            $column = $plan['column'];
            $parentKeyVal = self::extractParentKeyValue($row, $plan['parent_key_column'], $primaryColumnsByKey, $request);
            $selected = array_flip($column->extractExportValues($row, $request));

            $rowOut = [$parentKeyVal];

            foreach ($plan['options'] as $opt) {
                $rowOut[] = isset($selected[$opt]) ? $matrixCfg->checkedValue : $matrixCfg->uncheckedValue;
            }

            $matrixSpools[$sheetIdx]->append($rowOut);
        }
    }

    /**
     * @param  array<string, Column<mixed>>  $primaryColumnsByKey
     */
    private static function extractParentKeyValue(
        mixed $row,
        string $parentKeyColumn,
        array $primaryColumnsByKey,
        Request $request,
    ): string|int|float|bool|null {
        if (isset($primaryColumnsByKey[$parentKeyColumn])) {
            $formatted = $primaryColumnsByKey[$parentKeyColumn]->formatForExport($row, $request);

            return is_scalar($formatted) || $formatted === null ? $formatted : json_encode($formatted, JSON_THROW_ON_ERROR);
        }

        $raw = ScalarNormalizer::enumValue(data_get($row, $parentKeyColumn));

        return is_scalar($raw) || $raw === null ? $raw : json_encode($raw, JSON_THROW_ON_ERROR);
    }

    /**
     * @return list<mixed>
     */
    private static function readParentRelationChildren(mixed $parent, string $relation): array
    {
        if ($parent instanceof Model) {
            if (! Column::isSafeRelationMethod($parent, $relation)) {
                return [];
            }

            $value = $parent->relationLoaded($relation)
                ? $parent->getRelation($relation)
                : $parent->getRelationValue($relation);
        } else {
            $value = data_get($parent, $relation);
        }

        if ($value === null) {
            return [];
        }

        if ($value instanceof Model || (is_array($value) && ! array_is_list($value))) {
            return [$value];
        }

        if ($value instanceof Traversable) {
            return iterator_to_array($value, false);
        }

        return is_array($value) ? array_values($value) : [];
    }

    private static function invokeRelationScope(Closure $scope, mixed $query, Request $request): void
    {
        $params = (new ReflectionFunction($scope))->getParameters();

        if (count($params) <= 1) {
            $scope($query);

            return;
        }

        $secondType = $params[1]->getType();

        if ($secondType instanceof ReflectionNamedType && ! is_a($request, $secondType->getName())) {
            $scope($query);

            return;
        }

        $scope($query, $request);
    }

    /**
     * @param  list<Column<mixed>>  $columns
     * @return list<scalar|null>
     */
    public static function extractRow(mixed $row, array $columns, Request $request): array
    {
        $values = [];

        foreach ($columns as $column) {
            $val = $column->formatForExport($row, $request);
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
