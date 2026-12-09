<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Actions\ActionField;
use Tabula\Actions\QuickCreateConfig;
use Tabula\Actions\QuickCreateField;
use Tabula\Ai\DTO\AiAggregateSnapshot;
use Tabula\Ai\DTO\AiImportAssistRequest;
use Tabula\Ai\DTO\AiQuickCreateSchema;
use Tabula\Ai\DTO\AiTableSchema;
use Tabula\Charts\ChartSeries;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\Column;
use Tabula\Columns\CountColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\EnumColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\SumColumn;
use Tabula\Components\Cells\CheckboxCell;
use Tabula\Components\Cells\DateCell;
use Tabula\Components\Cells\EnumCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\Cells\MoneyCell;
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

    /** @var WeakMap<Request, array<string, AiQuickCreateSchema>>|null */
    private static ?WeakMap $requestQuickCreateSchemaCache = null;

    public static function flushRequestCache(?Request $request = null): void
    {
        if ($request === null) {
            self::$requestSchemaCache = null;
            self::$requestQuickCreateSchemaCache = null;

            return;
        }

        if (self::$requestSchemaCache !== null) {
            unset(self::$requestSchemaCache[$request]);
        }

        if (self::$requestQuickCreateSchemaCache !== null) {
            unset(self::$requestQuickCreateSchemaCache[$request]);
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

        $schemaHash = hash('sha256', json_encode([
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
        ], JSON_THROW_ON_ERROR));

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
}
