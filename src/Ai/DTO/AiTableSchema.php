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
     * @param  list<string>|null  $compareColumns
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
        public bool $pinRowsEnabled = false,
        public int $maxPinRows = 0,
        public bool $queryEnabled = true,
        public bool $compareRowsEnabled = false,
        public int $compareRowsMin = 2,
        public int $compareRowsMax = 4,
        public ?array $compareColumns = null,
        public bool $compareDefaultHighlightDifferencesOnly = false,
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

        if ($this->pinRowsEnabled || $this->compareRowsEnabled || ! $this->queryEnabled) {
            $data['query_enabled'] = $this->queryEnabled;
        }

        if ($this->pinRowsEnabled) {
            $data['pin_rows_enabled'] = true;
            $data['max_pin_rows'] = $this->maxPinRows;
        }

        if ($this->compareRowsEnabled) {
            $data['compare_rows_enabled'] = true;
            $data['compare_rows_min'] = $this->compareRowsMin;
            $data['compare_rows_max'] = $this->compareRowsMax;
            $data['compare_columns'] = $this->compareColumns;
            $data['compare_default_highlight_differences_only'] = $this->compareDefaultHighlightDifferencesOnly;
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

        $proposedStateSchema = $this->queryEnabled
            ? [
                'type' => 'object',
                'description' => 'Target table state patch implementing every filter, sort, search, tab, group_by, mode, or per_page mentioned in explanation; in merge mode, include only fields requested by the user.',
                'additionalProperties' => false,
                'properties' => $proposedStateProps === [] ? new stdClass : $proposedStateProps,
            ]
            : [
                'type' => 'object',
                'description' => 'Query state changes are disabled for this table; always emit an empty object {}.',
                'additionalProperties' => false,
                'properties' => new stdClass,
            ];

        $rootRequired = ['explanation', 'proposed_state', 'confidence', 'ambiguities'];
        $rootProperties = [
            'explanation' => [
                'type' => 'string',
                'maxLength' => 500,
            ],
            'proposed_state' => $proposedStateSchema,
        ];

        if ($this->pinRowsEnabled) {
            $maxPin = max(1, $this->maxPinRows);
            $rowPinningProps = [
                'unpin' => [
                    'type' => 'boolean',
                    'description' => 'Set true to unpin matching (or all) pinned rows; false to pin rows.',
                ],
                'unpin_all' => [
                    'type' => 'boolean',
                    'description' => 'Only when unpin is true: set true to unpin all currently pinned rows (or all rows in the specified position band).',
                ],
                'position' => [
                    'type' => ['string', 'null'],
                    'enum' => ['top', 'bottom', null],
                    'description' => 'Target band ("top" or "bottom") when pinning; optional band filter when unpinning.',
                ],
                'limit' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => $maxPin,
                    'description' => "Maximum number of matching rows to pin (1..{$maxPin}).",
                ],
                'filter_state' => $proposedStateProps['filters'],
            ];

            foreach (['search', 'sort', 'tab', 'filter_presets', 'date_start', 'date_end', 'date_period'] as $sharedKey) {
                if (isset($proposedStateProps[$sharedKey])) {
                    $rowPinningProps[$sharedKey] = $proposedStateProps[$sharedKey];
                }
            }

            $rootProperties['row_pinning'] = [
                'type' => ['object', 'null'],
                'description' => "Optional row-matching rule to pin up to {$maxPin} matching rows to 'top' or 'bottom', or unpin matching/all currently pinned rows. Emit null when the user is not asking to pin or unpin rows. NEVER invent row IDs; express matching strictly via filter_state, search, sort, tab, filter_presets, date fields, and limit.",
                'additionalProperties' => false,
                'properties' => $rowPinningProps,
            ];

            if (! $this->queryEnabled) {
                $rootRequired = ['explanation', 'proposed_state', 'row_pinning', 'confidence', 'ambiguities'];
            }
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

        if ($this->compareRowsEnabled) {
            $rootRequired[] = 'compare_rows';
            $rootProperties['compare_rows'] = $this->compareRowsJsonSchema($proposedStateProps);
        }

        return [
            '$schema' => 'https://json-schema.org/draft/2020-12/schema',
            'type' => 'object',
            'additionalProperties' => false,
            'required' => $rootRequired,
            'properties' => $rootProperties,
        ];
    }

    /**
     * @param  array<string, mixed>  $proposedStateProps
     * @return array<string, mixed>
     */
    private function compareRowsJsonSchema(array $proposedStateProps): array
    {
        $focusColumnKeys = array_values(array_map(
            static fn (array $col): string => (string) $col['key'],
            $this->columns,
        ));

        if ($this->compareColumns !== null) {
            $allowedCompare = array_flip($this->compareColumns);
            $focusColumnKeys = array_values(array_filter(
                $focusColumnKeys,
                static fn (string $k): bool => isset($allowedCompare[$k]),
            ));
        }

        $compareProps = [
            'filter_state' => $proposedStateProps['filters'],
            'limit' => [
                'type' => 'integer',
                'minimum' => $this->compareRowsMin,
                'maximum' => $this->compareRowsMax,
                'description' => "Number of rows to compare (between {$this->compareRowsMin} and {$this->compareRowsMax}).",
            ],
            'highlight_differences_only' => [
                'type' => 'boolean',
                'description' => 'Set true when the user asks to show/highlight only differences, changes, or contrasting fields.',
            ],
        ];

        if ($this->searchEnabled) {
            $compareProps['search'] = [
                'type' => ['string', 'null'],
                'maxLength' => max(1, $this->searchMaxLength),
                'description' => 'Single search query for ranked/filtered row comparison.',
            ];
            $compareProps['search_terms'] = [
                'type' => 'array',
                'description' => "Use ONLY when the user names 2..{$this->compareRowsMax} specific records to compare (e.g. ['ORD-2026-0042', 'ORD-2026-0081']). Omit or leave empty for ranked comparisons.",
                'maxItems' => $this->compareRowsMax,
                'items' => [
                    'type' => 'string',
                    'maxLength' => max(1, $this->searchMaxLength),
                ],
            ];
        }

        if (isset($proposedStateProps['sort'])) {
            $compareProps['sort'] = $proposedStateProps['sort'];
        }

        if (isset($proposedStateProps['tab'])) {
            $compareProps['tab'] = $proposedStateProps['tab'];
        }

        if (isset($proposedStateProps['filter_presets'])) {
            $compareProps['filter_presets'] = $proposedStateProps['filter_presets'];
        }

        $compareProps['date_start'] = $proposedStateProps['date_start'];
        $compareProps['date_end'] = $proposedStateProps['date_end'];
        $compareProps['date_period'] = $proposedStateProps['date_period'];

        if ($focusColumnKeys !== []) {
            $compareProps['focus_columns'] = [
                'type' => 'array',
                'description' => 'Optional subset of column keys the user explicitly asked to compare (e.g. ["total", "status"]). Omit or empty to show all comparison columns.',
                'maxItems' => min(12, count($focusColumnKeys)),
                'items' => [
                    'type' => 'string',
                    'enum' => $focusColumnKeys,
                ],
            ];
        }

        return [
            'type' => ['object', 'null'],
            'description' => 'Populate ONLY when the user explicitly asks to compare rows side by side. Set null for normal filter/sort/search queries.',
            'additionalProperties' => false,
            'required' => ['limit', 'highlight_differences_only'],
            'properties' => $compareProps,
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
