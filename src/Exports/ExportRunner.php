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
use Tabula\Components\Cells\SelectCell;
use Tabula\Components\Cells\TagListCell;
use Tabula\Contracts\DataSource;
use Tabula\Enums\PaginationMode;
use Tabula\Enums\RedactionStrategy;
use Tabula\Enums\XlsxMultiSelectMode;
use Tabula\Exports\Governance\ExportRedactionPlan;
use Tabula\Exports\Governance\ExportRedactionProfile;
use Tabula\Exports\Governance\ExportValueRedactor;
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
        ?ExportRedactionPlan $redactionPlan = null,
    ): array {
        /** @var array<string, Column<mixed>> $visibleByKey */
        $visibleByKey = [];

        foreach ($builder->columns() as $col) {
            if ($col->isVisible($request)) {
                $visibleByKey[$col->getKey()] = $col;
            }
        }

        $allColumnsByKey = XlsxWorkbookPlanner::indexColumnsByKey($builder->columns());

        $isChildRedactedToOmit = static function (Column $col) use ($allColumnsByKey, $request, $redactionPlan): bool {
            if ($col->getExportChildSheet() === null) {
                return false;
            }

            $resolved = XlsxWorkbookPlanner::resolveOwningColumnChildRedaction($col, $allColumnsByKey, $request, $redactionPlan);

            return $resolved['strategy'] === RedactionStrategy::Omit->value || $resolved['all_children_omitted'];
        };

        $isColumnPermitted = static function (Column $col, string $key) use ($request, $redactionPlan, $isChildRedactedToOmit): bool {
            if (! $col->isExportable()) {
                return false;
            }

            if (($redactionPlan !== null && $redactionPlan->isOmitted($key)) || $isChildRedactedToOmit($col)) {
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

            if (($redactionPlan !== null && $redactionPlan->isOmitted($key)) || $isChildRedactedToOmit($col)) {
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
        ?ExportRedactionPlan $redactionPlan = null,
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
     * @param  AbstractTable<mixed>|null  $table
     * @param  list<Column<mixed>>|null  $allColumns
     * @return list<XlsxChildSheet>
     */
    public static function collectActiveChildSheets(
        ExportConfig $exportConfig,
        array $exportColumns,
        Request $request,
        ?XlsxMultiSelectMode $requestedLayout = null,
        ?ExportRedactionPlan $redactionPlan = null,
        ?AbstractTable $table = null,
        ?TableConfig $tableConfig = null,
        ?array $allColumns = null,
    ): array {
        $hasExplicitChildSheetOption = in_array(XlsxMultiSelectMode::ChildSheet, $exportConfig->getAllowedMultiSelectModes(), true);
        $skipConfigChildSheets = $requestedLayout !== null
            && $requestedLayout !== XlsxMultiSelectMode::ChildSheet
            && $hasExplicitChildSheetOption;

        $effectiveConfig = $tableConfig ?? $table?->resolveConfig() ?? TableConfig::make();
        $resolvedAllColumns = $allColumns ?? ($table !== null ? TableBuilder::resolve($table, $effectiveConfig, $request)->columns() : []);
        $allColumnsByKey = XlsxWorkbookPlanner::indexColumnsByKey($resolvedAllColumns, $exportColumns);
        $defaultParentKey = XlsxWorkbookPlanner::resolveDefaultParentKey($exportColumns, $effectiveConfig, $table?->import());

        $sheets = [];
        $seen = [];

        if (! $skipConfigChildSheets) {
            foreach ($exportConfig->resolveChildSheets($request) as $sheet) {
                $filtered = XlsxWorkbookPlanner::filterActiveChildSheet(
                    childSheet: $sheet,
                    allColumnsByKey: $allColumnsByKey,
                    defaultParentKey: $defaultParentKey,
                    request: $request,
                    redactionPlan: $redactionPlan,
                );

                if ($filtered !== null) {
                    $seen[$filtered->getKey()] = true;
                    $sheets[] = $filtered;
                }
            }
        }

        if ($requestedLayout === null || $requestedLayout === XlsxMultiSelectMode::ChildSheet) {
            foreach ($exportColumns as $col) {
                $colChild = $col->getExportChildSheet();

                if ($colChild === null || isset($seen[$colChild->getKey()])) {
                    continue;
                }

                $childRedaction = XlsxWorkbookPlanner::resolveOwningColumnChildRedaction(
                    column: $col,
                    allColumnsByKey: $allColumnsByKey,
                    request: $request,
                    redactionPlan: $redactionPlan,
                );

                if (
                    $childRedaction['strategy'] !== RedactionStrategy::Allow->value
                    || $childRedaction['has_non_allow_non_omit_child']
                    || $childRedaction['all_children_omitted']
                ) {
                    continue;
                }

                if (
                    $redactionPlan !== null
                    && (
                        $redactionPlan->strategyFor($col->getKey()) !== RedactionStrategy::Allow->value
                        || $redactionPlan->strategyFor($colChild->getKey()) !== RedactionStrategy::Allow->value
                    )
                ) {
                    continue;
                }

                $filtered = XlsxWorkbookPlanner::filterActiveChildSheet(
                    childSheet: $colChild,
                    allColumnsByKey: $allColumnsByKey,
                    defaultParentKey: $defaultParentKey,
                    request: $request,
                    redactionPlan: $redactionPlan,
                );

                if ($filtered !== null) {
                    $seen[$filtered->getKey()] = true;
                    $sheets[] = $filtered;
                }
            }
        }

        return $sheets;
    }

    /**
     * Check CSV fallback semantics and throw HTTP 422 if csvChildSheetFallback is 'reject'.
     *
     * @param  list<Column<mixed>>  $exportColumns
     * @param  AbstractTable<mixed>|null  $table
     * @param  list<Column<mixed>>|null  $allColumns
     */
    public static function resolveCsvFallbackHeader(
        ExportConfig $exportConfig,
        array $exportColumns,
        Request $request,
        ?XlsxMultiSelectMode $requestedLayout = null,
        ?ExportRedactionPlan $redactionPlan = null,
        ?AbstractTable $table = null,
        ?TableConfig $tableConfig = null,
        ?array $allColumns = null,
    ): ?string {
        $activeChildSheets = self::collectActiveChildSheets(
            $exportConfig,
            $exportColumns,
            $request,
            $requestedLayout,
            $redactionPlan,
            $table,
            $tableConfig,
            $allColumns,
        );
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
        ?ExportRedactionPlan $redactionPlan = null,
        ?ExportRedactionProfile $redactionProfile = null,
    ): array {
        $normalizedFormat = strtolower($format);
        $csvFallback = null;
        $builderColumns = TableBuilder::resolve($table, $config, $request)->columns();
        $allColumnsByKey = XlsxWorkbookPlanner::indexColumnsByKey($builderColumns, $exportColumns);
        $exportColumns = array_values(array_filter(
            $exportColumns,
            static function (Column $col) use ($redactionPlan, $allColumnsByKey, $request): bool {
                if ($redactionPlan !== null && $redactionPlan->isOmitted($col->getKey())) {
                    return false;
                }

                if ($col->getExportChildSheet() !== null) {
                    $childRedaction = XlsxWorkbookPlanner::resolveOwningColumnChildRedaction(
                        column: $col,
                        allColumnsByKey: $allColumnsByKey,
                        request: $request,
                        redactionPlan: $redactionPlan,
                    );

                    if ($childRedaction['strategy'] === RedactionStrategy::Omit->value || $childRedaction['all_children_omitted']) {
                        return false;
                    }
                }

                return true;
            },
        ));
        $defaultParentKey = XlsxWorkbookPlanner::resolveDefaultParentKey($exportColumns, $config, $table->import());

        if ($normalizedFormat === 'csv') {
            $csvFallback = self::resolveCsvFallbackHeader(
                $exportConfig,
                $exportColumns,
                $request,
                $requestedLayout,
                $redactionPlan,
                $table,
                $config,
                array_values($allColumnsByKey),
            );

            if ($exportConfig->getCsvChildSheetFallback() === 'delimited') {
                $existingKeys = [];

                foreach ($exportColumns as $col) {
                    $existingKeys[$col->getKey()] = true;
                }

                foreach ($exportConfig->resolveChildSheets($request) as $childSheet) {
                    $sheetKey = $childSheet->getKey();

                    if (! $childSheet->isSimpleValuesSheet() || isset($existingKeys[$sheetKey]) || isset($allColumnsByKey[$sheetKey])) {
                        continue;
                    }

                    $parentKeyColumn = $childSheet->getParentKeyColumn() ?? $defaultParentKey;

                    if (! XlsxWorkbookPlanner::isParentKeyAllowedForExport($parentKeyColumn, $allColumnsByKey, $request, $redactionPlan)) {
                        continue;
                    }

                    $filteredSheet = XlsxWorkbookPlanner::filterActiveChildSheet(
                        childSheet: $childSheet,
                        allColumnsByKey: $allColumnsByKey,
                        defaultParentKey: $defaultParentKey,
                        request: $request,
                        redactionPlan: $redactionPlan,
                    );

                    if ($filteredSheet === null || ! $filteredSheet->isSimpleValuesSheet()) {
                        continue;
                    }

                    $simpleAttr = $filteredSheet->getSimpleValueAttribute();

                    if ($simpleAttr === null || $simpleAttr === '') {
                        continue;
                    }

                    $resolvedRedaction = XlsxWorkbookPlanner::resolveChildColumnRedaction(
                        sheetKey: $sheetKey,
                        attribute: $simpleAttr,
                        allColumnsByKey: $allColumnsByKey,
                        request: $request,
                        redactionPlan: $redactionPlan,
                    );
                    $strategy = $resolvedRedaction['strategy'];

                    if ($strategy === RedactionStrategy::Omit->value) {
                        continue;
                    }

                    $attr = $filteredSheet->getRelation().'.*.'.$simpleAttr;
                    $syntheticCol = Column::make($sheetKey, $filteredSheet->getLabel())->attribute($attr);

                    if ($strategy !== RedactionStrategy::Allow->value) {
                        if ($redactionPlan !== null) {
                            $redactionPlan = $redactionPlan->withColumnStrategy($sheetKey, $strategy, $resolvedRedaction['rule_key']);
                        }

                        if ($strategy === 'custom') {
                            $closure = $redactionProfile?->getColumnRedactor($resolvedRedaction['rule_key'])
                                ?? $redactionProfile?->getColumnRedactor($sheetKey);

                            if ($closure instanceof Closure) {
                                $syntheticCol->exportRedaction($closure);
                            }
                        }
                    }

                    $exportColumns[] = $syntheticCol;
                    $existingKeys[$sheetKey] = true;

                    if ($query !== null) {
                        self::applyChildSheetEagerLoads($query, [$filteredSheet], $request);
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
            redactionPlan: $redactionPlan,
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
                    redactionPlan: $redactionPlan,
                    redactionProfile: $redactionProfile,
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
                    redactionPlan: $redactionPlan,
                    redactionProfile: $redactionProfile,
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
                redactionPlan: $redactionPlan,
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
                        $extracted = self::extractWorkbookPrimaryRow(
                            $row,
                            $planner,
                            $request,
                            $observedMaxSlots,
                            $redactionPlan,
                            $redactionProfile,
                        );
                        $primarySpool->append($extracted);

                        self::appendCompanionRowsForParent(
                            row: $row,
                            planner: $planner,
                            primaryColumnsByKey: $primaryColumnsByKey,
                            childSpools: $childSpools,
                            matrixSpools: $matrixSpools,
                            prefetchedChildLookups: $prefetchedChildLookups,
                            request: $request,
                            redactionPlan: $redactionPlan,
                            redactionProfile: $redactionProfile,
                            allColumnsByKey: $allColumnsByKey,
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
                    $redactionPlan,
                    $redactionProfile,
                    $allColumnsByKey,
                ): Generator {
                    $chunkStream = $customDataSource !== null
                        ? self::streamDataSourceModelChunks($customDataSource, $table, $config, $queryContext, $scope, $rawIds, $excludedIds, $chunkSize)
                        : self::streamEloquentModelChunks($query, $scope, $queryContext->state->page, $queryContext->state->perPage, $chunkSize, $preloadedPageModels, $table, $config, $queryContext, $request, $config->getPaginationMode());

                    foreach ($chunkStream as $chunkModels) {
                        $prefetchedChildLookups = self::prefetchChildSheetLookupsForChunk($chunkModels, $planner->getChildSheetPlans(), $request);

                        foreach ($chunkModels as $row) {
                            $dummyMax = [];
                            $extracted = self::extractWorkbookPrimaryRow(
                                $row,
                                $planner,
                                $request,
                                $dummyMax,
                                $redactionPlan,
                                $redactionProfile,
                            );
                            self::appendCompanionRowsForParent(
                                row: $row,
                                planner: $planner,
                                primaryColumnsByKey: $primaryColumnsByKey,
                                childSpools: $childSpools,
                                matrixSpools: $matrixSpools,
                                prefetchedChildLookups: $prefetchedChildLookups,
                                request: $request,
                                redactionPlan: $redactionPlan,
                                redactionProfile: $redactionProfile,
                                allColumnsByKey: $allColumnsByKey,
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
                redactionPlan: $redactionPlan,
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
        ?ExportRedactionPlan $redactionPlan = null,
        ?ExportRedactionProfile $redactionProfile = null,
    ): array {
        $extracted = [];

        foreach ($planner->getPrimaryEntries() as $entry) {
            /** @var Column<mixed> $column */
            $column = $entry['column'];

            if ($entry['mode'] === XlsxMultiSelectMode::Slots && $entry['slot_config'] !== null) {
                $vals = self::extractSlotValues($row, $column, $request, $redactionPlan, $redactionProfile);

                if (! $entry['slot_config']->allowDuplicates) {
                    $vals = array_values(array_unique($vals));
                }

                $colKey = $entry['key'];
                $observedMaxSlots[$colKey] = max($observedMaxSlots[$colKey] ?? 0, count($vals));
                $extracted[] = $vals;

                continue;
            }

            $extracted[] = self::extractColumnValue($row, $column, $request, $redactionPlan, $redactionProfile);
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
     * @param  array<string, Column<mixed>>  $allColumnsByKey
     */
    private static function appendCompanionRowsForParent(
        mixed $row,
        XlsxWorkbookPlanner $planner,
        array $primaryColumnsByKey,
        array $childSpools,
        array $matrixSpools,
        array $prefetchedChildLookups,
        Request $request,
        ?ExportRedactionPlan $redactionPlan = null,
        ?ExportRedactionProfile $redactionProfile = null,
        array $allColumnsByKey = [],
    ): void {
        foreach ($planner->getChildSheetPlans() as $plan) {
            $sheetIdx = $plan['sheet_index'];
            $childSheet = $plan['child_sheet'];
            $parentKeyVal = self::extractParentKeyValue(
                row: $row,
                parentKeyColumn: $plan['parent_key_column'],
                primaryColumnsByKey: $primaryColumnsByKey,
                request: $request,
                redactionPlan: $redactionPlan,
                redactionProfile: $redactionProfile,
                allColumnsByKey: $allColumnsByKey,
            );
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

            $sheetKey = $childSheet->getKey();
            $colRedactions = [];

            foreach ($childCols as $cCol) {
                $attr = $cCol->getAttribute();
                $colRedactions[$attr] = XlsxWorkbookPlanner::resolveChildColumnRedaction(
                    sheetKey: $sheetKey,
                    attribute: $attr,
                    allColumnsByKey: $allColumnsByKey,
                    request: $request,
                    redactionPlan: $redactionPlan,
                );
            }

            foreach ($children as $child) {
                $rowOut = [$parentKeyVal];

                foreach ($childCols as $cCol) {
                    $attr = $cCol->getAttribute();
                    $resolvedRedaction = $colRedactions[$attr];
                    $strategy = $resolvedRedaction['strategy'];

                    if ($strategy === RedactionStrategy::Omit->value) {
                        $rowOut[] = null;

                        continue;
                    }

                    $val = $cCol->extractExportValue(
                        child: $child,
                        parent: $row,
                        request: $request,
                        prefetchedLookupByFk: $prefetchedChildLookups[$sheetIdx][$attr] ?? null,
                        resolvedForeignKey: $resolvedFks[$attr] ?? null,
                    );

                    if ($strategy !== RedactionStrategy::Allow->value) {
                        if ($redactionPlan === null) {
                            $val = null;
                        } else {
                            $ruleKey = $resolvedRedaction['rule_key'];
                            $targetColumn = $allColumnsByKey[$ruleKey]
                                ?? $allColumnsByKey[$attr]
                                ?? $allColumnsByKey[$sheetKey]
                                ?? Column::make($ruleKey, $cCol->getLabel());

                            if ($strategy === 'custom' && $targetColumn->getKey() !== $ruleKey) {
                                $closure = $redactionProfile?->getColumnRedactor($ruleKey)
                                    ?? $targetColumn->getExportRedaction();
                                $targetColumn = Column::make($ruleKey, $cCol->getLabel());

                                if ($closure instanceof Closure) {
                                    $targetColumn->exportRedaction($closure);
                                }
                            }

                            $val = ExportValueRedactor::apply(
                                raw: $val,
                                strategy: $strategy,
                                row: $child,
                                column: $targetColumn,
                                request: $request,
                                plan: $redactionPlan,
                                profile: $redactionProfile,
                                ruleKey: $ruleKey,
                            );
                        }
                    }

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
            $parentKeyVal = self::extractParentKeyValue(
                row: $row,
                parentKeyColumn: $plan['parent_key_column'],
                primaryColumnsByKey: $primaryColumnsByKey,
                request: $request,
                redactionPlan: $redactionPlan,
                redactionProfile: $redactionProfile,
                allColumnsByKey: $allColumnsByKey,
            );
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
     * @param  array<string, Column<mixed>>  $allColumnsByKey
     */
    private static function extractParentKeyValue(
        mixed $row,
        string $parentKeyColumn,
        array $primaryColumnsByKey,
        Request $request,
        ?ExportRedactionPlan $redactionPlan = null,
        ?ExportRedactionProfile $redactionProfile = null,
        array $allColumnsByKey = [],
    ): string|int|float|bool|null {
        if ($parentKeyColumn === '' || ($redactionPlan !== null && $redactionPlan->isOmitted($parentKeyColumn))) {
            return null;
        }

        $column = $primaryColumnsByKey[$parentKeyColumn] ?? $allColumnsByKey[$parentKeyColumn] ?? null;

        if ($column instanceof Column) {
            $component = $column->getComponent();

            if (
                $component instanceof MaskedTextCell
                && ! $component->allowsExportUnmasked($request)
                && ($redactionPlan === null || ! $redactionPlan->allowsMaskedCell($parentKeyColumn))
            ) {
                return null;
            }

            $effectivePlan = $redactionPlan;

            if ($effectivePlan !== null && ! array_key_exists($parentKeyColumn, $effectivePlan->columnStrategies)) {
                $hiddenStrategy = XlsxWorkbookPlanner::resolveHiddenColumnStrategy($column, $request, $redactionProfile);
                $effectivePlan = $effectivePlan->withColumnStrategy($parentKeyColumn, $hiddenStrategy);
            }

            if ($effectivePlan !== null && $effectivePlan->isOmitted($parentKeyColumn)) {
                return null;
            }

            return self::extractColumnValue($row, $column, $request, $effectivePlan, $redactionProfile);
        }

        $raw = ScalarNormalizer::enumValue(data_get($row, $parentKeyColumn));

        if ($redactionPlan !== null) {
            $strategy = $redactionPlan->strategyFor($parentKeyColumn);

            if ($strategy !== RedactionStrategy::Allow->value) {
                $redacted = ExportValueRedactor::apply(
                    raw: $raw,
                    strategy: $strategy,
                    row: $row,
                    column: Column::make($parentKeyColumn),
                    request: $request,
                    plan: $redactionPlan,
                    profile: $redactionProfile,
                );

                return is_scalar($redacted) || $redacted === null ? $redacted : json_encode($redacted, JSON_THROW_ON_ERROR);
            }
        }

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
    public static function extractRow(
        mixed $row,
        array $columns,
        Request $request,
        ?ExportRedactionPlan $redactionPlan = null,
        ?ExportRedactionProfile $redactionProfile = null,
    ): array {
        $values = [];

        foreach ($columns as $column) {
            $values[] = self::extractColumnValue($row, $column, $request, $redactionPlan, $redactionProfile);
        }

        return $values;
    }

    /**
     * @param  Column<mixed>  $column
     * @return array{strategy: string, column: Column<mixed>, rule_key: ?string}
     */
    private static function resolveEffectiveStrategyAndColumn(
        Column $column,
        ExportRedactionPlan $redactionPlan,
        ?ExportRedactionProfile $redactionProfile,
        ?Request $request = null,
    ): array {
        $key = $column->getKey();
        $strategy = $redactionPlan->strategyFor($key);
        $ruleKey = $redactionPlan->ruleKeyFor($key);
        $colChild = $column->getExportChildSheet();
        $childSheetKey = $colChild?->getKey();

        if ($colChild !== null) {
            $effectiveRequest = $request ?? Request::create('/');
            $childRedaction = XlsxWorkbookPlanner::resolveOwningColumnChildRedaction(
                column: $column,
                allColumnsByKey: [$key => $column],
                request: $effectiveRequest,
                redactionPlan: $redactionPlan,
            );

            $component = $column->getComponent();
            $isMaskedCell = $component instanceof MaskedTextCell;
            $maskedAllowsUnmasked = $isMaskedCell && $component->allowsExportUnmasked($effectiveRequest);

            if ($strategy !== RedactionStrategy::Omit->value) {
                if ($childRedaction['strategy'] === RedactionStrategy::Omit->value) {
                    $strategy = RedactionStrategy::Omit->value;
                    $ruleKey = $childRedaction['rule_key'];
                } elseif ($childRedaction['is_composite_override']) {
                    if (
                        ! ($isMaskedCell
                            && ! $maskedAllowsUnmasked
                            && $childRedaction['strategy'] === RedactionStrategy::Allow->value)
                    ) {
                        $strategy = $childRedaction['strategy'];
                        $ruleKey = $childRedaction['rule_key'];
                    }
                } elseif ($strategy === RedactionStrategy::Allow->value) {
                    if ($childSheetKey !== null && $childSheetKey !== $key) {
                        $childStrategy = $redactionPlan->strategyFor($childSheetKey);

                        if ($childStrategy !== RedactionStrategy::Allow->value) {
                            $strategy = $childStrategy;
                            $ruleKey = $childSheetKey;
                        }
                    }

                    if ($strategy === RedactionStrategy::Allow->value && $childRedaction['strategy'] !== RedactionStrategy::Allow->value) {
                        $strategy = $childRedaction['strategy'];
                        $ruleKey = $childRedaction['rule_key'];
                    }
                }
            }
        }

        $effectiveColumn = $column;

        if ($strategy === 'custom') {
            $profileClosure = ($ruleKey !== null ? $redactionProfile?->getColumnRedactor($ruleKey) : null)
                ?? $redactionProfile?->getColumnRedactor($key)
                ?? ($childSheetKey !== null ? $redactionProfile?->getColumnRedactor($childSheetKey) : null);

            if ($profileClosure === null && ! ($column->getExportRedaction() instanceof Closure) && $colChild !== null && $colChild->isSimpleValuesSheet() && $redactionProfile !== null) {
                $simpleAttr = $colChild->getSimpleValueAttribute();

                if ($simpleAttr !== null && $simpleAttr !== '') {
                    $profileClosure = $redactionProfile->getColumnRedactor("{$colChild->getKey()}.{$simpleAttr}")
                        ?? $redactionProfile->getColumnRedactor($simpleAttr);
                }
            }

            if ($profileClosure instanceof Closure) {
                $effectiveColumn = (clone $column)->exportRedaction($profileClosure);
            }
        }

        return [
            'strategy' => $strategy,
            'column' => $effectiveColumn,
            'rule_key' => $ruleKey,
        ];
    }

    /**
     * @param  Column<mixed>  $column
     */
    private static function extractColumnValue(
        mixed $row,
        Column $column,
        Request $request,
        ?ExportRedactionPlan $redactionPlan,
        ?ExportRedactionProfile $redactionProfile,
    ): string|int|float|bool|null {
        if ($redactionPlan === null) {
            $val = $column->formatForExport($row, $request);

            return is_scalar($val) || $val === null ? $val : json_encode($val, JSON_THROW_ON_ERROR);
        }

        $key = $column->getKey();
        ['strategy' => $strategy, 'column' => $effectiveColumn, 'rule_key' => $ruleKey] = self::resolveEffectiveStrategyAndColumn(
            $column,
            $redactionPlan,
            $redactionProfile,
            $request,
        );

        if ($strategy === RedactionStrategy::Omit->value) {
            return null;
        }

        $component = $effectiveColumn->getComponent();

        if ($strategy === RedactionStrategy::Allow->value) {
            if ($component instanceof MaskedTextCell && ! $component->allowsExportUnmasked($request) && $redactionPlan->allowsMaskedCell($key)) {
                $val = ExportValueExtractor::normalize($effectiveColumn->extractValue($row));
            } else {
                $val = $effectiveColumn->formatForExport($row, $request);
            }
        } elseif ($component instanceof MaskedTextCell) {
            $raw = $effectiveColumn->extractValue($row);

            if (is_array($raw) || $raw instanceof Traversable) {
                $rawItems = $raw instanceof Traversable ? iterator_to_array($raw, false) : array_values($raw);
                $redacted = self::redactSlotItems($rawItems, $strategy, $row, $effectiveColumn, $request, $redactionPlan, $redactionProfile, $ruleKey);
                $val = implode($effectiveColumn->getExportSeparator(), $redacted);
            } elseif ($strategy === RedactionStrategy::Mask->value) {
                $val = $component->serializeValue($raw, $row);
            } else {
                $val = ExportValueRedactor::apply($raw, $strategy, $row, $effectiveColumn, $request, $redactionPlan, $redactionProfile, $ruleKey);
            }
        } elseif (self::isMultiValueExportColumn($effectiveColumn)) {
            $items = $effectiveColumn->extractExportValues($row, $request);
            $redacted = self::redactSlotItems($items, $strategy, $row, $effectiveColumn, $request, $redactionPlan, $redactionProfile, $ruleKey);
            $val = implode($effectiveColumn->getExportSeparator(), $redacted);
        } else {
            $raw = $effectiveColumn->formatForExport($row, $request);
            $val = ExportValueRedactor::apply($raw, $strategy, $row, $effectiveColumn, $request, $redactionPlan, $redactionProfile, $ruleKey);
        }

        return is_scalar($val) || $val === null ? $val : json_encode($val, JSON_THROW_ON_ERROR);
    }

    /**
     * @param  Column<mixed>  $column
     */
    private static function isMultiValueExportColumn(Column $column): bool
    {
        $component = $column->getComponent();

        if ($component instanceof TagListCell || ($component instanceof SelectCell && $component->isMultiple())) {
            return true;
        }

        if (! $column->hasJsonPath() && str_contains($column->getAttribute(), '.*')) {
            return true;
        }

        return $column->getExportChildSheet() !== null || $column->getExportMultiSelectMode() !== null;
    }

    /**
     * @param  Column<mixed>  $column
     * @return list<string>
     */
    private static function extractSlotValues(
        mixed $row,
        Column $column,
        Request $request,
        ?ExportRedactionPlan $redactionPlan,
        ?ExportRedactionProfile $redactionProfile,
    ): array {
        if ($redactionPlan === null) {
            return $column->extractExportValues($row, $request);
        }

        $key = $column->getKey();
        ['strategy' => $strategy, 'column' => $effectiveColumn, 'rule_key' => $ruleKey] = self::resolveEffectiveStrategyAndColumn(
            $column,
            $redactionPlan,
            $redactionProfile,
            $request,
        );

        if ($strategy === RedactionStrategy::Omit->value) {
            return [];
        }

        $component = $effectiveColumn->getComponent();

        if ($component instanceof MaskedTextCell) {
            $raw = $effectiveColumn->extractValue($row);

            if ($strategy === RedactionStrategy::Allow->value) {
                if (! $component->allowsExportUnmasked($request) && $redactionPlan->allowsMaskedCell($key)) {
                    return self::normalizeSlotValues(ExportValueExtractor::normalize($raw));
                }

                return $effectiveColumn->extractExportValues($row, $request);
            }

            if ($strategy === RedactionStrategy::Mask->value) {
                $masked = $component->serializeValue($raw, $row);

                return is_scalar($masked) && (string) $masked !== '' ? [(string) $masked] : [];
            }

            $rawItems = $raw instanceof Traversable
                ? iterator_to_array($raw, false)
                : (is_array($raw) ? array_values($raw) : ($raw !== null && $raw !== '' ? [$raw] : []));

            return self::redactSlotItems($rawItems, $strategy, $row, $effectiveColumn, $request, $redactionPlan, $redactionProfile, $ruleKey);
        }

        $vals = $effectiveColumn->extractExportValues($row, $request);

        if ($strategy === RedactionStrategy::Allow->value) {
            return $vals;
        }

        return self::redactSlotItems($vals, $strategy, $row, $effectiveColumn, $request, $redactionPlan, $redactionProfile, $ruleKey);
    }

    /**
     * @param  list<mixed>  $items
     * @param  Column<mixed>  $column
     * @return list<string>
     */
    private static function redactSlotItems(
        array $items,
        string $strategy,
        mixed $row,
        Column $column,
        Request $request,
        ExportRedactionPlan $redactionPlan,
        ?ExportRedactionProfile $redactionProfile,
        ?string $ruleKey = null,
    ): array {
        $redacted = [];

        foreach ($items as $item) {
            $value = ExportValueRedactor::apply($item, $strategy, $row, $column, $request, $redactionPlan, $redactionProfile, $ruleKey);

            if ($value === null) {
                continue;
            }

            $str = is_scalar($value) ? (string) $value : json_encode($value, JSON_THROW_ON_ERROR);

            if ($str !== '') {
                $redacted[] = $str;
            }
        }

        return $redacted;
    }

    /**
     * @return list<string>
     */
    private static function normalizeSlotValues(mixed $value): array
    {
        if ($value === null) {
            return [];
        }

        $items = is_array($value) ? array_values($value) : [$value];
        $result = [];

        foreach ($items as $item) {
            if ($item === null) {
                continue;
            }

            $str = is_scalar($item) ? (string) $item : json_encode($item, JSON_THROW_ON_ERROR);

            if ($str !== '') {
                $result[] = $str;
            }
        }

        return $result;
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
