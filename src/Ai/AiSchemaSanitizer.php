<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Carbon\CarbonImmutable;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use ReflectionProperty;
use Tabula\AbstractTable;
use Tabula\Actions\ActionField;
use Tabula\Actions\QuickCreateConfig;
use Tabula\Actions\QuickCreateField;
use Tabula\Ai\DTO\AiAggregateSnapshot;
use Tabula\Ai\DTO\AiCompareRowsSettings;
use Tabula\Ai\DTO\AiEditableColumnDescriptor;
use Tabula\Ai\DTO\AiImportAssistRequest;
use Tabula\Ai\DTO\AiQuickCreateSchema;
use Tabula\Ai\DTO\AiSavedViewContext;
use Tabula\Ai\DTO\AiSimulatableColumn;
use Tabula\Ai\DTO\AiSimulationDimension;
use Tabula\Ai\DTO\AiTableSchema;
use Tabula\Ai\DTO\AiWhatIfCatalog;
use Tabula\Ai\Formulas\AiFormulaBridge;
use Tabula\Charts\ChartSeries;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\Column;
use Tabula\Columns\ColumnSet;
use Tabula\Columns\ComputedColumn;
use Tabula\Columns\CountColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\EnumColumn;
use Tabula\Columns\ExistsColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\SumColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\CellComponent;
use Tabula\Components\Cells\ActionButtonCell;
use Tabula\Components\Cells\AttachmentCell;
use Tabula\Components\Cells\AvatarCell;
use Tabula\Components\Cells\BooleanCell;
use Tabula\Components\Cells\CheckboxCell;
use Tabula\Components\Cells\DateCell;
use Tabula\Components\Cells\EditableDateCell;
use Tabula\Components\Cells\EditableMoneyCell;
use Tabula\Components\Cells\EditableNumberCell;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Components\Cells\EnumCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\Cells\MoneyCell;
use Tabula\Components\Cells\NumberCell;
use Tabula\Components\Cells\ProgressCell;
use Tabula\Components\Cells\SelectCell;
use Tabula\Components\Cells\TagListCell;
use Tabula\Components\Cells\ToggleCell;
use Tabula\Components\Cells\TruncatedTextCell;
use Tabula\Components\ComponentInteraction;
use Tabula\Components\CustomCell;
use Tabula\Components\ExpandableRow;
use Tabula\Contracts\DataSourceCapabilities;
use Tabula\Contracts\PreferenceStore;
use Tabula\DataSources\EloquentDataSource;
use Tabula\DataSources\QueryBuilderDataSource;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Enums\ChartType;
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
use Tabula\Search\SearchQueryApplier;
use Tabula\Security\PolicyResolver;
use Tabula\Support\Bcp47Locale;
use Tabula\Support\ContainerConfig;
use Tabula\Support\Iso4217;
use Tabula\Support\JsonPathSql;
use Tabula\Support\ScalarNormalizer;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\Views\Modes\TableViewMode;
use Tabula\Views\SavedViewData;
use WeakMap;

/**
 * Builds actor-authorized, MaskedTextCell-stripped AI schemas, aggregate-only snapshots,
 * optional redacted row samples, and PII-scrubbed import metadata with Octane-safe WeakMap memoization.
 */
final class AiSchemaSanitizer
{
    public const string PII_TOKEN_REGEX = '/\b(?:Bearer\s+[A-Za-z0-9._~+\/-]+=*(?![A-Za-z0-9._~+\/=-])|(?:sk-[A-Za-z0-9_-]{8,}|AIza[0-9A-Za-z_-]{16,}|gh[pousr]_[A-Za-z0-9]{12,}|xox[baprs]-[A-Za-z0-9-]{8,})\b)/i';

    public const string PII_SSN_REGEX = '/\b\d{3}-\d{2}-\d{4}\b/';

    public const string PII_CARD_REGEX = '/(?<!\d)(?:\d[ \-]*?){13,19}(?!\d)/';

    /** @var WeakMap<Request, array<string, AiTableSchema>>|null */
    private static ?WeakMap $requestSchemaCache = null;

    /** @var WeakMap<Request, array<string, list<AiEditableColumnDescriptor>>>|null */
    private static ?WeakMap $requestEditableColumnsCache = null;

    /** @var WeakMap<Request, array<string, AiQuickCreateSchema>>|null */
    private static ?WeakMap $requestQuickCreateSchemaCache = null;

    /** @var WeakMap<Request, array<string, AiWhatIfCatalog>>|null */
    private static ?WeakMap $requestWhatIfCatalogCache = null;

    public function __construct(
        private readonly ?AiCompareRowsSettingsResolver $compareSettingsResolver = null,
        private readonly ?AiPrefillSchemaBuilder $prefillSchemaBuilder = null,
        private readonly ?AiUnitGroundingResolver $unitGroundingResolver = null,
        private readonly ?AiValueHintResolver $valueHintResolver = null,
        private readonly ?ConditionalFormattingBridge $formattingBridge = null,
    ) {}

