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
                static fn (array $mode): string => (string) $mode['key'],
                $this->viewModes,
            ));
            $proposedStateProps['mode'] = [
                'type' => 'string',
                'description' => $this->viewNavigationEnabled
                    ? 'View mode key from allowed view_modes (inspect type, date_paginated, supported_granularities, lanes, group_by_column, and resource_column); omit in merge mode unless the user explicitly asks to change or target a view mode.'
                    : 'View mode key from allowed view_modes; omit in merge mode unless the user explicitly asks to change view mode.',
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

        if (! $this->viewNavigationEnabled) {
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

                $proposedStateProps['date_window_expression'] = [
                    'type' => ['string', 'null'],
                    'maxLength' => 64,
                    'description' => 'Relative or calendar date-window phrase to be resolved authoritatively in PHP using schema.timezone and schema.current_date (e.g., "today", "this week", "next 2 weeks", "next month", "Q4 2026", "January 2027", "this year"). Prefer this over manual date_start/date_end math whenever the user uses relative or named calendar periods; omit unless targeting a date_paginated view mode.',
                ];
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
                    'enum' => [...$unionGranularities, null],
                ];
            }

            if ($this->viewOptionSchemas !== []) {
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
                    $proposedStateProps['view_options'] = [
                        'type' => ['object', 'null'],
                        'description' => 'Optional mode-specific runtime options declared in schema.view_option_schemas for the target mode.',
                        'additionalProperties' => false,
                        'properties' => $mergedOptionProps,
                    ];
                }
            }
        }

        return [
            '$schema' => 'https://json-schema.org/draft/2020-12/schema',
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['explanation', 'proposed_state', 'confidence', 'ambiguities'],
            'properties' => [
                'explanation' => [
                    'type' => 'string',
                    'maxLength' => 500,
                ],
                'proposed_state' => [
                    'type' => 'object',
                    'description' => 'Target table state patch implementing every filter, sort, search, tab, group_by, mode, or per_page mentioned in explanation; in merge mode, include only fields requested by the user.',
                    'additionalProperties' => false,
                    'properties' => $proposedStateProps === [] ? new stdClass : $proposedStateProps,
                ],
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
            ],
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
