<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Carbon\CarbonImmutable;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use ReflectionProperty;
use Tabula\AbstractTable;
use Tabula\Ai\DTO\AiAggregateSnapshot;
use Tabula\Ai\DTO\AiCompareRowsSettings;
use Tabula\Ai\DTO\AiEditableColumnDescriptor;
use Tabula\Ai\DTO\AiImportAssistRequest;
use Tabula\Ai\DTO\AiTableSchema;
use Tabula\Ai\Formulas\AiFormulaBridge;
use Tabula\Charts\ChartSeries;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\Column;
use Tabula\Columns\ColumnSet;
use Tabula\Columns\ComputedColumn;
use Tabula\Columns\CountColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\EnumColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\SumColumn;
use Tabula\Components\CellComponent;
use Tabula\Components\Cells\CheckboxCell;
use Tabula\Components\Cells\DateCell;
use Tabula\Components\Cells\EditableDateCell;
use Tabula\Components\Cells\EditableMoneyCell;
use Tabula\Components\Cells\EditableNumberCell;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Components\Cells\EnumCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\Cells\MoneyCell;
use Tabula\Components\Cells\ProgressCell;
use Tabula\Components\Cells\SelectCell;
use Tabula\Components\Cells\TagListCell;
use Tabula\Components\Cells\ToggleCell;
use Tabula\Components\ComponentInteraction;
use Tabula\Enums\WrapMode;
use Tabula\Filters\CallbackFilter;
use Tabula\Filters\DateRangeFilter;
use Tabula\Filters\Filter;
use Tabula\Filters\FilterPreset;
use Tabula\Filters\HasRelationFilter;
use Tabula\Filters\NumberRangeFilter;
use Tabula\Filters\QueryBuilderFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Grouping\RowGroup;
use Tabula\Imports\ImportColumn;
use Tabula\Imports\ImportConfig;
use Tabula\Query\TableExecutionResult;
use Tabula\Query\TableQueryEngine;
use Tabula\Security\PolicyResolver;
use Tabula\Support\ScalarNormalizer;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\Views\Modes\TableViewMode;
use WeakMap;

/**
 * Builds actor-authorized, MaskedTextCell-stripped AI schemas, aggregate-only snapshots,
 * optional redacted row samples, and PII-scrubbed import metadata with Octane-safe WeakMap memoization.
 */
final class AiSchemaSanitizer
{
    /** @var WeakMap<Request, array<string, AiTableSchema>>|null */
    private static ?WeakMap $requestSchemaCache = null;

    /** @var WeakMap<Request, array<string, list<AiEditableColumnDescriptor>>>|null */
    private static ?WeakMap $requestEditableColumnsCache = null;

    public function __construct(
        private readonly ?AiCompareRowsSettingsResolver $compareSettingsResolver = null,
    ) {}

