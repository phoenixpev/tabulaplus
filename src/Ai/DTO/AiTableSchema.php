<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

use stdClass;
use Tabula\Query\DateWindowResolver;

/**
 * Immutable actor-authorized, sensitivity-stripped AI table schema descriptor and Draft 2020-12 JSON Schema generator.
 */
final readonly class AiTableSchema
{
    /**
     * @param  list<array<string, mixed>>  $columns
     * @param  list<string>  $sortableColumns
     * @param  list<array<string, mixed>>  $filters
     * @param  list<array{key: string, label: string}>  $tabs
     * @param  list<array{key: string, label: string}>  $filterPresets
     * @param  list<array{key: string, label: string}>  $groupByOptions
     * @param  list<array{key: string, label: string}>  $viewModes
     * @param  list<int>  $perPageOptions
     * @param  list<array{key: string, label: string}>  $detailTabs
     * @param  list<array{key: string, label: string}>  $subTables
     * @param  list<array{key: string, label: string}>  $linkedTables
     * @param  list<array{
     *     key: string,
     *     label: string,
     *     kind: 'date'|'enum'|'boolean'|'category',
     *     supports_date_bucket: bool,
     *     supports_series: bool,
     *     matching_row_group_key: string|null,
     * }>  $chartDimensions
     * @param  list<array{
     *     key: string,
     *     label: string,
     *     type: 'number'|'money',
     *     unit: string|null,
     *     currency: string|null,
     *     currency_column: string|null,
     *     multi_currency: bool,
     *     currency_filter_key: string|null,
     * }>  $chartMetrics
     * @param  list<string>  $allowedChartTypes
     */
    public function __construct(
        public string $tableName,
        public string $schemaHash,
        public string $locale,
        public string $timezone,
        public string $currentDate,
        public bool $searchEnabled,
        public bool $structuredSearch,
        public int $searchMaxLength,
        public array $columns,
        public array $sortableColumns,
        public int $maxSortColumns,
        public array $filters,
        public array $tabs,
        public array $filterPresets,
        public array $groupByOptions,
        public array $viewModes,
        public array $perPageOptions,
        public ?string $systemContext = null,
        public bool $queryEnabled = true,
        public bool $rowDrillDownEnabled = false,
        public bool $canOpenDetail = false,
        public bool $canFocusLinkBus = false,
        public ?string $detailPresentation = null,
        public array $detailTabs = [],
        public array $subTables = [],
        public array $linkedTables = [],
        public bool $chartComposerEnabled = false,
        public array $chartDimensions = [],
        public array $chartMetrics = [],
        public array $allowedChartTypes = [],
        public int $maxChartBuckets = 25,
        public bool $allowSeriesBreakdown = true,
    ) {}

    public function withQueryEnabled(bool $enabled = true): self
    {
        return new self(
            tableName: $this->tableName,
            schemaHash: $this->schemaHash,
            locale: $this->locale,
            timezone: $this->timezone,
            currentDate: $this->currentDate,
            searchEnabled: $this->searchEnabled,
            structuredSearch: $this->structuredSearch,
            searchMaxLength: $this->searchMaxLength,
            columns: $this->columns,
            sortableColumns: $this->sortableColumns,
            maxSortColumns: $this->maxSortColumns,
            filters: $this->filters,
            tabs: $this->tabs,
            filterPresets: $this->filterPresets,
            groupByOptions: $this->groupByOptions,
            viewModes: $this->viewModes,
            perPageOptions: $this->perPageOptions,
            systemContext: $this->systemContext,
            queryEnabled: $enabled,
            rowDrillDownEnabled: $this->rowDrillDownEnabled,
            canOpenDetail: $this->canOpenDetail,
            canFocusLinkBus: $this->canFocusLinkBus,
            detailPresentation: $this->detailPresentation,
            detailTabs: $this->detailTabs,
            subTables: $this->subTables,
            linkedTables: $this->linkedTables,
            chartComposerEnabled: $this->chartComposerEnabled,
            chartDimensions: $this->chartDimensions,
            chartMetrics: $this->chartMetrics,
            allowedChartTypes: $this->allowedChartTypes,
            maxChartBuckets: $this->maxChartBuckets,
            allowSeriesBreakdown: $this->allowSeriesBreakdown,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $payload = [
            'table_name' => $this->tableName,
            'schema_hash' => $this->schemaHash,
            'locale' => $this->locale,
            'timezone' => $this->timezone,
            'current_date' => $this->currentDate,
            'search_enabled' => $this->searchEnabled,
            'structured_search' => $this->structuredSearch,
            'search_max_length' => $this->searchMaxLength,
            'columns' => $this->columns,
            'sortable_columns' => $this->sortableColumns,
            'max_sort_columns' => $this->maxSortColumns,
            'filters' => $this->filters,
            'tabs' => $this->tabs,
            'filter_presets' => $this->filterPresets,
            'group_by_options' => $this->groupByOptions,
            'view_modes' => $this->viewModes,
            'per_page_options' => $this->perPageOptions,
            'system_context' => $this->systemContext,
        ];

        if ($this->rowDrillDownEnabled) {
            $payload['row_drill_down'] = [
                'can_open_detail' => $this->canOpenDetail,
                'can_focus_link_bus' => $this->canFocusLinkBus,
                'presentation' => $this->detailPresentation,
                'detail_tabs' => $this->detailTabs,
                'sub_tables' => $this->subTables,
                'linked_tables' => $this->linkedTables,
            ];
        }

        if ($this->chartComposerEnabled) {
            $payload['chart_composer_enabled'] = true;
            $payload['chart_dimensions'] = $this->chartDimensions;
            $payload['chart_metrics'] = $this->chartMetrics;
            $payload['allowed_chart_types'] = $this->allowedChartTypes;
            $payload['max_chart_buckets'] = $this->maxChartBuckets;
            $payload['allow_series_breakdown'] = $this->allowSeriesBreakdown;
        }

        return $payload;
    }

    /**
     * Generate a strict Draft 2020-12 JSON Schema for structured LLM query translation outputs.
     *
     * @return array<string, mixed>
     */
    public function toOutputJsonSchema(): array
    {
        $proposedStateProps = [];

        if ($this->searchEnabled) {
            $proposedStateProps['search'] = [
                'type' => ['string', 'null'],
                'maxLength' => max(1, $this->searchMaxLength),
            ];
        }

        $filterProperties = [];

        foreach ($this->filters as $filter) {
            $key = is_string($filter['key'] ?? null) ? $filter['key'] : '';

            if ($key === '') {
                continue;
            }

            $filterProperties[$key] = $this->filterJsonSchema($filter);
        }

        $proposedStateProps['filters'] = [
            'type' => 'object',
            'description' => 'Filter key-value map: select uses exact option value string, multi_select uses array of option strings, number_range uses {"min": number|null, "max": number|null}, date_range uses {"preset": "..."} or {"from": "YYYY-MM-DD", "to": "YYYY-MM-DD"}.',
            'additionalProperties' => false,
            'properties' => $filterProperties === [] ? new stdClass : $filterProperties,
        ];

        if ($this->sortableColumns !== []) {
            $proposedStateProps['sort'] = [
                'type' => 'array',
                'description' => 'Ordered list of sort clauses using allowed sortable_columns keys and "asc" or "desc" direction.',
                'maxItems' => max(1, $this->maxSortColumns),
                'items' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['column', 'direction'],
                    'properties' => [
                        'column' => [
                            'type' => 'string',
                            'enum' => $this->sortableColumns,
                        ],
                        'direction' => [
                            'type' => 'string',
                            'enum' => ['asc', 'desc'],
                        ],
                    ],
                ],
            ];
        }

        if ($this->tabs !== []) {
            $tabKeys = array_values(array_map(
                static fn (array $tab): string => $tab['key'],
                $this->tabs,
            ));
            $proposedStateProps['tab'] = [
                'type' => ['string', 'null'],
                'description' => 'Active tab key from allowed tabs, or null to clear.',
                'enum' => [...$tabKeys, null],
            ];
        }

        if ($this->filterPresets !== []) {
            $presetKeys = array_values(array_map(
                static fn (array $preset): string => $preset['key'],
                $this->filterPresets,
            ));
            $proposedStateProps['filter_presets'] = [
                'type' => 'array',
                'items' => [
                    'type' => 'string',
                    'enum' => $presetKeys,
                ],
            ];
        }

        if ($this->groupByOptions !== []) {
            $groupKeys = array_values(array_map(
                static fn (array $group): string => $group['key'],
                $this->groupByOptions,
            ));
            $proposedStateProps['group_by'] = [
                'type' => ['string', 'null'],
                'description' => 'Grouping key from allowed group_by_options, or null to clear.',
                'enum' => [...$groupKeys, null],
            ];
        }

        if ($this->viewModes !== []) {
            $modeKeys = array_values(array_map(
                static fn (array $mode): string => $mode['key'],
                $this->viewModes,
            ));
            $proposedStateProps['mode'] = [
                'type' => 'string',
                'description' => 'View mode key from allowed view_modes; omit in merge mode unless the user explicitly asks to change view mode.',
                'enum' => $modeKeys,
            ];
        }

        if ($this->perPageOptions !== []) {
            $proposedStateProps['per_page'] = [
                'type' => 'integer',
                'description' => 'Rows per page from allowed per_page_options; omit in merge mode unless the user explicitly asks to change page size.',
                'enum' => $this->perPageOptions,
            ];
        }

        $proposedStateProps['date_start'] = [
            'type' => ['string', 'null'],
            'format' => 'date',
        ];
        $proposedStateProps['date_end'] = [
            'type' => ['string', 'null'],
            'format' => 'date',
        ];
        $proposedStateProps['date_period'] = [
            'type' => ['string', 'null'],
            'enum' => [...DateWindowResolver::PERIODS, null],
        ];

        $supportsChartProposal = $this->chartComposerEnabled
            && $this->chartDimensions !== []
            && $this->allowedChartTypes !== [];

        $proposedStateDescription = $supportsChartProposal
            ? 'Target table state patch (filters, sort, search, tab, group_by, mode, date_*, per_page). May be {} for chart-only requests; populate filters/date window/group_by alongside chart_proposal when the prompt asks for both.'
            : 'Target table state patch implementing every filter, sort, search, tab, group_by, mode, or per_page mentioned in explanation; in merge mode, include only fields requested by the user.';

        $rootProperties = [
            'explanation' => [
                'type' => 'string',
                'maxLength' => 500,
            ],
            'proposed_state' => $this->queryEnabled
                ? [
                    'type' => 'object',
                    'description' => $proposedStateDescription,
                    'additionalProperties' => false,
                    'properties' => $proposedStateProps === [] ? new stdClass : $proposedStateProps,
                ]
                : [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => new stdClass,
                ],
        ];

        if ($this->rowDrillDownEnabled) {
            $rootProperties['row_drill_down'] = $this->buildRowDrillDownOutputSchema($proposedStateProps);
        }

        if ($supportsChartProposal) {
            $rootProperties['chart_proposal'] = $this->chartProposalJsonSchema();
        }

        $rootProperties['confidence'] = [
            'type' => 'number',
            'minimum' => 0,
            'maximum' => 1,
        ];
        $rootProperties['ambiguities'] = [
            'type' => 'array',
            'items' => [
                'type' => 'string',
                'maxLength' => 240,
            ],
        ];

        $required = ($this->rowDrillDownEnabled && ! $this->queryEnabled)
            ? ['explanation', 'proposed_state', 'row_drill_down', 'confidence', 'ambiguities']
            : ['explanation', 'proposed_state', 'confidence', 'ambiguities'];

        return [
            '$schema' => 'https://json-schema.org/draft/2020-12/schema',
            'type' => 'object',
            'additionalProperties' => false,
            'required' => $required,
            'properties' => $rootProperties,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function chartProposalJsonSchema(): array
    {
        $chartTypeEnum = array_values($this->allowedChartTypes);

        if (in_array('donut', $chartTypeEnum, true) && ! in_array('pie', $chartTypeEnum, true)) {
            $chartTypeEnum[] = 'pie';
        }

        $dimensionKeys = array_values(array_map(
            static fn (array $dim): string => $dim['key'],
            $this->chartDimensions,
        ));

        $hasDateDim = false;
        $seriesDimKeys = [];

        foreach ($this->chartDimensions as $dim) {
            if ($dim['supports_date_bucket']) {
                $hasDateDim = true;
            }

            if ($dim['supports_series']) {
                $seriesDimKeys[] = $dim['key'];
            }
        }

        $metricKeys = array_values(array_map(
            static fn (array $metric): string => $metric['key'],
            $this->chartMetrics,
        ));

        $properties = [
            'chart_type' => [
                'type' => 'string',
                'enum' => $chartTypeEnum,
                'description' => "Visualization type restricted to enabled allowed_chart_types ('pie' is allowed when 'donut' is enabled).",
            ],
            'title' => [
                'type' => 'string',
                'maxLength' => 120,
                'description' => "Concise human-readable chart title (e.g., 'Revenue by Region').",
            ],
            'x_column' => [
                'type' => 'string',
                'enum' => $dimensionKeys,
                'description' => 'Allowlisted dimension key from schema.chart_dimensions.',
            ],
        ];

        if ($hasDateDim) {
            $properties['date_bucket'] = [
                'type' => ['string', 'null'],
                'enum' => ['day', 'week', 'month', 'quarter', 'year', null],
                'description' => "Required when x_column has kind='date'; must be null for non-date dimensions.",
            ];
        }

        if ($metricKeys !== []) {
            $properties['aggregate'] = [
                'type' => 'string',
                'enum' => ['count', 'sum', 'avg', 'min', 'max'],
                'description' => "Y-axis aggregation function. Use 'count' with metric_column=null for record counts.",
            ];
            $properties['metric_column'] = [
                'type' => ['string', 'null'],
                'enum' => [...$metricKeys, null],
                'description' => "Allowlisted numeric/money column key from schema.chart_metrics. Must be null when aggregate='count' and non-null for sum/avg/min/max.",
            ];
        } else {
            $properties['aggregate'] = [
                'type' => 'string',
                'enum' => ['count'],
                'description' => "Y-axis aggregation function. Use 'count' with metric_column=null for record counts.",
            ];
            $properties['metric_column'] = [
                'type' => 'null',
                'description' => "Must be null when aggregate='count'.",
            ];
        }

        if ($this->allowSeriesBreakdown && $seriesDimKeys !== []) {
            $properties['series_column'] = [
                'type' => ['string', 'null'],
                'enum' => [...$seriesDimKeys, null],
                'description' => 'Optional categorical breakdown dimension (omitted when allow_series_breakdown is false or chart_type is donut/pie). Must differ from x_column.',
            ];
        }

        $properties['limit'] = [
            'type' => 'integer',
            'minimum' => 1,
            'maximum' => max(1, $this->maxChartBuckets),
            'description' => "Maximum buckets to return (capped by schema.max_chart_buckets). Use e.g. 10 for 'top 10' requests.",
        ];
        $properties['include_other'] = [
            'type' => 'boolean',
            'description' => "Roll remaining categorical buckets into an 'Other' bucket when truncated (supported for sum/count on non-date dimensions).",
        ];
        $properties['sort_direction'] = [
            'type' => 'string',
            'enum' => ['desc', 'asc'],
            'description' => "Bucket ordering: 'asc' for chronological date series; 'desc' for top-N categorical ranking.",
        ];

        return [
            'type' => ['object', 'null'],
            'description' => 'Optional chart specification. Include ONLY when the user asks to chart, plot, visualize, graph, or show a visual breakdown. Use only keys from schema.chart_dimensions and schema.chart_metrics.',
            'additionalProperties' => false,
            'required' => ['chart_type', 'title', 'x_column', 'aggregate'],
            'properties' => $properties,
        ];
    }

    /**
     * @param  array<string, mixed>  $proposedStateProps
     * @return array<string, mixed>
     */
    private function buildRowDrillDownOutputSchema(array $proposedStateProps): array
    {
        $allowedActions = [];

        if ($this->canOpenDetail) {
            $allowedActions[] = 'open_detail';
        }

        if ($this->canFocusLinkBus) {
            $allowedActions[] = 'focus_link_bus';
        }

        if ($this->canOpenDetail && $this->canFocusLinkBus) {
            $allowedActions[] = 'both';
        }

        if ($allowedActions === []) {
            $allowedActions = ['open_detail'];
        }

        $drillDownProps = [
            'action' => [
                'type' => 'string',
                'enum' => $allowedActions,
                'description' => 'Drill-down intent: "open_detail" opens the matched row detail panel/drawer, "focus_link_bus" focuses the row to filter linked sibling tables, "both" performs both.',
            ],
            'filter_state' => $proposedStateProps['filters'],
        ];

        foreach (['search', 'sort', 'tab', 'filter_presets', 'date_start', 'date_end', 'date_period'] as $sharedKey) {
            if (array_key_exists($sharedKey, $proposedStateProps)) {
                $drillDownProps[$sharedKey] = $proposedStateProps[$sharedKey];
            }
        }

        if ($this->canOpenDetail) {
            if ($this->detailTabs !== []) {
                $tabKeys = array_values(array_map(static fn (array $t): string => $t['key'], $this->detailTabs));
                $drillDownProps['detail_tab'] = [
                    'type' => ['string', 'null'],
                    'enum' => [...$tabKeys, null],
                    'description' => 'Optional detail tab key to activate when opening the row detail.',
                ];
            } else {
                $drillDownProps['detail_tab'] = [
                    'type' => ['string', 'null'],
                    'maxLength' => 64,
                    'description' => 'Optional detail tab key if explicitly requested by the user; otherwise null.',
                ];
            }

            if ($this->subTables !== []) {
                $subKeys = array_values(array_map(static fn (array $s): string => $s['key'], $this->subTables));
                $drillDownProps['sub_table_key'] = [
                    'type' => ['string', 'null'],
                    'enum' => [...$subKeys, null],
                    'description' => 'Optional nested sub-table key to focus when opening the row detail.',
                ];
            } else {
                $drillDownProps['sub_table_key'] = [
                    'type' => ['string', 'null'],
                    'maxLength' => 64,
                    'description' => 'Optional nested sub-table key if explicitly requested by the user; otherwise null.',
                ];
            }
        }

        if ($this->canFocusLinkBus && $this->linkedTables !== []) {
            $linkedKeys = array_values(array_map(static fn (array $t): string => $t['key'], $this->linkedTables));
            $drillDownProps['target_linked_tables'] = [
                'type' => 'array',
                'maxItems' => count($linkedKeys),
                'items' => [
                    'type' => 'string',
                    'enum' => $linkedKeys,
                ],
                'description' => 'Optional subset of linked sibling table keys mentioned by the user for preview attribution.',
            ];
        }

        return [
            'type' => $this->queryEnabled ? ['object', 'null'] : 'object',
            'description' => 'Optional target-row rule to open a single matching row detail panel/sub-table and/or focus it on the cross-table link bus. Emit null when the user is only filtering/sorting the grid. NEVER invent row IDs or keys; identify the target row strictly via filter_state, search, sort, tab, filter_presets, and date fields.',
            'additionalProperties' => false,
            'required' => ['action'],
            'properties' => $drillDownProps,
        ];
    }

    /**
     * @param  array<string, mixed>  $filter
     * @return array<string, mixed>
     */
    private function filterJsonSchema(array $filter): array
    {
        $type = is_string($filter['type'] ?? null) ? $filter['type'] : 'callback';

        if ($type === 'async_select') {
            $multiple = (bool) ($filter['multiple'] ?? false);

            return $multiple
                ? ['type' => 'array', 'items' => ['type' => 'string', 'maxLength' => 255]]
                : ['type' => ['string', 'null'], 'maxLength' => 255];
        }

        if ($type === 'select' || $type === 'multi_select') {
            $options = is_array($filter['options'] ?? null) ? $filter['options'] : [];
            $enumValues = array_values(array_map(
                static fn (array $opt): string => (string) ($opt['value'] ?? ''),
                array_filter($options, 'is_array'),
            ));

            if ($type === 'multi_select' || (bool) ($filter['multiple'] ?? false)) {
                $items = ['type' => 'string'];

                if ($enumValues !== []) {
                    $items['enum'] = $enumValues;
                }

                return [
                    'type' => 'array',
                    'items' => $items,
                ];
            }

            $schema = ['type' => ['string', 'null']];

            if ($enumValues !== []) {
                $schema['enum'] = [...$enumValues, null];
            }

            return $schema;
        }

        if ($type === 'trashed') {
            return [
                'type' => ['string', 'null'],
                'enum' => ['with', 'only', null],
            ];
        }

        if ($type === 'boolean') {
            return [
                'type' => ['boolean', 'null'],
            ];
        }

        if ($type === 'number_range') {
            return [
                'type' => ['object', 'null'],
                'additionalProperties' => false,
                'properties' => [
                    'min' => ['type' => ['number', 'null']],
                    'max' => ['type' => ['number', 'null']],
                ],
            ];
        }

        if ($type === 'date_range') {
            $presets = is_array($filter['presets'] ?? null) ? $filter['presets'] : [];
            $presetValues = array_values(array_filter(array_map(
                static fn (mixed $preset): ?string => is_array($preset) && is_string($preset['value'] ?? null)
                    ? $preset['value']
                    : (is_string($preset) ? $preset : null),
                $presets,
            )));
            $presetSchema = ['type' => ['string', 'null']];

            if ($presetValues !== []) {
                $presetSchema['enum'] = [...$presetValues, null];
            }

            return [
                'type' => ['object', 'null'],
                'additionalProperties' => false,
                'properties' => [
                    'from' => ['type' => ['string', 'null'], 'format' => 'date'],
                    'to' => ['type' => ['string', 'null'], 'format' => 'date'],
                    'preset' => $presetSchema,
                ],
            ];
        }

        if ($type === 'has_relation') {
            $allowCount = (bool) ($filter['allow_count'] ?? true);

            if (! $allowCount) {
                return [
                    'type' => ['string', 'null'],
                    'enum' => ['has', 'doesnt_have', null],
                ];
            }

            return [
                'type' => ['string', 'object', 'null'],
            ];
        }

        if ($type === 'query_builder') {
            $fields = is_array($filter['fields'] ?? null) ? $filter['fields'] : [];
            $fieldKeys = array_values(array_filter(array_map(
                static fn (mixed $f): ?string => is_array($f) && is_string($f['key'] ?? null) ? $f['key'] : null,
                $fields,
            )));

            return [
                'type' => ['object', 'null'],
                'additionalProperties' => false,
                'properties' => [
                    'combinator' => ['type' => 'string', 'enum' => ['and', 'or']],
                    'rules' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'field' => $fieldKeys !== [] ? ['type' => 'string', 'enum' => $fieldKeys] : ['type' => 'string'],
                                'operator' => ['type' => 'string'],
                                'value' => ['type' => ['string', 'number', 'boolean', 'array', 'null']],
                            ],
                        ],
                    ],
                ],
            ];
        }

        return ['type' => ['string', 'number', 'boolean', 'array', 'object', 'null']];
    }
}
