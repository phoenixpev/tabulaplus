<?php

declare(strict_types=1);

namespace Tabula\Exports;

use Carbon\CarbonImmutable;
use Closure;
use Generator;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use SplQueue;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Columns\FormulaColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Contracts\DataSource;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Enums\PaginationMode;
use Tabula\Filters\Filter;
use Tabula\Formatting\ConditionalFormattingFieldResolver;
use Tabula\Formatting\ConditionalFormattingSanitizer;
use Tabula\Formatting\ExportFormattingContext;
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
        ?ExportFormattingContext $formattingContext = null,
        ?SplQueue $formattingRowBuffer = null,
        ?TableBuilder $builder = null,
    ): Generator {
        $effectiveRequest = $request ?? $queryContext?->request ?? Request::create('/');
        $safeFormattingColumns = ($formattingContext !== null && $formattingRowBuffer !== null && $table !== null)
            ? self::resolveSafeFormattingColumns($builder ?? TableBuilder::resolve($table, $config ?? $table->resolveConfig(), $effectiveRequest), $effectiveRequest)
            : [];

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
                if ($formattingContext !== null && $formattingRowBuffer !== null && $table !== null) {
                    self::enqueueFormattingSnapshot($formattingRowBuffer, $row, $table, $columns, $safeFormattingColumns, $formattingContext);
                }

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
                if ($formattingContext !== null && $formattingRowBuffer !== null && $table !== null) {
                    self::enqueueFormattingSnapshot($formattingRowBuffer, $row, $table, $columns, $safeFormattingColumns, $formattingContext);
                }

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
        ?ExportFormattingContext $formattingContext = null,
        ?SplQueue $formattingRowBuffer = null,
        ?TableBuilder $builder = null,
    ): Generator {
        $extractor = $extractRow ?? self::extractRow(...);
        $safeFormattingColumns = ($formattingContext !== null && $formattingRowBuffer !== null)
            ? self::resolveSafeFormattingColumns($builder ?? TableBuilder::resolve($table, $config, $request), $request)
            : [];

        if ($scope === 'selected') {
            $rows = [];

            foreach ($rawIds as $id) {
                $row = $dataSource->findRow((string) $id, $queryContext);

                if ($row !== null) {
                    $rows[] = $row;
                }
            }

            foreach (self::emitDataSourceChunks($rows, $table, $queryContext, $exportColumns, $request, $chunkSize, $extractor, $onChunkProcessed, $formattingContext, $formattingRowBuffer, $safeFormattingColumns) as $outRow) {
                yield $outRow;
            }

            return;
        }

        if ($scope === 'page') {
            $rows = $dataSource->execute($queryContext)->rows->all();

            foreach (self::emitDataSourceChunks($rows, $table, $queryContext, $exportColumns, $request, max(1, count($rows)), $extractor, $onChunkProcessed, $formattingContext, $formattingRowBuffer, $safeFormattingColumns) as $outRow) {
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
                foreach (self::flushDataSourceBuffer($buffer, $table, $queryContext, $exportColumns, $request, $extractor, $onChunkProcessed, $formattingContext, $formattingRowBuffer, $safeFormattingColumns) as $outRow) {
                    yield $outRow;
                }
                $buffer = [];
            }
        }

        if ($buffer !== []) {
            foreach (self::flushDataSourceBuffer($buffer, $table, $queryContext, $exportColumns, $request, $extractor, $onChunkProcessed, $formattingContext, $formattingRowBuffer, $safeFormattingColumns) as $outRow) {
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
        ?ExportFormattingContext $formattingContext = null,
        ?SplQueue $formattingRowBuffer = null,
    ): array {
        $options = [
            'metadata_header' => $metadataHeader,
            'watermark' => $watermark,
            'password' => $password,
            'sanitize_formulas' => $sanitizeFormulas,
        ];

        $columnKeys = array_map(static fn (Column $col): string => $col->getKey(), $exportColumns);

        if ($includeXlsxLookups) {
            $lookupSheets = XlsxLookupSheet::resolveForColumns(
                columns: $exportColumns,
                explicitSheets: $exportConfig->resolveLookupSheets($request),
                request: $request,
                includeAutoLookups: $exportConfig->shouldIncludeRelationLookups(),
                allowedColumnKeys: $columnKeys,
            );
            $headline = Str::headline($table->name());
            $options['sheet_name'] = $headline !== '' ? $headline : 'Data';
            $options['column_keys'] = $columnKeys;
            $options['header_row_index'] = $metadataHeader !== [] ? count($metadataHeader) + 2 : 1;

            if ($lookupSheets !== []) {
                $options['lookup_sheets'] = $lookupSheets;
            }
        }

        if ($formattingContext !== null) {
            $options['column_keys'] = $columnKeys;
            $options['masked_column_keys'] = self::maskedExportColumnKeys($exportColumns);
            $options['formatting_context'] = $formattingContext;

            if ($formattingRowBuffer !== null) {
                $options['formatting_row_buffer'] = $formattingRowBuffer;
            }
        }

        return $options;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<array<string, mixed>>|null  $preResolvedRules
     */
    public static function buildFormattingContext(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        TableQueryState $state,
        Request $request,
        ?array $preResolvedRules = null,
    ): ?ExportFormattingContext {
        if (! $config->allowsConditionalFormatting() || ! $config->allowsFormattingExportStyling()) {
            return null;
        }

        $safeColumns = self::resolveSafeFormattingColumns($builder, $request);

        if ($safeColumns === []) {
            return null;
        }

        $rawRules = $preResolvedRules ?? self::resolveActiveFormattingRules($table, $config, $builder, $state, $request, $safeColumns);
        $sanitizedRules = ConditionalFormattingSanitizer::sanitizeForRead(
            rawRules: $rawRules,
            config: $config,
            visibleColumns: $safeColumns,
            builder: $builder,
            request: $request,
        );

        $hasEnabledRule = false;

        foreach ($sanitizedRules as $rule) {
            if (($rule['enabled'] ?? false) === true) {
                $hasEnabledRule = true;

                break;
            }
        }

        if (! $hasEnabledRule) {
            return null;
        }

        $fieldsByKey = ConditionalFormattingFieldResolver::indexByKey(
            visibleColumns: $safeColumns,
            builder: $builder,
            request: $request,
            allowColumnComparison: $config->allowsFormattingColumnComparison(),
        );

        $now = $state->now !== ''
            ? CarbonImmutable::parse($state->now)->setTimezone($state->timezone)
            : CarbonImmutable::now($state->timezone);

        return new ExportFormattingContext(
            rules: $sanitizedRules,
            fieldsByKey: $fieldsByKey,
            precedence: $config->getFormattingPrecedence(),
            mergeStrategy: $config->getFormattingMergeStrategy(),
            now: $now,
            timezone: $state->timezone,
        );
    }

    /**
     * Resolve visible, exportable, non-sensitive columns eligible for conditional formatting evaluation.
     *
     * @return list<Column<mixed>>
     */
    public static function resolveSafeFormattingColumns(TableBuilder $builder, Request $request): array
    {
        $sensitive = TableQueryEngine::resolveSensitiveColumnTargets($builder);
        $sensitiveKeys = $sensitive['keys'];
        $sensitiveAttributes = $sensitive['attributes'];
        $safe = [];

        foreach ($builder->columns() as $column) {
            if (! $column->isVisible($request) || ! $column->isExportable() || ! $column->isConditionallyFormattable()) {
                continue;
            }

            if ($column->getComponent() instanceof MaskedTextCell) {
                continue;
            }

            if (
                isset($sensitiveKeys[$column->getKey()])
                || TableQueryEngine::matchesSensitiveTarget($column->getKey(), $sensitiveAttributes)
                || TableQueryEngine::matchesSensitiveTarget($column->getAttribute(), $sensitiveAttributes)
                || TableQueryEngine::matchesSensitiveTarget($column->getJsonPath(), $sensitiveAttributes)
            ) {
                continue;
            }

            $safe[] = $column;
        }

        return $safe;
    }

    /**
     * @param  list<Column<mixed>>  $exportColumns
     * @return list<string>
     */
    private static function maskedExportColumnKeys(array $exportColumns): array
    {
        $keys = [];

        foreach ($exportColumns as $column) {
            if ($column->getComponent() instanceof MaskedTextCell) {
                $keys[] = $column->getKey();
            }
        }

        return $keys;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<Column<mixed>>  $safeColumns
     * @return list<array<string, mixed>>
     */
    private static function resolveActiveFormattingRules(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        TableQueryState $state,
        Request $request,
        array $safeColumns,
    ): array {
        $container = Container::getInstance();
        $preferenceManager = $container->bound(PreferenceManager::class)
            ? $container->make(PreferenceManager::class)
            : new PreferenceManager;
        $store = $preferenceManager->resolveForTable($config);

        if ($state->view !== null && $state->view !== '') {
            foreach ($builder->presetViews() as $preset) {
                if (! $preset->isAuthorized($request)) {
                    continue;
                }

                if ($preset->getId() === $state->view || $preset->getKey() === $state->view) {
                    $migrated = $preset->toSavedViewData($table->schemaVersion())
                        ->migrateAndSanitize($table, $config, $safeColumns, [], $request, $builder);

                    return is_array($migrated->state['formatting_rules'] ?? null)
                        ? $migrated->state['formatting_rules']
                        : [];
                }
            }

            if ($config->allowsSavedViews()) {
                foreach ($store->listViews($request, $table->name()) as $savedView) {
                    if ($savedView->id === $state->view) {
                        $migrated = $savedView->migrateAndSanitize($table, $config, $safeColumns, [], $request, $builder);

                        return is_array($migrated->state['formatting_rules'] ?? null)
                            ? $migrated->state['formatting_rules']
                            : [];
                    }
                }
            }

            return [];
        }

        $storedPrefs = $store->getPreferences($request, $table->name());

        if ($storedPrefs === null) {
            return [];
        }

        return $storedPrefs->reconcile($safeColumns, $table, $config, $builder, $request)->formattingRules;
    }

    /**
     * @param  SplQueue<array{cells: array<string, mixed>, row_tone: ?string, cell_meta: array<string, array{tone?: string, tooltip?: string}>}>  $buffer
     * @param  AbstractTable<mixed>  $table
     * @param  list<Column<mixed>>  $exportColumns
     * @param  list<Column<mixed>>  $safeColumns
     */
    private static function enqueueFormattingSnapshot(
        SplQueue $buffer,
        mixed $row,
        AbstractTable $table,
        array $exportColumns,
        array $safeColumns,
        ExportFormattingContext $ctx,
    ): void {
        $cells = [];
        $rawCache = [];

        foreach ($safeColumns as $column) {
            $colKey = $column->getKey();
            $raw = $column->extractValue($row);
            $rawCache[$colKey] = $raw;
            $cells[$colKey] = $column->getComponent()->serializeValue($raw, $row);
        }

        $cellMeta = [];

        foreach ($exportColumns as $column) {
            if ($column->getComponent() instanceof MaskedTextCell) {
                continue;
            }

            $colKey = $column->getKey();
            $raw = array_key_exists($colKey, $rawCache) ? $rawCache[$colKey] : $column->extractValue($row);
            $meta = $column->resolveCellMeta($row, $raw, $ctx->timezone, $ctx->now);

            if ($meta !== []) {
                $cellMeta[$colKey] = $meta;
            }
        }

        $buffer->enqueue([
            'cells' => $cells,
            'row_tone' => $table->rowTone($row),
            'cell_meta' => $cellMeta,
        ]);
    }

    /**
     * @param  list<Column<mixed>>  $columns
     * @return list<scalar|null>
     */
    public static function extractRow(mixed $row, array $columns, Request $request): array
    {
        $values = [];

        foreach ($columns as $column) {
            if ($column instanceof FormulaColumn) {
                $column->activateRequest($request);
            }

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
        ?ExportFormattingContext $formattingContext = null,
        ?SplQueue $formattingRowBuffer = null,
        array $safeFormattingColumns = [],
    ): Generator {
        if ($rows === []) {
            return;
        }

        $effectiveChunk = max(1, $chunkSize);

        foreach (array_chunk($rows, $effectiveChunk) as $chunk) {
            foreach (self::flushDataSourceBuffer($chunk, $table, $queryContext, $exportColumns, $request, $extractRow, $onChunkProcessed, $formattingContext, $formattingRowBuffer, $safeFormattingColumns) as $outRow) {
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
     * @param  list<Column<mixed>>  $safeFormattingColumns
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
        ?ExportFormattingContext $formattingContext = null,
        ?SplQueue $formattingRowBuffer = null,
        array $safeFormattingColumns = [],
    ): Generator {
        $collection = new Collection($buffer);
        $table->afterPaginate($collection, $queryContext);
        $table->authorizeMany($collection, $request);

        foreach ($collection as $row) {
            if ($formattingContext !== null && $formattingRowBuffer !== null) {
                self::enqueueFormattingSnapshot($formattingRowBuffer, $row, $table, $exportColumns, $safeFormattingColumns, $formattingContext);
            }

            yield $extractRow($row, $exportColumns, $request);
        }

        if ($onChunkProcessed !== null) {
            $onChunkProcessed($collection->count());
        }
    }
}