    public static function flushRequestCache(?Request $request = null): void
    {
        if ($request === null) {
            self::$requestSchemaCache = null;
            self::$requestEditableColumnsCache = null;

            return;
        }

        if (self::$requestSchemaCache !== null) {
            unset(self::$requestSchemaCache[$request]);
        }

        if (self::$requestEditableColumnsCache !== null) {
            unset(self::$requestEditableColumnsCache[$request]);
        }
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function buildSchema(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
        ?bool $queryEnabled = null,
        ?AiCompareRowsSettings $compareSettings = null,
    ): AiTableSchema {
        self::$requestSchemaCache ??= new WeakMap;

        $builder = TableBuilder::resolve($table, $config, $request);
        $resolvedQueryEnabled = $queryEnabled ?? ($aiConfig->allowsQuery() && PolicyResolver::authorizeAi($aiConfig, 'query', $table, $config, $request));

        if (func_num_args() >= 6) {
            $resolvedCompareSettings = $compareSettings;
        } elseif ($aiConfig->allowsCompareRows() && PolicyResolver::authorizeAi($aiConfig, 'compare_rows', $table, $config, $request)) {
            $resolver = $this->compareSettingsResolver ?? new AiCompareRowsSettingsResolver;
            $resolvedCompareSettings = $resolver->resolve($table, $config, $request, $builder);
        } else {
            $resolvedCompareSettings = null;
        }

        $compareSig = $resolvedCompareSettings !== null
            ? implode(',', [
                '1',
                (string) $resolvedCompareSettings->minRows,
                (string) $resolvedCompareSettings->maxRows,
                $resolvedCompareSettings->defaultHighlightDifferencesOnly ? '1' : '0',
                $resolvedCompareSettings->compareColumns !== null ? implode('|', $resolvedCompareSettings->compareColumns) : '*',
            ])
            : '0';

        [$baseCacheKey, $locale, $timezone] = $this->resolveRequestCacheIdentity($table, $config, $aiConfig, $request);

        $columnVisibilityEnabled = $resolvedQueryEnabled
            && $aiConfig->allowsColumnVisibility()
            && $config->allowsColumnVisibility();

        $baseLayout = $resolvedQueryEnabled && $aiConfig->allowsColumnLayout();
        $layoutCapabilities = [
            'ordering' => $baseLayout && $config->allowsColumnOrdering(),
            'pinning' => $baseLayout && $config->allowsColumnPinning(),
            'density' => $baseLayout && $config->allowsDensityToggle(),
            'wrap' => $baseLayout && $config->allowsWrapToggle(),
        ];
        $columnLayoutEnabled = $layoutCapabilities['ordering']
            || $layoutCapabilities['pinning']
            || $layoutCapabilities['density']
            || $layoutCapabilities['wrap'];

        $pinRowsEnabled = $config->allowsRowPinning()
            && $aiConfig->allowsPinRows()
            && PolicyResolver::authorizeAi($aiConfig, 'pin_rows', $table, $config, $request);
        $maxPinRows = $pinRowsEnabled ? $aiConfig->getMaxPinRows() : 0;

        $cacheKey = implode("\0", [
            $baseCacheKey,
            $columnVisibilityEnabled ? '1' : '0',
            $layoutCapabilities['ordering'] ? '1' : '0',
            $layoutCapabilities['pinning'] ? '1' : '0',
            $layoutCapabilities['density'] ? '1' : '0',
            $layoutCapabilities['wrap'] ? '1' : '0',
            $pinRowsEnabled ? '1' : '0',
            (string) $maxPinRows,
            $resolvedQueryEnabled ? '1' : '0',
            $compareSig,
        ]);

        $bucket = self::$requestSchemaCache[$request] ?? [];

        if (isset($bucket[$cacheKey])) {
            return $bucket[$cacheKey];
        }
        $targets = TableQueryEngine::resolveSensitiveColumnTargets($builder);
        $sensitiveKeys = $targets['keys'];
        $sensitiveAttributes = $targets['attributes'];
        $excludedColumns = array_flip($aiConfig->getExcludedColumns());
        $excludedFilters = array_flip($aiConfig->getExcludedFilters());

        $columns = [];
        $sortableColumns = [];
        $exposedColumnKeys = [];
        $toggleableColumns = [];
        $orderableColumns = [];
        $pinnableColumns = [];
        $firstExposedWrap = null;

        foreach ($builder->columns() as $column) {
            if (! $column->isVisible($request)) {
                continue;
            }

            if ($column->getComponent() instanceof MaskedTextCell) {
                continue;
            }

            $colKey = $column->getKey();

            if (isset($sensitiveKeys[$colKey]) || isset($excludedColumns[$colKey])) {
                continue;
            }

            $exposedColumnKeys[$colKey] = true;

            $entry = [
                'key' => $colKey,
                'label' => $column->getLabel(),
                'type' => $this->resolveColumnType($column),
                'sortable' => $column->isSortable(),
                'searchable' => $column->isSearchable(),
            ];

            if ($column->getDescription() !== null) {
                $entry['description'] = $column->getDescription();
            }

            if ($column->getUnit() !== null) {
                $entry['unit'] = $column->getUnit();
            }

            if ($columnVisibilityEnabled) {
                $isToggleable = $column->isToggleable();
                $hiddenByDefault = $column->isHiddenByDefault();

                $entry['toggleable'] = $isToggleable;
                $entry['hidden_by_default'] = $hiddenByDefault;

                if ($isToggleable) {
                    $toggleableColumns[] = [
                        'key' => $colKey,
                        'label' => $column->getLabel(),
                        'hidden_by_default' => $hiddenByDefault,
                    ];
                }
            }

            if ($columnLayoutEnabled) {
                $firstExposedWrap ??= $column->getWrap()->value;
                $isLocked = ($column->getMeta()['locked'] ?? false) === true;

                if ($layoutCapabilities['ordering'] && ! $isLocked) {
                    $orderableColumns[] = $colKey;
                }

                if ($layoutCapabilities['pinning'] && $column->isPinnable()) {
                    $pinnableColumns[] = $colKey;
                }

                if ($layoutCapabilities['pinning']) {
                    $entry['pinnable'] = $column->isPinnable();

                    $defaultPin = $column->getDefaultPin();
                    if ($defaultPin !== null) {
                        $entry['default_pin'] = $defaultPin->value;
                    }
                }

                if ($layoutCapabilities['wrap']) {
                    $entry['wrap'] = $column->getWrap()->value;
                }

                if ($isLocked) {
                    $entry['locked'] = true;
                }
            }

            $columns[] = $entry;

            if ($column->isSortable()) {
                $sortableColumns[] = $colKey;
            }
        }

        $columnSets = [];

        if ($columnVisibilityEnabled) {
            foreach ($builder->columnSets() as $set) {
                if (! $set instanceof ColumnSet || ! $set->isVisible($request)) {
                    continue;
                }

                $allowedSetCols = array_values(array_filter(
                    $set->getColumns(),
                    static fn (string $k): bool => isset($exposedColumnKeys[$k]),
                ));

                if ($allowedSetCols === []) {
                    continue;
                }

                $columnSets[] = [
                    'key' => $set->getKey(),
                    'label' => $set->getLabel(),
                    'columns' => $allowedSetCols,
                ];
            }
        }

        $filters = [];

        foreach ($builder->filters() as $filter) {
            if (! $filter->isVisible($request)) {
                continue;
            }

            if (isset($excludedFilters[$filter->getKey()])) {
                continue;
            }

            $sanitizedFilter = $this->sanitizeFilter($filter, $aiConfig, $sensitiveAttributes, $request);

            if ($sanitizedFilter !== null) {
                $filters[] = $sanitizedFilter;
            }
        }

        $tabs = [];

        foreach ($builder->tabs() as $tab) {
            if (! $tab->isAuthorized($request)) {
                continue;
            }

            $matchColumn = $tab->getMatchColumn();

            if (TableQueryEngine::matchesSensitiveTarget($tab->getKey(), $sensitiveAttributes)
                || ($matchColumn !== null && TableQueryEngine::matchesSensitiveTarget($matchColumn, $sensitiveAttributes))) {
                continue;
            }

            $tabs[] = [
                'key' => $tab->getKey(),
                'label' => $tab->getLabel(),
            ];
        }

        $filterPresets = [];

        foreach ($builder->filterPresets() as $preset) {
            if ($preset instanceof FilterPreset && $preset->isAuthorized($request)) {
                $filterPresets[] = [
                    'key' => $preset->getKey(),
                    'label' => $preset->getLabel(),
                ];
            }
        }

        $groupByOptions = [];

        foreach ($builder->groupByOptions() as $group) {
            if (! $group instanceof RowGroup || ! $group->isAuthorized($request)) {
                continue;
            }

            if (TableQueryEngine::matchesSensitiveTarget($group->getKey(), $sensitiveAttributes)
                || TableQueryEngine::matchesSensitiveTarget($group->getColumn(), $sensitiveAttributes)
                || TableQueryEngine::matchesSensitiveTarget($group->getJsonPath(), $sensitiveAttributes)
                || isset($excludedColumns[$group->getKey()])
                || isset($excludedColumns[$group->getColumn()])) {
                continue;
            }

            $groupByOptions[] = [
                'key' => $group->getKey(),
                'label' => $group->getLabel(),
            ];
        }

        $viewModes = [];

        foreach ($builder->viewModes() as $mode) {
            if ($mode instanceof TableViewMode && $mode->isAuthorized($request)) {
                $viewModes[] = [
                    'key' => $mode->key(),
                    'label' => (string) $mode->label(),
                ];
            }
        }

        if ($viewModes === []) {
            $viewModes[] = [
                'key' => 'table',
                'label' => 'Table',
            ];
        }

        $searchConfig = $table->search();
        $searchEnabled = $searchConfig !== null;
        $structuredSearch = $searchConfig?->isStructured() ?? false;
        $searchMaxLength = $searchConfig?->getMaxLength() ?? 100;
        $maxSortColumns = $config->allowsMultiSort() ? max(1, $config->getMaxSortColumns()) : 1;
        $perPageOptions = $config->getPerPageOptions();
        $systemContext = $aiConfig->getSystemContext();
        $currentDate = CarbonImmutable::now($timezone)->toDateString();
        $defaultDensity = $columnLayoutEnabled ? $config->getDefaultDensity()->value : null;
        $defaultWrapMode = $columnLayoutEnabled ? ($firstExposedWrap ?? WrapMode::Truncate->value) : null;

        $compareRowsEnabled = $resolvedCompareSettings !== null;
        $compareRowsMin = $resolvedCompareSettings?->minRows ?? 2;
        $compareRowsMax = $resolvedCompareSettings?->maxRows ?? 4;
        $compareDefaultHighlightDifferencesOnly = $resolvedCompareSettings?->defaultHighlightDifferencesOnly ?? false;
        $safeCompareColumns = null;

        if ($resolvedCompareSettings !== null && $resolvedCompareSettings->compareColumns !== null) {
            $safeColumnSet = array_flip(array_column($columns, 'key'));
            $safeCompareColumns = array_values(array_filter(
                $resolvedCompareSettings->compareColumns,
                static fn (string $key): bool => isset($safeColumnSet[$key]),
            ));
        }
        $hashPayload = [
            'table_name' => $table->name(),
            'locale' => $locale,
            'timezone' => $timezone,
            'search_enabled' => $searchEnabled,
            'structured_search' => $structuredSearch,
            'search_max_length' => $searchMaxLength,
            'columns' => $columns,
            'sortable_columns' => $sortableColumns,
            'max_sort_columns' => $maxSortColumns,
            'filters' => $filters,
            'tabs' => $tabs,
            'filter_presets' => $filterPresets,
            'group_by_options' => $groupByOptions,
            'view_modes' => $viewModes,
            'per_page_options' => $perPageOptions,
            'system_context' => $systemContext,
        ];

        if ($columnVisibilityEnabled) {
            $hashPayload['column_visibility_enabled'] = true;
            $hashPayload['toggleable_columns'] = $toggleableColumns;
            $hashPayload['column_sets'] = $columnSets;
        }

        if ($columnLayoutEnabled) {
            $hashPayload['column_layout_enabled'] = true;
            $hashPayload['column_layout_capabilities'] = $layoutCapabilities;
            $hashPayload['orderable_columns'] = $orderableColumns;
            $hashPayload['pinnable_columns'] = $pinnableColumns;
            $hashPayload['default_density'] = $defaultDensity;
            $hashPayload['default_wrap_mode'] = $defaultWrapMode;
        }

        if (! $resolvedQueryEnabled) {
            $hashPayload['query_enabled'] = false;
        }

        if ($pinRowsEnabled) {
            $hashPayload['pin_rows_enabled'] = true;
            $hashPayload['max_pin_rows'] = $maxPinRows;
        }

        if ($compareRowsEnabled) {
            $hashPayload['compare_rows_enabled'] = true;
            $hashPayload['compare_rows_min'] = $compareRowsMin;
            $hashPayload['compare_rows_max'] = $compareRowsMax;
            $hashPayload['compare_columns'] = $safeCompareColumns;
            $hashPayload['compare_default_highlight_differences_only'] = $compareDefaultHighlightDifferencesOnly;
        }

        $schemaHash = hash('sha256', json_encode($hashPayload, JSON_THROW_ON_ERROR));

        $schema = new AiTableSchema(
            tableName: $table->name(),
            schemaHash: $schemaHash,
            locale: $locale,
            timezone: $timezone,
            currentDate: $currentDate,
            searchEnabled: $searchEnabled,
            structuredSearch: $structuredSearch,
            searchMaxLength: $searchMaxLength,
            columns: $columns,
            sortableColumns: $sortableColumns,
            maxSortColumns: $maxSortColumns,
            filters: $filters,
            tabs: $tabs,
            filterPresets: $filterPresets,
            groupByOptions: $groupByOptions,
            viewModes: $viewModes,
            perPageOptions: $perPageOptions,
            systemContext: $systemContext,
            columnVisibilityEnabled: $columnVisibilityEnabled,
            toggleableColumns: $toggleableColumns,
            columnSets: $columnSets,
            columnLayoutEnabled: $columnLayoutEnabled,
            columnLayoutCapabilities: $layoutCapabilities,
            orderableColumns: $orderableColumns,
            pinnableColumns: $pinnableColumns,
            defaultDensity: $defaultDensity,
            defaultWrapMode: $defaultWrapMode,
            pinRowsEnabled: $pinRowsEnabled,
            maxPinRows: $maxPinRows,
            queryEnabled: $resolvedQueryEnabled,
            compareRowsEnabled: $compareRowsEnabled,
            compareRowsMin: $compareRowsMin,
            compareRowsMax: $compareRowsMax,
            compareColumns: $safeCompareColumns,
            compareDefaultHighlightDifferencesOnly: $compareDefaultHighlightDifferencesOnly,
        );

        $bucket = self::$requestSchemaCache[$request] ?? [];
        $bucket[$cacheKey] = $schema;
        self::$requestSchemaCache[$request] = $bucket;

        return $schema;
    }

    /**
     * Build the allowlisted catalog of actor-authorized editable columns for AI batch edit staging.
     *
     * @param  AbstractTable<mixed>  $table
     * @return list<AiEditableColumnDescriptor>
     */
    public function buildEditableColumns(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
    ): array {
        self::$requestEditableColumnsCache ??= new WeakMap;

        [$cacheKey] = $this->resolveRequestCacheIdentity($table, $config, $aiConfig, $request);
        $bucket = self::$requestEditableColumnsCache[$request] ?? [];

        if (isset($bucket[$cacheKey])) {
            return $bucket[$cacheKey];
        }

        $builder = TableBuilder::resolve($table, $config, $request);
        $targets = TableQueryEngine::resolveSensitiveColumnTargets($builder);
        $sensitiveKeys = $targets['keys'];
        $sensitiveAttributes = $targets['attributes'];
        $excludedColumns = array_flip($aiConfig->getExcludedColumns());
        $excludedEditableColumns = array_flip($aiConfig->getExcludedEditableColumns());

        $descriptors = [];

        foreach ($builder->columns() as $column) {
            if (! $column->isVisible($request)) {
                continue;
            }

            if ($column instanceof ComputedColumn || $column->isRelationAggregate()) {
                continue;
            }

            $component = $column->getComponent();

            if ($component instanceof MaskedTextCell) {
                continue;
            }

            $expectedInteraction = $this->resolveAllowlistedEditableInteraction($component);

            if ($expectedInteraction === null) {
                continue;
            }

            $colKey = $column->getKey();
            $colAttr = $column->getAttribute();
            $colJsonPath = $column->getJsonPath();

            if (isset($sensitiveKeys[$colKey])
                || isset($excludedColumns[$colKey])
                || isset($excludedEditableColumns[$colKey])
                || TableQueryEngine::matchesSensitiveTarget($colKey, $sensitiveAttributes)
                || TableQueryEngine::matchesSensitiveTarget($colAttr, $sensitiveAttributes)
                || TableQueryEngine::matchesSensitiveTarget($colJsonPath, $sensitiveAttributes)
            ) {
                continue;
            }

            if ($column->usesDotRelation() && ! $component->allowsRelationSave()) {
                continue;
            }

            if ($column->getValueResolver() !== null && ! ($component->allowsRelationSave() && $component->hasExplicitSaveRelation())) {
                continue;
            }

            $interaction = $this->findInteraction($component, $expectedInteraction);

            if ($interaction === null || ! $interaction->isAuthorizedForSchema($request)) {
                continue;
            }

            if (! $interaction->hasExplicitAuthorize() && $config->usesPolicy()) {
                $ability = $interaction->getPolicyAbility() ?? 'update';

                if (! PolicyResolver::allowsSchemaLevel($request, $config, $table, $ability)) {
                    continue;
                }
            }

            $descriptors[] = $this->buildEditableColumnDescriptor(
                column: $column,
                component: $component,
                interaction: $interaction,
                aiConfig: $aiConfig,
                request: $request,
            );
        }

        $bucket = self::$requestEditableColumnsCache[$request] ?? [];
        $bucket[$cacheKey] = $descriptors;
        self::$requestEditableColumnsCache[$request] = $bucket;

        return $descriptors;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function buildFormulaSchema(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
    ): AiTableSchema {
        self::$requestSchemaCache ??= new WeakMap;

        $locale = app()->getLocale();
        $timezone = $config->resolveTimezone($request);
        $user = $request->user();
        $userKey = $user !== null
            ? (is_object($user) ? spl_object_id($user).':' : '').(string) $user->getAuthIdentifier()
            : 'guest';

        $cacheKey = implode("\0", [
            'formula:',
            spl_object_id($table),
            spl_object_id($config),
            spl_object_id($aiConfig),
            $locale,
            $timezone,
            $userKey,
        ]);

        $bucket = self::$requestSchemaCache[$request] ?? [];

        if (isset($bucket[$cacheKey])) {
            return $bucket[$cacheKey];
        }

        $builder = TableBuilder::resolve($table, $config, $request);
        $bridge = Container::getInstance()->make(AiFormulaBridge::class);
        $bridgeConfig = $bridge->resolveConfig($table, $config, $request);
        $formulaSchema = $bridge->buildFormulaSchemaPayload($builder, $table, $bridgeConfig, $aiConfig, $request);
        $systemContext = $aiConfig->getSystemContext();
        $currentDate = CarbonImmutable::now($timezone)->toDateString();

        $schemaHash = hash('sha256', json_encode([
            'table_name' => $table->name(),
            'locale' => $locale,
            'timezone' => $timezone,
            'system_context' => $systemContext,
            'formula_schema' => $formulaSchema,
        ], JSON_THROW_ON_ERROR));

        $schema = new AiTableSchema(
            tableName: $table->name(),
            schemaHash: $schemaHash,
            locale: $locale,
            timezone: $timezone,
            currentDate: $currentDate,
            searchEnabled: false,
            structuredSearch: false,
            searchMaxLength: 0,
            columns: [],
            sortableColumns: [],
            maxSortColumns: 1,
            filters: [],
            tabs: [],
            filterPresets: [],
            groupByOptions: [],
            viewModes: [],
            perPageOptions: [],
            systemContext: $systemContext,
            formulaSchema: $formulaSchema,
        );

        $bucket = self::$requestSchemaCache[$request] ?? [];
        $bucket[$cacheKey] = $schema;
        self::$requestSchemaCache[$request] = $bucket;

        return $schema;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function buildAggregateSnapshot(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        TableExecutionResult $execution,
        Request $request,
    ): AiAggregateSnapshot {
        $builder = TableBuilder::resolve($table, $config, $request);
        $targets = TableQueryEngine::resolveSensitiveColumnTargets($builder);
        $sensitiveKeys = $targets['keys'];
        $sensitiveAttributes = $targets['attributes'];
        $excludedColumns = array_flip($aiConfig->getExcludedColumns());

        $isSensitiveCol = static fn (string $key): bool => isset($sensitiveKeys[$key])
            || isset($excludedColumns[$key])
            || TableQueryEngine::matchesSensitiveTarget($key, $sensitiveAttributes);

        $summaries = [];

        foreach ($execution->summaries as $colKey => $entry) {
            $strKey = (string) $colKey;

            if ($isSensitiveCol($strKey)) {
                continue;
            }

            $summaries[$strKey] = $entry;
        }

        $activeGroupKey = $execution->context->state->groupBy;
        $activeGroupSensitive = false;

        if ($activeGroupKey !== null && $activeGroupKey !== '') {
            if ($isSensitiveCol($activeGroupKey)) {
                $activeGroupSensitive = true;
            } else {
                foreach ($builder->groupByOptions() as $group) {
                    if ($group instanceof RowGroup && $group->getKey() === $activeGroupKey) {
                        if (! $group->isAuthorized($request)
                            || TableQueryEngine::matchesSensitiveTarget($group->getColumn(), $sensitiveAttributes)
                            || TableQueryEngine::matchesSensitiveTarget($group->getJsonPath(), $sensitiveAttributes)
                            || isset($excludedColumns[$group->getColumn()])) {
                            $activeGroupSensitive = true;
                        }

                        break;
                    }
                }
            }
        }

        $groups = [];

        if (! $activeGroupSensitive) {
            foreach ($execution->groups as $groupEntry) {
                if (! is_array($groupEntry)) {
                    continue;
                }

                $groupSummaries = [];

                if (is_array($groupEntry['summaries'] ?? null)) {
                    foreach ($groupEntry['summaries'] as $colKey => $entry) {
                        $strKey = (string) $colKey;

                        if (! $isSensitiveCol($strKey)) {
                            $groupSummaries[$strKey] = $entry;
                        }
                    }
                }

                $groupSubtotals = [];

                if (is_array($groupEntry['subtotals'] ?? null)) {
                    foreach ($groupEntry['subtotals'] as $colKey => $val) {
                        $strKey = (string) $colKey;

                        if (! $isSensitiveCol($strKey)) {
                            $groupSubtotals[$strKey] = $val;
                        }
                    }
                }

                $groups[] = [
                    'key' => (string) ($groupEntry['key'] ?? ''),
                    'label' => (string) ($groupEntry['label'] ?? ''),
                    'count' => (int) ($groupEntry['count'] ?? 0),
                    'summaries' => $groupSummaries,
                    'subtotals' => $groupSubtotals,
                ];
            }
        }

        $chartsByKey = [];

        foreach ($builder->charts() as $chart) {
            if ($chart instanceof ChartSeries) {
                $chartsByKey[$chart->getKey()] = $chart;
            }
        }

        $charts = [];

        foreach ($execution->charts as $chartKey => $chartData) {
            $strKey = (string) $chartKey;
            $chartDef = $chartsByKey[$strKey] ?? null;

            if ($chartDef !== null) {
                if (! $chartDef->isAuthorized($request)
                    || TableQueryEngine::matchesSensitiveTarget($chartDef->getGroupColumn(), $sensitiveAttributes)
                    || TableQueryEngine::matchesSensitiveTarget($chartDef->getAggregateColumn(), $sensitiveAttributes)
                    || TableQueryEngine::matchesSensitiveTarget($chartDef->getJsonPath(), $sensitiveAttributes)
                    || isset($excludedColumns[(string) $chartDef->getGroupColumn()])
                    || isset($excludedColumns[(string) $chartDef->getAggregateColumn()])) {
                    continue;
                }
            }

            $meta = is_array($chartData) && is_array($chartData['meta'] ?? null) ? $chartData['meta'] : [];
            $groupCol = is_string($meta['group_by'] ?? null) ? $meta['group_by'] : null;
            $aggCol = is_string($meta['aggregate_column'] ?? null) ? $meta['aggregate_column'] : null;

            if ($isSensitiveCol($strKey)
                || ($groupCol !== null && $isSensitiveCol($groupCol))
                || ($aggCol !== null && $isSensitiveCol($aggCol))) {
                continue;
            }

            $charts[$strKey] = $chartData;
        }

        $allowedTabKeys = [];

        foreach ($builder->tabs() as $tab) {
            if (! $tab->isAuthorized($request)) {
                continue;
            }

            $matchCol = $tab->getMatchColumn();

            if (TableQueryEngine::matchesSensitiveTarget($tab->getKey(), $sensitiveAttributes)
                || ($matchCol !== null && TableQueryEngine::matchesSensitiveTarget($matchCol, $sensitiveAttributes))) {
                continue;
            }

            $allowedTabKeys[$tab->getKey()] = true;
        }

        $tabCounts = [];

        foreach ($execution->tabCounts as $tabKey => $count) {
            $strKey = (string) $tabKey;

            if (isset($allowedTabKeys[$strKey])) {
                $tabCounts[$strKey] = (int) $count;
            }
        }

        return new AiAggregateSnapshot(
            totalRows: $execution->result->total,
            totalIsEstimate: $execution->result->totalIsEstimate,
            totalCapped: $execution->result->totalCapped,
            summaries: $summaries,
            groups: $groups,
            charts: $charts,
            tabCounts: $tabCounts,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return list<array<string, mixed>>
     */
    public function extractRedactedSampleRows(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        TableExecutionResult $execution,
        Request $request,
    ): array {
        if (! $aiConfig->allowsRowSample()) {
            return [];
        }

        $builder = TableBuilder::resolve($table, $config, $request);
        $targets = TableQueryEngine::resolveSensitiveColumnTargets($builder);
        $sensitiveKeys = $targets['keys'];
        $sensitiveAttributes = $targets['attributes'];
        $excludedColumns = array_flip($aiConfig->getExcludedColumns());

        $allowedColumns = [];

        foreach ($builder->columns() as $column) {
            if (! $column->isVisible($request)) {
                continue;
            }

            if ($column->getComponent() instanceof MaskedTextCell) {
                continue;
            }

            $colKey = $column->getKey();

            if (isset($sensitiveKeys[$colKey])
                || isset($excludedColumns[$colKey])
                || TableQueryEngine::matchesSensitiveTarget($colKey, $sensitiveAttributes)) {
                continue;
            }

            $allowedColumns[$colKey] = $column;
        }

        if ($allowedColumns === []) {
            return [];
        }

        $redactHook = $aiConfig->getRedactSampleRow();
        $maxRows = $aiConfig->getMaxSampleRows();
        $samples = [];

        foreach ($execution->result->rows->take($maxRows) as $row) {
            $sample = [];

            foreach ($allowedColumns as $colKey => $column) {
                if (str_starts_with($colKey, '_')) {
                    continue;
                }

                $sample[$colKey] = $this->sanitizeSampleCellValue($column->extractValue($row));
            }

            if ($redactHook !== null) {
                $redacted = $redactHook($sample, $request);
                $sample = is_array($redacted) ? $redacted : $sample;
            }

            $cleaned = [];

            foreach ($sample as $k => $v) {
                $strKey = (string) $k;

                if (str_starts_with($strKey, '_')
                    || isset($sensitiveKeys[$strKey])
                    || isset($excludedColumns[$strKey])
                    || TableQueryEngine::matchesSensitiveTarget($strKey, $sensitiveAttributes)) {
                    continue;
                }

                $cleaned[$strKey] = $this->sanitizeSampleCellValue($v);
            }

            $samples[] = $cleaned;
        }

        return $samples;
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function buildImportAssistRequest(
        string $tableName,
        ImportConfig $importConfig,
        AiConfig $aiConfig,
        array $metadata,
        Request $request,
    ): AiImportAssistRequest {
        $rawHeaders = is_array($metadata['headers'] ?? null) ? $metadata['headers'] : [];
        $headers = [];

        foreach (array_slice($rawHeaders, 0, 100) as $rawHeader) {
            if (! is_scalar($rawHeader)) {
                continue;
            }

            $clean = mb_substr(trim($this->stripControlBytes((string) $rawHeader)), 0, 128);

            if ($clean !== '') {
                $headers[] = $clean;
            }
        }

        $targetColumns = [];

        foreach ($importConfig->getColumns() as $column) {
            $example = $column->hasExample() ? $column->getExample() : null;
            $exampleScalar = is_scalar($example)
                ? mb_substr(trim($this->stripControlBytes((string) $example)), 0, 120)
                : null;

            $targetColumns[] = [
                'key' => $column->getKey(),
                'label' => $column->getLabel(),
                'aliases' => $column->getAliases(),
                'required' => $column->isRequired(),
                'nullable' => $column->isNullable(),
                'type_hints' => $this->extractImportColumnTypeHints($column),
                'example' => $exampleScalar !== '' ? $exampleScalar : null,
            ];
        }

        $heuristicMapping = [];
        $rawMapping = is_array($metadata['detected_mapping'] ?? null) ? $metadata['detected_mapping'] : [];
        $headerSet = array_flip($headers);

        foreach ($rawMapping as $colKey => $mappedHeader) {
            if (is_string($colKey) && is_string($mappedHeader) && isset($headerSet[$mappedHeader])) {
                $heuristicMapping[$colKey] = $mappedHeader;
            }
        }

        $sampleValuesByHeader = [];

        if ($aiConfig->allowsImportSampleValues()) {
            $rawRows = is_array($metadata['raw_rows'] ?? null) ? $metadata['raw_rows'] : [];
            $maxValues = $aiConfig->getMaxImportSampleValues();

            foreach ($headers as $header) {
                $distinct = [];

                foreach ($rawRows as $row) {
                    if (! is_array($row) || ! array_key_exists($header, $row)) {
                        continue;
                    }

                    $val = $row[$header];

                    if (! is_scalar($val)) {
                        continue;
                    }

                    $cleanVal = trim($this->stripControlBytes((string) $val));

                    if ($cleanVal === '') {
                        continue;
                    }

                    $masked = mb_substr($this->scrubPii($cleanVal), 0, 64);

                    if (! in_array($masked, $distinct, true)) {
                        $distinct[] = $masked;
                    }

                    if (count($distinct) >= $maxValues) {
                        break;
                    }
                }

                if ($distinct !== []) {
                    $sampleValuesByHeader[$header] = $distinct;
                }
            }
        }

        return new AiImportAssistRequest(
            tableName: $tableName,
            headers: $headers,
            targetColumns: $targetColumns,
            heuristicMapping: $heuristicMapping,
            sampleValuesByHeader: $sampleValuesByHeader,
            locale: app()->getLocale(),
            maxOutputTokens: $aiConfig->getMaxOutputTokens(),
        );
    }

    /**
     * @param  Filter<Model>  $filter
     * @param  array<string, true>  $sensitiveAttributes
     * @return array<string, mixed>|null
     */
    private function sanitizeFilter(
        Filter $filter,
        AiConfig $aiConfig,
        array $sensitiveAttributes,
        Request $request,
    ): ?array {
        $excludedColumns = array_flip($aiConfig->getExcludedColumns());

        if ($filter instanceof QueryBuilderFilter) {
            $sanitizedFields = [];

            foreach ($filter->getFields() as $field) {
                if (TableQueryEngine::matchesSensitiveTarget($field->getKey(), $sensitiveAttributes)
                    || TableQueryEngine::matchesSensitiveTarget($field->getColumn(), $sensitiveAttributes)
                    || TableQueryEngine::matchesSensitiveTarget($field->getJsonPath(), $sensitiveAttributes)
                    || isset($excludedColumns[$field->getKey()])
                    || isset($excludedColumns[$field->getColumn()])) {
                    continue;
                }

                $fieldSchema = $field->toSchema();

                if (isset($fieldSchema['options']) && is_array($fieldSchema['options'])) {
                    $fieldSchema['options'] = array_slice($fieldSchema['options'], 0, $aiConfig->getMaxEnumOptions());
                }

                $sanitizedFields[] = $fieldSchema;
            }

            if ($sanitizedFields === []) {
                return null;
            }

            return [
                'key' => $filter->getKey(),
                'label' => $filter->getLabel(),
                'type' => 'query_builder',
                'depends_on' => $filter->getDependsOn(),
                'max_depth' => $filter->getMaxDepth(),
                'max_rules' => $filter->getMaxRules(),
                'fields' => $sanitizedFields,
            ];
        }

        if (TableQueryEngine::matchesSensitiveTarget($filter->getKey(), $sensitiveAttributes)
            || TableQueryEngine::matchesSensitiveTarget($filter->getColumn(), $sensitiveAttributes)
            || TableQueryEngine::matchesSensitiveTarget($filter->getJsonPath(), $sensitiveAttributes)) {
            return null;
        }

        if ($filter instanceof SelectFilter) {
            if ($filter->isAsync()) {
                return [
                    'key' => $filter->getKey(),
                    'label' => $filter->getLabel(),
                    'type' => 'async_select',
                    'multiple' => $filter->isMultiple(),
                    'depends_on' => $filter->getDependsOn(),
                ];
            }

            $schema = $filter->toSchema($request);
            $options = is_array($schema['options'] ?? null)
                ? array_slice(array_values($schema['options']), 0, $aiConfig->getMaxEnumOptions())
                : [];

            return [
                'key' => $filter->getKey(),
                'label' => $filter->getLabel(),
                'type' => $filter->type(),
                'multiple' => $filter->isMultiple(),
                'depends_on' => $filter->getDependsOn(),
                'options' => $options,
            ];
        }

        $schema = $filter->toSchema($request);
        $entry = [
            'key' => $filter->getKey(),
            'label' => $filter->getLabel(),
            'type' => $filter->type(),
            'depends_on' => $filter->getDependsOn(),
        ];

        if ($filter instanceof NumberRangeFilter) {
            $entry['min'] = $schema['min'] ?? null;
            $entry['max'] = $schema['max'] ?? null;
            $entry['step'] = $schema['step'] ?? null;
        } elseif ($filter instanceof DateRangeFilter) {
            $entry['presets'] = is_array($schema['presets'] ?? null) ? $schema['presets'] : [];
        } elseif ($filter instanceof HasRelationFilter) {
            $entry['allow_count'] = (bool) ($schema['allow_count'] ?? true);
        } elseif (isset($schema['options']) && is_array($schema['options'])) {
            $entry['options'] = array_slice(array_values($schema['options']), 0, $aiConfig->getMaxEnumOptions());
        } elseif ($filter instanceof CallbackFilter && isset($schema['input_type'])) {
            $entry['input_type'] = $schema['input_type'];
        }

        return $entry;
    }

    /**
     * @param  Column<mixed>  $column
     */
    private function resolveColumnType(Column $column): string
    {
        $component = $column->getComponent();

        if ($component instanceof TagListCell) {
            return 'array';
        }

        if ($column instanceof BooleanColumn || $component instanceof ToggleCell || $component instanceof CheckboxCell) {
            return 'boolean';
        }

        if ($column instanceof MoneyColumn || $component instanceof MoneyCell) {
            return 'money';
        }

        if ($column instanceof NumberColumn || $column instanceof CountColumn || $column instanceof SumColumn || $component instanceof ProgressCell) {
            return 'number';
        }

        if ($column instanceof DateColumn || $component instanceof DateCell) {
            return 'date';
        }

        if ($column instanceof EnumColumn || $component instanceof EnumCell) {
            return 'enum';
        }

        return 'string';
    }

    private function sanitizeSampleCellValue(mixed $value): mixed
    {
        $value = ScalarNormalizer::enumValue($value);

        if ($value === null || is_bool($value) || is_int($value) || is_float($value)) {
            return $value;
        }

        if (is_string($value)) {
            return mb_substr($this->stripControlBytes($value), 0, 120);
        }

        if (is_array($value)) {
            $encoded = json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);

            return is_string($encoded) ? mb_substr($this->stripControlBytes($encoded), 0, 120) : null;
        }

        $str = ScalarNormalizer::toNullableString($value);

        return $str !== null ? mb_substr($this->stripControlBytes($str), 0, 120) : null;
    }

    /**
     * @return list<string>
     */
    private function extractImportColumnTypeHints(ImportColumn $column): array
    {
        $hints = [];

        if ($column->hasRelationSpec()) {
            $hints[] = 'relation';
        }

        if ($column->hasDynamicRules()) {
            return $hints;
        }

        foreach ($column->buildRules([]) as $rule) {
            if (! is_string($rule)) {
                continue;
            }

            if (in_array($rule, ['string', 'integer', 'numeric', 'decimal', 'boolean', 'email', 'url', 'date', 'uuid', 'ulid', 'ip', 'json'], true)
                || str_starts_with($rule, 'date_format:')
                || str_starts_with($rule, 'in:')
                || str_starts_with($rule, 'digits')) {
                $hints[] = $rule;
            }
        }

        return array_values(array_unique($hints));
    }

    private function stripControlBytes(string $value): string
    {
        $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value);

        if ($cleaned === null) {
            $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value);
        }

        return (string) $cleaned;
    }

    private function scrubPii(string $value): string
    {
        $value = (string) preg_replace('/\b(?:Bearer\s+[A-Za-z0-9._~+\/-]+=*|sk-[A-Za-z0-9_-]{8,}|AIza[0-9A-Za-z_-]{16,}|gh[pousr]_[A-Za-z0-9]{12,}|xox[baprs]-[A-Za-z0-9-]{8,})\b/i', '[REDACTED_TOKEN]', $value);
        $value = (string) preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[REDACTED_EMAIL]', $value);
        $value = (string) preg_replace('/\b\d{3}-\d{2}-\d{4}\b/', '[REDACTED_SSN]', $value);
        $value = (string) preg_replace('/(?<!\d)(?:\d[ \-]*?){13,19}(?!\d)/', '[REDACTED_CARD]', $value);

        return $value;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array{0: string, 1: string, 2: string}
     */
    private function resolveRequestCacheIdentity(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
    ): array {
        $locale = app()->getLocale();
        $timezone = $config->resolveTimezone($request);
        $user = $request->user();
        $userKey = $user !== null
            ? (is_object($user) ? spl_object_id($user).':' : '').(string) $user->getAuthIdentifier()
            : 'guest';

        $cacheKey = implode("\0", [
            spl_object_id($table),
            spl_object_id($config),
            spl_object_id($aiConfig),
            $locale,
            $timezone,
            $userKey,
        ]);

        return [$cacheKey, $locale, $timezone];
    }

    /**
     * @param  CellComponent<mixed>  $component
     */
    private function resolveAllowlistedEditableInteraction(CellComponent $component): ?string
    {
        return match (true) {
            $component instanceof EditableTextCell,
            $component instanceof EditableNumberCell,
            $component instanceof EditableMoneyCell,
            $component instanceof EditableDateCell,
            $component instanceof SelectCell => 'update',
            $component instanceof ToggleCell,
            $component instanceof CheckboxCell => 'toggle',
            default => null,
        };
    }

    /**
     * @param  CellComponent<mixed>  $component
     * @return ComponentInteraction<mixed>|null
     */
    private function findInteraction(CellComponent $component, string $name): ?ComponentInteraction
    {
        foreach ($component->interactions() as $interaction) {
            if ($interaction->getName() === $name) {
                return $interaction;
            }
        }

        return null;
    }

    /**
     * @param  Column<mixed>  $column
     * @param  CellComponent<mixed>  $component
     * @param  ComponentInteraction<mixed>  $interaction
     */
    private function buildEditableColumnDescriptor(
        Column $column,
        CellComponent $component,
        ComponentInteraction $interaction,
        AiConfig $aiConfig,
        Request $request,
    ): AiEditableColumnDescriptor {
        $props = $component->schemaProps($request);
        $requiresConfirm = $interaction->getConfirm() !== null;

        if ($component instanceof EditableTextCell) {
            return new AiEditableColumnDescriptor(
                key: $column->getKey(),
                label: $column->getLabel(),
                cellComponent: $component->component(),
                interaction: 'update',
                valueType: 'string',
                nullable: (bool) ($props['nullable'] ?? false),
                constraints: [
                    'multiline' => (bool) ($props['multiline'] ?? false),
                ],
                requiresConfirm: $requiresConfirm,
                description: $column->getDescription(),
                unit: $column->getUnit(),
            );
        }

        if ($component instanceof EditableNumberCell) {
            return new AiEditableColumnDescriptor(
                key: $column->getKey(),
                label: $column->getLabel(),
                cellComponent: $component->component(),
                interaction: 'update',
                valueType: 'number',
                nullable: (bool) ($props['nullable'] ?? false),
                constraints: [
                    'min' => $props['min'] ?? null,
                    'max' => $props['max'] ?? null,
                    'step' => $props['step'] ?? null,
                ],
                requiresConfirm: $requiresConfirm,
                description: $column->getDescription(),
                unit: $column->getUnit(),
            );
        }

        if ($component instanceof EditableMoneyCell) {
            $inCents = (bool) ($props['in_cents'] ?? true);

            return new AiEditableColumnDescriptor(
                key: $column->getKey(),
                label: $column->getLabel(),
                cellComponent: $component->component(),
                interaction: 'update',
                valueType: $inCents ? 'integer' : 'number',
                nullable: (bool) ($props['nullable'] ?? false),
                constraints: [
                    'in_cents' => $inCents,
                    'currency' => (string) ($props['currency'] ?? 'USD'),
                    'currency_exponent' => (int) ($props['currency_exponent'] ?? 2),
                    'allow_negative' => (bool) ($props['allow_negative'] ?? false),
                    'min' => $props['min'] ?? null,
                    'max' => $props['max'] ?? null,
                ],
                requiresConfirm: $requiresConfirm,
                description: $column->getDescription(),
                unit: $column->getUnit(),
            );
        }

        if ($component instanceof EditableDateCell) {
            $withTime = (bool) ($props['with_time'] ?? false);

            return new AiEditableColumnDescriptor(
                key: $column->getKey(),
                label: $column->getLabel(),
                cellComponent: $component->component(),
                interaction: 'update',
                valueType: $withTime ? 'datetime' : 'date',
                nullable: (bool) ($props['nullable'] ?? false),
                constraints: [
                    'with_time' => $withTime,
                    'timezone' => $props['timezone'] ?? null,
                    'min_date' => $props['min_date'] ?? null,
                    'max_date' => $props['max_date'] ?? null,
                ],
                requiresConfirm: $requiresConfirm,
                description: $column->getDescription(),
                unit: $column->getUnit(),
            );
        }

        if ($component instanceof SelectCell) {
            $multiple = (bool) ($props['multiple'] ?? false);
            $rawOptions = is_array($props['options'] ?? null)
                ? array_slice(array_values($props['options']), 0, $aiConfig->getMaxEnumOptions())
                : [];
            $options = [];

            foreach ($rawOptions as $opt) {
                if (is_array($opt) && array_key_exists('value', $opt) && array_key_exists('label', $opt)) {
                    $options[] = [
                        'value' => (string) $opt['value'],
                        'label' => (string) $opt['label'],
                    ];
                }
            }

            return new AiEditableColumnDescriptor(
                key: $column->getKey(),
                label: $column->getLabel(),
                cellComponent: $component->component(),
                interaction: 'update',
                valueType: $multiple ? 'multi_select' : 'select',
                nullable: (bool) ($props['nullable'] ?? false),
                constraints: [
                    'options' => $options,
                    'dynamic_options' => $this->selectCellHasRowOptionsResolver($component),
                ],
                requiresConfirm: $requiresConfirm,
                description: $column->getDescription(),
                unit: $column->getUnit(),
            );
        }

        if ($component instanceof ToggleCell) {
            return new AiEditableColumnDescriptor(
                key: $column->getKey(),
                label: $column->getLabel(),
                cellComponent: $component->component(),
                interaction: 'toggle',
                valueType: 'boolean',
                nullable: false,
                constraints: [
                    'on_label' => (string) ($props['on_label'] ?? 'On'),
                    'off_label' => (string) ($props['off_label'] ?? 'Off'),
                ],
                requiresConfirm: $requiresConfirm,
                description: $column->getDescription(),
                unit: $column->getUnit(),
            );
        }

        // CheckboxCell
        return new AiEditableColumnDescriptor(
            key: $column->getKey(),
            label: $column->getLabel(),
            cellComponent: $component->component(),
            interaction: 'toggle',
            valueType: 'boolean',
            nullable: false,
            constraints: [
                'on_label' => (string) ($props['true_label'] ?? 'Yes'),
                'off_label' => (string) ($props['false_label'] ?? 'No'),
            ],
            requiresConfirm: $requiresConfirm,
            description: $column->getDescription(),
            unit: $column->getUnit(),
        );
    }

    private function selectCellHasRowOptionsResolver(SelectCell $component): bool
    {
        static $prop = null;
        $prop ??= new ReflectionProperty(SelectCell::class, 'rowOptionsResolver');

        return $prop->getValue($component) !== null;
    }
}
