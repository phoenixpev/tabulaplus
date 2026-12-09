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
     * @param  list<array<string, mixed>>  $viewModes
     * @param  list<int>  $perPageOptions
     * @param  list<string>  $allowedResponseLocales
     * @param  array<string, mixed>|null  $exportPrefillSchema
     * @param  array<string, mixed>|null  $schedulePrefillSchema
     * @param  array<string, mixed>|null  $alertPrefillSchema
     * @param  array<string, array<string, array<string, mixed>>>  $viewOptionSchemas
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
        public bool $multiLanguageEnabled = false,
        public string $responseLocaleMode = 'table_locale',
        public array $allowedResponseLocales = [],
        public string $tableDirection = 'ltr',
        public ?array $exportPrefillSchema = null,
        public ?array $schedulePrefillSchema = null,
        public ?array $alertPrefillSchema = null,
        public bool $viewNavigationEnabled = false,
        public array $viewOptionSchemas = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [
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

        if ($this->multiLanguageEnabled) {
            $data['multi_language'] = [
                'enabled' => true,
                'response_locale_mode' => $this->responseLocaleMode,
                'allowed_response_locales' => $this->allowedResponseLocales,
                'table_dir' => $this->tableDirection,
            ];
        }

        if ($this->exportPrefillSchema !== null) {
            $data['export_prefill'] = $this->exportPrefillSchema;
        }

        if ($this->schedulePrefillSchema !== null) {
            $data['schedule_prefill'] = $this->schedulePrefillSchema;
        }

        if ($this->alertPrefillSchema !== null) {
            $data['alert_prefill'] = $this->alertPrefillSchema;
        }

        if ($this->viewNavigationEnabled) {
            $data['view_navigation_enabled'] = true;

            if ($this->viewOptionSchemas !== []) {
                $data['view_option_schemas'] = $this->viewOptionSchemas;
            }
        }

        return $data;
    }

    /**
     * Generate a strict Draft 2020-12 JSON Schema for structured LLM query translation outputs.
     *
     * @return array<string, mixed>
     */
    public function toOutputJsonSchema(): array
    {
        $required = ['explanation', 'proposed_state', 'confidence', 'ambiguities'];
        $rootProperties = [
            'explanation' => [
                'type' => 'string',
                'maxLength' => 500,
            ],
            'proposed_state' => $this->toProposedStateJsonSchema(),
            'confidence' => [
                'type' => 'number',
                'minimum' => 0,
                'maximum' => 1,
            ],
            'ambiguities' => [
                'type' => 'array',
                'items' => [
                    'type' => 'string',
                    'maxLength' => 240,
                ],
            ],
        ];

        $prefillBranches = $this->buildPrefillOutputBranches();

        if ($prefillBranches !== []) {
            $rootProperties['prefill'] = [
                'description' => 'Optional workflow pre-fill when the user asks to export data, schedule a recurring report, or create a threshold alert. Set to null for ordinary filter/sort queries. Never invent formats, columns, metrics, operators, cron expressions, or disallowed recipients.',
                'oneOf' => [
                    ['type' => 'null'],
                    ...$prefillBranches,
                ],
            ];
        }

        if ($this->multiLanguageEnabled) {
            $responseLocaleSchema = [
                'type' => 'string',
                'description' => 'BCP-47 language tag (e.g. "en", "es", "fr", "ja", "ar", "he") of the language used in explanation and ambiguities.',
                'maxLength' => 35,
            ];

            if ($this->allowedResponseLocales !== []) {
                $responseLocaleSchema['enum'] = $this->allowedResponseLocales;
            }

            $rootProperties['response_locale'] = $responseLocaleSchema;
            $required[] = 'response_locale';
        }

        return [
            '$schema' => 'https://json-schema.org/draft/2020-12/schema',
            'type' => 'object',
            'additionalProperties' => false,
            'required' => $required,
            'properties' => $rootProperties,
        ];
    }

    /**
     * Generate a strict Draft 2020-12 JSON Schema for a TableQueryState patch object.
     *
     * @return array<string, mixed>
     */
    public function toProposedStateJsonSchema(): array
    {
        $props = $this->buildStatePatchProperties(
            includeDateWindow: true,
            includeViewNavigation: $this->viewNavigationEnabled,
        );

        return [
            'type' => 'object',
            'description' => 'Target table state patch implementing every filter, sort, search, tab, group_by, mode, or per_page mentioned in explanation; in merge mode, include only fields requested by the user.',
            'additionalProperties' => false,
            'properties' => $props === [] ? new stdClass : $props,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function buildPrefillOutputBranches(): array
    {
        $branches = [];

        if ($this->exportPrefillSchema !== null) {
            $branch = $this->buildExportBranchSchema($this->exportPrefillSchema);

            if ($branch !== null) {
                $branches[] = $branch;
            }
        }

        if ($this->schedulePrefillSchema !== null) {
            $branch = $this->buildScheduleBranchSchema($this->schedulePrefillSchema);

            if ($branch !== null) {
                $branches[] = $branch;
            }
        }

        if ($this->alertPrefillSchema !== null) {
            $branch = $this->buildAlertBranchSchema($this->alertPrefillSchema);

            if ($branch !== null) {
                $branches[] = $branch;
            }
        }

        return $branches;
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>|null
     */
    private function buildExportBranchSchema(array $schema): ?array
    {
        $formatKeys = $this->extractSchemaKeys($schema['formats'] ?? null);

        if ($formatKeys === []) {
            return null;
        }

        $allowScope = (bool) ($schema['allow_scope_selection'] ?? true);
        $allowColumns = (bool) ($schema['allow_column_selection'] ?? false);
        $columnKeys = $this->extractSchemaKeys($schema['columns'] ?? null);
        $layoutKeys = $this->extractSchemaKeys($schema['xlsx_layouts'] ?? null);

        $props = [
            'kind' => ['const' => 'export'],
            'format' => ['type' => 'string', 'enum' => $formatKeys],
            'scope' => ['type' => 'string', 'enum' => $allowScope ? ['filtered', 'selected', 'page'] : ['filtered']],
        ];

        if ($allowColumns && $columnKeys !== []) {
            $props['columns'] = [
                'type' => 'array',
                'items' => [
                    'type' => 'string',
                    'enum' => $columnKeys,
                ],
            ];
        }

        if (in_array('xlsx', $formatKeys, true) && $layoutKeys !== []) {
            $props['xlsx_layout'] = [
                'type' => ['string', 'null'],
                'description' => "XLSX multi-select / child-sheet layout. Use 'child_sheet' when user asks for line items or related records on a separate sheet.",
                'enum' => [...$layoutKeys, null],
            ];
        }

        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['kind', 'format'],
            'properties' => $props,
        ];
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>|null
     */
    private function buildScheduleBranchSchema(array $schema): ?array
    {
        $formatKeys = $this->extractSchemaKeys($schema['formats'] ?? null);
        $channelKeys = $this->extractSchemaKeys($schema['channels'] ?? null);
        $cadenceSchema = $this->cadenceJsonSchema($schema);

        if ($formatKeys === [] || $channelKeys === [] || $cadenceSchema === null) {
            return null;
        }

        $allowColumns = (bool) ($schema['allow_column_selection'] ?? false);
        $columnKeys = $this->extractSchemaKeys($schema['columns'] ?? null);
        $allowTeamRecipients = (bool) ($schema['allow_team_recipients'] ?? false);

        $props = [
            'kind' => ['const' => 'schedule'],
            'name' => ['type' => ['string', 'null'], 'maxLength' => 120],
            'format' => ['type' => 'string', 'enum' => $formatKeys],
        ];

        if ($allowColumns && $columnKeys !== []) {
            $props['columns'] = [
                'type' => 'array',
                'items' => [
                    'type' => 'string',
                    'enum' => $columnKeys,
                ],
            ];
        }

        $props['cadence'] = $cadenceSchema;
        $props['timezone'] = ['type' => ['string', 'null'], 'maxLength' => 64];
        $props['channel'] = ['type' => 'string', 'enum' => $channelKeys];

        if ($allowTeamRecipients) {
            $props['recipients'] = [
                'type' => 'array',
                'items' => [
                    'type' => 'string',
                    'maxLength' => 255,
                ],
            ];
        }

        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['kind', 'format', 'cadence'],
            'properties' => $props,
        ];
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>|null
     */
    private function buildAlertBranchSchema(array $schema): ?array
    {
        $metricKeys = $this->extractSchemaKeys($schema['metrics'] ?? null);
        $operatorKeys = is_array($schema['operators'] ?? null)
            ? array_values(array_filter($schema['operators'], static fn (mixed $op): bool => is_string($op) && $op !== ''))
            : [];
        $channelKeys = $this->extractSchemaKeys($schema['channels'] ?? null);
        $cadenceSchema = $this->cadenceJsonSchema($schema);

        if ($metricKeys === [] || $operatorKeys === [] || $channelKeys === [] || $cadenceSchema === null) {
            return null;
        }

        $minCooldown = max(1, (int) ($schema['min_cooldown_minutes'] ?? 15));
        $allowRecovery = (bool) ($schema['allow_recovery_notification'] ?? false);
        $allowTeamRecipients = (bool) ($schema['allow_team_recipients'] ?? false);

        $conditionProps = [
            'metric' => ['type' => 'string', 'enum' => $metricKeys],
            'operator' => ['type' => 'string', 'enum' => $operatorKeys],
            'threshold' => ['type' => 'number'],
            'only_on_state_change' => ['type' => 'boolean'],
            'cooldown_minutes' => [
                'type' => 'integer',
                'minimum' => $minCooldown,
                'maximum' => 10080,
            ],
        ];

        if ($allowRecovery) {
            $conditionProps['notify_on_recovery'] = ['type' => 'boolean'];
        }

        $props = [
            'kind' => ['const' => 'alert'],
            'name' => ['type' => ['string', 'null'], 'maxLength' => 120],
            'condition' => [
                'type' => 'object',
                'additionalProperties' => false,
                'required' => ['metric', 'operator', 'threshold'],
                'properties' => $conditionProps,
            ],
            'cadence' => $cadenceSchema,
            'timezone' => ['type' => ['string', 'null'], 'maxLength' => 64],
            'channel' => ['type' => 'string', 'enum' => $channelKeys],
        ];

        if ($allowTeamRecipients) {
            $props['recipients'] = [
                'type' => 'array',
                'items' => [
                    'type' => 'string',
                    'maxLength' => 255,
                ],
            ];
        }

        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['kind', 'condition', 'cadence'],
            'properties' => $props,
        ];
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>|null
     */
    private function cadenceJsonSchema(array $schema): ?array
    {
        $presets = is_array($schema['presets'] ?? null)
            ? array_values(array_filter($schema['presets'], static fn (mixed $p): bool => is_string($p) && $p !== ''))
            : [];

        if ($presets === []) {
            return null;
        }

        $allowCustomTime = (bool) ($schema['allow_custom_time'] ?? true);
        $props = [
            'preset' => ['type' => 'string', 'enum' => $presets],
        ];

        if ($allowCustomTime) {
            $props['hour'] = ['type' => ['integer', 'null'], 'minimum' => 0, 'maximum' => 23];
        }

        $props['minute'] = ['type' => 'integer', 'minimum' => 0, 'maximum' => 59];

        if (in_array('weekly', $presets, true)) {
            $props['day_of_week'] = ['type' => ['integer', 'null'], 'minimum' => 0, 'maximum' => 6];
        }

        if (in_array('monthly', $presets, true)) {
            $props['day_of_month'] = ['type' => ['integer', 'null'], 'minimum' => 1, 'maximum' => 28];
        }

        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['preset', 'minute'],
            'properties' => $props,
        ];
    }

    /**
     * @return list<string>
     */
    private function extractSchemaKeys(mixed $items): array
    {
        if (! is_array($items)) {
            return [];
        }

        $keys = [];

        foreach ($items as $item) {
            if (is_array($item) && is_string($item['key'] ?? null) && $item['key'] !== '') {
                $keys[] = $item['key'];
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * Generate a strict Draft 2020-12 JSON Schema for structured LLM Saved View proposals (FEAT-17).
     *
     * @return array<string, mixed>
     */
    public function toSavedViewOutputJsonSchema(AiSavedViewContext $context): array
    {
        $statePatchProps = $this->buildStatePatchProperties(includeDateWindow: false);

        $allowedColumnKeys = array_values(array_filter(array_map(
            static fn (array $col): string => is_string($col['key'] ?? null) ? $col['key'] : '',
            $this->columns,
        ), static fn (string $key): bool => $key !== ''));

        $pinnableKeys = $context->pinnableColumns !== null
            ? array_values(array_intersect($allowedColumnKeys, $context->pinnableColumns))
            : $allowedColumnKeys;

        $columnsProps = [];

        if ($context->allowColumnVisibility && $allowedColumnKeys !== []) {
            $columnsProps['visible'] = [
                'type' => 'array',
                'description' => 'Ordered list of visible column keys from allowed schema columns.',
                'items' => [
                    'type' => 'string',
                    'enum' => $allowedColumnKeys,
                ],
            ];
        }

        if ($context->allowColumnOrdering && $allowedColumnKeys !== []) {
            $columnsProps['order'] = [
                'type' => 'array',
                'description' => 'Ordered list of column keys from allowed schema columns.',
                'items' => [
                    'type' => 'string',
                    'enum' => $allowedColumnKeys,
                ],
            ];
        }

        if ($context->allowColumnPinning && $pinnableKeys !== []) {
            $columnsProps['pinned'] = [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => [
                    'left' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'string',
                            'enum' => $pinnableKeys,
                        ],
                    ],
                    'right' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'string',
                            'enum' => $pinnableKeys,
                        ],
                    ],
                ],
            ];
        }

        if ($context->allowColumnResizing && $allowedColumnKeys !== []) {
            $widthProps = [];

            foreach ($allowedColumnKeys as $colKey) {
                $widthProps[$colKey] = [
                    'type' => ['number', 'null'],
                    'minimum' => 40,
                    'maximum' => 1200,
                ];
            }

            $columnsProps['widths'] = [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => $widthProps === [] ? new stdClass : $widthProps,
            ];
        }

        $uiPatchProps = [];

        if ($columnsProps !== []) {
            $uiPatchProps['columns'] = [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => $columnsProps,
            ];
        }

        if ($context->allowColumnVisibility && $allowedColumnKeys !== []) {
            $uiPatchProps['columns_mode'] = [
                'type' => 'string',
                'description' => 'Use "only" when the user explicitly asked to show ONLY the listed columns; otherwise use "merge".',
                'enum' => ['merge', 'only'],
            ];
        }

        $viewIds = array_values(array_unique(array_filter(array_map(
            static fn (array $view): string => is_string($view['id'] ?? null) ? $view['id'] : '',
            $context->existingViews,
        ), static fn (string $id): bool => $id !== '')));

        $targetViewSchema = [
            'type' => ['string', 'null'],
            'description' => 'Target view ID from view_context.existing_views when operation is "update"; null when creating a new view.',
        ];

        if ($viewIds !== []) {
            $targetViewSchema['enum'] = [...$viewIds, null];
        }

        $properties = [
            'operation' => [
                'type' => 'string',
                'enum' => ['create', 'update'],
            ],
            'target_view_id' => $targetViewSchema,
            'name' => [
                'type' => ['string', 'null'],
                'maxLength' => 120,
            ],
            'group' => [
                'type' => ['string', 'null'],
                'maxLength' => 80,
            ],
            'is_default' => [
                'type' => ['boolean', 'null'],
            ],
            'is_pinned' => [
                'type' => ['boolean', 'null'],
            ],
        ];

        if ($context->canShare) {
            $properties['is_shared'] = [
                'type' => ['boolean', 'null'],
            ];
        }

        if ($context->canLock) {
            $properties['is_locked'] = [
                'type' => ['boolean', 'null'],
            ];
        }

        $properties['state_patch'] = [
            'type' => 'object',
            'description' => 'Query state delta implementing every filter, sort, search, tab, preset, group_by, mode, or per_page change requested by the user.',
            'additionalProperties' => false,
            'properties' => $statePatchProps === [] ? new stdClass : $statePatchProps,
        ];

        $properties['ui_patch'] = [
            'type' => 'object',
            'description' => 'Column visibility, ordering, pinning, and width layout changes requested by the user.',
            'additionalProperties' => false,
            'properties' => $uiPatchProps === [] ? new stdClass : $uiPatchProps,
        ];

        $properties['explanation'] = [
            'type' => 'string',
            'maxLength' => 500,
        ];

        $properties['confidence'] = [
            'type' => 'number',
            'minimum' => 0,
            'maximum' => 1,
        ];

        $properties['ambiguities'] = [
            'type' => 'array',
            'items' => [
                'type' => 'string',
                'maxLength' => 240,
            ],
        ];

        return [
            '$schema' => 'https://json-schema.org/draft/2020-12/schema',
            'type' => 'object',
            'additionalProperties' => false,
            'required' => [
                'operation',
                'target_view_id',
                'name',
                'group',
                'state_patch',
                'ui_patch',
                'explanation',
                'confidence',
                'ambiguities',
            ],
            'properties' => $properties,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildStatePatchProperties(bool $includeDateWindow, bool $includeViewNavigation = false): array
    {
        $props = [];

        if ($this->searchEnabled) {
            $props['search'] = [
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

            $filterProperties[$key] = $this->filterJsonSchemaFor($filter);
        }

        $props['filters'] = [
            'type' => 'object',
            'description' => 'Filter key-value map: select uses exact option value string, multi_select uses array of option strings, number_range uses {"min": number|null, "max": number|null}, date_range uses {"preset": "..."} or {"from": "YYYY-MM-DD", "to": "YYYY-MM-DD"}.',
            'additionalProperties' => false,
            'properties' => $filterProperties === [] ? new stdClass : $filterProperties,
        ];

        if ($this->sortableColumns !== []) {
            $props['sort'] = [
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
            $props['tab'] = [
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
            $props['filter_presets'] = [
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
            $props['group_by'] = [
                'type' => ['string', 'null'],
                'description' => 'Grouping key from allowed group_by_options, or null to clear.',
                'enum' => [...$groupKeys, null],
            ];
        }

        if ($this->viewModes !== []) {
            $modeKeys = array_values(array_map(
                static fn (array $mode): string => (string) $mode['key'],
                $this->viewModes,
            ));
            $props['mode'] = [
                'type' => 'string',
                'description' => $includeViewNavigation
                    ? 'View mode key from allowed view_modes (inspect type, date_paginated, supported_granularities, lanes, group_by_column, and resource_column); omit in merge mode unless the user explicitly asks to change or target a view mode.'
                    : 'View mode key from allowed view_modes; omit in merge mode unless the user explicitly asks to change view mode.',
                'enum' => $modeKeys,
            ];
        }

        if ($this->perPageOptions !== []) {
            $props['per_page'] = [
                'type' => 'integer',
                'description' => 'Rows per page from allowed per_page_options; omit in merge mode unless the user explicitly asks to change page size.',
                'enum' => $this->perPageOptions,
            ];
        }

        if ($includeDateWindow) {
            if (! $includeViewNavigation) {
                $props['date_start'] = [
                    'type' => ['string', 'null'],
                    'format' => 'date',
                ];
                $props['date_end'] = [
                    'type' => ['string', 'null'],
                    'format' => 'date',
                ];
                $props['date_period'] = [
                    'type' => ['string', 'null'],
                    'enum' => [...DateWindowResolver::PERIODS, null],
                ];
            } else {
                $hasDatePaginatedMode = false;
                $granularitySet = [];

                foreach ($this->viewModes as $mode) {
                    if (($mode['date_paginated'] ?? false) === true) {
                        $hasDatePaginatedMode = true;

                        foreach (is_array($mode['supported_granularities'] ?? null) ? $mode['supported_granularities'] : [] as $granularity) {
                            if (is_string($granularity) && in_array($granularity, DateWindowResolver::PERIODS, true)) {
                                $granularitySet[$granularity] = true;
                            }
                        }
                    }
                }

                if ($hasDatePaginatedMode) {
                    $unionGranularities = array_values(array_filter(
                        DateWindowResolver::PERIODS,
                        static fn (string $p): bool => isset($granularitySet[$p]),
                    ));

                    if ($unionGranularities === []) {
                        $unionGranularities = DateWindowResolver::PERIODS;
                    }

                    $props['date_window_expression'] = [
                        'type' => ['string', 'null'],
                        'maxLength' => 64,
                        'description' => 'Relative or calendar date-window phrase to be resolved authoritatively in PHP using schema.timezone and schema.current_date (e.g., "today", "this week", "next 2 weeks", "next month", "Q4 2026", "January 2027", "this year"). Prefer this over manual date_start/date_end math whenever the user uses relative or named calendar periods; omit unless targeting a date_paginated view mode.',
                    ];
                    $props['date_start'] = [
                        'type' => ['string', 'null'],
                        'format' => 'date',
                    ];
                    $props['date_end'] = [
                        'type' => ['string', 'null'],
                        'format' => 'date',
                    ];
                    $props['date_period'] = [
                        'type' => ['string', 'null'],
                        'enum' => [...$unionGranularities, null],
                    ];
                }
            }
        }

        if ($includeViewNavigation && $this->viewOptionSchemas !== []) {
            $mergedOptionProps = [];

            foreach ($this->viewOptionSchemas as $modeOptions) {
                if (! is_array($modeOptions)) {
                    continue;
                }

                foreach ($modeOptions as $optKey => $optSchema) {
                    if (! is_string($optKey) || ! is_array($optSchema)) {
                        continue;
                    }

                    if (! isset($mergedOptionProps[$optKey])) {
                        $mergedOptionProps[$optKey] = $optSchema;
                    } elseif (isset($mergedOptionProps[$optKey]['enum'], $optSchema['enum'])
                        && is_array($mergedOptionProps[$optKey]['enum'])
                        && is_array($optSchema['enum'])) {
                        $mergedOptionProps[$optKey]['enum'] = array_values(array_unique(
                            [...$mergedOptionProps[$optKey]['enum'], ...$optSchema['enum']],
                            SORT_REGULAR,
                        ));
                    }
                }
            }

            if ($mergedOptionProps !== []) {
                $props['view_options'] = [
                    'type' => ['object', 'null'],
                    'description' => 'Optional mode-specific runtime options declared in schema.view_option_schemas for the target mode.',
                    'additionalProperties' => false,
                    'properties' => $mergedOptionProps,
                ];
            }
        }

        return $props;
    }

    /**
     * @param  array<string, mixed>  $filter
     * @return array<string, mixed>
     */
    public function filterJsonSchemaFor(array $filter): array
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
