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
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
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
    }

    /**
     * Generate a strict Draft 2020-12 JSON Schema for structured LLM query translation outputs.
     *
     * @return array<string, mixed>
     */
    public function toOutputJsonSchema(): array
    {
        $proposedStateProps = $this->buildStatePatchProperties(includeDateWindow: true);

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
    private function buildStatePatchProperties(bool $includeDateWindow): array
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

            $filterProperties[$key] = $this->filterJsonSchema($filter);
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
                static fn (array $mode): string => $mode['key'],
                $this->viewModes,
            ));
            $props['mode'] = [
                'type' => 'string',
                'description' => 'View mode key from allowed view_modes; omit in merge mode unless the user explicitly asks to change view mode.',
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
        }

        return $props;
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
