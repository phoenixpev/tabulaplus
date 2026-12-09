<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Ai\DTO\AiAggregateSnapshot;
use Tabula\Ai\DTO\AiImportAssistRequest;
use Tabula\Ai\DTO\AiSimulatableColumn;
use Tabula\Ai\DTO\AiSimulationDimension;
use Tabula\Ai\DTO\AiTableSchema;
use Tabula\Ai\DTO\AiWhatIfCatalog;
use Tabula\Charts\ChartSeries;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\Column;
use Tabula\Columns\ComputedColumn;
use Tabula\Columns\CountColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\EnumColumn;
use Tabula\Columns\ExistsColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\SumColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\BooleanCell;
use Tabula\Components\Cells\CheckboxCell;
use Tabula\Components\Cells\DateCell;
use Tabula\Components\Cells\EditableMoneyCell;
use Tabula\Components\Cells\EditableNumberCell;
use Tabula\Components\Cells\EnumCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\Cells\MoneyCell;
use Tabula\Components\Cells\NumberCell;
use Tabula\Components\Cells\ProgressCell;
use Tabula\Components\Cells\TagListCell;
use Tabula\Components\Cells\ToggleCell;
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
use Tabula\Support\Bcp47Locale;
use Tabula\Support\Iso4217;
use Tabula\Support\JsonPathSql;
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

    /** @var WeakMap<Request, array<string, AiWhatIfCatalog>>|null */
    private static ?WeakMap $requestWhatIfCatalogCache = null;

    public static function flushRequestCache(?Request $request = null): void
    {
        if ($request === null) {
            self::$requestSchemaCache = null;
            self::$requestWhatIfCatalogCache = null;

            return;
        }

        if (self::$requestSchemaCache !== null) {
            unset(self::$requestSchemaCache[$request]);
        }

        if (self::$requestWhatIfCatalogCache !== null) {
            unset(self::$requestWhatIfCatalogCache[$request]);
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
    ): AiTableSchema {
        self::$requestSchemaCache ??= new WeakMap;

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

        $bucket = self::$requestSchemaCache[$request] ?? [];

        if (isset($bucket[$cacheKey])) {
            return $bucket[$cacheKey];
        }

        $builder = TableBuilder::resolve($table, $config, $request);
        $targets = TableQueryEngine::resolveSensitiveColumnTargets($builder);
        $sensitiveKeys = $targets['keys'];
        $sensitiveAttributes = $targets['attributes'];
        $excludedColumns = array_flip($aiConfig->getExcludedColumns());
        $excludedFilters = array_flip($aiConfig->getExcludedFilters());

        $columns = [];
        $sortableColumns = [];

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

            $columns[] = $entry;

            if ($column->isSortable()) {
                $sortableColumns[] = $colKey;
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
        $multiLanguageEnabled = $aiConfig->allowsMultiLanguage();

        $hashInput = [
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

        $responseLocaleMode = 'table_locale';
        $allowedResponseLocales = [];
        $tableDirection = 'ltr';

        if ($multiLanguageEnabled) {
            $normalizedLocale = Bcp47Locale::normalize($locale) ?? 'en';
            $tableDirection = Bcp47Locale::direction($normalizedLocale);
            $responseLocaleMode = $aiConfig->getResponseLocaleMode();
            $allowedResponseLocales = $aiConfig->getAllowedResponseLocales();

            $hashInput['multi_language_enabled'] = true;
            $hashInput['response_locale_mode'] = $responseLocaleMode;
            $hashInput['allowed_response_locales'] = $allowedResponseLocales;
            $hashInput['table_dir'] = $tableDirection;
        }

        $schemaHash = hash('sha256', json_encode($hashInput, JSON_THROW_ON_ERROR));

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
            multiLanguageEnabled: $multiLanguageEnabled,
            responseLocaleMode: $responseLocaleMode,
            allowedResponseLocales: $allowedResponseLocales,
            tableDirection: $tableDirection,
        );

        $bucket = self::$requestSchemaCache[$request] ?? [];
        $bucket[$cacheKey] = $schema;
        self::$requestSchemaCache[$request] = $bucket;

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

            if ($component instanceof MaskedTextCell) {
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

                if ($component instanceof MaskedTextCell) {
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

    private function scrubPii(string $value): string
    {
        $value = (string) preg_replace('/\b(?:Bearer\s+[A-Za-z0-9._~+\/-]+=*|sk-[A-Za-z0-9_-]{8,}|AIza[0-9A-Za-z_-]{16,}|gh[pousr]_[A-Za-z0-9]{12,}|xox[baprs]-[A-Za-z0-9-]{8,})\b/i', '[REDACTED_TOKEN]', $value);
        $value = (string) preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[REDACTED_EMAIL]', $value);
        $value = (string) preg_replace('/\b\d{3}-\d{2}-\d{4}\b/', '[REDACTED_SSN]', $value);
        $value = (string) preg_replace('/(?<!\d)(?:\d[ \-]*?){13,19}(?!\d)/', '[REDACTED_CARD]', $value);

        return $value;
    }
}