    public static function flushRequestCache(?Request $request = null): void
    {
        AiValueHintResolver::flushRequestCache($request);

        if ($request === null) {
            self::$requestSchemaCache = null;
            self::$requestEditableColumnsCache = null;
            self::$requestQuickCreateSchemaCache = null;
            self::$requestWhatIfCatalogCache = null;

            return;
        }

        if (self::$requestSchemaCache !== null) {
            unset(self::$requestSchemaCache[$request]);
        }

        if (self::$requestEditableColumnsCache !== null) {
            unset(self::$requestEditableColumnsCache[$request]);
        }

        if (self::$requestQuickCreateSchemaCache !== null) {
            unset(self::$requestQuickCreateSchemaCache[$request]);
        }

        if (self::$requestWhatIfCatalogCache !== null) {
            unset(self::$requestWhatIfCatalogCache[$request]);
        }
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<string>  $clientLinkedTables
     */
    public function buildSchema(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
        bool|string|array|null $queryEnabled = null,
        AiCompareRowsSettings|false|null $compareSettings = false,
        string $intent = 'auto',
        array $clientLinkedTables = [],
    ): AiTableSchema {
        self::$requestSchemaCache ??= new WeakMap;

        if (is_array($queryEnabled)) {
            $clientLinkedTables = $queryEnabled;
            $queryEnabled = null;
        } elseif (is_string($queryEnabled)) {
            $intent = $queryEnabled;
            $queryEnabled = null;
        }

        $normalizedIntent = in_array($intent, ['auto', 'query', 'export', 'schedule', 'alert'], true)
            ? $intent
            : 'auto';

        $builder = TableBuilder::resolve($table, $config, $request);
        $queryAuthorized = PolicyResolver::authorizeAi($aiConfig, 'query', $table, $config, $request);
        $resolvedQueryEnabled = $queryEnabled ?? ($aiConfig->allowsQuery() && $queryAuthorized);

        if ($compareSettings !== false) {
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

        $sanitizedClientLinkedTables = $this->sanitizeClientLinkedTables($clientLinkedTables);
        $rowComponent = $table->rowComponent();
        $hasExpandableRow = $rowComponent instanceof ExpandableRow;
        $linkBusMode = $aiConfig->getRowDrillDownLinkBusMode();
        $mergedLinkedTables = $this->mergeLinkedTables(
            $aiConfig->getRowDrillDownLinkedTables(),
            $sanitizedClientLinkedTables,
            $linkBusMode,
        );
        $hasLinkBus = match ($linkBusMode) {
            'disabled' => false,
            'enabled' => true,
            default => $mergedLinkedTables !== [],
        };

        $drillDownAuthorized = $aiConfig->allowsRowDrillDown()
            && ($hasExpandableRow || $hasLinkBus)
            && PolicyResolver::authorizeAi($aiConfig, 'row_drill_down', $table, $config, $request);

        $effectiveCanOpenDetail = $drillDownAuthorized && $hasExpandableRow;
        $effectiveCanFocusLinkBus = $drillDownAuthorized && $hasLinkBus;
        $effectiveRowDrillDown = $effectiveCanOpenDetail || $effectiveCanFocusLinkBus;

        $detailPresentation = $effectiveCanOpenDetail ? $rowComponent->getPresentation()->value : null;
        $detailTabs = $effectiveCanOpenDetail ? $this->toOptionList($aiConfig->getRowDrillDownDetailTabs()) : [];
        $subTables = $effectiveCanOpenDetail ? $this->toOptionList($aiConfig->getRowDrillDownSubTables()) : [];
        $linkedTables = $effectiveCanFocusLinkBus ? $mergedLinkedTables : [];

        [$baseCacheKey, $locale, $timezone] = $this->resolveRequestCacheIdentity($table, $config, $aiConfig, $request);
        $currentDate = CarbonImmutable::now($timezone)->toDateString();

        $columnVisibilityEnabled = $resolvedQueryEnabled
            && $aiConfig->allowsColumnVisibility()
            && $config->allowsColumnVisibility();

        $baseLayout = $resolvedQueryEnabled && $aiConfig->allowsColumnLayout();
        $layoutCapabilities = [
            'ordering' => $baseLayout && $config->allowsColumnOrdering(),
            'pinning' => $baseLayout && $config->allowsColumnPinning(),
            'density' => $baseLayout && $config->allowsDensityToggle(),
            'wrap' => $baseLayout && $config->allowsWrapToggle(),
            'resize' => $baseLayout && $config->allowsColumnResizing(),
        ];
        $columnLayoutEnabled = $layoutCapabilities['ordering']
            || $layoutCapabilities['pinning']
            || $layoutCapabilities['density']
            || $layoutCapabilities['wrap']
            || $layoutCapabilities['resize'];

        $pinRowsEnabled = $config->allowsRowPinning()
            && $aiConfig->allowsPinRows()
            && PolicyResolver::authorizeAi($aiConfig, 'pin_rows', $table, $config, $request);
        $maxPinRows = $pinRowsEnabled ? $aiConfig->getMaxPinRows() : 0;

        $viewNavigationEnabled = $resolvedQueryEnabled && $aiConfig->allowsViewNavigation();

        $unitGroundingEnabled = $aiConfig->allowsUnitGrounding()
            && PolicyResolver::authorizeAi($aiConfig, 'unit_grounding', $table, $config, $request);
        $valueHintsEnabled = $aiConfig->allowsValueHints()
            && PolicyResolver::authorizeAi($aiConfig, 'value_hints', $table, $config, $request);
        $clarificationChipsEnabled = $resolvedQueryEnabled
            && $aiConfig->allowsClarificationChips()
            && PolicyResolver::authorizeAi($aiConfig, 'clarification_chips', $table, $config, $request);

        $cacheKey = implode("\0", [
            $baseCacheKey,
            $currentDate,
            $columnVisibilityEnabled ? '1' : '0',
            $layoutCapabilities['ordering'] ? '1' : '0',
            $layoutCapabilities['pinning'] ? '1' : '0',
            $layoutCapabilities['density'] ? '1' : '0',
            $layoutCapabilities['wrap'] ? '1' : '0',
            $layoutCapabilities['resize'] ? '1' : '0',
            $pinRowsEnabled ? '1' : '0',
            (string) $maxPinRows,
            $resolvedQueryEnabled ? '1' : '0',
            $queryAuthorized ? 'qa1' : 'qa0',
            $viewNavigationEnabled ? 'vn1' : 'vn0',
            $compareSig,
            $normalizedIntent,
            $effectiveCanOpenDetail ? '1' : '0',
            $effectiveCanFocusLinkBus ? '1' : '0',
            (string) ($detailPresentation ?? ''),
            json_encode($detailTabs, JSON_THROW_ON_ERROR),
            json_encode($subTables, JSON_THROW_ON_ERROR),
            json_encode($linkedTables, JSON_THROW_ON_ERROR),
            implode(',', $sanitizedClientLinkedTables),
            (string) ContainerConfig::int('tabula.charts.max_buckets', 60, min: 1),
            $unitGroundingEnabled ? 'ug1' : 'ug0',
            $valueHintsEnabled ? 'vh1' : 'vh0',
            $clarificationChipsEnabled ? 'cc1' : 'cc0',
            (string) $aiConfig->getMaxValueHints(),
            (string) $aiConfig->getValueHintMinOccurrences(),
            (string) $aiConfig->getValueHintCacheTtlSeconds(),
            (string) $aiConfig->getClarificationConfidenceThreshold(),
        ]);

        $bucket = self::$requestSchemaCache[$request] ?? [];

        if (isset($bucket[$cacheKey])) {
            return $bucket[$cacheKey];
        }
        $targets = TableQueryEngine::resolveSensitiveColumnTargets($builder);
        $sensitiveKeys = $targets['keys'];
        $sensitiveAttributes = $targets['attributes'];
        $excludedColumns = array_fill_keys($aiConfig->getExcludedColumns(), true);
        $excludedFilters = array_flip($aiConfig->getExcludedFilters());
        $chartComposerEnabled = AiChartCapabilityGate::isEnabled($table, $config, $aiConfig, $request, $builder);
        $excludedChartColumns = $chartComposerEnabled ? array_flip($aiConfig->getExcludedChartColumns()) : [];

        $columns = [];
        $sortableColumns = [];
        $exposedColumnKeys = [];
        $toggleableColumns = [];
        $orderableColumns = [];
        $pinnableColumns = [];
        $firstExposedWrap = null;
        $hiddenColumns = [];
        $visibleColumnMap = [];
        /** @var list<Column<mixed>> $chartCandidateColumns */
        $chartCandidateColumns = [];
        /** @var list<Column<mixed>> $hintCandidates */
        $hintCandidates = [];

        foreach ($builder->columns() as $column) {
            if (! $column->isVisible($request)) {
                if ($viewNavigationEnabled) {
                    $hiddenColumns[$column->getKey()] = true;
                }

                continue;
            }

            if ($column->isSensitive() || $column->getComponent() instanceof MaskedTextCell) {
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

            if ($unitGroundingEnabled) {
                $grounding = $this->unitGroundingResolver()->resolve($column);
                if ($grounding !== null) {
                    $cc = $grounding['currency_column'] ?? null;

                    if (is_string($cc) && (
                        isset($excludedColumns[$cc])
                        || isset($sensitiveKeys[$cc])
                        || TableQueryEngine::matchesSensitiveTarget($cc, $sensitiveAttributes)
                    )) {
                        unset($grounding['currency_column']);
                    }

                    $entry = array_merge($entry, $grounding);
                }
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

                if ($layoutCapabilities['resize']) {
                    $entry['resizable'] = $column->isResizable();

                    if ($column->getMinWidth() !== null) {
                        $entry['min_width'] = $column->getMinWidth();
                    }

                    if ($column->getMaxWidth() !== null) {
                        $entry['max_width'] = $column->getMaxWidth();
                    }
                }

                if ($isLocked) {
                    $entry['locked'] = true;
                }
            }

            $columns[] = $entry;

            if ($viewNavigationEnabled) {
                $visibleColumnMap[$colKey] = $column->getLabel();
            }

            if ($column->isSortable()) {
                $sortableColumns[] = $colKey;
            }

            if ($chartComposerEnabled) {
                $chartCandidateColumns[] = $column;
            }

            if ($valueHintsEnabled
                && count($hintCandidates) < AiValueHintResolver::HARD_MAX_COLUMNS
                && AiValueHintResolver::isEligibleColumn($column, $sensitiveKeys, $sensitiveAttributes, $excludedColumns, $request)
            ) {
                $hintCandidates[] = $column;
            }
        }

        if ($valueHintsEnabled && $hintCandidates !== []) {
            $hints = $this->valueHintResolver()->resolve($table, $config, $aiConfig, $hintCandidates, $builder, $request);

            foreach ($columns as &$entry) {
                if (isset($hints[$entry['key']])) {
                    $entry['value_hints'] = $hints[$entry['key']];
                }
            }
            unset($entry);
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
        /** @var array<string, string> $filterKeysByColumn */
        $filterKeysByColumn = [];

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

                if ($chartComposerEnabled && ! ($filter instanceof QueryBuilderFilter)) {
                    $fTarget = $filter->getJsonPath() !== null
                        ? (string) $filter->getJsonPath()
                        : $filter->getColumn();
                    $prefer = $filter instanceof SelectFilter && ! $filter->isMultiple();

                    if ($fTarget !== '' && (! isset($filterKeysByColumn[$fTarget]) || $prefer)) {
                        $filterKeysByColumn[$fTarget] = $filter->getKey();
                    }

                    if (! isset($filterKeysByColumn[$filter->getKey()]) || $prefer) {
                        $filterKeysByColumn[$filter->getKey()] = $filter->getKey();
                    }
                }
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
        /** @var list<RowGroup> $authorizedRowGroups */
        $authorizedRowGroups = [];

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

            if ($chartComposerEnabled) {
                $authorizedRowGroups[] = $group;
            }
        }

        $viewModes = [];
        $viewOptionSchemas = [];

        if (! $viewNavigationEnabled) {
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
        } else {
            $sensitivityContext = [
                'sensitive_keys' => $sensitiveKeys,
                'sensitive_attributes' => $sensitiveAttributes,
                'excluded_columns' => $excludedColumns,
                'hidden_columns' => $hiddenColumns,
                'visible_columns' => $visibleColumnMap,
            ];

            foreach ($builder->viewModes() as $mode) {
                if (! $mode instanceof TableViewMode || ! $mode->isAuthorized($request)) {
                    continue;
                }

                $modeKey = $mode->key();
                $isDatePaginated = $mode->isDatePaginated();
                $descriptor = [
                    'key' => $modeKey,
                    'label' => $this->stripControlBytes((string) $mode->label()),
                    'type' => $mode->viewType(),
                    'date_paginated' => $isDatePaginated,
                    'supported_granularities' => $isDatePaginated ? array_values($mode->supportedDatePeriods()) : [],
                ];

                if ($isDatePaginated) {
                    $descriptor['default_date_period'] = $mode->getDefaultDatePeriod();
                }

                $metadata = $mode->aiViewMetadata($request, $sensitivityContext, $aiConfig->getMaxEnumOptions());

                if ($metadata !== []) {
                    $sanitizedMeta = $this->sanitizeMetadataValue($metadata);

                    if (is_array($sanitizedMeta)) {
                        $descriptor = array_merge($sanitizedMeta, $descriptor);

                        if ($isDatePaginated && is_string($sanitizedMeta['default_date_period'] ?? null)) {
                            $descriptor['default_date_period'] = $sanitizedMeta['default_date_period'];
                        }
                    }
                }

                $viewModes[] = $descriptor;

                $optSchema = $mode->aiViewOptionSchema($builder, $request, $sensitivityContext, $aiConfig->getMaxEnumOptions());

                if ($optSchema !== []) {
                    $viewOptionSchemas[$modeKey] = $optSchema;
                }
            }

            if ($viewModes === []) {
                $viewModes[] = [
                    'key' => 'table',
                    'label' => 'Table',
                    'type' => 'table',
                    'date_paginated' => false,
                    'supported_granularities' => [],
                ];
            }
        }

        $searchConfig = $table->search();
        $searchEnabled = $searchConfig !== null;
        $structuredSearch = $searchConfig?->isStructured() ?? false;
        $searchMaxLength = $searchConfig?->getMaxLength() ?? 100;
        $maxSortColumns = $config->allowsMultiSort() ? max(1, $config->getMaxSortColumns()) : 1;
        $perPageOptions = $config->getPerPageOptions();
        $systemContext = $aiConfig->getSystemContext();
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

        $exportPrefillSchema = null;
        $schedulePrefillSchema = null;
        $alertPrefillSchema = null;

        if ($aiConfig->allowsAnyPrefill() && $normalizedIntent !== 'query') {
            $prefillBuilder = $this->prefillSchemaBuilder ?? new AiPrefillSchemaBuilder;

            if ($aiConfig->allowsExportPrefill() && ($normalizedIntent === 'auto' || $normalizedIntent === 'export')) {
                $exportPrefillSchema = $prefillBuilder->buildExportSchema($table, $config, $aiConfig, $builder, $request);
            }

            if ($aiConfig->allowsSchedulePrefill() && ($normalizedIntent === 'auto' || $normalizedIntent === 'schedule')) {
                $schedulePrefillSchema = $prefillBuilder->buildScheduleSchema($table, $config, $aiConfig, $builder, $request);
            }

            if ($aiConfig->allowsAlertPrefill() && ($normalizedIntent === 'auto' || $normalizedIntent === 'alert')) {
                $alertPrefillSchema = $prefillBuilder->buildAlertSchema($table, $config, $aiConfig, $request);
            }
        }

        $multiLanguageEnabled = $aiConfig->allowsMultiLanguage();

        $chartDimensions = [];
        $chartMetrics = [];
        $allowedChartTypes = [];
        $maxChartBuckets = 25;
        $allowSeriesBreakdown = true;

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

        if (! $queryAuthorized) {
            $hashPayload['query_authorized'] = false;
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

        if ($exportPrefillSchema !== null) {
            $hashPayload['export_prefill'] = $exportPrefillSchema;
        }

        if ($schedulePrefillSchema !== null) {
            $hashPayload['schedule_prefill'] = $schedulePrefillSchema;
        }

        if ($alertPrefillSchema !== null) {
            $hashPayload['alert_prefill'] = $alertPrefillSchema;
        }

        if ($viewNavigationEnabled) {
            $hashPayload['view_navigation_enabled'] = true;
            $hashPayload['view_option_schemas'] = $viewOptionSchemas;
        }

        $responseLocaleMode = 'table_locale';
        $allowedResponseLocales = [];
        $tableDirection = 'ltr';

        if ($multiLanguageEnabled) {
            $normalizedLocale = Bcp47Locale::normalize($locale) ?? 'en';
            $tableDirection = Bcp47Locale::direction($normalizedLocale);
            $responseLocaleMode = $aiConfig->getResponseLocaleMode();
            $allowedResponseLocales = $aiConfig->getAllowedResponseLocales();

            $hashPayload['multi_language_enabled'] = true;
            $hashPayload['response_locale_mode'] = $responseLocaleMode;
            $hashPayload['allowed_response_locales'] = $allowedResponseLocales;
            $hashPayload['table_dir'] = $tableDirection;
        }

        if ($effectiveRowDrillDown) {
            $hashPayload['row_drill_down'] = [
                'can_open_detail' => $effectiveCanOpenDetail,
                'can_focus_link_bus' => $effectiveCanFocusLinkBus,
                'presentation' => $detailPresentation,
                'detail_tabs' => $detailTabs,
                'sub_tables' => $subTables,
                'linked_tables' => $linkedTables,
            ];
        }

        if ($chartComposerEnabled) {
            [$chartDimensions, $chartMetrics] = $this->extractChartMetadata(
                table: $table,
                candidateColumns: $chartCandidateColumns,
                authorizedRowGroups: $authorizedRowGroups,
                filterKeysByColumn: $filterKeysByColumn,
                sensitiveKeys: $sensitiveKeys,
                sensitiveAttributes: $sensitiveAttributes,
                excludedColumns: $excludedColumns,
                excludedChartColumns: $excludedChartColumns,
            );
            $allowedChartTypes = array_values(array_map(
                static fn (ChartType $t): string => $t->value,
                $aiConfig->getChartTypes(),
            ));
            $globalMaxBuckets = ContainerConfig::int('tabula.charts.max_buckets', 60, min: 1);
            $maxChartBuckets = max(1, min($aiConfig->getMaxChartBuckets(), $globalMaxBuckets));
            $allowSeriesBreakdown = $aiConfig->allowsSeriesBreakdown();

            $hashPayload['chart_composer_enabled'] = true;
            $hashPayload['chart_dimensions'] = $chartDimensions;
            $hashPayload['chart_metrics'] = $chartMetrics;
            $hashPayload['allowed_chart_types'] = $allowedChartTypes;
            $hashPayload['max_chart_buckets'] = $maxChartBuckets;
            $hashPayload['allow_series_breakdown'] = $allowSeriesBreakdown;
        }

        if ($unitGroundingEnabled) {
            $hashPayload['unit_grounding_enabled'] = true;
        }

        if ($valueHintsEnabled) {
            $hashPayload['value_hints_enabled'] = true;
        }

        if ($clarificationChipsEnabled) {
            $hashPayload['clarification_chips_enabled'] = true;
            $hashPayload['max_clarifications'] = AiClarificationResolver::MAX_QUESTIONS;
            $hashPayload['clarification_confidence_threshold'] = $aiConfig->getClarificationConfidenceThreshold();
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
            multiLanguageEnabled: $multiLanguageEnabled,
            responseLocaleMode: $responseLocaleMode,
            allowedResponseLocales: $allowedResponseLocales,
            tableDirection: $tableDirection,
            exportPrefillSchema: $exportPrefillSchema,
            schedulePrefillSchema: $schedulePrefillSchema,
            alertPrefillSchema: $alertPrefillSchema,
            viewNavigationEnabled: $viewNavigationEnabled,
            viewOptionSchemas: $viewOptionSchemas,
            rowDrillDownEnabled: $effectiveRowDrillDown,
            canOpenDetail: $effectiveCanOpenDetail,
            canFocusLinkBus: $effectiveCanFocusLinkBus,
            detailPresentation: $detailPresentation,
            detailTabs: $detailTabs,
            subTables: $subTables,
            linkedTables: $linkedTables,
            chartComposerEnabled: $chartComposerEnabled,
            chartDimensions: $chartDimensions,
            chartMetrics: $chartMetrics,
            allowedChartTypes: $allowedChartTypes,
            maxChartBuckets: $maxChartBuckets,
            allowSeriesBreakdown: $allowSeriesBreakdown,
            unitGroundingEnabled: $unitGroundingEnabled,
            valueHintsEnabled: $valueHintsEnabled,
            clarificationChipsEnabled: $clarificationChipsEnabled,
            maxClarifications: AiClarificationResolver::MAX_QUESTIONS,
            clarificationConfidenceThreshold: $aiConfig->getClarificationConfidenceThreshold(),
        );

        $bucket = self::$requestSchemaCache[$request] ?? [];
        $bucket[$cacheKey] = $schema;
        self::$requestSchemaCache[$request] = $bucket;

        return $schema;
    }

    private function unitGroundingResolver(): AiUnitGroundingResolver
    {
        return $this->unitGroundingResolver ?? new AiUnitGroundingResolver;
    }

    private function valueHintResolver(): AiValueHintResolver
    {
        if ($this->valueHintResolver !== null) {
            return $this->valueHintResolver;
        }

        $container = Container::getInstance();

        if ($container->bound(AiValueHintResolver::class)) {
            return $container->make(AiValueHintResolver::class);
        }

        $engine = $container->bound(TableQueryEngine::class)
            ? $container->make(TableQueryEngine::class)
            : new TableQueryEngine(new SearchQueryApplier);

        return new AiValueHintResolver($engine);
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

            if ($column->isSensitive() || $component instanceof MaskedTextCell) {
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
     * Build an actor-authorized, MaskedTextCell-stripped QuickCreateField schema with Octane-safe WeakMap memoization.
     *
     * @param  AbstractTable<mixed>  $table
     */
    public function buildQuickCreateSchema(
        AbstractTable $table,
        TableConfig $config,
        QuickCreateConfig $quickCreate,
        AiConfig $aiConfig,
        Request $request,
    ): AiQuickCreateSchema {
        self::$requestQuickCreateSchemaCache ??= new WeakMap;

        $locale = app()->getLocale();
        $timezone = $config->resolveTimezone($request);
        $user = $request->user();
        $userKey = $user !== null
            ? (is_object($user) ? spl_object_id($user).':' : '').(string) $user->getAuthIdentifier()
            : 'guest';

        $cacheKey = implode("\0", [
            spl_object_id($table),
            spl_object_id($config),
            spl_object_id($quickCreate),
            spl_object_id($aiConfig),
            $locale,
            $timezone,
            $userKey,
        ]);

        $bucket = self::$requestQuickCreateSchemaCache[$request] ?? [];

        if (isset($bucket[$cacheKey])) {
            return $bucket[$cacheKey];
        }

        $builder = TableBuilder::resolve($table, $config, $request);
        $targets = TableQueryEngine::resolveSensitiveColumnTargets($builder);
        $sensitiveKeys = $targets['keys'];
        $sensitiveAttributes = $targets['attributes'];
        $excludedColumns = array_flip($aiConfig->getExcludedColumns());
        $excludedQuickCreate = array_flip($aiConfig->getExcludedQuickCreateFields());

        /** @var array<string, MoneyCell<mixed>> $moneyCellsByKey */
        $moneyCellsByKey = [];
        /** @var array<string, MoneyCell<mixed>> $moneyCellsByAttribute */
        $moneyCellsByAttribute = [];

        foreach ($builder->columns() as $column) {
            $component = $column->getComponent();

            if ($component instanceof MoneyCell) {
                $moneyCellsByKey[$column->getKey()] ??= $component;
                $moneyCellsByAttribute[$column->getAttribute()] ??= $component;
            }
        }

        $isExcludedField = static fn (string $name): bool => isset($excludedQuickCreate[$name])
            || isset($excludedColumns[$name])
            || isset($sensitiveKeys[$name])
            || TableQueryEngine::matchesSensitiveTarget($name, $sensitiveAttributes);

        $nonExcludedFieldNames = [];

        foreach ($quickCreate->getFields() as $field) {
            $name = $field->getName();

            if (! $isExcludedField($name)) {
                $nonExcludedFieldNames[$name] = true;
            }
        }

        $maxEnum = $aiConfig->getMaxEnumOptions();
        $fields = [];

        foreach ($quickCreate->getFields() as $field) {
            $name = $field->getName();

            if (! isset($nonExcludedFieldNames[$name])) {
                continue;
            }

            $fields[] = $this->serializeQuickCreateFieldSchema(
                field: $field,
                request: $request,
                maxEnum: $maxEnum,
                moneyCellsByKey: $moneyCellsByKey,
                moneyCellsByAttribute: $moneyCellsByAttribute,
                nonExcludedFieldNames: $nonExcludedFieldNames,
                isExcludedField: $isExcludedField,
            );
        }

        $systemContext = $aiConfig->getSystemContext();
        $currentDate = CarbonImmutable::now($timezone)->toDateString();

        $schemaHash = hash('sha256', json_encode([
            'table_name' => $table->name(),
            'locale' => $locale,
            'timezone' => $timezone,
            'current_date' => $currentDate,
            'fields' => $fields,
            'system_context' => $systemContext,
        ], JSON_THROW_ON_ERROR));

        $schema = new AiQuickCreateSchema(
            tableName: $table->name(),
            fields: $fields,
            locale: $locale,
            timezone: $timezone,
            currentDate: $currentDate,
            systemContext: $systemContext,
            schemaHash: $schemaHash,
        );

        $bucket = self::$requestQuickCreateSchemaCache[$request] ?? [];
        $bucket[$cacheKey] = $schema;
        self::$requestQuickCreateSchemaCache[$request] = $bucket;

        return $schema;
    }

    /**
     * Build the actor-authorized What-If simulation catalog of eligible numeric/currency columns and dimensions.
     *
     * @param  AbstractTable<mixed>  $table
     */
    public function buildWhatIfCatalog(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
    ): AiWhatIfCatalog {
        self::$requestWhatIfCatalogCache ??= new WeakMap;

        $locale = app()->getLocale();
        $user = $request->user();
        $userKey = $user !== null
            ? (is_object($user) ? spl_object_id($user).':' : '').(string) $user->getAuthIdentifier()
            : 'guest';

        $cacheKey = implode("\0", [
            spl_object_id($table),
            spl_object_id($config),
            spl_object_id($aiConfig),
            $locale,
            $userKey,
        ]);

        $bucket = self::$requestWhatIfCatalogCache[$request] ?? [];

        if (isset($bucket[$cacheKey])) {
            return $bucket[$cacheKey];
        }

        $builder = TableBuilder::resolve($table, $config, $request);
        $targets = TableQueryEngine::resolveSensitiveColumnTargets($builder);
        $sensitiveKeys = $targets['keys'];
        $sensitiveAttributes = $targets['attributes'];
        $excludedColumns = array_flip($aiConfig->getExcludedColumns());
        $excludedSimColumns = array_flip($aiConfig->getWhatIfSimulationExcludedColumns());
        $hasCustomDataSource = $table->dataSource() !== null;

        $isBlockedTarget = static function (string $key, ?string $attribute = null, ?string $jsonPath = null) use (
            $sensitiveKeys,
            $sensitiveAttributes,
            $excludedColumns,
            $excludedSimColumns,
        ): bool {
            if (isset($sensitiveKeys[$key]) || isset($excludedColumns[$key]) || isset($excludedSimColumns[$key])) {
                return true;
            }

            if (TableQueryEngine::matchesSensitiveTarget($key, $sensitiveAttributes)
                || TableQueryEngine::matchesSensitiveTarget($attribute, $sensitiveAttributes)
                || TableQueryEngine::matchesSensitiveTarget($jsonPath, $sensitiveAttributes)) {
                return true;
            }

            if ($attribute !== null && (isset($excludedColumns[$attribute]) || isset($excludedSimColumns[$attribute]))) {
                return true;
            }

            return false;
        };

        $simulatableColumns = [];

        foreach ($builder->columns() as $column) {
            if (! $column->isVisible($request)) {
                continue;
            }

            $component = $column->getComponent();

            if ($column->isSensitive() || $component instanceof MaskedTextCell) {
                continue;
            }

            $colKey = $column->getKey();

            if ($isBlockedTarget($colKey, $column->getAttribute(), $column->getJsonPath())) {
                continue;
            }

            if ($column instanceof CountColumn
                || $column instanceof SumColumn
                || $column instanceof ExistsColumn
                || $column->isRelationAggregate()
                || $column instanceof BooleanColumn
                || $column instanceof DateColumn
                || $column instanceof EnumColumn
                || $column instanceof TextColumn
                || $component instanceof ProgressCell) {
                continue;
            }

            $isMoney = $column instanceof MoneyColumn || $component instanceof MoneyCell;
            $isNumber = $column instanceof NumberColumn || $component instanceof NumberCell;

            if (! $isMoney && ! $isNumber) {
                continue;
            }

            $currencyCol = null;
            $currency = null;
            $inCents = false;

            if ($component instanceof MoneyCell) {
                $inCents = $component->isInCents();
                $currencyCol = $component->getCurrencyColumn();

                if ($currencyCol !== null && $currencyCol !== '') {
                    if ($isBlockedTarget($currencyCol, $currencyCol)) {
                        continue;
                    }
                } else {
                    $currencyCol = null;
                    $currency = strtoupper(trim($component->getCurrency()));
                }
            }

            $props = $component->schemaProps($request);
            $minProp = $props['min'] ?? null;
            $hasNonNegativeMin = is_numeric($minProp) && (float) $minProp >= 0;

            if ($component instanceof EditableMoneyCell) {
                $allowNegative = (($props['allow_negative'] ?? false) === true) && ! $hasNonNegativeMin;
            } else {
                $allowNegative = ! $hasNonNegativeMin;
            }

            $rawDecimals = is_int($props['decimals'] ?? null) ? $props['decimals'] : 0;
            $decimals = $isMoney
                ? ($rawDecimals > 0 ? $rawDecimals : Iso4217::exponent($component instanceof MoneyCell ? $component->getCurrency() : 'USD'))
                : $rawDecimals;

            $sqlSafeCurrencyCol = $currencyCol === null
                || ! str_contains($currencyCol, '.')
                || JsonPathSql::isJsonPath($currencyCol);
            $sqlSafeComputed = ! ($column instanceof ComputedColumn) || $column->getSelectRaw() !== null;
            $executionStrategy = ! $hasCustomDataSource
                && $column->getValueResolver() === null
                && ! $column->usesDotRelation()
                && $sqlSafeCurrencyCol
                && $sqlSafeComputed
                    ? 'sql'
                    : 'chunked_php';

            $simulatableColumns[] = new AiSimulatableColumn(
                key: $colKey,
                label: $column->getLabel(),
                kind: $isMoney ? 'money' : 'number',
                inCents: $inCents,
                currency: $currency,
                currencyColumn: $currencyCol,
                decimals: $decimals,
                prefix: is_string($props['prefix'] ?? null) ? $props['prefix'] : null,
                suffix: is_string($props['suffix'] ?? null) ? $props['suffix'] : null,
                unit: $column->getUnit(),
                allowNegative: $allowNegative,
                editable: $component instanceof EditableMoneyCell || $component instanceof EditableNumberCell,
                executionStrategy: $executionStrategy,
                locale: is_string($props['locale'] ?? null) ? $props['locale'] : null,
            );
        }

        $dimensions = [];
        $seenDimKeys = [];

        foreach ($builder->groupByOptions() as $group) {
            if (! $group instanceof RowGroup || ! $group->isAuthorized($request)) {
                continue;
            }

            $groupKey = $group->getKey();

            if ($isBlockedTarget($groupKey, $group->getColumn(), $group->getJsonPath())) {
                continue;
            }

            $seenDimKeys[$groupKey] = true;
            $attribute = $group->getColumn();
            $jsonPath = $group->getJsonPath();
            $sqlGroupable = ! $hasCustomDataSource && ($jsonPath !== null || ! str_contains($attribute, '.'));

            $dimensions[] = new AiSimulationDimension(
                key: $groupKey,
                label: $group->getLabel(),
                source: 'row_group',
                attribute: $attribute,
                jsonPath: $jsonPath,
                optionLabels: [],
                sqlGroupable: $sqlGroupable,
            );

            if (count($dimensions) >= 20) {
                break;
            }
        }

        if (count($dimensions) < 20) {
            foreach ($builder->columns() as $column) {
                if (! $column->isVisible($request)) {
                    continue;
                }

                $component = $column->getComponent();

                if ($column->isSensitive() || $component instanceof MaskedTextCell) {
                    continue;
                }

                if ($column instanceof CountColumn
                    || $column instanceof SumColumn
                    || $column instanceof ExistsColumn
                    || $column->isRelationAggregate()) {
                    continue;
                }

                if (! ($column instanceof EnumColumn
                    || $column instanceof BooleanColumn
                    || $component instanceof EnumCell
                    || $component instanceof BooleanCell)) {
                    continue;
                }

                $colKey = $column->getKey();

                if (isset($seenDimKeys[$colKey])) {
                    continue;
                }

                if ($isBlockedTarget($colKey, $column->getAttribute(), $column->getJsonPath())) {
                    continue;
                }

                $optionLabels = [];

                if ($component instanceof EnumCell) {
                    $props = $component->schemaProps($request);
                    $labels = is_array($props['labels'] ?? null) ? $props['labels'] : [];

                    foreach ($labels as $optKey => $optLabel) {
                        $optionLabels[(string) $optKey] = (string) $optLabel;
                    }
                } elseif ($component instanceof BooleanCell) {
                    $props = $component->schemaProps($request);
                    $optionLabels = [
                        '1' => is_string($props['true_label'] ?? null) ? $props['true_label'] : 'Yes',
                        '0' => is_string($props['false_label'] ?? null) ? $props['false_label'] : 'No',
                    ];
                }

                $attribute = $column->getAttribute();
                $jsonPath = $column->getJsonPath();
                $sqlGroupable = ! $hasCustomDataSource
                    && $column->getValueResolver() === null
                    && (! ($column instanceof ComputedColumn) || $column->getSelectRaw() !== null)
                    && ($jsonPath !== null || ! str_contains($attribute, '.'));

                $seenDimKeys[$colKey] = true;
                $dimensions[] = new AiSimulationDimension(
                    key: $colKey,
                    label: $column->getLabel(),
                    source: 'column',
                    attribute: $attribute,
                    jsonPath: $jsonPath,
                    optionLabels: $optionLabels,
                    sqlGroupable: $sqlGroupable,
                );

                if (count($dimensions) >= 20) {
                    break;
                }
            }
        }

        $catalogHash = hash('sha256', json_encode([
            'columns' => array_map(static fn (AiSimulatableColumn $c): array => $c->toArray(), $simulatableColumns),
            'dimensions' => array_map(static fn (AiSimulationDimension $d): array => [
                ...$d->toArray(),
                'sql_groupable' => $d->sqlGroupable,
            ], $dimensions),
        ], JSON_THROW_ON_ERROR));

        $catalog = new AiWhatIfCatalog(
            catalogHash: $catalogHash,
            columns: $simulatableColumns,
            dimensions: $dimensions,
        );

        $bucket = self::$requestWhatIfCatalogCache[$request] ?? [];
        $bucket[$cacheKey] = $catalog;
        self::$requestWhatIfCatalogCache[$request] = $bucket;

        return $catalog;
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

        /** @var array<string, Column<mixed>> $columnsByKey */
        $columnsByKey = [];

        foreach ($builder->columns() as $col) {
            $columnsByKey[$col->getKey()] = $col;
        }

        $summaries = [];

        foreach ($execution->summaries as $colKey => $entry) {
            $strKey = (string) $colKey;

            if ($isSensitiveCol($strKey)) {
                continue;
            }

            $sanitizedEntry = $this->sanitizeSummaryEntryForAi($strKey, $entry, $columnsByKey);

            if ($sanitizedEntry !== null) {
                $summaries[$strKey] = $sanitizedEntry;
            }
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
                            $sanitizedEntry = $this->sanitizeSummaryEntryForAi($strKey, $entry, $columnsByKey);

                            if ($sanitizedEntry !== null) {
                                $groupSummaries[$strKey] = $sanitizedEntry;
                            }
                        }
                    }
                }

                $groupSubtotals = [];

                if (is_array($groupEntry['subtotals'] ?? null)) {
                    foreach ($groupEntry['subtotals'] as $colKey => $val) {
                        $strKey = (string) $colKey;

                        if (! $isSensitiveCol($strKey)) {
                            $groupSubtotals[$strKey] = $this->scrubPiiRecursive($val);
                        }
                    }
                }

                $groups[] = [
                    'key' => $this->scrubPii((string) ($groupEntry['key'] ?? '')),
                    'label' => $this->scrubPii((string) ($groupEntry['label'] ?? '')),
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

            $charts[$strKey] = $this->scrubPiiRecursive($chartData);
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

            $component = $column->getComponent();

            if ($column->isSensitive() || $component instanceof MaskedTextCell) {
                continue;
            }

            if ($component instanceof AttachmentCell && ! PolicyResolver::authorizeAttachmentAction('view', $component, $table, $config, $request)) {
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

                $rawOrFormatted = $column->getComponent() instanceof AttachmentCell
                    ? $column->formatForExport($row, $request, $table, $config)
                    : $column->extractValue($row);

                $sample[$colKey] = $this->sanitizeSampleCellValue($rawOrFormatted);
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
        /** @var array<string, string> $rawToCleanHeader */
        $rawToCleanHeader = [];

        foreach (array_slice($rawHeaders, 0, 100) as $rawHeader) {
            if (! is_scalar($rawHeader)) {
                continue;
            }

            $rawStr = (string) $rawHeader;
            $clean = mb_substr(trim($this->scrubPii($this->stripControlBytes($rawStr))), 0, 128);

            if ($clean !== '') {
                $headers[] = $clean;
                $rawToCleanHeader[$rawStr] = $clean;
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

        foreach ($rawMapping as $colKey => $mappedHeader) {
            if (is_string($colKey) && is_string($mappedHeader) && isset($rawToCleanHeader[$mappedHeader])) {
                $heuristicMapping[$colKey] = $rawToCleanHeader[$mappedHeader];
            }
        }

        $sampleValuesByHeader = [];

        if ($aiConfig->allowsImportSampleValues()) {
            $rawRows = is_array($metadata['raw_rows'] ?? null) ? $metadata['raw_rows'] : [];
            $maxValues = $aiConfig->getMaxImportSampleValues();

            foreach ($rawToCleanHeader as $rawHeaderKey => $cleanHeader) {
                $distinct = $sampleValuesByHeader[$cleanHeader] ?? [];

                if (count($distinct) >= $maxValues) {
                    continue;
                }

                foreach ($rawRows as $row) {
                    if (! is_array($row) || ! array_key_exists($rawHeaderKey, $row)) {
                        continue;
                    }

                    $val = $row[$rawHeaderKey];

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
                    $sampleValuesByHeader[$cleanHeader] = $distinct;
                }
            }
        }

        $rawLocale = app()->getLocale();
        $multiLanguage = $aiConfig->allowsMultiLanguage();
        $responseLocale = $multiLanguage
            ? Bcp47Locale::resolveAllowedFallback($rawLocale, $aiConfig->getAllowedResponseLocales())
            : null;

        return new AiImportAssistRequest(
            tableName: $tableName,
            headers: $headers,
            targetColumns: $targetColumns,
            heuristicMapping: $heuristicMapping,
            sampleValuesByHeader: $sampleValuesByHeader,
            locale: $rawLocale,
            maxOutputTokens: $aiConfig->getMaxOutputTokens(),
            responseLocale: $responseLocale,
            multiLanguage: $multiLanguage,
        );
    }

    /**
     * Build actor-scoped saved-view context (never exposing owner IDs, sharing targets, or non-active view states).
     *
     * @param  AbstractTable<mixed>  $table
     * @param  list<array{id: string, name: string, group?: string|null}>  $clientViews
     */
    public function buildSavedViewContext(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
        ?PreferenceStore $store = null,
        ?PreferenceManager $preferenceManager = null,
        ?string $activeViewId = null,
        array $clientViews = [],
        ?int $maxViewsPerUser = null,
    ): AiSavedViewContext {
        $builder = TableBuilder::resolve($table, $config, $request);
        $schema = $this->buildSchema($table, $config, $aiConfig, $request);
        $columnMeta = $this->resolveAiPermittedColumnMeta($builder, $aiConfig, $request);

        $container = Container::getInstance();

        if ($preferenceManager === null && $container->bound(PreferenceManager::class)) {
            $preferenceManager = $container->make(PreferenceManager::class);
        }

        if ($store === null && $preferenceManager !== null) {
            $store = $preferenceManager->resolveForTable($config);
        }

        $isServerBacked = $store?->isServerBacked() ?? false;
        $isClientDriver = $config->getPreferenceDriver() === 'client';

        /** @var array<string, SavedViewData> $viewsById */
        $viewsById = [];
        /** @var list<array{id: string, name: string, group: ?string, is_preset: bool, is_shared: bool, is_locked: bool, can_edit: bool}> $existingViews */
        $existingViews = [];
        $rawGroups = [];

        foreach ($builder->presetViews() as $preset) {
            if (! $preset->isAuthorized($request)) {
                continue;
            }

            $view = $preset->toSavedViewData($table->schemaVersion());
            $viewsById[$view->id] = $view;

            if (count($existingViews) < 50) {
                $existingViews[] = [
                    'id' => $view->id,
                    'name' => mb_substr(trim($this->stripControlBytes($view->name)), 0, 120),
                    'group' => $this->sanitizeNullableGroup($view->group),
                    'is_preset' => true,
                    'is_shared' => true,
                    'is_locked' => false,
                    'can_edit' => false,
                ];
            }

            if ($view->group !== null && trim($view->group) !== '') {
                $rawGroups[] = $view->group;
            }
        }

        if ($isServerBacked && $store !== null) {
            foreach ($store->listViews($request, $table->name()) as $savedView) {
                $canEdit = $preferenceManager !== null
                    ? $preferenceManager->canEditView($savedView, $request, $config)
                    : $savedView->canEdit;

                if ($savedView->isLocked && ! $config->canManageLockedViews($request)) {
                    $canEdit = false;
                }

                $hydrated = $savedView->withCanEdit($canEdit);
                $viewsById[$hydrated->id] = $hydrated;

                if (count($existingViews) < 50) {
                    $existingViews[] = [
                        'id' => $hydrated->id,
                        'name' => mb_substr(trim($this->stripControlBytes($hydrated->name)), 0, 120),
                        'group' => $this->sanitizeNullableGroup($hydrated->group),
                        'is_preset' => false,
                        'is_shared' => $hydrated->isShared,
                        'is_locked' => $hydrated->isLocked,
                        'can_edit' => $canEdit,
                    ];
                }

                if ($hydrated->group !== null && trim($hydrated->group) !== '') {
                    $rawGroups[] = $hydrated->group;
                }
            }
        } elseif ($isClientDriver) {
            foreach (array_slice($clientViews, 0, 50) as $entry) {
                if (! is_array($entry)) {
                    continue;
                }

                $rawId = is_string($entry['id'] ?? null) ? trim($this->stripControlBytes($entry['id'])) : '';
                $rawName = is_string($entry['name'] ?? null) ? trim($this->stripControlBytes($entry['name'])) : '';

                if ($rawId === '' || $rawName === '' || str_starts_with($rawId, 'preset:') || isset($viewsById[$rawId])) {
                    continue;
                }

                $cleanId = mb_substr($rawId, 0, 128);
                $cleanName = mb_substr($rawName, 0, 120);
                $cleanGroup = $this->sanitizeNullableGroup(is_string($entry['group'] ?? null) ? $entry['group'] : null);

                $clientView = new SavedViewData(
                    id: $cleanId,
                    name: $cleanName,
                    group: $cleanGroup,
                    isPreset: false,
                    isShared: false,
                    isLocked: false,
                    canEdit: true,
                    state: [],
                );

                $viewsById[$cleanId] = $clientView;

                if (count($existingViews) < 50) {
                    $existingViews[] = [
                        'id' => $cleanId,
                        'name' => $cleanName,
                        'group' => $cleanGroup,
                        'is_preset' => false,
                        'is_shared' => false,
                        'is_locked' => false,
                        'can_edit' => true,
                    ];
                }

                if ($cleanGroup !== null) {
                    $rawGroups[] = $cleanGroup;
                }
            }
        }

        $existingGroups = [];
        foreach ($rawGroups as $groupName) {
            $cleanGroup = $this->sanitizeNullableGroup($groupName);

            if ($cleanGroup !== null && ! in_array($cleanGroup, $existingGroups, true)) {
                $existingGroups[] = $cleanGroup;
            }
        }

        $normalizedActiveId = is_string($activeViewId) && trim($activeViewId) !== '' ? trim($activeViewId) : null;
        $validatedActiveId = null;
        $activeViewState = null;

        if ($normalizedActiveId !== null && isset($viewsById[$normalizedActiveId])) {
            $activeView = $viewsById[$normalizedActiveId];
            $validatedActiveId = $activeView->id;

            if ($activeView->state !== [] || $activeView->isPreset || $isServerBacked) {
                $migrated = $activeView->migrateAndSanitize(
                    $table,
                    $config,
                    $columnMeta['visible_columns'],
                    $columnMeta['visible_filters'],
                    $request,
                    $builder,
                );
                $activeViewState = $this->sanitizeViewStateForAi(
                    $migrated->state,
                    $schema,
                    $columnMeta['allowed_set'],
                    $columnMeta['pinnable_set'],
                );
            }
        }

        $canShare = $config->allowsSharedViews() && $isServerBacked && $request->user() !== null;
        $canLock = $canShare && $config->canManageLockedViews($request);
        $ownedCount = ($isServerBacked && $store !== null && $preferenceManager !== null)
            ? $preferenceManager->countOwnedViews($store, $request, $table->name())
            : 0;
        $maxViews = $maxViewsPerUser ?? ContainerConfig::int('tabula.preferences.max_views_per_user_per_table', 25, 1);

        $formattingBridge = $this->formattingBridge ?? new ConditionalFormattingBridge;
        $formattingEnabled = $formattingBridge->isFeaturePresent()
            && $aiConfig->allowsConditionalFormatting()
            && $formattingBridge->allowsConditionalFormatting($config)
            && $formattingBridge->canManageConditionalFormatting($config, $request)
            && PolicyResolver::authorizeAi($aiConfig, 'conditional_formatting', $table, $config, $request);

        return new AiSavedViewContext(
            activeViewId: $validatedActiveId,
            activeViewState: $activeViewState,
            existingViews: $existingViews,
            existingGroups: $existingGroups,
            canShare: $canShare,
            canLock: $canLock,
            allowColumnVisibility: $config->allowsColumnVisibility(),
            allowColumnOrdering: $config->allowsColumnOrdering(),
            allowColumnPinning: $config->allowsColumnPinning(),
            allowColumnResizing: $config->allowsColumnResizing(),
            ownedViewsCount: $ownedCount,
            maxViewsPerUser: max(1, $maxViews),
            pinnableColumns: $columnMeta['pinnable_keys'],
            allowFormattingRules: $formattingEnabled,
            formattingMaxRules: $formattingEnabled ? $formattingBridge->getFormattingMaxRules($config) : 0,
            formattingMergeMode: $aiConfig->getFormattingMergeMode(),
        );
    }

    /**
     * Strip MaskedTextCell, sensitive, hidden, and AI-excluded columns from client ui_state before sending to an AI driver.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $rawUiState
     * @return array<string, mixed>
     */
    public function sanitizeUiStateForAi(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        array $rawUiState,
        Request $request,
    ): array {
        $rawColumns = $rawUiState['columns'] ?? null;

        if (! is_array($rawColumns)) {
            return [];
        }

        $builder = TableBuilder::resolve($table, $config, $request);
        $columnMeta = $this->resolveAiPermittedColumnMeta($builder, $aiConfig, $request);
        $cleanColumns = $this->sanitizeColumnsArrayForAi(
            $rawColumns,
            $columnMeta['allowed_set'],
            $columnMeta['pinnable_set'],
        );

        return $cleanColumns !== [] ? ['columns' => $cleanColumns] : [];
    }

    /**
     * @return array{
     *     allowed_keys: list<string>,
     *     allowed_set: array<string, true>,
     *     pinnable_keys: list<string>,
     *     pinnable_set: array<string, true>,
     *     visible_columns: list<Column<mixed>>,
     *     visible_filters: list<Filter<Model>>,
     * }
     */
    private function resolveAiPermittedColumnMeta(
        TableBuilder $builder,
        AiConfig $aiConfig,
        Request $request,
    ): array {
        $targets = TableQueryEngine::resolveSensitiveColumnTargets($builder);
        $sensitiveKeys = $targets['keys'];
        $sensitiveAttributes = $targets['attributes'];
        $excludedColumns = array_flip($aiConfig->getExcludedColumns());

        $allowedKeys = [];
        $allowedSet = [];
        $pinnableKeys = [];
        $pinnableSet = [];
        $visibleColumns = [];

        foreach ($builder->columns() as $column) {
            if (! $column->isVisible($request)) {
                continue;
            }

            $visibleColumns[] = $column;

            if ($column->isSensitive() || $column->getComponent() instanceof MaskedTextCell) {
                continue;
            }

            $colKey = $column->getKey();

            if (isset($sensitiveKeys[$colKey])
                || isset($excludedColumns[$colKey])
                || TableQueryEngine::matchesSensitiveTarget($colKey, $sensitiveAttributes)) {
                continue;
            }

            $allowedKeys[] = $colKey;
            $allowedSet[$colKey] = true;

            if ($column->isPinnable()) {
                $pinnableKeys[] = $colKey;
                $pinnableSet[$colKey] = true;
            }
        }

        $visibleFilters = array_values(array_filter(
            $builder->filters(),
            static fn (Filter $filter): bool => $filter->isVisible($request),
        ));

        return [
            'allowed_keys' => $allowedKeys,
            'allowed_set' => $allowedSet,
            'pinnable_keys' => $pinnableKeys,
            'pinnable_set' => $pinnableSet,
            'visible_columns' => $visibleColumns,
            'visible_filters' => $visibleFilters,
        ];
    }

    /**
     * Sanitize validated query state against the actor-exposed AI schema before AI driver egress.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    public function sanitizeStateForAi(
        array $state,
        AiTableSchema $schema,
        bool $redactSearch = false,
    ): array {
        $allowedFilters = [];
        $qbAllowedFields = [];

        foreach ($schema->filters as $filterSchema) {
            $fKey = is_string($filterSchema['key'] ?? null) ? $filterSchema['key'] : '';

            if ($fKey === '') {
                continue;
            }

            $allowedFilters[$fKey] = $filterSchema;

            if (($filterSchema['type'] ?? null) === 'query_builder' && is_array($filterSchema['fields'] ?? null)) {
                $fields = [];

                foreach ($filterSchema['fields'] as $field) {
                    if (is_array($field) && is_string($field['key'] ?? null)) {
                        $fields[$field['key']] = true;
                    }
                }

                $qbAllowedFields[$fKey] = $fields;
            }
        }

        $sortableSet = array_flip($schema->sortableColumns);
        $tabSet = array_flip(array_column($schema->tabs, 'key'));
        $presetSet = array_flip(array_column($schema->filterPresets, 'key'));
        $groupSet = array_flip(array_column($schema->groupByOptions, 'key'));
        $modeSet = array_flip(array_column($schema->viewModes, 'key'));
        $sanitized = [];

        if (isset($state['filters']) && is_array($state['filters'])) {
            $filters = [];

            foreach ($state['filters'] as $fKey => $fVal) {
                $strKey = (string) $fKey;

                if (! isset($allowedFilters[$strKey])) {
                    continue;
                }

                if (($allowedFilters[$strKey]['type'] ?? null) === 'query_builder' && is_array($fVal)) {
                    $sanitizedQb = $this->sanitizeQueryBuilderNodeForAi($fVal, $qbAllowedFields[$strKey] ?? []);

                    if ($sanitizedQb === null) {
                        continue;
                    }

                    $filters[$strKey] = $sanitizedQb;

                    continue;
                }

                $filters[$strKey] = $this->scrubPiiRecursive($fVal);
            }

            $sanitized['filters'] = $filters;
        }

        if ($redactSearch) {
            $sanitized['has_active_search'] = is_string($state['search'] ?? null) && trim($state['search']) !== '';
        } elseif ($schema->searchEnabled && array_key_exists('search', $state) && is_string($state['search'])) {
            $sanitized['search'] = $this->scrubPii($state['search']);
        }

        if (isset($state['sort']) && is_array($state['sort'])) {
            $sorts = [];

            foreach ($state['sort'] as $clause) {
                if (! is_array($clause) || ! is_string($clause['column'] ?? null)) {
                    continue;
                }

                if (isset($sortableSet[$clause['column']])) {
                    $sorts[] = [
                        'column' => $clause['column'],
                        'direction' => strtolower((string) ($clause['direction'] ?? 'asc')) === 'desc' ? 'desc' : 'asc',
                    ];
                }
            }

            $sanitized['sort'] = $sorts;
        }

        if (isset($state['page']) && is_int($state['page']) && $state['page'] >= 1) {
            $sanitized['page'] = $state['page'];
        }

        if (isset($state['per_page']) && is_int($state['per_page']) && ($schema->perPageOptions === [] || in_array($state['per_page'], $schema->perPageOptions, true))) {
            $sanitized['per_page'] = $state['per_page'];
        }

        if (array_key_exists('tab', $state) && ($state['tab'] === null || (is_string($state['tab']) && isset($tabSet[$state['tab']])))) {
            $sanitized['tab'] = $state['tab'];
        }

        if (isset($state['filter_presets']) && is_array($state['filter_presets'])) {
            $sanitized['filter_presets'] = array_values(array_filter(
                array_map('strval', $state['filter_presets']),
                static fn (string $k): bool => isset($presetSet[$k]),
            ));
        }

        if (array_key_exists('group_by', $state) && ($state['group_by'] === null || (is_string($state['group_by']) && isset($groupSet[$state['group_by']])))) {
            $sanitized['group_by'] = $state['group_by'];
        }

        if (isset($state['mode']) && is_string($state['mode']) && isset($modeSet[$state['mode']])) {
            $sanitized['mode'] = $state['mode'];
        }

        foreach (['date_start', 'date_end', 'date_period'] as $dateKey) {
            if (array_key_exists($dateKey, $state) && ($state[$dateKey] === null || is_string($state[$dateKey]))) {
                $sanitized[$dateKey] = is_string($state[$dateKey]) ? $this->stripControlBytes($state[$dateKey]) : null;
            }
        }

        if (isset($state['timezone']) && is_string($state['timezone'])) {
            $sanitized['timezone'] = $this->stripControlBytes($state['timezone']);
        }

        if (isset($state['view_options']) && is_array($state['view_options'])) {
            $cleanViewOptions = $this->sanitizeViewOptionsForAi(
                $state['view_options'],
                $schema,
                is_string($sanitized['mode'] ?? null) ? $sanitized['mode'] : null,
            );

            if ($cleanViewOptions !== []) {
                $sanitized['view_options'] = $cleanViewOptions;
            }
        }

        return $sanitized;
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, true>  $allowedColumnSet
     * @param  array<string, true>  $pinnableColumnSet
     * @return array<string, mixed>
     */
    private function sanitizeViewStateForAi(
        array $state,
        AiTableSchema $schema,
        array $allowedColumnSet,
        array $pinnableColumnSet,
    ): array {
        $sanitized = $this->sanitizeStateForAi($state, $schema, redactSearch: false);
        unset($sanitized['page'], $sanitized['date_start'], $sanitized['date_end'], $sanitized['date_period'], $sanitized['timezone']);

        if (isset($state['columns']) && is_array($state['columns'])) {
            $cols = $this->sanitizeColumnsArrayForAi($state['columns'], $allowedColumnSet, $pinnableColumnSet);

            if ($cols !== []) {
                $sanitized['columns'] = $cols;
            }
        }

        return $sanitized;
    }

    /**
     * Recursively strip QueryBuilderFilter rules/groups referencing disallowed fields.
     *
     * @param  array<string, mixed>  $node
     * @param  array<string, true>  $allowedFieldKeys
     * @return array<string, mixed>|null
     */
    private function sanitizeQueryBuilderNodeForAi(array $node, array $allowedFieldKeys): ?array
    {
        $rules = $node['rules'] ?? null;

        if (! is_array($rules)) {
            return null;
        }

        $cleanRules = [];

        foreach ($rules as $child) {
            if (! is_array($child)) {
                continue;
            }

            if (array_key_exists('rules', $child) || (array_key_exists('combinator', $child) && ! array_key_exists('field', $child))) {
                $cleanChild = $this->sanitizeQueryBuilderNodeForAi($child, $allowedFieldKeys);

                if ($cleanChild !== null) {
                    $cleanRules[] = $cleanChild;
                }

                continue;
            }

            $fieldKey = $child['field'] ?? null;

            if (is_string($fieldKey) && isset($allowedFieldKeys[$fieldKey])) {
                if (array_key_exists('value', $child)) {
                    $child['value'] = $this->scrubPiiRecursive($child['value']);
                }

                $cleanRules[] = $child;
            }
        }

        if ($cleanRules === []) {
            return null;
        }

        $cleanNode = $node;
        $cleanNode['rules'] = $cleanRules;

        return $cleanNode;
    }

    /**
     * @param  array<mixed>  $rawViewOptions
     * @return array<string, mixed>
     */
    private function sanitizeViewOptionsForAi(
        array $rawViewOptions,
        AiTableSchema $schema,
        ?string $effectiveMode,
    ): array {
        if (! $schema->viewNavigationEnabled || $schema->viewOptionSchemas === []) {
            return [];
        }

        $allowedOptSchemas = $effectiveMode !== null
            ? ($schema->viewOptionSchemas[$effectiveMode] ?? [])
            : array_merge(...array_values($schema->viewOptionSchemas));

        if (! is_array($allowedOptSchemas) || $allowedOptSchemas === []) {
            return [];
        }

        $clean = [];

        foreach ($rawViewOptions as $optKey => $optVal) {
            $strKey = (string) $optKey;

            if (! isset($allowedOptSchemas[$strKey])) {
                continue;
            }

            $optSchema = $allowedOptSchemas[$strKey];

            if (is_array($optSchema['enum'] ?? null) && ! in_array($optVal, $optSchema['enum'], true)) {
                continue;
            }

            $clean[$strKey] = is_string($optVal) ? $this->scrubPii($this->stripControlBytes($optVal)) : $optVal;
        }

        return $clean;
    }

    /**
     * @param  array<string, mixed>  $columns
     * @param  array<string, true>  $allowedColumnSet
     * @param  array<string, true>  $pinnableColumnSet
     * @return array<string, mixed>
     */
    private function sanitizeColumnsArrayForAi(
        array $columns,
        array $allowedColumnSet,
        array $pinnableColumnSet,
    ): array {
        $clean = [];

        foreach (['visible', 'order'] as $listKey) {
            if (isset($columns[$listKey]) && is_array($columns[$listKey])) {
                $filtered = [];

                foreach ($columns[$listKey] as $colKey) {
                    if (is_string($colKey) && isset($allowedColumnSet[$colKey]) && ! in_array($colKey, $filtered, true)) {
                        $filtered[] = $colKey;
                    }
                }

                $clean[$listKey] = $filtered;
            }
        }

        if (isset($columns['pinned']) && is_array($columns['pinned'])) {
            $left = [];

            if (isset($columns['pinned']['left']) && is_array($columns['pinned']['left'])) {
                foreach ($columns['pinned']['left'] as $colKey) {
                    if (is_string($colKey) && isset($pinnableColumnSet[$colKey]) && ! in_array($colKey, $left, true)) {
                        $left[] = $colKey;
                    }
                }
            }

            $right = [];

            if (isset($columns['pinned']['right']) && is_array($columns['pinned']['right'])) {
                foreach ($columns['pinned']['right'] as $colKey) {
                    if (is_string($colKey) && isset($pinnableColumnSet[$colKey]) && ! in_array($colKey, $left, true) && ! in_array($colKey, $right, true)) {
                        $right[] = $colKey;
                    }
                }
            }

            $clean['pinned'] = [
                'left' => $left,
                'right' => $right,
            ];
        }

        if (isset($columns['widths']) && is_array($columns['widths'])) {
            $widths = [];

            foreach ($columns['widths'] as $colKey => $width) {
                $strKey = (string) $colKey;

                if (! isset($allowedColumnSet[$strKey])) {
                    continue;
                }

                if ((is_int($width) || (is_float($width) && is_finite($width))) && $width > 0) {
                    $clamped = max(40.0, min(1200.0, (float) $width));
                    $widths[$strKey] = floor($clamped) === $clamped ? (int) $clamped : $clamped;
                }
            }

            if ($widths !== []) {
                $clean['widths'] = $widths;
            }
        }

        return $clean;
    }

    private function sanitizeNullableGroup(?string $group): ?string
    {
        if ($group === null) {
            return null;
        }

        $clean = mb_substr(trim($this->stripControlBytes($group)), 0, 80);

        return $clean !== '' ? $clean : null;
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
            || TableQueryEngine::matchesSensitiveTarget($filter->getJsonPath(), $sensitiveAttributes)
            || isset($excludedColumns[$filter->getKey()])
            || isset($excludedColumns[$filter->getColumn()])
            || ($filter->getJsonPath() !== null && isset($excludedColumns[(string) $filter->getJsonPath()]))) {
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

            if ($aiConfig->allowsMultiLanguage()) {
                $options = $this->attachEnumSynonyms($options, $filter->getKey(), $aiConfig);
            }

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

            $multiplier = $filter->getMultiplier();

            if ($multiplier !== 1 && $multiplier !== 1.0) {
                $entry['multiplier'] = $multiplier;
            }
        } elseif ($filter instanceof DateRangeFilter) {
            $entry['presets'] = is_array($schema['presets'] ?? null) ? $schema['presets'] : [];
        } elseif ($filter instanceof HasRelationFilter) {
            $entry['allow_count'] = (bool) ($schema['allow_count'] ?? true);
        } elseif (isset($schema['options']) && is_array($schema['options'])) {
            $options = array_slice(array_values($schema['options']), 0, $aiConfig->getMaxEnumOptions());
            $entry['options'] = $aiConfig->allowsMultiLanguage()
                ? $this->attachEnumSynonyms($options, $filter->getKey(), $aiConfig)
                : $options;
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

        if ($column instanceof BooleanColumn || $component instanceof BooleanCell || $component instanceof ToggleCell || $component instanceof CheckboxCell) {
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
            return mb_substr($this->scrubPii($this->stripControlBytes($value)), 0, 120);
        }

        if (is_array($value)) {
            $encoded = json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);

            return is_string($encoded) ? mb_substr($this->scrubPii($this->stripControlBytes($encoded)), 0, 120) : null;
        }

        $str = ScalarNormalizer::toNullableString($value);

        return $str !== null ? mb_substr($this->scrubPii($this->stripControlBytes($str)), 0, 120) : null;
    }

    /**
     * Omit Min/Max summary values on non-numeric/non-date columns and scrub PII from string summary values.
     *
     * @param  array<string, Column<mixed>>  $columnsByKey
     */
    private function sanitizeSummaryEntryForAi(string $colKey, mixed $entry, array $columnsByKey): mixed
    {
        $column = $columnsByKey[$colKey] ?? null;
        $allowsMinMax = $column instanceof Column && (
            in_array($this->resolveColumnType($column), ['number', 'money', 'date'], true)
            || $column->getComponent() instanceof NumberCell
        );

        if (is_array($entry)) {
            if ($entry === []) {
                return [];
            }

            if (array_is_list($entry)) {
                $filtered = [];

                foreach ($entry as $item) {
                    if (is_array($item)) {
                        $aggKey = is_string($item['key'] ?? null) ? strtolower(trim($item['key'])) : '';

                        if (! $allowsMinMax && in_array($aggKey, ['min', 'max'], true)) {
                            continue;
                        }
                    }

                    $filtered[] = $this->scrubPiiRecursive($item);
                }

                return $filtered !== [] ? $filtered : null;
            }

            $aggKey = is_string($entry['key'] ?? null) ? strtolower(trim($entry['key'])) : '';

            if (! $allowsMinMax && in_array($aggKey, ['min', 'max'], true)) {
                return null;
            }

            return $this->scrubPiiRecursive($entry);
        }

        return $this->scrubPiiRecursive($entry);
    }

    private function scrubPiiRecursive(mixed $value): mixed
    {
        if (is_string($value)) {
            return $this->scrubPii($value);
        }

        if (is_array($value)) {
            $cleaned = [];

            foreach ($value as $k => $v) {
                $cleanKey = is_string($k) ? $this->scrubPii($k) : $k;
                $cleaned[$cleanKey] = $this->scrubPiiRecursive($v);
            }

            return $cleaned;
        }

        return $value;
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

    private function sanitizeMetadataValue(mixed $value): mixed
    {
        if (is_string($value)) {
            return $this->stripControlBytes($value);
        }

        if (is_array($value)) {
            $cleaned = [];

            foreach ($value as $k => $v) {
                $cleanKey = is_string($k) ? $this->stripControlBytes($k) : $k;
                $cleaned[$cleanKey] = $this->sanitizeMetadataValue($v);
            }

            return $cleaned;
        }

        return $value;
    }

    /**
     * @param  list<mixed>  $options
     * @return list<mixed>
     */
    private function attachEnumSynonyms(array $options, string $filterKey, AiConfig $aiConfig): array
    {
        $filterSynonyms = $aiConfig->getEnumSynonyms()[$filterKey] ?? null;

        if (! is_array($filterSynonyms) || $filterSynonyms === []) {
            return $options;
        }

        foreach ($options as $index => $opt) {
            if (! is_array($opt) || ! array_key_exists('value', $opt) || ! is_scalar($opt['value'])) {
                continue;
            }

            $valueKey = (string) $opt['value'];

            if (isset($filterSynonyms[$valueKey]) && $filterSynonyms[$valueKey] !== []) {
                $opt['synonyms'] = $filterSynonyms[$valueKey];
                $options[$index] = $opt;
            }
        }

        return $options;
    }

    private function stripControlBytes(string $value): string
    {
        return Bcp47Locale::stripUnsafeBidiAndControl($value);
    }

    public function scrubPii(string $value): string
    {
        $value = (string) preg_replace(self::PII_TOKEN_REGEX, '[REDACTED_TOKEN]', $value);
        $value = (string) preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[REDACTED_EMAIL]', $value);
        $value = (string) preg_replace(self::PII_SSN_REGEX, '[REDACTED_SSN]', $value);
        $value = (string) preg_replace(self::PII_CARD_REGEX, '[REDACTED_CARD]', $value);
        $value = (string) preg_replace('/(?<![\d.])(?:(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)\.){3}(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)(?![\d.])/', '[REDACTED_IP]', $value);
        $value = (string) preg_replace('/(?<![:\w])(?:[0-9a-f]{1,4}:){5,7}[0-9a-f]{1,4}(?![:\w])/i', '[REDACTED_IP]', $value);
        $value = (string) preg_replace_callback(
            '/(?<!\w)\+\d{1,3}(?:[\s.\-]?\(?\d{1,4}\)?){2,5}(?!\w)/',
            static function (array $matches): string {
                $digitCount = strlen((string) preg_replace('/\D/', '', $matches[0]));

                return ($digitCount >= 7 && $digitCount <= 15) ? '[REDACTED_PHONE]' : $matches[0];
            },
            $value,
        );
        $value = (string) preg_replace('/(?<!\d)(?:\(\d{3}\)\s*\d{3}[\s.\-]\d{4}|\d{3}[\s.]\d{3}[\s.]\d{4}|\d{3}-\d{3}-\d{4})(?!\d)/', '[REDACTED_PHONE]', $value);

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
     * @param  list<string>  $clientLinkedTables
     * @return list<string>
     */
    private function sanitizeClientLinkedTables(array $clientLinkedTables): array
    {
        $sanitized = [];

        foreach ($clientLinkedTables as $slug) {
            if (! is_string($slug)) {
                continue;
            }

            $clean = trim($slug);

            if ($clean === '' || preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $clean) !== 1) {
                continue;
            }

            if (! in_array($clean, $sanitized, true)) {
                $sanitized[] = $clean;
            }

            if (count($sanitized) >= 10) {
                break;
            }
        }

        return $sanitized;
    }

    /**
     * @param  array<string, string>  $serverLinkedTables
     * @param  list<string>  $clientLinkedTables
     * @return list<array{key: string, label: string}>
     */
    private function mergeLinkedTables(array $serverLinkedTables, array $clientLinkedTables, string $linkBusMode): array
    {
        if ($linkBusMode === 'disabled') {
            return [];
        }

        $merged = [];
        $seen = [];

        foreach ($serverLinkedTables as $key => $label) {
            $merged[] = ['key' => $key, 'label' => $label];
            $seen[$key] = true;

            if (count($merged) >= 12) {
                return $merged;
            }
        }

        foreach ($clientLinkedTables as $slug) {
            if (isset($seen[$slug])) {
                continue;
            }

            $seen[$slug] = true;
            $merged[] = ['key' => $slug, 'label' => Str::headline($slug)];

            if (count($merged) >= 12) {
                break;
            }
        }

        return $merged;
    }

    /**
     * @param  array<string, string>  $map
     * @return list<array{key: string, label: string}>
     */
    private function toOptionList(array $map): array
    {
        $options = [];

        foreach ($map as $key => $label) {
            $options[] = ['key' => $key, 'label' => $label];
        }

        return $options;
    }

    /**
     * Extract actor-authorized, sensitivity-stripped, queryable chart dimensions and metrics.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  list<Column<mixed>>  $candidateColumns
     * @param  list<RowGroup>  $authorizedRowGroups
     * @param  array<string, string>  $filterKeysByColumn
     * @param  array<string, true>  $sensitiveKeys
     * @param  array<string, true>  $sensitiveAttributes
     * @param  array<string, int|string>  $excludedColumns
     * @param  array<string, int|string>  $excludedChartColumns
     * @return array{
     *     0: list<array{
     *         key: string,
     *         label: string,
     *         kind: 'date'|'enum'|'boolean'|'category',
     *         supports_date_bucket: bool,
     *         supports_series: bool,
     *         matching_row_group_key: string|null,
     *     }>,
     *     1: list<array{
     *         key: string,
     *         label: string,
     *         type: 'number'|'money',
     *         unit: string|null,
     *         currency: string|null,
     *         currency_column: string|null,
     *         multi_currency: bool,
     *         currency_filter_key: string|null,
     *     }>,
     * }
     */
    private function extractChartMetadata(
        AbstractTable $table,
        array $candidateColumns,
        array $authorizedRowGroups,
        array $filterKeysByColumn,
        array $sensitiveKeys,
        array $sensitiveAttributes,
        array $excludedColumns,
        array $excludedChartColumns,
    ): array {
        $dataSource = $table->dataSource();
        $caps = $dataSource?->capabilities() ?? DataSourceCapabilities::all();
        $isSqlSource = $dataSource === null
            || $dataSource instanceof EloquentDataSource
            || $dataSource instanceof QueryBuilderDataSource;
        $isEloquentSource = $dataSource === null || $dataSource instanceof EloquentDataSource;

        $rowGroupByColumn = [];

        foreach ($authorizedRowGroups as $group) {
            $gKey = $group->getKey();
            $gCol = $group->getColumn();

            if (isset($excludedChartColumns[$gKey]) || isset($excludedChartColumns[$gCol])) {
                continue;
            }

            $rowGroupByColumn[$gCol] ??= $gKey;
            $rowGroupByColumn[$gKey] ??= $gKey;

            if ($group->getJsonPath() !== null) {
                $rowGroupByColumn[(string) $group->getJsonPath()] ??= $gKey;
            }
        }

        $dimensions = [];
        $metrics = [];
        $representedTargets = [];

        foreach ($candidateColumns as $column) {
            $colKey = $column->getKey();
            $attr = $column->getAttribute();
            $jsonPath = $column->getJsonPath();

            if (isset($excludedChartColumns[$colKey])
                || isset($excludedChartColumns[$attr])
                || isset($excludedColumns[$attr])
                || TableQueryEngine::matchesSensitiveTarget($colKey, $sensitiveAttributes)
                || TableQueryEngine::matchesSensitiveTarget($attr, $sensitiveAttributes)
                || TableQueryEngine::matchesSensitiveTarget($jsonPath, $sensitiveAttributes)) {
                continue;
            }

            $component = $column->getComponent();

            if ($component instanceof ActionButtonCell
                || $component instanceof AvatarCell
                || $component instanceof TagListCell
                || $component instanceof TruncatedTextCell
                || $component instanceof CustomCell) {
                continue;
            }

            if (! $this->isQueryableForChart($column, $isSqlSource, $isEloquentSource, $caps->jsonPaths)) {
                continue;
            }

            if ($column instanceof MoneyColumn || $component instanceof MoneyCell) {
                /** @var MoneyCell<mixed> $moneyCell */
                $moneyCell = $component;
                $currencyCol = $moneyCell->getCurrencyColumn();

                if ($currencyCol !== null && (
                    isset($sensitiveKeys[$currencyCol])
                    || TableQueryEngine::matchesSensitiveTarget($currencyCol, $sensitiveAttributes)
                    || isset($excludedColumns[$currencyCol])
                )) {
                    continue;
                }

                $metrics[] = [
                    'key' => $colKey,
                    'label' => $column->getLabel(),
                    'type' => 'money',
                    'unit' => $column->getUnit(),
                    'currency' => $currencyCol === null ? strtoupper($moneyCell->getCurrency()) : null,
                    'currency_column' => $currencyCol,
                    'multi_currency' => $currencyCol !== null,
                    'currency_filter_key' => $currencyCol !== null ? ($filterKeysByColumn[$currencyCol] ?? null) : null,
                ];

                continue;
            }

            if ($column instanceof NumberColumn
                || $component instanceof NumberCell
                || $component instanceof ProgressCell
                || ($column instanceof ComputedColumn && $column->getSelectRaw() !== null)) {
                $metrics[] = [
                    'key' => $colKey,
                    'label' => $column->getLabel(),
                    'type' => 'number',
                    'unit' => $column->getUnit(),
                    'currency' => null,
                    'currency_column' => null,
                    'multi_currency' => false,
                    'currency_filter_key' => null,
                ];

                continue;
            }

            $kind = match (true) {
                $column instanceof DateColumn || $component instanceof DateCell => 'date',
                $column instanceof EnumColumn || $component instanceof EnumCell => 'enum',
                $column instanceof BooleanColumn || $component instanceof BooleanCell || $component instanceof ToggleCell || $component instanceof CheckboxCell => 'boolean',
                default => 'category',
            };

            $matchingGroupKey = $rowGroupByColumn[$attr]
                ?? $rowGroupByColumn[$colKey]
                ?? ($jsonPath !== null ? ($rowGroupByColumn[$jsonPath] ?? null) : null);

            $dimensions[] = [
                'key' => $colKey,
                'label' => $column->getLabel(),
                'kind' => $kind,
                'supports_date_bucket' => $kind === 'date',
                'supports_series' => $kind !== 'date',
                'matching_row_group_key' => $matchingGroupKey,
            ];

            $representedTargets[$colKey] = true;
            $representedTargets[$attr] = true;

            if ($jsonPath !== null) {
                $representedTargets[$jsonPath] = true;
            }
        }

        foreach ($authorizedRowGroups as $group) {
            $gKey = $group->getKey();
            $gCol = $group->getColumn();
            $gJsonPath = $group->getJsonPath();

            if (isset($excludedChartColumns[$gKey])
                || isset($excludedChartColumns[$gCol])
                || ($gJsonPath !== null && isset($excludedChartColumns[$gJsonPath]))) {
                continue;
            }

            if (isset($representedTargets[$gKey]) || isset($representedTargets[$gCol])) {
                continue;
            }

            if ($gJsonPath !== null && isset($representedTargets[$gJsonPath])) {
                continue;
            }

            if ($gJsonPath !== null) {
                if (! $caps->jsonPaths) {
                    continue;
                }
            } elseif ($isSqlSource) {
                if (str_contains($gCol, '.') || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $gCol) !== 1) {
                    continue;
                }
            } elseif (preg_match('/^[A-Za-z_][A-Za-z0-9_.]*$/', $gCol) !== 1) {
                continue;
            }

            $groupKind = $group->getDateBucket() !== null
                ? 'date'
                : ($group->getEnumClass() !== null ? 'enum' : 'category');

            $dimensions[] = [
                'key' => $gKey,
                'label' => $group->getLabel(),
                'kind' => $groupKind,
                'supports_date_bucket' => $groupKind === 'date',
                'supports_series' => $groupKind !== 'date',
                'matching_row_group_key' => $gKey,
            ];

            $representedTargets[$gKey] = true;
            $representedTargets[$gCol] = true;

            if ($gJsonPath !== null) {
                $representedTargets[$gJsonPath] = true;
            }
        }

        return [$dimensions, $metrics];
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

    /**
     * @param  array<string, MoneyCell<mixed>>  $moneyCellsByKey
     * @param  array<string, MoneyCell<mixed>>  $moneyCellsByAttribute
     * @param  array<string, true>  $nonExcludedFieldNames
     * @param  callable(string): bool  $isExcludedField
     * @return array<string, mixed>
     */
    private function serializeQuickCreateFieldSchema(
        ActionField $field,
        Request $request,
        int $maxEnum,
        array $moneyCellsByKey,
        array $moneyCellsByAttribute,
        array $nonExcludedFieldNames,
        callable $isExcludedField,
    ): array {
        $name = $field->getName();
        $isMoney = $field instanceof QuickCreateField && $field->isMoney();
        $kind = $isMoney
            ? 'money'
            : match ($field->getType()) {
                'textarea' => 'textarea',
                'number' => 'number',
                'select' => 'select',
                'date' => 'date',
                'checkbox' => 'boolean',
                default => 'text',
            };

        $rawDefault = $field->hasDefault() ? ScalarNormalizer::enumValue($field->getDefault()) : null;
        $safeDefault = is_scalar($rawDefault) ? $rawDefault : null;
        $ruleHints = $this->extractSafeQuickCreateRuleHints($field);

        $entry = [
            'name' => $name,
            'label' => $field->getLabel(),
            'kind' => $kind,
            'required' => $field->isRequired(),
            'nullable' => $field->isNullable(),
            'has_default' => $field->hasDefault(),
            'default' => $safeDefault,
            'min' => $field->getMin(),
            'max' => $field->getMax(),
            'placeholder' => $this->sanitizeNullableQuickCreateString($field->getPlaceholder(), 120),
            'ai_hint' => $field->getAiHint(),
            'rule_hints' => $ruleHints,
            'visible_when' => $field->getVisibleWhen(),
            'required_when' => $field->getRequiredWhen(),
        ];

        if ($kind === 'select') {
            $entry['options'] = array_slice($field->resolveOptions($request), 0, $maxEnum);
            $optionsMapField = $field->getOptionsMapField();
            $resolvedMap = $field->resolveOptionsMap();

            if ($optionsMapField !== null && $resolvedMap !== []) {
                $cappedMap = [];

                foreach ($resolvedMap as $parentValue => $options) {
                    $cappedMap[(string) $parentValue] = array_slice($options, 0, $maxEnum);
                }

                $entry['options_map'] = [
                    'field' => $optionsMapField,
                    'options' => $cappedMap,
                ];
            }
        }

        if ($kind === 'money') {
            $moneyCell = $moneyCellsByKey[$name] ?? $moneyCellsByAttribute[$name] ?? null;
            $explicitCurrency = $field instanceof QuickCreateField ? $field->getCurrency() : null;
            $cellCurrency = $moneyCell instanceof MoneyCell ? strtoupper(trim($moneyCell->getCurrency())) : null;
            $currency = $explicitCurrency ?? ($cellCurrency !== null && $cellCurrency !== '' ? $cellCurrency : 'USD');

            $explicitCurrencyField = $field instanceof QuickCreateField ? $field->getCurrencyField() : null;
            $resolvedCurrencyField = null;

            if ($explicitCurrencyField !== null && ! $isExcludedField($explicitCurrencyField)) {
                $resolvedCurrencyField = $explicitCurrencyField;
            } elseif ($moneyCell instanceof MoneyCell) {
                $cellCurrencyCol = $moneyCell->getCurrencyColumn();

                if ($cellCurrencyCol !== null && $cellCurrencyCol !== '' && isset($nonExcludedFieldNames[$cellCurrencyCol])) {
                    $resolvedCurrencyField = $cellCurrencyCol;
                }
            }

            $explicitInMinor = $field instanceof QuickCreateField ? $field->getInMinorUnits() : null;

            if ($explicitInMinor !== null) {
                $resolvedInMinor = $explicitInMinor;
            } elseif ($moneyCell instanceof MoneyCell) {
                $resolvedInMinor = $moneyCell->isInCents();
            } else {
                $resolvedInMinor = in_array('integer', $ruleHints, true)
                    || preg_match('/(?:_cents|_minor|_subunits)$/i', $name) === 1;
            }

            $entry['money'] = [
                'currency' => $currency,
                'currency_field' => $resolvedCurrencyField,
                'in_minor_units' => $resolvedInMinor,
            ];
        }

        return $entry;
    }

    /**
     * Extract only allowlisted non-secret rule hints; never expose unique:, exists:, regex:, or Closure source.
     *
     * @return list<string>
     */
    private function extractSafeQuickCreateRuleHints(ActionField $field): array
    {
        $hints = [];

        foreach ($field->getRules() as $rule) {
            if (! is_string($rule)) {
                continue;
            }

            foreach (explode('|', $rule) as $segment) {
                $trimmed = trim($segment);

                if ($trimmed === '') {
                    continue;
                }

                $lower = strtolower($trimmed);

                if (in_array($lower, ['email', 'url', 'uuid', 'integer', 'numeric', 'alpha', 'alpha_num', 'alpha_dash'], true)) {
                    $hints[] = $lower;

                    continue;
                }

                if (preg_match('/^(max|min|size|digits):(-?\d+(?:\.\d+)?)$/', $lower, $matches) === 1) {
                    if ($matches[1] === 'digits' && str_contains($matches[2], '.')) {
                        continue;
                    }

                    $hints[] = $lower;
                }
            }
        }

        return array_values(array_unique($hints));
    }

    private function sanitizeNullableQuickCreateString(?string $value, int $maxLength): ?string
    {
        if ($value === null) {
            return null;
        }

        $clean = trim($this->stripControlBytes($value));

        return $clean !== '' ? mb_substr($clean, 0, $maxLength) : null;
    }

    /**
     * @param  Column<mixed>  $column
     */
    private function isQueryableForChart(
        Column $column,
        bool $isSqlSource,
        bool $isEloquentSource,
        bool $supportsJsonPaths,
    ): bool {
        if ($column->isRelationAggregate()) {
            return false;
        }

        if ($column instanceof ComputedColumn) {
            return $isEloquentSource && $column->getSelectRaw() !== null;
        }

        if ($column->hasJsonPath()) {
            return $supportsJsonPaths;
        }

        if ($column->getValueResolver() !== null) {
            return false;
        }

        $attr = $column->getAttribute();

        if ($isSqlSource) {
            return ! str_contains($attr, '.') && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $attr) === 1;
        }

        return preg_match('/^[A-Za-z_][A-Za-z0-9_.]*$/', $attr) === 1;
    }
}
