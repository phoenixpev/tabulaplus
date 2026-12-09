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
     * @param  array{
     *     referenceable_columns: list<array{
     *         key: string,
     *         label: string,
     *         value_type: string,
     *         sql_compilable: bool,
     *         description?: string,
     *         unit?: string,
     *     }>,
     *     functions: list<array{
     *         name: string,
     *         signature: string,
     *         min_args: int,
     *         max_args: int,
     *         description: string,
     *         sql_compilable: bool,
     *     }>,
     *     allow_sql_sort: bool,
     *     max_expression_length: int,
     *     max_ast_depth: int,
     *     max_ast_nodes: int,
     *     default_currency: string,
     * }|null  $formulaSchema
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
        public ?array $formulaSchema = null,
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

        if ($this->formulaSchema !== null) {
            $data['formula_schema'] = $this->formulaSchema;
        }

        return $data;
    }

    /**
     * Generate a strict Draft 2020-12 JSON Schema for structured LLM formula authoring outputs.
     *
     * @return array<string, mixed>
     */
    public function toFormulaOutputJsonSchema(): array
    {
        $maxExprLen = max(1, (int) ($this->formulaSchema['max_expression_length'] ?? 1024));

        return [
            '$schema' => 'https://json-schema.org/draft/2020-12/schema',
            'type' => 'object',
            'additionalProperties' => false,
            'required' => [
                'label',
                'expression',
                'format',
                'decimals',
                'currency_code',
                'prefix',
                'suffix',
                'sql_sortable',
                'explanation',
                'confidence',
                'ambiguities',
            ],
            'properties' => [
                'label' => [
                    'type' => 'string',
                    'minLength' => 1,
                    'maxLength' => 120,
                ],
                'expression' => [
                    'type' => 'string',
                    'minLength' => 1,
                    'maxLength' => $maxExprLen,
                ],
                'format' => [
                    'type' => 'string',
                    'enum' => ['number', 'money', 'text', 'boolean', 'date'],
                ],
                'decimals' => [
                    'type' => ['integer', 'null'],
                    'minimum' => 0,
                    'maximum' => 6,
                ],
                'currency_code' => [
                    'type' => ['string', 'null'],
                    'pattern' => '^[A-Z]{3}$',
                ],
                'prefix' => [
                    'type' => ['string', 'null'],
                    'maxLength' => 16,
                ],
                'suffix' => [
                    'type' => ['string', 'null'],
                    'maxLength' => 16,
                ],
                'sql_sortable' => [
                    'type' => 'boolean',
                ],
                'explanation' => [
                    'type' => 'string',
                    'minLength' => 1,
                    'maxLength' => 500,
                ],
                'confidence' => [
                    'type' => 'number',
                    'minimum' => 0,
                    'maximum' => 1,
                ],
                'ambiguities' => [
                    'type' => 'array',
                    'maxItems' => 6,
                    'items' => [
                        'type' => 'string',
                        'maxLength' => 240,
                    ],
                ],
            ],
        ];
    }

    /**
     * Generate a strict Draft 2020-12 JSON Schema for structured LLM query translation outputs.
     *
     * @return array<string, mixed>
     */
    public function toOutputJsonSchema(): array
    {
        $proposedStateProps = $this->buildQueryStatePropertiesSchema(includePresentationFields: true);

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
     * Generate a strict Draft 2020-12 JSON Schema for structured LLM batch cell edit staging.
     *
     * @param  list<AiEditableColumnDescriptor>  $editableColumns
     * @return array<string, mixed>
     */
    public function toBatchEditOutputJsonSchema(array $editableColumns): array
    {
        $targetQueryProps = $this->buildQueryStatePropertiesSchema(includePresentationFields: false);

        $columnKeys = [];
        $interactions = [];

        foreach ($editableColumns as $descriptor) {
            $columnKeys[] = $descriptor->key;

            if (! in_array($descriptor->interaction, $interactions, true)) {
                $interactions[] = $descriptor->interaction;
            }
        }

        $columnKeys = array_values(array_unique($columnKeys));

        return [
            '$schema' => 'https://json-schema.org/draft/2020-12/schema',
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['explanation', 'target_scope', 'target_query', 'edits', 'confidence', 'ambiguities'],
            'properties' => [
                'explanation' => [
                    'type' => 'string',
                    'maxLength' => 500,
                ],
                'target_scope' => [
                    'type' => 'string',
                    'enum' => ['query', 'current_view', 'selected'],
                    'description' => 'Use "selected" when targeting selected rows, "current_view" for the current view as-is, or "query" when applying filter/search/tab criteria in target_query.',
                ],
                'target_query' => [
                    'type' => 'object',
                    'description' => 'Target row query filters, search, tab, filter_presets, date window, and optional sort; omit presentation fields.',
                    'additionalProperties' => false,
                    'properties' => $targetQueryProps === [] ? new stdClass : $targetQueryProps,
                ],
                'edits' => [
                    'type' => 'array',
                    'minItems' => 1,
                    'maxItems' => max(1, count($editableColumns)),
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['column_key', 'interaction', 'value'],
                        'properties' => [
                            'column_key' => $columnKeys !== []
                                ? ['type' => 'string', 'enum' => $columnKeys]
                                : ['type' => 'string'],
                            'interaction' => [
                                'type' => 'string',
                                'enum' => $interactions !== [] ? $interactions : ['update', 'toggle'],
                            ],
                            'value' => $this->buildBatchEditValueSchema($editableColumns),
                        ],
                    ],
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
     * @return array<string, mixed>
     */
    private function buildQueryStatePropertiesSchema(bool $includePresentationFields): array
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

        if ($includePresentationFields) {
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
        }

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

        return $props;
    }

    /**
     * @param  list<AiEditableColumnDescriptor>  $editableColumns
     * @return array<string, mixed>
     */
    private function buildBatchEditValueSchema(array $editableColumns): array
    {
        $types = [];
        $hasArray = false;
        $hasNullable = false;

        foreach ($editableColumns as $descriptor) {
            if ($descriptor->nullable) {
                $hasNullable = true;
            }

            match ($descriptor->valueType) {
                'string', 'date', 'datetime', 'select' => $types['string'] = true,
                'integer' => $types['integer'] = true,
                'number' => $types['number'] = true,
                'boolean' => $types['boolean'] = true,
                'multi_select' => $hasArray = $types['array'] = true,
                default => $types['string'] = true,
            };
        }

        if (isset($types['number'], $types['integer'])) {
            unset($types['integer']);
        }

        if ($hasNullable && $types !== []) {
            $types['null'] = true;
        }

        $typeList = array_keys($types);

        if ($typeList === []) {
            $typeList = ['string', 'number', 'boolean', 'array', 'null'];
            $hasArray = true;
        }

        $schema = [
            'type' => count($typeList) === 1 ? $typeList[0] : $typeList,
        ];

        if ($hasArray) {
            $schema['items'] = ['type' => 'string'];
        }

        return $schema;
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
