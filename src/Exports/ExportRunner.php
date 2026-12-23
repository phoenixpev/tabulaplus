<?php

declare(strict_types=1);

namespace Tabula\Exports;

use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Generator;
use Illuminate\Container\Container;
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
use SplQueue;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Columns\FormulaColumn;
use Tabula\Comparison\PeriodComparisonResolver;
use Tabula\Components\Cells\AttachmentCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\Cells\MoneyCell;
use Tabula\Components\Cells\SelectCell;
use Tabula\Components\Cells\TagListCell;
use Tabula\Contracts\DataSource;
use Tabula\Contracts\FxRateProvider;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Enums\FxFallbackBehavior;
use Tabula\Enums\FxRateMode;
use Tabula\Enums\PaginationMode;
use Tabula\Enums\RedactionStrategy;
use Tabula\Enums\SummaryScope;
use Tabula\Enums\XlsxMultiSelectMode;
use Tabula\Exports\Governance\ExportRedactionPlan;
use Tabula\Exports\Governance\ExportRedactionProfile;
use Tabula\Exports\Governance\ExportValueRedactor;
use Tabula\Exports\Pdf\PdfBrandConfig;
use Tabula\Filters\Filter;
use Tabula\Filters\QueryBuilderFilter;
use Tabula\Formatting\ConditionalFormattingFieldResolver;
use Tabula\Formatting\ConditionalFormattingSanitizer;
use Tabula\Formatting\ExportFormattingContext;
use Tabula\Fx\FxConfig;
use Tabula\Fx\FxExecutionContext;
use Tabula\Fx\FxManager;
use Tabula\Fx\FxRateKey;
use Tabula\Fx\FxSqlCompiler;
use Tabula\Portals\PartnerPortalContext;
use Tabula\Query\SqlSummaryCompiler;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Security\PolicyResolver;
use Tabula\Support\ContainerConfig;
use Tabula\Support\JsonPathSql;
use Tabula\Support\ScalarNormalizer;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Throwable;
use Traversable;
use UnitEnum;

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

        $isColumnPermitted = static function (Column $col, string $key) use ($builder, $config, $request, $redactionPlan, $isChildRedactedToOmit): bool {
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

            if ($component instanceof AttachmentCell && ! PolicyResolver::authorizeAttachmentAction('view', $component, $builder->table(), $config, $request)) {
                return false;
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

            if ($component instanceof AttachmentCell && ! PolicyResolver::authorizeAttachmentAction('view', $component, $builder->table(), $config, $request)) {
                throw ValidationException::withMessages([
                    'columns' => ["Attachment column [{$key}] cannot be exported without view authorization."],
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
        $portalContext = PartnerPortalContext::fromRequest($request);
        $sensitiveTargets = $portalContext !== null
            ? TableQueryEngine::resolveSensitiveColumnTargets($builder, true)
            : ['keys' => [], 'attributes' => []];
        $sensitiveKeys = $sensitiveTargets['keys'];
        $sensitiveAttributes = $sensitiveTargets['attributes'];

        $visibleColumns = array_values(array_filter(
            $builder->columns(),
            static function (Column $c) use ($request, $portalContext, $sensitiveKeys): bool {
                if ($portalContext !== null) {
                    if ($c->isSensitive() || isset($sensitiveKeys[$c->getKey()])) {
                        return false;
                    }

                    if (! $portalContext->allowsColumn($c->getKey())) {
                        return false;
                    }
                }

                return $c->isVisible($request);
            },
        ));
        $visibleFilters = array_values(array_filter(
            $builder->filters(),
            static function (Filter $f) use ($request, $portalContext, $sensitiveAttributes): bool {
                if (! $f->isVisible($request)) {
                    return false;
                }

                if ($portalContext === null) {
                    return true;
                }

                if ($f instanceof QueryBuilderFilter) {
                    return true;
                }

                if (! $portalContext->allowsColumn($f->getKey())) {
                    return false;
                }

                return ! TableQueryEngine::matchesSensitiveTarget($f->getKey(), $sensitiveAttributes)
                    && ! TableQueryEngine::matchesSensitiveTarget($f->getColumn(), $sensitiveAttributes)
                    && ! TableQueryEngine::matchesSensitiveTarget($f->getJsonPath(), $sensitiveAttributes);
            },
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
        ?ExportFormattingContext $formattingContext = null,
        ?SplQueue $formattingRowBuffer = null,
        ?TableBuilder $builder = null,
    ): Generator {
        $effectiveRequest = $request ?? $queryContext?->request ?? Request::create('/');
        $effectiveBuilder = ($formattingContext !== null && $formattingRowBuffer !== null && $table !== null)
            ? ($builder ?? TableBuilder::resolve($table, $config ?? $table->resolveConfig(), $effectiveRequest))
            : null;
        $dlpContext = $effectiveBuilder !== null
            ? self::buildDlpSafetyContext($effectiveBuilder, $effectiveRequest, $columns)
            : null;
        $safeFormattingColumns = ($effectiveBuilder !== null && $dlpContext !== null)
            ? self::filterSafeFormattingColumns($effectiveBuilder, $effectiveRequest, $redactionPlan, $columns, $dlpContext)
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
                if ($formattingContext !== null && $formattingRowBuffer !== null && $table !== null && $dlpContext !== null) {
                    self::enqueueFormattingSnapshot(
                        $formattingRowBuffer,
                        $row,
                        $table,
                        $columns,
                        $safeFormattingColumns,
                        $formattingContext,
                        $effectiveRequest,
                        $redactionPlan,
                        $dlpContext['sensitive_keys'],
                        $dlpContext['sensitive_attributes'],
                        $dlpContext['all_columns_by_key'],
                        $dlpContext['visible_key_set'],
                        $dlpContext['excluded_formula_set'],
                        $dlpContext['allowed_formula_set'],
                    );
                }

                yield self::extractRow($row, $columns, $effectiveRequest, $redactionPlan, $redactionProfile, $table, $config);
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
                if ($formattingContext !== null && $formattingRowBuffer !== null && $table !== null && $dlpContext !== null) {
                    self::enqueueFormattingSnapshot(
                        $formattingRowBuffer,
                        $row,
                        $table,
                        $columns,
                        $safeFormattingColumns,
                        $formattingContext,
                        $effectiveRequest,
                        $redactionPlan,
                        $dlpContext['sensitive_keys'],
                        $dlpContext['sensitive_attributes'],
                        $dlpContext['all_columns_by_key'],
                        $dlpContext['visible_key_set'],
                        $dlpContext['excluded_formula_set'],
                        $dlpContext['allowed_formula_set'],
                    );
                }

                yield self::extractRow($row, $columns, $effectiveRequest, $redactionPlan, $redactionProfile, $table, $config);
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
        ?ExportFormattingContext $formattingContext = null,
        ?SplQueue $formattingRowBuffer = null,
        ?TableBuilder $builder = null,
    ): Generator {
        $extractor = $extractRow ?? static fn (mixed $row, array $cols, Request $req): array => self::extractRow(
            $row,
            $cols,
            $req,
            $redactionPlan,
            $redactionProfile,
            $table,
            $config,
        );
        $effectiveBuilder = ($formattingContext !== null && $formattingRowBuffer !== null)
            ? ($builder ?? TableBuilder::resolve($table, $config, $request))
            : null;
        $dlpContext = $effectiveBuilder !== null
            ? self::buildDlpSafetyContext($effectiveBuilder, $request, $exportColumns)
            : [
                'sensitive_keys' => [],
                'sensitive_attributes' => [],
                'all_columns_by_key' => [],
                'visible_key_set' => null,
                'excluded_formula_set' => [],
                'allowed_formula_set' => null,
            ];
        $safeFormattingColumns = $effectiveBuilder !== null
            ? self::filterSafeFormattingColumns($effectiveBuilder, $request, $redactionPlan, $exportColumns, $dlpContext)
            : [];

        if ($scope === 'selected') {
            $rows = [];

            foreach ($rawIds as $id) {
                $row = $dataSource->findRow((string) $id, $queryContext);

                if ($row !== null) {
                    $rows[] = $row;
                }
            }

            foreach (self::emitDataSourceChunks(
                $rows,
                $table,
                $queryContext,
                $exportColumns,
                $request,
                $chunkSize,
                $extractor,
                $onChunkProcessed,
                $formattingContext,
                $formattingRowBuffer,
                $safeFormattingColumns,
                $redactionPlan,
                $dlpContext['sensitive_keys'],
                $dlpContext['sensitive_attributes'],
                $dlpContext['all_columns_by_key'],
                $dlpContext['visible_key_set'],
                $dlpContext['excluded_formula_set'],
                $dlpContext['allowed_formula_set'],
            ) as $outRow) {
                yield $outRow;
            }

            return;
        }

        if ($scope === 'page') {
            $rows = $dataSource->execute($queryContext)->rows->all();

            foreach (self::emitDataSourceChunks(
                $rows,
                $table,
                $queryContext,
                $exportColumns,
                $request,
                max(1, count($rows)),
                $extractor,
                $onChunkProcessed,
                $formattingContext,
                $formattingRowBuffer,
                $safeFormattingColumns,
                $redactionPlan,
                $dlpContext['sensitive_keys'],
                $dlpContext['sensitive_attributes'],
                $dlpContext['all_columns_by_key'],
                $dlpContext['visible_key_set'],
                $dlpContext['excluded_formula_set'],
                $dlpContext['allowed_formula_set'],
            ) as $outRow) {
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
                foreach (self::flushDataSourceBuffer(
                    $buffer,
                    $table,
                    $queryContext,
                    $exportColumns,
                    $request,
                    $extractor,
                    $onChunkProcessed,
                    $formattingContext,
                    $formattingRowBuffer,
                    $safeFormattingColumns,
                    $redactionPlan,
                    $dlpContext['sensitive_keys'],
                    $dlpContext['sensitive_attributes'],
                    $dlpContext['all_columns_by_key'],
                    $dlpContext['visible_key_set'],
                    $dlpContext['excluded_formula_set'],
                    $dlpContext['allowed_formula_set'],
                ) as $outRow) {
                    yield $outRow;
                }
                $buffer = [];
            }
        }

        if ($buffer !== []) {
            foreach (self::flushDataSourceBuffer(
                $buffer,
                $table,
                $queryContext,
                $exportColumns,
                $request,
                $extractor,
                $onChunkProcessed,
                $formattingContext,
                $formattingRowBuffer,
                $safeFormattingColumns,
                $redactionPlan,
                $dlpContext['sensitive_keys'],
                $dlpContext['sensitive_attributes'],
                $dlpContext['all_columns_by_key'],
                $dlpContext['visible_key_set'],
                $dlpContext['excluded_formula_set'],
                $dlpContext['allowed_formula_set'],
            ) as $outRow) {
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
        ?ExportFormattingContext $formattingContext = null,
        ?SplQueue $formattingRowBuffer = null,
        ?TableBuilder $builder = null,
    ): array {
        $options = [
            'metadata_header' => $metadataHeader,
            'watermark' => $watermark,
            'password' => $password,
            'sanitize_formulas' => $sanitizeFormulas,
        ];

        $columnKeys = array_map(static fn (Column $col): string => $col->getKey(), $exportColumns);
        $effectiveColumnKeys = $columnKeys;

        if ($planner !== null && $slotCounts !== []) {
            $effectiveColumnKeys = [];

            foreach ($planner->getPrimaryEntries() as $entry) {
                $colKey = $entry['key'];

                if ($entry['mode'] === XlsxMultiSelectMode::Slots && $entry['slot_config'] !== null) {
                    $count = max(1, $slotCounts[$colKey] ?? $entry['slot_config']->resolveEffectiveMinSlots());

                    for ($n = 0; $n < $count; $n++) {
                        $effectiveColumnKeys[] = $colKey;
                    }

                    continue;
                }

                $effectiveColumnKeys[] = $colKey;
            }
        }

        if ($includeXlsxLookups) {
            $headline = Str::headline($table->name());
            $options['sheet_name'] = $planner !== null
                ? $planner->getPrimarySheetName()
                : ($headline !== '' ? $headline : 'Data');
            $options['column_keys'] = $effectiveColumnKeys;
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

        if ($formattingContext !== null) {
            $options['column_keys'] = $effectiveColumnKeys;
            $options['masked_column_keys'] = self::maskedExportColumnKeys($exportColumns, $redactionPlan, $request, $builder);
            $options['formatting_context'] = $formattingContext;

            if ($formattingRowBuffer !== null) {
                $options['formatting_row_buffer'] = $formattingRowBuffer;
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
        ?ExportFormattingContext $formattingContext = null,
        ?SplQueue $formattingRowBuffer = null,
        ?TableBuilder $builder = null,
        ?string $pdfPaper = null,
        ?string $pdfOrientation = null,
        ?FxExecutionContext $fxContext = null,
    ): array {
        $normalizedFormat = strtolower($format);
        $csvFallback = null;
        $builder ??= TableBuilder::resolve($table, $config, $request);
        $builderColumns = $builder->columns();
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
        $effectiveFormattingContext = $normalizedFormat === 'xlsx' ? $formattingContext : null;
        $effectiveFormattingBuffer = $effectiveFormattingContext !== null ? $formattingRowBuffer : null;
        $dlpContext = ($effectiveFormattingContext !== null && $effectiveFormattingBuffer !== null)
            ? self::buildDlpSafetyContext($builder, $request, $exportColumns)
            : null;
        $safeFormattingColumns = ($dlpContext !== null)
            ? self::filterSafeFormattingColumns($builder, $request, $redactionPlan, $exportColumns, $dlpContext)
            : [];
        $defaultParentKey = XlsxWorkbookPlanner::resolveDefaultParentKey($exportColumns, $config, $table->import());

        $comparisonResolver = new PeriodComparisonResolver;
        $resolvedComparison = $exportConfig->shouldIncludePeriodComparison()
            ? $comparisonResolver->resolveWindowOrInactive($queryContext, $table->dataSource())
            : ['active' => false, 'meta' => null];

        if ($resolvedComparison['active'] && $exportConfig->hasMetadataHeader()) {
            $hasComparisonHeader = false;

            foreach ($metadataHeader as $metaRow) {
                if (($metaRow[0] ?? null) === 'Comparison Period') {
                    $hasComparisonHeader = true;

                    break;
                }
            }

            if (! $hasComparisonHeader) {
                $modeVal = (string) ($resolvedComparison['meta']['mode'] ?? '');
                $modeLabel = trans("tabula::tabula.comparison.modes.{$modeVal}");
                $compareLabel = (string) ($resolvedComparison['meta']['compare_label'] ?? '');
                $metadataHeader[] = ['Comparison Period', "{$compareLabel} ({$modeLabel})"];
            }
        }

        /** @var list<Column<mixed>> $comparableExportColumns */
        $comparableExportColumns = [];

        if ($resolvedComparison['active'] && ($resolvedComparison['config'] ?? null)?->hasRowKeyMatcher() === true) {
            $compDlpContext = $dlpContext ?? self::buildDlpSafetyContext($builder, $request, $exportColumns);

            foreach ($exportColumns as $col) {
                if ($col->isSensitive() || $col->isComparisonExcluded()) {
                    continue;
                }

                $rule = $col->getComparisonRule();

                if ($rule === null || ! $rule->isEnabled()) {
                    continue;
                }

                if (! self::isColumnDlpSafe(
                    $col,
                    $request,
                    $redactionPlan,
                    $compDlpContext['sensitive_keys'],
                    $compDlpContext['sensitive_attributes'],
                    $compDlpContext['all_columns_by_key'],
                    $compDlpContext['visible_key_set'],
                    $compDlpContext['excluded_formula_set'],
                    $compDlpContext['allowed_formula_set'],
                )) {
                    continue;
                }

                $comparableExportColumns[] = $col;
            }
        }

        $comparisonHeaders = self::buildComparisonExportHeaders($comparableExportColumns);

        $fxConfig = $config->getFxConfig();
        $fxExportMode = $exportConfig->getFxExportMode();
        $fxFallbackProvider = null;

        /** @var list<Column<mixed>> $convertibleFxColumns */
        $convertibleFxColumns = [];
        /** @var array<string, true> $convertibleFxKeySet */
        $convertibleFxKeySet = [];

        if ($fxExportMode !== 'native_only' && ($fxContext !== null || ($fxConfig !== null && $fxConfig->isAuthorized($request)))) {
            foreach ($exportColumns as $col) {
                if (! $col->getComponent() instanceof MoneyCell) {
                    continue;
                }

                if ($col->isSensitive() || ($redactionPlan !== null && $redactionPlan->strategyFor($col->getKey()) !== RedactionStrategy::Allow->value)) {
                    continue;
                }

                $convertibleFxColumns[] = $col;
                $convertibleFxKeySet[$col->getKey()] = true;
            }
        }

        $effectiveFxContext = null;

        if ($fxContext !== null) {
            $effectiveFxContext = ($fxContext->active && $fxExportMode !== 'native_only') ? $fxContext : null;
        } elseif ($convertibleFxColumns !== [] && $fxConfig !== null) {
            $effectiveFxContext = self::resolveFxContextForExport(
                config: $config,
                fxConfig: $fxConfig,
                queryContext: $queryContext,
                convertibleFxColumns: $convertibleFxColumns,
                query: $query,
                request: $request,
                fallbackProvider: $fxFallbackProvider,
            );
        }

        if ($effectiveFxContext !== null && $effectiveFxContext->active && $effectiveFxContext->reportingCurrency !== null && $convertibleFxColumns !== []) {
            if ($exportConfig->hasMetadataHeader()) {
                $metadataHeader = self::appendFxMetadataHeader(
                    $metadataHeader,
                    $effectiveFxContext,
                    $convertibleFxColumns,
                    $query,
                    $fxConfig,
                );
            }
        } else {
            $effectiveFxContext = null;
            $convertibleFxColumns = [];
            $convertibleFxKeySet = [];
        }

        $fxHeaders = ($effectiveFxContext !== null && $fxExportMode === 'both')
            ? self::buildFxExportHeaders($convertibleFxColumns, (string) $effectiveFxContext->reportingCurrency)
            : [];
        $fxFallbackState = [
            'provider' => $table->dataSource() !== null ? $fxFallbackProvider : null,
            'memo' => [],
            'lookups' => 0,
        ];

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

        // Keep workbook planning scoped to XLSX and CSV (CSV supports slot expansion while flattening matrix/child sheets);
        // PDF and other non-spreadsheet formats always stream flat rows without workbook planning or companion spooling.
        $planner = in_array($normalizedFormat, ['xlsx', 'csv'], true)
            ? XlsxWorkbookPlanner::planExport(
                table: $table,
                tableConfig: $config,
                exportConfig: $exportConfig,
                exportColumns: $exportColumns,
                request: $request,
                requestedLayout: $requestedLayout,
                format: $normalizedFormat,
                redactionPlan: $redactionPlan,
            )
            : null;

        $customDataSource = $table->dataSource();

        if ($planner === null || (! $planner->hasSlotColumns() && ! $planner->hasCompanionSheets())) {
            $baseHeaders = array_map(static fn (Column $col): string => $col->getLabel(), $exportColumns);
            $headers = [
                ...self::applyFxToPrimaryHeaders($baseHeaders, $exportColumns, $effectiveFxContext, $fxExportMode, $convertibleFxKeySet),
                ...$comparisonHeaders,
                ...$fxHeaders,
            ];

            if ($comparableExportColumns !== [] || $effectiveFxContext !== null) {
                $rows = self::streamRowsWithPeriodComparison(
                    customDataSource: $customDataSource,
                    table: $table,
                    config: $config,
                    queryContext: $queryContext,
                    exportColumns: $exportColumns,
                    comparableExportColumns: $comparableExportColumns,
                    comparisonResolver: $comparisonResolver,
                    scope: $scope,
                    rawIds: $rawIds,
                    excludedIds: $excludedIds,
                    query: $query,
                    preloadedPageModels: $preloadedPageModels,
                    chunkSize: $chunkSize,
                    request: $request,
                    onChunkProcessed: $onChunkProcessed,
                    redactionPlan: $redactionPlan,
                    redactionProfile: $redactionProfile,
                    formattingContext: $effectiveFormattingContext,
                    formattingRowBuffer: $effectiveFormattingBuffer,
                    safeFormattingColumns: $safeFormattingColumns,
                    dlpContext: $dlpContext,
                    fxContext: $effectiveFxContext,
                    fxConfig: $fxConfig,
                    fxExportMode: $fxExportMode,
                    convertibleFxColumns: $convertibleFxColumns,
                    convertibleFxKeySet: $convertibleFxKeySet,
                    fxFallbackState: $fxFallbackState,
                );
            } else {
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
                        formattingContext: $effectiveFormattingContext,
                        formattingRowBuffer: $effectiveFormattingBuffer,
                        builder: $builder,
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
                        formattingContext: $effectiveFormattingContext,
                        formattingRowBuffer: $effectiveFormattingBuffer,
                        builder: $builder,
                    );
            }

            $driverOptions = $normalizedFormat === 'pdf'
                ? self::buildPdfDriverOptions(
                    exportConfig: $exportConfig,
                    exportColumns: $exportColumns,
                    queryContext: $queryContext,
                    request: $request,
                    scope: $scope,
                    query: $query,
                    preloadedPageModels: $preloadedPageModels,
                    customDataSource: $customDataSource,
                    metadataHeader: $metadataHeader,
                    watermark: $watermark,
                    redactionPlan: $redactionPlan,
                    dlpContext: $dlpContext,
                    builder: $builder,
                    pdfPaper: $pdfPaper,
                    pdfOrientation: $pdfOrientation,
                    fxContext: $effectiveFxContext,
                )
                : self::buildXlsxDriverOptions(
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
                    formattingContext: $effectiveFormattingContext,
                    formattingRowBuffer: $effectiveFormattingBuffer,
                    builder: $builder,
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
                $comparisonSpool = $comparableExportColumns !== [] ? new XlsxSpoolBuffer : null;
                $fxSpool = ($effectiveFxContext !== null && $fxExportMode === 'both' && $convertibleFxColumns !== []) ? new XlsxSpoolBuffer : null;

                if ($comparisonSpool !== null) {
                    $allSpools[] = $comparisonSpool;
                }

                if ($fxSpool !== null) {
                    $allSpools[] = $fxSpool;
                }

                /** @var array<string, int> $observedMaxSlots */
                $observedMaxSlots = [];

                $chunkStream = $customDataSource !== null
                    ? self::streamDataSourceModelChunks($customDataSource, $table, $config, $queryContext, $scope, $rawIds, $excludedIds, $chunkSize)
                    : self::streamEloquentModelChunks($query, $scope, $queryContext->state->page, $queryContext->state->perPage, $chunkSize, $preloadedPageModels, $table, $config, $queryContext, $request, $config->getPaginationMode());

                $comparisonEngine = $comparableExportColumns !== [] ? new TableQueryEngine : null;
                $rowKeyColumn = $config->getRowKey();
                $primaryEntries = $planner->getPrimaryEntries();

                foreach ($chunkStream as $chunkModels) {
                    $prefetchedChildLookups = self::prefetchChildSheetLookupsForChunk($chunkModels, $planner->getChildSheetPlans(), $request);
                    $chunkComparisons = ($comparisonEngine !== null && $comparableExportColumns !== [])
                        ? $comparisonResolver->resolveForRowChunk($comparisonEngine, $queryContext, $chunkModels, $comparableExportColumns, $customDataSource)
                        : [];

                    foreach ($chunkModels as $row) {
                        if ($effectiveFormattingContext !== null && $effectiveFormattingBuffer !== null && $dlpContext !== null) {
                            self::enqueueFormattingSnapshot(
                                $effectiveFormattingBuffer,
                                $row,
                                $table,
                                $exportColumns,
                                $safeFormattingColumns,
                                $effectiveFormattingContext,
                                $request,
                                $redactionPlan,
                                $dlpContext['sensitive_keys'],
                                $dlpContext['sensitive_attributes'],
                                $dlpContext['all_columns_by_key'],
                                $dlpContext['visible_key_set'],
                                $dlpContext['excluded_formula_set'],
                                $dlpContext['allowed_formula_set'],
                            );
                        }

                        $extracted = self::extractWorkbookPrimaryRow(
                            $row,
                            $planner,
                            $request,
                            $observedMaxSlots,
                            $redactionPlan,
                            $redactionProfile,
                            $table,
                            $config,
                        );
                        $fxCells = $effectiveFxContext !== null
                            ? self::applyFxToWorkbookPrimaryRow(
                                $row,
                                $extracted,
                                $primaryEntries,
                                $effectiveFxContext,
                                $fxConfig,
                                $fxExportMode,
                                $convertibleFxColumns,
                                $convertibleFxKeySet,
                                $fxFallbackState,
                            )
                            : [];
                        $primarySpool->append($extracted);

                        if ($comparisonSpool !== null) {
                            $comparisonSpool->append(self::extractComparisonCellsForRow(
                                $row,
                                $rowKeyColumn,
                                $comparableExportColumns,
                                $chunkComparisons,
                            ));
                        }

                        if ($fxSpool !== null) {
                            $fxSpool->append($fxCells);
                        }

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
                            table: $table,
                            config: $config,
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

                $headers = [
                    ...self::applyFxToWorkbookPrimaryHeaders($planner->buildPrimaryHeaders($slotCounts), $primaryEntries, $slotCounts, $effectiveFxContext, $fxExportMode, $convertibleFxKeySet),
                    ...$comparisonHeaders,
                    ...$fxHeaders,
                ];
                $rows = (static function () use ($primarySpool, $comparisonSpool, $fxSpool, $planner, $slotCounts): Generator {
                    if ($comparisonSpool === null && $fxSpool === null) {
                        foreach ($primarySpool->iterate() as $rawRow) {
                            yield $planner->expandPrimaryRow($rawRow, $slotCounts);
                        }

                        return;
                    }

                    $compIterator = $comparisonSpool?->iterate();
                    $compIterator?->rewind();
                    $fxIterator = $fxSpool?->iterate();
                    $fxIterator?->rewind();

                    foreach ($primarySpool->iterate() as $rawRow) {
                        $compCells = ($compIterator !== null && $compIterator->valid()) ? $compIterator->current() : [];
                        $compIterator?->next();
                        $fxCells = ($fxIterator !== null && $fxIterator->valid()) ? $fxIterator->current() : [];
                        $fxIterator?->next();

                        yield [...$planner->expandPrimaryRow($rawRow, $slotCounts), ...$compCells, ...$fxCells];
                    }
                })();
            } else {
                $slotCounts = $planner->resolveFinalSlotCounts([]);
                $primaryEntries = $planner->getPrimaryEntries();
                $headers = [
                    ...self::applyFxToWorkbookPrimaryHeaders($planner->buildPrimaryHeaders($slotCounts), $primaryEntries, $slotCounts, $effectiveFxContext, $fxExportMode, $convertibleFxKeySet),
                    ...$comparisonHeaders,
                    ...$fxHeaders,
                ];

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
                    $primaryEntries,
                    $primaryColumnsByKey,
                    $childSpools,
                    $matrixSpools,
                    $onChunkProcessed,
                    $redactionPlan,
                    $redactionProfile,
                    $allColumnsByKey,
                    $exportColumns,
                    $effectiveFormattingContext,
                    $effectiveFormattingBuffer,
                    $safeFormattingColumns,
                    $dlpContext,
                    $comparableExportColumns,
                    $comparisonResolver,
                    $effectiveFxContext,
                    $fxConfig,
                    $fxExportMode,
                    $convertibleFxColumns,
                    $convertibleFxKeySet,
                    $fxFallbackState,
                ): Generator {
                    $chunkStream = $customDataSource !== null
                        ? self::streamDataSourceModelChunks($customDataSource, $table, $config, $queryContext, $scope, $rawIds, $excludedIds, $chunkSize)
                        : self::streamEloquentModelChunks($query, $scope, $queryContext->state->page, $queryContext->state->perPage, $chunkSize, $preloadedPageModels, $table, $config, $queryContext, $request, $config->getPaginationMode());

                    $comparisonEngine = $comparableExportColumns !== [] ? new TableQueryEngine : null;
                    $rowKeyColumn = $config->getRowKey();

                    foreach ($chunkStream as $chunkModels) {
                        $prefetchedChildLookups = self::prefetchChildSheetLookupsForChunk($chunkModels, $planner->getChildSheetPlans(), $request);
                        $chunkComparisons = ($comparisonEngine !== null && $comparableExportColumns !== [])
                            ? $comparisonResolver->resolveForRowChunk($comparisonEngine, $queryContext, $chunkModels, $comparableExportColumns, $customDataSource)
                            : [];

                        foreach ($chunkModels as $row) {
                            if ($effectiveFormattingContext !== null && $effectiveFormattingBuffer !== null && $dlpContext !== null) {
                                self::enqueueFormattingSnapshot(
                                    $effectiveFormattingBuffer,
                                    $row,
                                    $table,
                                    $exportColumns,
                                    $safeFormattingColumns,
                                    $effectiveFormattingContext,
                                    $request,
                                    $redactionPlan,
                                    $dlpContext['sensitive_keys'],
                                    $dlpContext['sensitive_attributes'],
                                    $dlpContext['all_columns_by_key'],
                                    $dlpContext['visible_key_set'],
                                    $dlpContext['excluded_formula_set'],
                                    $dlpContext['allowed_formula_set'],
                                );
                            }

                            $dummyMax = [];
                            $extracted = self::extractWorkbookPrimaryRow(
                                $row,
                                $planner,
                                $request,
                                $dummyMax,
                                $redactionPlan,
                                $redactionProfile,
                                $table,
                                $config,
                            );
                            $fxCells = $effectiveFxContext !== null
                                ? self::applyFxToWorkbookPrimaryRow(
                                    $row,
                                    $extracted,
                                    $primaryEntries,
                                    $effectiveFxContext,
                                    $fxConfig,
                                    $fxExportMode,
                                    $convertibleFxColumns,
                                    $convertibleFxKeySet,
                                    $fxFallbackState,
                                )
                                : [];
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
                                table: $table,
                                config: $config,
                            );

                            $expanded = $planner->expandPrimaryRow($extracted, $slotCounts);

                            if ($comparableExportColumns !== [] || $fxCells !== []) {
                                $compCells = $comparableExportColumns !== []
                                    ? self::extractComparisonCellsForRow(
                                        $row,
                                        $rowKeyColumn,
                                        $comparableExportColumns,
                                        $chunkComparisons,
                                    )
                                    : [];

                                yield [...$expanded, ...$compCells, ...$fxCells];
                            } else {
                                yield $expanded;
                            }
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
                formattingContext: $effectiveFormattingContext,
                formattingRowBuffer: $effectiveFormattingBuffer,
                builder: $builder,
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
     * @param  AbstractTable<mixed>|null  $table
     * @return list<mixed>
     */
    private static function extractWorkbookPrimaryRow(
        mixed $row,
        XlsxWorkbookPlanner $planner,
        Request $request,
        array &$observedMaxSlots,
        ?ExportRedactionPlan $redactionPlan = null,
        ?ExportRedactionProfile $redactionProfile = null,
        ?AbstractTable $table = null,
        ?TableConfig $config = null,
    ): array {
        $extracted = [];

        foreach ($planner->getPrimaryEntries() as $entry) {
            /** @var Column<mixed> $column */
            $column = $entry['column'];

            if ($entry['mode'] === XlsxMultiSelectMode::Slots && $entry['slot_config'] !== null) {
                $vals = self::extractSlotValues($row, $column, $request, $redactionPlan, $redactionProfile, $table, $config);

                if (! $entry['slot_config']->allowDuplicates) {
                    $vals = array_values(array_unique($vals));
                }

                $colKey = $entry['key'];
                $observedMaxSlots[$colKey] = max($observedMaxSlots[$colKey] ?? 0, count($vals));
                $extracted[] = $vals;

                continue;
            }

            $extracted[] = self::extractColumnValue($row, $column, $request, $redactionPlan, $redactionProfile, $table, $config);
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
     * @param  AbstractTable<mixed>|null  $table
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
        ?AbstractTable $table = null,
        ?TableConfig $config = null,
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
                table: $table,
                config: $config,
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
                table: $table,
                config: $config,
            );
            $selected = array_flip($column->extractExportValues($row, $request, $table, $config));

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
     * @param  AbstractTable<mixed>|null  $table
     */
    private static function extractParentKeyValue(
        mixed $row,
        string $parentKeyColumn,
        array $primaryColumnsByKey,
        Request $request,
        ?ExportRedactionPlan $redactionPlan = null,
        ?ExportRedactionProfile $redactionProfile = null,
        array $allColumnsByKey = [],
        ?AbstractTable $table = null,
        ?TableConfig $config = null,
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

            return self::extractColumnValue($row, $column, $request, $effectivePlan, $redactionProfile, $table, $config);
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
     * @param  AbstractTable<mixed>  $table
     * @param  list<array<string, mixed>>|null  $preResolvedRules
     * @param  list<Column<mixed>>|null  $exportColumns
     */
    public static function buildFormattingContext(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        TableQueryState $state,
        Request $request,
        ?array $preResolvedRules = null,
        ?ExportRedactionPlan $redactionPlan = null,
        ?array $exportColumns = null,
    ): ?ExportFormattingContext {
        if (! $config->allowsConditionalFormatting() || ! $config->allowsFormattingExportStyling()) {
            return null;
        }

        $safeColumns = self::resolveSafeFormattingColumns($builder, $request, $redactionPlan, $exportColumns);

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
     * Resolve visible, exportable, non-sensitive, unredacted columns eligible for conditional formatting evaluation.
     *
     * @param  list<Column<mixed>>|null  $exportColumns
     * @return list<Column<mixed>>
     */
    public static function resolveSafeFormattingColumns(
        TableBuilder $builder,
        Request $request,
        ?ExportRedactionPlan $redactionPlan = null,
        ?array $exportColumns = null,
    ): array {
        $dlpContext = self::buildDlpSafetyContext($builder, $request, $exportColumns ?? []);

        return self::filterSafeFormattingColumns($builder, $request, $redactionPlan, $exportColumns, $dlpContext);
    }

    /**
     * @param  list<Column<mixed>>|null  $exportColumns
     * @param  array{
     *     sensitive_keys: array<string, true>,
     *     sensitive_attributes: array<string, true>,
     *     all_columns_by_key: array<string, Column<mixed>>,
     *     visible_key_set: array<string, true>,
     *     excluded_formula_set: array<string, int>,
     *     allowed_formula_set: array<string, int>|null,
     * }  $dlpContext
     * @return list<Column<mixed>>
     */
    private static function filterSafeFormattingColumns(
        TableBuilder $builder,
        Request $request,
        ?ExportRedactionPlan $redactionPlan,
        ?array $exportColumns,
        array $dlpContext,
    ): array {
        $exportedKeySet = null;

        if ($exportColumns !== null) {
            $exportedKeySet = [];

            foreach ($exportColumns as $col) {
                $exportedKeySet[$col->getKey()] = true;
            }
        }

        $safe = [];

        foreach ($builder->columns() as $column) {
            if (! $column->isVisible($request) || ! $column->isExportable() || ! $column->isConditionallyFormattable()) {
                continue;
            }

            if ($exportedKeySet !== null && ! isset($exportedKeySet[$column->getKey()])) {
                continue;
            }

            if (! self::isColumnDlpSafe(
                $column,
                $request,
                $redactionPlan,
                $dlpContext['sensitive_keys'],
                $dlpContext['sensitive_attributes'],
                $dlpContext['all_columns_by_key'],
                $dlpContext['visible_key_set'],
                $dlpContext['excluded_formula_set'],
                $dlpContext['allowed_formula_set'],
            )) {
                continue;
            }

            $safe[] = $column;
        }

        return $safe;
    }

    /**
     * Precompute sensitive targets, column lookup maps, visibility, and formula reference boundaries for DLP safety checks.
     *
     * @param  list<Column<mixed>>  $exportColumns
     * @return array{
     *     sensitive_keys: array<string, true>,
     *     sensitive_attributes: array<string, true>,
     *     all_columns_by_key: array<string, Column<mixed>>,
     *     visible_key_set: array<string, true>,
     *     excluded_formula_set: array<string, int>,
     *     allowed_formula_set: array<string, int>|null,
     * }
     */
    private static function buildDlpSafetyContext(
        ?TableBuilder $builder,
        Request $request,
        array $exportColumns = [],
    ): array {
        if ($builder !== null) {
            // Export DLP evaluates ->sensitive() per-actor via ExportRedactionPlan below; keep MaskedTextCell targets strictly blocked.
            $sensitive = TableQueryEngine::resolveSensitiveColumnTargets($builder, includeFlaggedSensitive: false);
            $sensitiveKeys = $sensitive['keys'];
            $sensitiveAttributes = $sensitive['attributes'];
            $allColumnsByKey = XlsxWorkbookPlanner::indexColumnsByKey($builder->columns(), $exportColumns);
            $formulaConfig = $builder->formulaColumnsConfig();
        } else {
            $sensitiveKeys = [];
            $sensitiveAttributes = [];

            foreach ($exportColumns as $col) {
                if ($col->getComponent() instanceof MaskedTextCell) {
                    $sensitiveKeys[$col->getKey()] = true;
                    $sensitiveAttributes[$col->getKey()] = true;
                    $sensitiveAttributes[$col->getAttribute()] = true;

                    if ($col->getJsonPath() !== null) {
                        $sensitiveAttributes[(string) $col->getJsonPath()] = true;
                    }
                }
            }

            $allColumnsByKey = XlsxWorkbookPlanner::indexColumnsByKey($exportColumns);
            $formulaConfig = null;
        }

        $visibleKeySet = [];

        foreach ($allColumnsByKey as $key => $col) {
            if ($col->isVisible($request)) {
                $visibleKeySet[$key] = true;
            }
        }

        $excludedFormulaSet = $formulaConfig !== null ? array_flip($formulaConfig->getExcludedColumns()) : [];
        $allowedFormulaSet = $formulaConfig?->getAllowedReferenceColumns() !== null
            ? array_flip($formulaConfig->getAllowedReferenceColumns())
            : null;

        return [
            'sensitive_keys' => $sensitiveKeys,
            'sensitive_attributes' => $sensitiveAttributes,
            'all_columns_by_key' => $allColumnsByKey,
            'visible_key_set' => $visibleKeySet,
            'excluded_formula_set' => $excludedFormulaSet,
            'allowed_formula_set' => $allowedFormulaSet,
        ];
    }

    /**
     * Single shared DLP-safety predicate governing both conditional formatting and XLSX styling/cellMeta suppression.
     *
     * @param  Column<mixed>  $column
     * @param  array<string, true>  $sensitiveKeys
     * @param  array<string, true>  $sensitiveAttributes
     * @param  array<string, Column<mixed>>  $allColumnsByKey
     * @param  array<string, true>  $visibleKeySet
     * @param  array<string, int|true>  $excludedFormulaSet
     * @param  array<string, int|true>|null  $allowedFormulaSet
     */
    private static function isColumnDlpSafe(
        Column $column,
        Request $request,
        ?ExportRedactionPlan $redactionPlan,
        array $sensitiveKeys,
        array $sensitiveAttributes,
        array $allColumnsByKey,
        array $visibleKeySet,
        array $excludedFormulaSet = [],
        ?array $allowedFormulaSet = null,
    ): bool {
        if ($column->getComponent() instanceof MaskedTextCell) {
            return false;
        }

        $key = $column->getKey();

        if (
            isset($sensitiveKeys[$key])
            || TableQueryEngine::matchesSensitiveTarget($key, $sensitiveAttributes)
            || TableQueryEngine::matchesSensitiveTarget($column->getAttribute(), $sensitiveAttributes)
            || TableQueryEngine::matchesSensitiveTarget($column->getJsonPath(), $sensitiveAttributes)
        ) {
            return false;
        }

        if ($redactionPlan !== null) {
            if ($redactionPlan->isOmitted($key) || $redactionPlan->strategyFor($key) !== RedactionStrategy::Allow->value) {
                return false;
            }

            $childSheet = $column->getExportChildSheet();

            if ($childSheet !== null) {
                $childSheetKey = $childSheet->getKey();

                if (
                    $childSheetKey !== $key
                    && ($redactionPlan->isOmitted($childSheetKey) || $redactionPlan->strategyFor($childSheetKey) !== RedactionStrategy::Allow->value)
                ) {
                    return false;
                }

                $childRedaction = XlsxWorkbookPlanner::resolveOwningColumnChildRedaction(
                    column: $column,
                    allColumnsByKey: $allColumnsByKey !== [] ? $allColumnsByKey : [$key => $column],
                    request: $request,
                    redactionPlan: $redactionPlan,
                );

                if (
                    $childRedaction['strategy'] !== RedactionStrategy::Allow->value
                    || $childRedaction['has_non_allow_non_omit_child']
                    || $childRedaction['all_children_omitted']
                ) {
                    return false;
                }
            }
        }

        if ($column->isSensitive() || $column->getExportRedaction() !== null) {
            if ($redactionPlan !== null) {
                if (($redactionPlan->columnStrategies[$key] ?? null) !== RedactionStrategy::Allow->value) {
                    return false;
                }
            } elseif ($column->getExportRedaction() !== RedactionStrategy::Allow) {
                return false;
            }
        }

        if ($column instanceof FormulaColumn) {
            try {
                $ast = $column->parsedAst();
            } catch (Throwable) {
                return false;
            }

            foreach ($ast->referencedColumns as $refKey) {
                $refCol = $allColumnsByKey[$refKey] ?? null;

                if (
                    $refCol === null
                    || $refCol instanceof FormulaColumn
                    || ! isset($visibleKeySet[$refKey])
                    || ! $refCol->isExportable()
                    || isset($excludedFormulaSet[$refKey])
                    || ($allowedFormulaSet !== null && ! isset($allowedFormulaSet[$refKey]))
                    || ! self::isColumnDlpSafe(
                        $refCol,
                        $request,
                        $redactionPlan,
                        $sensitiveKeys,
                        $sensitiveAttributes,
                        $allColumnsByKey,
                        $visibleKeySet,
                        $excludedFormulaSet,
                        $allowedFormulaSet,
                    )
                ) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param  Column<mixed>  $column
     * @param  array<string, true>  $sensitiveKeys
     * @param  array<string, true>  $sensitiveAttributes
     * @param  array<string, Column<mixed>>  $allColumnsByKey
     * @param  array<string, true>|null  $visibleKeySet
     * @param  array<string, int|true>  $excludedFormulaSet
     * @param  array<string, int|true>|null  $allowedFormulaSet
     */
    private static function isColumnStylingSuppressed(
        Column $column,
        ?ExportRedactionPlan $redactionPlan,
        ?Request $request = null,
        array $sensitiveKeys = [],
        array $sensitiveAttributes = [],
        array $allColumnsByKey = [],
        ?array $visibleKeySet = null,
        array $excludedFormulaSet = [],
        ?array $allowedFormulaSet = null,
    ): bool {
        $effectiveRequest = $request ?? Request::create('/');
        $effectiveAllColumns = $allColumnsByKey !== [] ? $allColumnsByKey : [$column->getKey() => $column];

        if ($visibleKeySet === null) {
            $visibleKeySet = [];

            foreach ($effectiveAllColumns as $key => $col) {
                if ($col->isVisible($effectiveRequest)) {
                    $visibleKeySet[$key] = true;
                }
            }
        }

        return ! self::isColumnDlpSafe(
            $column,
            $effectiveRequest,
            $redactionPlan,
            $sensitiveKeys,
            $sensitiveAttributes,
            $effectiveAllColumns,
            $visibleKeySet,
            $excludedFormulaSet,
            $allowedFormulaSet,
        );
    }

    /**
     * @param  list<Column<mixed>>  $exportColumns
     * @return list<string>
     */
    private static function maskedExportColumnKeys(
        array $exportColumns,
        ?ExportRedactionPlan $redactionPlan = null,
        ?Request $request = null,
        ?TableBuilder $builder = null,
    ): array {
        $effectiveRequest = $request ?? Request::create('/');
        $dlp = self::buildDlpSafetyContext($builder, $effectiveRequest, $exportColumns);
        $keys = [];

        foreach ($exportColumns as $column) {
            if (self::isColumnStylingSuppressed(
                $column,
                $redactionPlan,
                $effectiveRequest,
                $dlp['sensitive_keys'],
                $dlp['sensitive_attributes'],
                $dlp['all_columns_by_key'],
                $dlp['visible_key_set'],
                $dlp['excluded_formula_set'],
                $dlp['allowed_formula_set'],
            )) {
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
     * @param  array<string, true>  $sensitiveKeys
     * @param  array<string, true>  $sensitiveAttributes
     * @param  array<string, Column<mixed>>  $allColumnsByKey
     * @param  array<string, true>|null  $visibleKeySet
     * @param  array<string, int|true>  $excludedFormulaSet
     * @param  array<string, int|true>|null  $allowedFormulaSet
     */
    private static function enqueueFormattingSnapshot(
        SplQueue $buffer,
        mixed $row,
        AbstractTable $table,
        array $exportColumns,
        array $safeColumns,
        ExportFormattingContext $ctx,
        ?Request $request = null,
        ?ExportRedactionPlan $redactionPlan = null,
        array $sensitiveKeys = [],
        array $sensitiveAttributes = [],
        array $allColumnsByKey = [],
        ?array $visibleKeySet = null,
        array $excludedFormulaSet = [],
        ?array $allowedFormulaSet = null,
    ): void {
        $cells = [];
        $rawCache = [];

        foreach ($safeColumns as $column) {
            if ($column->getComponent() instanceof AttachmentCell) {
                continue;
            }

            if ($column instanceof FormulaColumn && $request !== null) {
                $column->activateRequest($request);
            }

            $colKey = $column->getKey();
            $raw = $column->extractValue($row);
            $rawCache[$colKey] = $raw;
            $cells[$colKey] = $column->getComponent()->serializeValue($raw, $row);
        }

        $cellMeta = [];

        foreach ($exportColumns as $column) {
            if (self::isColumnStylingSuppressed(
                $column,
                $redactionPlan,
                $request,
                $sensitiveKeys,
                $sensitiveAttributes,
                $allColumnsByKey,
                $visibleKeySet,
                $excludedFormulaSet,
                $allowedFormulaSet,
            )) {
                continue;
            }

            if ($column instanceof FormulaColumn && $request !== null) {
                $column->activateRequest($request);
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
     * @param  AbstractTable<mixed>|null  $table
     * @return list<scalar|null>
     */
    public static function extractRow(
        mixed $row,
        array $columns,
        Request $request,
        ?ExportRedactionPlan $redactionPlan = null,
        ?ExportRedactionProfile $redactionProfile = null,
        ?AbstractTable $table = null,
        ?TableConfig $config = null,
    ): array {
        $values = [];

        foreach ($columns as $column) {
            if ($column instanceof FormulaColumn) {
                $column->activateRequest($request);
            }

            $values[] = self::extractColumnValue($row, $column, $request, $redactionPlan, $redactionProfile, $table, $config);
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
     * @param  AbstractTable<mixed>|null  $table
     */
    private static function extractColumnValue(
        mixed $row,
        Column $column,
        Request $request,
        ?ExportRedactionPlan $redactionPlan,
        ?ExportRedactionProfile $redactionProfile,
        ?AbstractTable $table = null,
        ?TableConfig $config = null,
    ): string|int|float|bool|null {
        if ($column instanceof FormulaColumn) {
            $column->activateRequest($request);
        }

        $rawComponent = $column->getComponent();

        if ($rawComponent instanceof AttachmentCell && ! $rawComponent->canViewForExport($request, $row, $table, $config)) {
            return null;
        }

        if ($redactionPlan === null) {
            $val = $column->formatForExport($row, $request, $table, $config);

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

        if ($component instanceof AttachmentCell && ! $component->canViewForExport($request, $row, $table, $config)) {
            return null;
        }

        if ($strategy === RedactionStrategy::Allow->value) {
            if ($component instanceof MaskedTextCell && ! $component->allowsExportUnmasked($request) && $redactionPlan->allowsMaskedCell($key)) {
                $val = ExportValueExtractor::normalize($effectiveColumn->extractValue($row));
            } else {
                $val = $effectiveColumn->formatForExport($row, $request, $table, $config);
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
            $items = $effectiveColumn->extractExportValues($row, $request, $table, $config);
            $redacted = self::redactSlotItems($items, $strategy, $row, $effectiveColumn, $request, $redactionPlan, $redactionProfile, $ruleKey);
            $val = implode($effectiveColumn->getExportSeparator(), $redacted);
        } else {
            $raw = $effectiveColumn->formatForExport($row, $request, $table, $config);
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
     * @param  AbstractTable<mixed>|null  $table
     * @return list<string>
     */
    private static function extractSlotValues(
        mixed $row,
        Column $column,
        Request $request,
        ?ExportRedactionPlan $redactionPlan,
        ?ExportRedactionProfile $redactionProfile,
        ?AbstractTable $table = null,
        ?TableConfig $config = null,
    ): array {
        if ($column instanceof FormulaColumn) {
            $column->activateRequest($request);
        }

        $rawComponent = $column->getComponent();

        if ($rawComponent instanceof AttachmentCell && ! $rawComponent->canViewForExport($request, $row, $table, $config)) {
            return [];
        }

        if ($redactionPlan === null) {
            return $column->extractExportValues($row, $request, $table, $config);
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

        if ($component instanceof AttachmentCell && ! $component->canViewForExport($request, $row, $table, $config)) {
            return [];
        }

        if ($component instanceof MaskedTextCell) {
            $raw = $effectiveColumn->extractValue($row);

            if ($strategy === RedactionStrategy::Allow->value) {
                if (! $component->allowsExportUnmasked($request) && $redactionPlan->allowsMaskedCell($key)) {
                    return self::normalizeSlotValues(ExportValueExtractor::normalize($raw));
                }

                return $effectiveColumn->extractExportValues($row, $request, $table, $config);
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

        $vals = $effectiveColumn->extractExportValues($row, $request, $table, $config);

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
     * @param  list<Column<mixed>>  $safeFormattingColumns
     * @param  array<string, true>  $sensitiveKeys
     * @param  array<string, true>  $sensitiveAttributes
     * @param  array<string, Column<mixed>>  $allColumnsByKey
     * @param  array<string, true>|null  $visibleKeySet
     * @param  array<string, int|true>  $excludedFormulaSet
     * @param  array<string, int|true>|null  $allowedFormulaSet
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
        ?ExportRedactionPlan $redactionPlan = null,
        array $sensitiveKeys = [],
        array $sensitiveAttributes = [],
        array $allColumnsByKey = [],
        ?array $visibleKeySet = null,
        array $excludedFormulaSet = [],
        ?array $allowedFormulaSet = null,
    ): Generator {
        if ($rows === []) {
            return;
        }

        $effectiveChunk = max(1, $chunkSize);

        foreach (array_chunk($rows, $effectiveChunk) as $chunk) {
            foreach (self::flushDataSourceBuffer(
                $chunk,
                $table,
                $queryContext,
                $exportColumns,
                $request,
                $extractRow,
                $onChunkProcessed,
                $formattingContext,
                $formattingRowBuffer,
                $safeFormattingColumns,
                $redactionPlan,
                $sensitiveKeys,
                $sensitiveAttributes,
                $allColumnsByKey,
                $visibleKeySet,
                $excludedFormulaSet,
                $allowedFormulaSet,
            ) as $outRow) {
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
     * @param  array<string, true>  $sensitiveKeys
     * @param  array<string, true>  $sensitiveAttributes
     * @param  array<string, Column<mixed>>  $allColumnsByKey
     * @param  array<string, true>|null  $visibleKeySet
     * @param  array<string, int|true>  $excludedFormulaSet
     * @param  array<string, int|true>|null  $allowedFormulaSet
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
        ?ExportRedactionPlan $redactionPlan = null,
        array $sensitiveKeys = [],
        array $sensitiveAttributes = [],
        array $allColumnsByKey = [],
        ?array $visibleKeySet = null,
        array $excludedFormulaSet = [],
        ?array $allowedFormulaSet = null,
    ): Generator {
        $collection = new Collection($buffer);
        $table->afterPaginate($collection, $queryContext);
        $table->authorizeMany($collection, $request);

        foreach ($collection as $row) {
            if ($formattingContext !== null && $formattingRowBuffer !== null) {
                self::enqueueFormattingSnapshot(
                    $formattingRowBuffer,
                    $row,
                    $table,
                    $exportColumns,
                    $safeFormattingColumns,
                    $formattingContext,
                    $request,
                    $redactionPlan,
                    $sensitiveKeys,
                    $sensitiveAttributes,
                    $allColumnsByKey,
                    $visibleKeySet,
                    $excludedFormulaSet,
                    $allowedFormulaSet,
                );
            }

            yield $extractRow($row, $exportColumns, $request);
        }

        if ($onChunkProcessed !== null) {
            $onChunkProcessed($collection->count());
        }
    }

    /**
     * @param  list<Column<mixed>>  $comparableExportColumns
     * @return list<string>
     */
    private static function buildComparisonExportHeaders(array $comparableExportColumns): array
    {
        $headers = [];

        foreach ($comparableExportColumns as $col) {
            $label = $col->getLabel();
            $headers[] = "{$label} (Prior)";
            $headers[] = "{$label} (\u{0394})";
            $headers[] = "{$label} (\u{0394}%)";
        }

        return $headers;
    }

    /**
     * @param  DataSource<mixed>|null  $customDataSource
     * @param  AbstractTable<mixed>  $table
     * @param  list<Column<mixed>>  $exportColumns
     * @param  list<Column<mixed>>  $comparableExportColumns
     * @param  list<string|int>  $rawIds
     * @param  list<string|int>  $excludedIds
     * @param  EloquentBuilder<Model>|null  $query
     * @param  list<Model>|null  $preloadedPageModels
     * @param  (callable(int): void)|null  $onChunkProcessed
     * @param  list<Column<mixed>>  $safeFormattingColumns
     * @param  array{sensitive_keys: array<string, true>, sensitive_attributes: array<string, true>, all_columns_by_key: array<string, Column<mixed>>, visible_key_set: array<string, true>|null, excluded_formula_set: array<string, int|true>, allowed_formula_set: array<string, int|true>|null}|null  $dlpContext
     * @param  list<Column<mixed>>  $convertibleFxColumns
     * @param  array<string, true>  $convertibleFxKeySet
     * @param  array{provider: ?FxRateProvider, memo: array<string, mixed>, lookups: int}  $fxFallbackState
     * @return Generator<int, list<scalar|null>>
     */
    private static function streamRowsWithPeriodComparison(
        ?DataSource $customDataSource,
        AbstractTable $table,
        TableConfig $config,
        TableQueryContext $queryContext,
        array $exportColumns,
        array $comparableExportColumns,
        PeriodComparisonResolver $comparisonResolver,
        string $scope,
        array $rawIds,
        array $excludedIds,
        ?EloquentBuilder $query,
        ?array $preloadedPageModels,
        int $chunkSize,
        Request $request,
        ?callable $onChunkProcessed,
        ?ExportRedactionPlan $redactionPlan,
        ?ExportRedactionProfile $redactionProfile,
        ?ExportFormattingContext $formattingContext,
        ?SplQueue $formattingRowBuffer,
        array $safeFormattingColumns,
        ?array $dlpContext,
        ?FxExecutionContext $fxContext = null,
        ?FxConfig $fxConfig = null,
        string $fxExportMode = 'both',
        array $convertibleFxColumns = [],
        array $convertibleFxKeySet = [],
        array $fxFallbackState = ['provider' => null, 'memo' => [], 'lookups' => 0],
    ): Generator {
        $chunkStream = $customDataSource !== null
            ? self::streamDataSourceModelChunks($customDataSource, $table, $config, $queryContext, $scope, $rawIds, $excludedIds, $chunkSize)
            : self::streamEloquentModelChunks($query, $scope, $queryContext->state->page, $queryContext->state->perPage, $chunkSize, $preloadedPageModels, $table, $config, $queryContext, $request, $config->getPaginationMode());

        $engine = $comparableExportColumns !== [] ? new TableQueryEngine : null;
        $rowKeyColumn = $config->getRowKey();

        foreach ($chunkStream as $chunkModels) {
            $chunkComparisons = ($engine !== null && $comparableExportColumns !== [])
                ? $comparisonResolver->resolveForRowChunk(
                    $engine,
                    $queryContext,
                    $chunkModels,
                    $comparableExportColumns,
                    $customDataSource,
                )
                : [];

            foreach ($chunkModels as $row) {
                if ($formattingContext !== null && $formattingRowBuffer !== null && $dlpContext !== null) {
                    self::enqueueFormattingSnapshot(
                        $formattingRowBuffer,
                        $row,
                        $table,
                        $exportColumns,
                        $safeFormattingColumns,
                        $formattingContext,
                        $request,
                        $redactionPlan,
                        $dlpContext['sensitive_keys'],
                        $dlpContext['sensitive_attributes'],
                        $dlpContext['all_columns_by_key'],
                        $dlpContext['visible_key_set'],
                        $dlpContext['excluded_formula_set'],
                        $dlpContext['allowed_formula_set'],
                    );
                }

                $baseRow = self::extractRow($row, $exportColumns, $request, $redactionPlan, $redactionProfile, $table, $config);
                $compCells = $comparableExportColumns !== []
                    ? self::extractComparisonCellsForRow($row, $rowKeyColumn, $comparableExportColumns, $chunkComparisons)
                    : [];
                $fxCells = $fxContext !== null
                    ? self::applyFxToFlatRow(
                        $row,
                        $baseRow,
                        $exportColumns,
                        $fxContext,
                        $fxConfig,
                        $fxExportMode,
                        $convertibleFxColumns,
                        $convertibleFxKeySet,
                        $fxFallbackState,
                    )
                    : [];

                yield [...$baseRow, ...$compCells, ...$fxCells];
            }

            if ($onChunkProcessed !== null) {
                $onChunkProcessed(count($chunkModels));
            }
        }
    }

    /**
     * @param  list<Column<mixed>>  $comparableExportColumns
     * @param  array<string, array<string, array<string, mixed>>>  $chunkComparisons
     * @return list<scalar|null>
     */
    private static function extractComparisonCellsForRow(
        mixed $row,
        string $rowKeyColumn,
        array $comparableExportColumns,
        array $chunkComparisons,
    ): array {
        $rawKey = data_get($row, $rowKeyColumn);
        $rowKeyStr = (is_int($rawKey) || is_string($rawKey)) ? (string) $rawKey : '';
        $rowComp = $rowKeyStr !== '' ? ($chunkComparisons[$rowKeyStr] ?? []) : [];
        $cells = [];

        foreach ($comparableExportColumns as $col) {
            $metric = $rowComp[$col->getKey()] ?? null;

            if (! is_array($metric)) {
                $cells[] = null;
                $cells[] = null;
                $cells[] = null;

                continue;
            }

            $prior = $metric['prior'] ?? null;
            $delta = $metric['delta'] ?? null;

            $cells[] = is_int($prior) || is_float($prior) ? $prior : null;
            $cells[] = is_int($delta) || is_float($delta) ? $delta : null;
            $cells[] = self::formatExportDeltaPercent($metric);
        }

        return $cells;
    }

    /**
     * @param  array<string, mixed>  $metric
     */
    private static function formatExportDeltaPercent(array $metric): ?string
    {
        $status = (string) ($metric['status'] ?? '');

        if ($status === 'new') {
            return (string) trans('tabula::tabula.comparison.status_new');
        }

        if ($status === 'zero_baseline') {
            return (string) trans('tabula::tabula.comparison.status_na');
        }

        if ($status === 'currency_mismatch') {
            return (string) trans('tabula::tabula.comparison.status_currency_mismatch');
        }

        if ($status === 'missing_current' || ! isset($metric['delta_percent']) || ! is_numeric($metric['delta_percent'])) {
            return null;
        }

        $pct = (float) $metric['delta_percent'];
        $formatted = number_format(abs($pct), 1, '.', '');

        if ($status === 'capped') {
            return ($pct >= 0.0 ? '>+' : '<-').$formatted.'%';
        }

        $sign = $pct > 0.0 ? '+' : ($pct < 0.0 ? '-' : '');

        return $sign.$formatted.'%';
    }

    /**
     * Build sanitized driver options for PdfExportDriver (brand, layout, active filters, DLP-safe summaries, and row cap).
     *
     * @param  list<Column<mixed>>  $exportColumns
     * @param  EloquentBuilder<Model>|null  $query
     * @param  list<Model>|null  $preloadedPageModels
     * @param  DataSource<mixed>|null  $customDataSource
     * @param  list<list<scalar|null>>  $metadataHeader
     * @param  array{sensitive_keys: array<string, true>, sensitive_attributes: array<string, true>, all_columns_by_key: array<string, Column<mixed>>, visible_key_set: array<string, true>, excluded_formula_set: array<string, int>, allowed_formula_set: array<string, int>|null}|null  $dlpContext
     * @return array<string, mixed>
     */
    private static function buildPdfDriverOptions(
        ExportConfig $exportConfig,
        array $exportColumns,
        TableQueryContext $queryContext,
        Request $request,
        string $scope,
        ?EloquentBuilder $query,
        ?array $preloadedPageModels,
        ?DataSource $customDataSource,
        array $metadataHeader,
        ?string $watermark,
        ?ExportRedactionPlan $redactionPlan,
        ?array $dlpContext,
        TableBuilder $builder,
        ?string $pdfPaper = null,
        ?string $pdfOrientation = null,
        ?FxExecutionContext $fxContext = null,
    ): array {
        $pdfBrand = $exportConfig->resolvePdfBrandConfig($request) ?? PdfBrandConfig::fromConfig();
        $hardMaxRows = ContainerConfig::int('tabula.exports.drivers.pdf.hard_max_rows', 25000, min: 1);
        $pdfDlpContext = $dlpContext ?? self::buildDlpSafetyContext($builder, $request, $exportColumns);

        $options = [
            'pdf_brand' => $pdfBrand,
            'metadata_header' => $metadataHeader,
            'watermark' => $watermark,
            'max_rows' => min($pdfBrand->getMaxRows(), $hardMaxRows),
        ];

        if ($pdfPaper !== null && $pdfPaper !== '') {
            $options['pdf_paper'] = $pdfPaper;
        }

        if ($pdfOrientation !== null && $pdfOrientation !== '') {
            $options['pdf_orientation'] = $pdfOrientation;
        }

        if ($pdfBrand->includesActiveFilters()) {
            $activeFilters = self::buildPdfActiveFilters($queryContext, $redactionPlan, $pdfDlpContext);

            if ($activeFilters !== []) {
                $options['active_filters'] = $activeFilters;
            }
        }

        if ($pdfBrand->includesSummaries()) {
            $summaries = self::buildPdfSummaries(
                $queryContext,
                $exportColumns,
                $request,
                $scope,
                $query,
                $preloadedPageModels,
                $customDataSource,
                $redactionPlan,
                $pdfDlpContext,
                $fxContext,
            );

            if ($summaries !== []) {
                $options['summaries'] = $summaries;
            }
        }

        return $options;
    }

    /**
     * @param  array{sensitive_keys: array<string, true>, sensitive_attributes: array<string, true>, all_columns_by_key: array<string, Column<mixed>>, visible_key_set: array<string, true>, excluded_formula_set: array<string, int>, allowed_formula_set: array<string, int>|null}  $dlpContext
     * @return list<array{label: string, value: string}>
     */
    private static function buildPdfActiveFilters(
        TableQueryContext $queryContext,
        ?ExportRedactionPlan $redactionPlan,
        array $dlpContext,
    ): array {
        $visibleFiltersByKey = [];

        foreach ($queryContext->visibleFilters as $filter) {
            $visibleFiltersByKey[$filter->getKey()] = $filter;
        }

        $items = [];

        foreach ($queryContext->state->filters as $key => $value) {
            if ($value === null || $value === '' || $value === []) {
                continue;
            }

            if (! isset($visibleFiltersByKey[$key])) {
                continue;
            }

            if (
                isset($dlpContext['sensitive_keys'][$key])
                || TableQueryEngine::matchesSensitiveTarget($key, $dlpContext['sensitive_attributes'])
                || ($redactionPlan !== null && $redactionPlan->strategyFor($key) !== RedactionStrategy::Allow->value)
            ) {
                continue;
            }

            $formatted = self::stringifyPdfPairValue($value);

            if ($formatted !== '') {
                $items[] = [
                    'label' => $visibleFiltersByKey[$key]->getLabel(),
                    'value' => $formatted,
                ];
            }
        }

        if ($queryContext->state->search !== '') {
            $items[] = ['label' => 'Search', 'value' => $queryContext->state->search];
        }

        if ($queryContext->state->tab !== null && $queryContext->state->tab !== '') {
            $items[] = ['label' => 'Tab', 'value' => $queryContext->state->tab];
        }

        return $items;
    }

    /**
     * Compute DLP-safe PDF footer summaries, excluding sensitive, masked, redacted, and tainted formula columns.
     *
     * @param  list<Column<mixed>>  $exportColumns
     * @param  EloquentBuilder<Model>|null  $query
     * @param  list<Model>|null  $preloadedPageModels
     * @param  DataSource<mixed>|null  $customDataSource
     * @param  array{sensitive_keys: array<string, true>, sensitive_attributes: array<string, true>, all_columns_by_key: array<string, Column<mixed>>, visible_key_set: array<string, true>, excluded_formula_set: array<string, int>, allowed_formula_set: array<string, int>|null}  $dlpContext
     * @return list<array{label: string, value: string}>
     */
    private static function buildPdfSummaries(
        TableQueryContext $queryContext,
        array $exportColumns,
        Request $request,
        string $scope,
        ?EloquentBuilder $query,
        ?array $preloadedPageModels,
        ?DataSource $customDataSource,
        ?ExportRedactionPlan $redactionPlan,
        array $dlpContext,
        ?FxExecutionContext $fxContext = null,
    ): array {
        $safeSummaryColumns = [];

        foreach ($exportColumns as $col) {
            if ($col->getSummarizers() === [] || ! $col->isVisible($request) || ! $col->isExportable()) {
                continue;
            }

            if (! self::isColumnDlpSafe(
                $col,
                $request,
                $redactionPlan,
                $dlpContext['sensitive_keys'],
                $dlpContext['sensitive_attributes'],
                $dlpContext['all_columns_by_key'],
                $dlpContext['visible_key_set'],
                $dlpContext['excluded_formula_set'],
                $dlpContext['allowed_formula_set'],
            )) {
                continue;
            }

            $safeSummaryColumns[] = $col;
        }

        if ($safeSummaryColumns === []) {
            return [];
        }

        $isPageScope = $scope === 'page';

        if ($isPageScope && ($preloadedPageModels === null || $preloadedPageModels === [])) {
            return [];
        }

        if (! $isPageScope && $customDataSource === null && $query === null) {
            return [];
        }

        $pageCollection = $isPageScope && $preloadedPageModels !== null
            ? new Collection($preloadedPageModels)
            : new Collection;
        $scopedQuery = (! $isPageScope && $query !== null)
            ? (clone $query)->setEagerLoads([])
            : null;
        $engine = new TableQueryEngine;
        $computed = $engine->computeColumnSummaries(
            $queryContext,
            $safeSummaryColumns,
            $pageCollection,
            $customDataSource,
            skipFiltered: $isPageScope,
            scopedQuery: $scopedQuery,
            fxContext: $fxContext,
        );

        $expectedScope = $isPageScope ? SummaryScope::Page->value : SummaryScope::Filtered->value;
        $items = [];

        foreach ($safeSummaryColumns as $col) {
            $entries = $computed[$col->getKey()] ?? [];

            foreach ($entries as $entry) {
                if (($entry['scope'] ?? null) !== $expectedScope) {
                    continue;
                }

                // Skip non-FX-normalized money totals when FX reporting currency is active to avoid mixing currencies.
                if (
                    $fxContext !== null
                    && $fxContext->active
                    && $col->getComponent() instanceof MoneyCell
                    && (is_array($entry['value'] ?? null) || ($entry['fx_normalized'] ?? null) === false)
                ) {
                    continue;
                }

                $formatted = self::stringifyPdfPairValue($entry['value'] ?? null);

                if ($formatted === '') {
                    continue;
                }

                $label = trim((string) ($entry['label'] ?? ''));
                $items[] = [
                    'label' => $label !== '' ? "{$col->getLabel()} ({$label})" : $col->getLabel(),
                    'value' => $formatted,
                ];
            }
        }

        return $items;
    }

    private static function stringifyPdfPairValue(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_scalar($value)) {
            return trim((string) $value);
        }

        if (is_array($value)) {
            if (array_is_list($value)) {
                $parts = [];

                foreach ($value as $entry) {
                    $str = self::stringifyPdfPairValue($entry);

                    if ($str !== '') {
                        $parts[] = $str;
                    }
                }

                return implode(', ', $parts);
            }

            if (array_key_exists('from', $value) || array_key_exists('to', $value)) {
                $from = self::stringifyPdfPairValue($value['from'] ?? null);
                $to = self::stringifyPdfPairValue($value['to'] ?? null);

                return match (true) {
                    $from !== '' && $to !== '' => "{$from} - {$to}",
                    $from !== '' => $from,
                    default => $to,
                };
            }

            $pairs = [];

            foreach ($value as $k => $v) {
                $str = self::stringifyPdfPairValue($v);

                if ($str !== '') {
                    $pairs[] = "{$k}: {$str}";
                }
            }

            return implode(', ', $pairs);
        }

        return '';
    }

    /**
     * Resolve request-scoped FX execution context for export normalization (spot or transaction_date).
     *
     * @param  list<Column<mixed>>  $convertibleFxColumns
     * @param  EloquentBuilder<Model>|null  $query
     */
    private static function resolveFxContextForExport(
        TableConfig $config,
        FxConfig $fxConfig,
        TableQueryContext $queryContext,
        array $convertibleFxColumns,
        ?EloquentBuilder $query,
        Request $request,
        ?FxRateProvider &$fallbackProvider = null,
    ): ?FxExecutionContext {
        $state = $queryContext->state;
        $requested = property_exists($state, 'currency') && is_string($state->currency)
            ? trim($state->currency)
            : '';
        $activeCurrency = $requested !== '' ? $requested : $fxConfig->getReportingCurrency();

        if ($activeCurrency === null || trim($activeCurrency) === '' || strtolower(trim($activeCurrency)) === 'native') {
            return null;
        }

        $container = Container::getInstance();
        $fxManager = $container->bound(FxManager::class)
            ? $container->make(FxManager::class)
            : new FxManager;
        $provider = $fxManager->resolveForTable($config, $request);
        $fallbackProvider = $provider;

        $fixedCurrencies = [];
        $currencyColumns = [];

        foreach ($convertibleFxColumns as $col) {
            $component = $col->getComponent();

            if (! $component instanceof MoneyCell) {
                continue;
            }

            $currencyCol = $component->getCurrencyColumn() ?? $fxConfig->getFxColumn();

            if ($currencyCol !== null && trim($currencyCol) !== '') {
                $currencyColumns[trim($currencyCol)] = trim($currencyCol);
            } else {
                $fixed = FxRateKey::normalizeCurrency($component->getCurrency());

                if ($fixed !== '') {
                    $fixedCurrencies[$fixed] = $fixed;
                }
            }
        }

        $dateColumn = $fxConfig->getDateColumn();
        $useDated = $fxConfig->getRateMode() === FxRateMode::TransactionDate && $dateColumn !== null && trim($dateColumn) !== '';
        $currencies = $fixedCurrencies;
        $datedPairs = [];

        if ($query !== null && $currencyColumns !== []) {
            $maxCurrencies = ContainerConfig::int('tabula.fx.max_distinct_currencies', 200, 1);
            $maxPairs = ContainerConfig::int('tabula.fx.max_distinct_rate_pairs', 500, 1);

            foreach ($currencyColumns as $currencyCol) {
                if (str_contains($currencyCol, '.*')) {
                    continue;
                }

                if ($useDated) {
                    $discovered = FxSqlCompiler::discoverDistinctCurrencyDatePairs($query, $currencyCol, $dateColumn, $maxPairs);

                    foreach ($discovered['pairs'] as $pair) {
                        $datedPairs[$pair['currency'].'|'.($pair['date'] ?? '')] = $pair;
                    }
                } else {
                    $discovered = FxSqlCompiler::discoverDistinctCurrencies($query, $currencyCol, $maxCurrencies);

                    foreach ($discovered['currencies'] as $code) {
                        $currencies[$code] = $code;
                    }
                }
            }
        } else {
            foreach ($fxConfig->getEffectiveAllowedCurrencies() as $code) {
                $currencies[$code] = $code;
            }
        }

        return FxExecutionContext::resolveBatch(
            provider: $provider,
            config: $fxConfig,
            activeCurrency: $activeCurrency,
            currencies: array_values($currencies),
            datedPairs: array_values($datedPairs),
        );
    }

    /**
     * Append FX reporting metadata rows without duplicating labels already supplied by the caller.
     *
     * @param  list<list<scalar|null>>  $metadataHeader
     * @param  list<Column<mixed>>  $convertibleFxColumns
     * @param  EloquentBuilder<Model>|null  $query
     * @return list<list<scalar|null>>
     */
    private static function appendFxMetadataHeader(
        array $metadataHeader,
        FxExecutionContext $fxContext,
        array $convertibleFxColumns,
        ?EloquentBuilder $query,
        ?FxConfig $fxConfig,
    ): array {
        $existingLabels = [];

        foreach ($metadataHeader as $row) {
            if (is_string($row[0] ?? null)) {
                $existingLabels[$row[0]] = true;
            }
        }

        $meta = $fxContext->toMetaArray();
        $sources = [];
        $dates = [];

        foreach ($meta['rates_used'] as $quote) {
            $sources[$quote['source']] = $quote['source'];
            $dates[$quote['as_of']] = $quote['as_of'];
        }

        ksort($sources);
        ksort($dates);

        $unconvertibleCount = $fxContext->getUnconvertibleCount();

        if ($query !== null && ! $fxContext->usesChunkedFallback() && $convertibleFxColumns !== []) {
            $unconvertibleCount = self::countUnconvertibleExportRows($query, $convertibleFxColumns[0], $fxContext, $fxConfig);
        }

        $asOfLabel = match (count($dates)) {
            0 => null,
            1 => array_values($dates)[0],
            default => array_values($dates)[0].' .. '.array_values($dates)[count($dates) - 1],
        };

        $entries = [
            ['Reporting Currency', $fxContext->reportingCurrency],
            ['FX Rate Mode', $fxContext->rateMode->value],
            ['FX Source', $sources !== [] ? implode(', ', $sources) : 'identity'],
        ];

        if ($asOfLabel !== null) {
            $entries[] = ['FX As Of', $asOfLabel];
        }

        $entries[] = ['FX Unconvertible Rows', $unconvertibleCount];

        if ($fxContext->isStale()) {
            $entries[] = ['FX Stale Rates', 'true'];
        }

        if ($fxContext->hasMissingRates()) {
            $entries[] = ['FX Missing Rates', implode(', ', $fxContext->getMissingPairs())];
        }

        foreach ($entries as $entry) {
            if (! isset($existingLabels[$entry[0]])) {
                $metadataHeader[] = $entry;
            }
        }

        return $metadataHeader;
    }

    /**
     * @param  EloquentBuilder<Model>  $query
     * @param  Column<mixed>  $column
     */
    private static function countUnconvertibleExportRows(
        EloquentBuilder $query,
        Column $column,
        FxExecutionContext $fxContext,
        ?FxConfig $fxConfig,
    ): int {
        $component = $column->getComponent();

        if (! $component instanceof MoneyCell || $column instanceof FormulaColumn || $column->getValueResolver() !== null) {
            return $fxContext->getUnconvertibleCount();
        }

        $attr = $column->getAttribute();

        if ($attr === '' || str_contains($attr, '.*')) {
            return $fxContext->getUnconvertibleCount();
        }

        $currencyCol = $component->getCurrencyColumn() ?? $fxConfig?->getFxColumn();

        if ($currencyCol !== null && str_contains($currencyCol, '.*')) {
            return $fxContext->getUnconvertibleCount();
        }

        $amountSql = $column->hasJsonPath()
            ? JsonPathSql::extract($query, (string) $column->getJsonPath(), 'text')
            : SqlSummaryCompiler::wrapColumn($query, $attr);
        $dateCol = $fxConfig?->getDateColumn();
        $compiled = FxSqlCompiler::compileUnconvertibleCountExpression($query, $amountSql, $currencyCol, $fxContext, $dateCol);
        $base = (clone $query)->setEagerLoads([])->toBase();
        $base->orders = null;
        $base->columns = null;
        $row = $base->selectRaw("({$compiled->sql}) AS tabula_fx_unconv", $compiled->bindings)->first();

        return (int) (data_get($row, 'tabula_fx_unconv') ?? 0);
    }

    /**
     * @param  list<Column<mixed>>  $convertibleFxColumns
     * @return list<string>
     */
    private static function buildFxExportHeaders(array $convertibleFxColumns, string $reportingCurrency): array
    {
        $headers = [];

        foreach ($convertibleFxColumns as $col) {
            $label = $col->getLabel();
            $headers[] = "{$label} ({$reportingCurrency})";
            $headers[] = "{$label} (FX Rate)";
            $headers[] = "{$label} (FX Source)";
        }

        return $headers;
    }

    /**
     * @param  list<string>  $baseHeaders
     * @param  list<Column<mixed>>  $exportColumns
     * @param  array<string, true>  $convertibleFxKeySet
     * @return list<string>
     */
    private static function applyFxToPrimaryHeaders(
        array $baseHeaders,
        array $exportColumns,
        ?FxExecutionContext $fxContext,
        string $fxExportMode,
        array $convertibleFxKeySet,
    ): array {
        if ($fxContext === null || ! $fxContext->active || $fxExportMode !== 'converted_only' || $fxContext->reportingCurrency === null) {
            return $baseHeaders;
        }

        $reporting = $fxContext->reportingCurrency;
        $updated = [];

        foreach ($baseHeaders as $idx => $label) {
            $col = $exportColumns[$idx] ?? null;
            $updated[] = ($col !== null && isset($convertibleFxKeySet[$col->getKey()]))
                ? "{$label} ({$reporting})"
                : $label;
        }

        return $updated;
    }

    /**
     * @param  list<string>  $baseHeaders
     * @param  list<array<string, mixed>>  $primaryEntries
     * @param  array<string, int>  $slotCounts
     * @param  array<string, true>  $convertibleFxKeySet
     * @return list<string>
     */
    private static function applyFxToWorkbookPrimaryHeaders(
        array $baseHeaders,
        array $primaryEntries,
        array $slotCounts,
        ?FxExecutionContext $fxContext,
        string $fxExportMode,
        array $convertibleFxKeySet,
    ): array {
        if ($fxContext === null || ! $fxContext->active || $fxExportMode !== 'converted_only' || $fxContext->reportingCurrency === null) {
            return $baseHeaders;
        }

        $reporting = $fxContext->reportingCurrency;
        $updated = $baseHeaders;
        $cursor = 0;

        foreach ($primaryEntries as $entry) {
            $colKey = (string) ($entry['key'] ?? '');

            if (($entry['mode'] ?? null) === XlsxMultiSelectMode::Slots && isset($entry['slot_config'])) {
                $cursor += max(1, $slotCounts[$colKey] ?? $entry['slot_config']->resolveEffectiveMinSlots());

                continue;
            }

            if (isset($convertibleFxKeySet[$colKey]) && isset($updated[$cursor])) {
                $updated[$cursor] = "{$updated[$cursor]} ({$reporting})";
            }

            $cursor++;
        }

        return $updated;
    }

    /**
     * @param  list<scalar|null>  $baseRow
     * @param  list<Column<mixed>>  $exportColumns
     * @param  list<Column<mixed>>  $convertibleFxColumns
     * @param  array<string, true>  $convertibleFxKeySet
     * @param  array{provider: ?FxRateProvider, memo: array<string, mixed>, lookups: int}  $fxFallbackState
     * @return list<scalar|null>
     */
    private static function applyFxToFlatRow(
        mixed $row,
        array &$baseRow,
        array $exportColumns,
        FxExecutionContext $fxContext,
        ?FxConfig $fxConfig,
        string $fxExportMode,
        array $convertibleFxColumns,
        array $convertibleFxKeySet,
        array &$fxFallbackState,
    ): array {
        if ($fxExportMode === 'converted_only') {
            foreach ($exportColumns as $idx => $col) {
                if (! isset($convertibleFxKeySet[$col->getKey()])) {
                    continue;
                }

                $meta = self::resolveExportCellFxMeta($row, $col, $fxContext, $fxConfig, $fxFallbackState);
                $baseRow[$idx] = self::formatConvertedFxValue($meta, $fxContext);
            }

            return [];
        }

        $appended = [];

        foreach ($convertibleFxColumns as $col) {
            $meta = self::resolveExportCellFxMeta($row, $col, $fxContext, $fxConfig, $fxFallbackState);
            $appended[] = $meta !== null ? $meta['converted'] : null;
            $appended[] = $meta !== null ? $meta['rate'] : null;
            $appended[] = $meta !== null ? $meta['source'] : null;
        }

        return $appended;
    }

    /**
     * @param  list<mixed>  $extracted
     * @param  list<array<string, mixed>>  $primaryEntries
     * @param  list<Column<mixed>>  $convertibleFxColumns
     * @param  array<string, true>  $convertibleFxKeySet
     * @param  array{provider: ?FxRateProvider, memo: array<string, mixed>, lookups: int}  $fxFallbackState
     * @return list<scalar|null>
     */
    private static function applyFxToWorkbookPrimaryRow(
        mixed $row,
        array &$extracted,
        array $primaryEntries,
        FxExecutionContext $fxContext,
        ?FxConfig $fxConfig,
        string $fxExportMode,
        array $convertibleFxColumns,
        array $convertibleFxKeySet,
        array &$fxFallbackState,
    ): array {
        if ($fxExportMode === 'converted_only') {
            foreach ($primaryEntries as $idx => $entry) {
                $colKey = (string) ($entry['key'] ?? '');

                if (! isset($convertibleFxKeySet[$colKey]) || ! ($entry['column'] ?? null) instanceof Column) {
                    continue;
                }

                $meta = self::resolveExportCellFxMeta($row, $entry['column'], $fxContext, $fxConfig, $fxFallbackState);
                $extracted[$idx] = self::formatConvertedFxValue($meta, $fxContext);
            }

            return [];
        }

        $appended = [];

        foreach ($convertibleFxColumns as $col) {
            $meta = self::resolveExportCellFxMeta($row, $col, $fxContext, $fxConfig, $fxFallbackState);
            $appended[] = $meta !== null ? $meta['converted'] : null;
            $appended[] = $meta !== null ? $meta['rate'] : null;
            $appended[] = $meta !== null ? $meta['source'] : null;
        }

        return $appended;
    }

    /**
     * @param  Column<mixed>  $column
     * @param  array{provider: ?FxRateProvider, memo: array<string, mixed>, lookups: int}  $fxFallbackState
     * @return array{
     *     converted: int|float|null,
     *     currency: string,
     *     in_cents: bool,
     *     native_amount: int|float|string,
     *     native_currency: string,
     *     rate: string|null,
     *     source: string|null,
     *     as_of: string|null,
     *     stale: bool,
     *     unconvertible: bool,
     * }|null
     */
    private static function resolveExportCellFxMeta(
        mixed $row,
        Column $column,
        FxExecutionContext $fxContext,
        ?FxConfig $fxConfig,
        array &$fxFallbackState,
    ): ?array {
        $component = $column->getComponent();

        if (! $component instanceof MoneyCell || ! $fxContext->active || $fxContext->reportingCurrency === null) {
            return null;
        }

        $rawAmount = $column->extractValue($row);

        if ($rawAmount === null || $rawAmount === '' || ! is_numeric($rawAmount)) {
            return null;
        }

        $amount = is_int($rawAmount) || is_float($rawAmount) ? $rawAmount : (string) $rawAmount;
        $currencyCol = $component->getCurrencyColumn() ?? $fxConfig?->getFxColumn();
        $rawCurrency = $currencyCol !== null && trim($currencyCol) !== ''
            ? data_get($row, trim($currencyCol))
            : $component->getCurrency();

        if ($rawCurrency instanceof UnitEnum) {
            $rawCurrency = ScalarNormalizer::toString($rawCurrency);
        }

        $nativeCurrency = is_string($rawCurrency) ? FxRateKey::normalizeCurrency($rawCurrency) : '';
        $asOf = null;

        if ($fxContext->rateMode === FxRateMode::TransactionDate && $fxConfig?->getDateColumn() !== null) {
            $rawDate = data_get($row, $fxConfig->getDateColumn());

            if ($rawDate instanceof DateTimeInterface) {
                $asOf = CarbonImmutable::instance($rawDate)->utc()->startOfDay();
            } elseif (is_string($rawDate) && trim($rawDate) !== '') {
                try {
                    $asOf = CarbonImmutable::parse($rawDate, 'UTC')->startOfDay();
                } catch (Throwable) {
                    $asOf = null;
                }
            }
        }

        $quote = $fxContext->quoteFor($nativeCurrency, $asOf);

        if ($quote === null && $nativeCurrency !== '' && $fxFallbackState['provider'] instanceof FxRateProvider) {
            $lookupKey = FxRateKey::make($nativeCurrency, $fxContext->reportingCurrency, $fxContext->rateMode === FxRateMode::TransactionDate ? $asOf : null);

            if (! array_key_exists($lookupKey, $fxFallbackState['memo'])) {
                $cap = $fxContext->rateMode === FxRateMode::TransactionDate
                    ? $fxContext->maxDistinctRatePairs
                    : $fxContext->maxDistinctCurrencies;

                if ($fxFallbackState['lookups'] < $cap) {
                    $fxFallbackState['lookups']++;
                    $fxFallbackState['memo'][$lookupKey] = $fxFallbackState['provider']->rate(
                        $nativeCurrency,
                        $fxContext->reportingCurrency,
                        $fxContext->rateMode === FxRateMode::TransactionDate ? $asOf : null,
                    );
                } else {
                    $fxFallbackState['memo'][$lookupKey] = null;
                }
            }

            $quote = $fxFallbackState['memo'][$lookupKey];
        }

        $decimals = null;

        if (! $component->isInCents()) {
            $schemaDecimals = $component->schemaProps(Request::create('/'))['decimals'];
            $decimals = $schemaDecimals > 0 ? $schemaDecimals : null;
        }

        $meta = $fxContext->converter->buildCellMeta(
            nativeAmount: $amount,
            nativeCurrency: $nativeCurrency,
            reportingCurrency: $fxContext->reportingCurrency,
            quote: $quote,
            inCents: $component->isInCents(),
            decimals: $decimals,
        );

        if ($meta !== null && $meta['unconvertible']) {
            $fxContext->recordMissingPair($nativeCurrency !== '' ? $nativeCurrency : 'UNKNOWN', $fxContext->reportingCurrency);
            $fxContext->recordUnconvertible();
            $fxContext->assertNoMissingRatesIfFailMode();
        }

        return $meta;
    }

    /**
     * @param  array{
     *     converted: int|float|null,
     *     currency: string,
     *     in_cents: bool,
     *     native_amount: int|float|string,
     *     native_currency: string,
     *     rate: string|null,
     *     source: string|null,
     *     as_of: string|null,
     *     stale: bool,
     *     unconvertible: bool,
     * }|null  $meta
     */
    private static function formatConvertedFxValue(?array $meta, FxExecutionContext $fxContext): int|float|string|null
    {
        if ($meta === null) {
            return null;
        }

        if (! $meta['unconvertible']) {
            return $meta['converted'];
        }

        if ($fxContext->fallbackBehavior === FxFallbackBehavior::KeepNative) {
            return $meta['native_currency'] !== ''
                ? "{$meta['native_amount']} {$meta['native_currency']}"
                : $meta['native_amount'];
        }

        return null;
    }
}
