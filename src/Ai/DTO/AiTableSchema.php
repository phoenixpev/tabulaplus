<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

use stdClass;
use Tabula\Enums\TableDensity;
use Tabula\Enums\WrapMode;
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
     * @param  list<array{key: string, label: string, hidden_by_default: bool}>  $toggleableColumns
     * @param  list<array{key: string, label: string, columns: list<string>}>  $columnSets
     * @param  array{ordering?: bool, pinning?: bool, density?: bool, wrap?: bool}  $columnLayoutCapabilities
     * @param  list<string>  $orderableColumns
     * @param  list<string>  $pinnableColumns
     * @param  list<string>|null  $compareColumns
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
        public bool $columnVisibilityEnabled = false,
        public array $toggleableColumns = [],
        public array $columnSets = [],
        public bool $columnLayoutEnabled = false,
        public array $columnLayoutCapabilities = [
            'ordering' => false,
            'pinning' => false,
            'density' => false,
            'wrap' => false,
        ],
        public array $orderableColumns = [],
        public array $pinnableColumns = [],
        public ?string $defaultDensity = null,
        public ?string $defaultWrapMode = null,
        public bool $pinRowsEnabled = false,
        public int $maxPinRows = 0,
        public bool $queryEnabled = true,
        public bool $compareRowsEnabled = false,
        public int $compareRowsMin = 2,
        public int $compareRowsMax = 4,
        public ?array $compareColumns = null,
        public bool $compareDefaultHighlightDifferencesOnly = false,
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

        if ($this->columnVisibilityEnabled) {
            $data['column_visibility_enabled'] = true;
            $data['toggleable_columns'] = $this->toggleableColumns;
            $data['column_sets'] = $this->columnSets;
        }

        if ($this->columnLayoutEnabled) {
            $data['column_layout_enabled'] = true;
            $data['column_layout_capabilities'] = $this->columnLayoutCapabilities;
            $data['orderable_columns'] = $this->orderableColumns;
            $data['pinnable_columns'] = $this->pinnableColumns;
            $data['default_density'] = $this->defaultDensity;
            $data['default_wrap_mode'] = $this->defaultWrapMode;
        }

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

        $visibilityUiProps = $this->queryEnabled ? $this->buildVisibilityUiPatchJsonProperties() : [];
        $layoutUiProps = $this->queryEnabled ? $this->buildLayoutUiPatchJsonProperties() : [];
        $uiPatchProps = array_merge($visibilityUiProps, $layoutUiProps);

        $proposedStateDescription = 'Target table state patch implementing every filter, sort, search, tab, group_by, mode, or per_page mentioned in explanation; in merge mode, include only fields requested by the user.';

        if ($visibilityUiProps !== [] && $layoutUiProps !== []) {
            $proposedStateDescription .= ' For pure column-visibility, ColumnSet, or layout-only prompts (column order, pinning, density, text wrap, or layout reset), leave proposed_state empty ({}) and populate ui_patch.';
        } elseif ($visibilityUiProps !== []) {
            $proposedStateDescription .= ' For pure column-visibility or ColumnSet requests, leave proposed_state empty ({}) and populate ui_patch.';
        } elseif ($layoutUiProps !== []) {
            $proposedStateDescription .= ' For layout-only prompts (column order, pinning, density, text wrap, or layout reset), leave proposed_state as {} and populate ui_patch.';
        }

        $proposedStateSchema = $this->queryEnabled
            ? [
                'type' => 'object',
                'description' => $proposedStateDescription,
                'additionalProperties' => false,
                'properties' => $proposedStateProps === [] ? new stdClass : $proposedStateProps,
            ]
            : [
                'type' => 'object',
                'description' => 'Query state changes are disabled for this table; always emit an empty object {}.',
                'additionalProperties' => false,
                'properties' => new stdClass,
            ];

        $rootRequired = ['explanation', 'proposed_state'];

        if ($this->pinRowsEnabled && ! $this->queryEnabled) {
            $rootRequired[] = 'row_pinning';
        }

        $rootRequired[] = 'confidence';
        $rootRequired[] = 'ambiguities';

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

        if ($this->queryEnabled && $uiPatchProps !== []) {
            $uiPatchDescription = match (true) {
                $visibilityUiProps !== [] && $layoutUiProps !== [] => 'Optional UI column visibility, ColumnSet, and layout patch (show/hide columns, ColumnSet presets, column ordering, pinning, row density, cell text wrap, or layout reset). Include only fields requested by the user.',
                $visibilityUiProps !== [] => 'Optional UI column visibility / ColumnSet patch. Include ONLY when the user explicitly asks to hide/show columns, display a specific subset of columns, or switch to a ColumnSet.',
                default => 'Optional UI layout patch for column ordering, pinning, row density, cell text wrap, or layout reset. Include only fields requested by the user.',
            };

            $rootProperties['ui_patch'] = [
                'type' => ['object', 'null'],
                'description' => $uiPatchDescription,
                'additionalProperties' => false,
                'properties' => $uiPatchProps,
            ];
        }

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
     * @return array<string, mixed>
     */
    private function buildVisibilityUiPatchJsonProperties(): array
    {
        if (! $this->columnVisibilityEnabled || ($this->toggleableColumns === [] && $this->columnSets === [])) {
            return [];
        }

        $toggleableKeys = array_values(array_unique(array_filter(array_map(
            static fn (array $col): string => is_string($col['key'] ?? null) ? $col['key'] : '',
            $this->toggleableColumns,
        ), static fn (string $k): bool => $k !== '')));

        $exposedColumnKeys = array_values(array_unique(array_filter(array_map(
            static fn (array $col): string => is_string($col['key'] ?? null) ? $col['key'] : '',
            $this->columns,
        ), static fn (string $k): bool => $k !== '')));

        $columnSetKeys = array_values(array_unique(array_filter(array_map(
            static fn (array $set): string => is_string($set['key'] ?? null) ? $set['key'] : '',
            $this->columnSets,
        ), static fn (string $k): bool => $k !== '')));

        $uiPatchProps = [];

        if ($toggleableKeys !== []) {
            $uiPatchProps['show_columns'] = [
                'type' => 'array',
                'description' => 'Toggleable column keys to show (make visible).',
                'maxItems' => count($toggleableKeys),
                'items' => [
                    'type' => 'string',
                    'enum' => $toggleableKeys,
                ],
            ];
            $uiPatchProps['hide_columns'] = [
                'type' => 'array',
                'description' => 'Toggleable column keys to hide. Non-toggleable columns are excluded and can never be hidden.',
                'maxItems' => count($toggleableKeys),
                'items' => [
                    'type' => 'string',
                    'enum' => $toggleableKeys,
                ],
            ];
        }

        if ($exposedColumnKeys !== []) {
            $uiPatchProps['visible_columns'] = [
                'type' => 'array',
                'description' => 'Exact set of visible column keys to display; non-toggleable columns always remain visible. Omit unless the user asks to show only specific columns.',
                'minItems' => 1,
                'maxItems' => count($exposedColumnKeys),
                'items' => [
                    'type' => 'string',
                    'enum' => $exposedColumnKeys,
                ],
            ];
        }

        if ($columnSetKeys !== []) {
            $uiPatchProps['column_set'] = [
                'type' => ['string', 'null'],
                'description' => 'Named ColumnSet preset key from allowed column_sets, or null to omit.',
                'enum' => [...$columnSetKeys, null],
            ];
        }

        return $uiPatchProps;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildLayoutUiPatchJsonProperties(): array
    {
        if (! $this->columnLayoutEnabled) {
            return [];
        }

        $uiPatchProps = [];
        $densityValues = array_map(static fn (TableDensity $d): string => $d->value, TableDensity::cases());
        $wrapValues = array_map(static fn (WrapMode $w): string => $w->value, WrapMode::cases());

        if (($this->columnLayoutCapabilities['ordering'] ?? false) && $this->orderableColumns !== []) {
            $maxOrder = count($this->orderableColumns);
            $uiPatchProps['column_order'] = [
                'type' => 'array',
                'description' => 'Explicit ordered list of column keys from left to right. Any omitted columns stay appended in their current order.',
                'minItems' => 1,
                'maxItems' => $maxOrder,
                'items' => ['type' => 'string', 'enum' => $this->orderableColumns],
            ];
            $uiPatchProps['move_columns_first'] = [
                'type' => 'array',
                'description' => 'Column keys to move to the very beginning of the table (in the specified order), keeping all other columns in their existing relative order.',
                'minItems' => 1,
                'maxItems' => $maxOrder,
                'items' => ['type' => 'string', 'enum' => $this->orderableColumns],
            ];
            $uiPatchProps['move_columns_last'] = [
                'type' => 'array',
                'description' => 'Column keys to move to the very end of the table (in the specified order), keeping all other columns in their existing relative order.',
                'minItems' => 1,
                'maxItems' => $maxOrder,
                'items' => ['type' => 'string', 'enum' => $this->orderableColumns],
            ];
        }

        if (($this->columnLayoutCapabilities['pinning'] ?? false) && $this->pinnableColumns !== []) {
            $maxPin = count($this->pinnableColumns);
            $uiPatchProps['pin_left'] = [
                'type' => 'array',
                'description' => 'Pinnable column keys to pin to the left (start) edge of the table.',
                'minItems' => 1,
                'maxItems' => $maxPin,
                'items' => ['type' => 'string', 'enum' => $this->pinnableColumns],
            ];
            $uiPatchProps['pin_right'] = [
                'type' => 'array',
                'description' => 'Pinnable column keys to pin to the right (end) edge of the table.',
                'minItems' => 1,
                'maxItems' => $maxPin,
                'items' => ['type' => 'string', 'enum' => $this->pinnableColumns],
            ];
            $uiPatchProps['unpin_columns'] = [
                'type' => 'array',
                'description' => 'Pinnable column keys to unpin from either edge.',
                'minItems' => 1,
                'maxItems' => $maxPin,
                'items' => ['type' => 'string', 'enum' => $this->pinnableColumns],
            ];
        }

        if ($this->columnLayoutCapabilities['density'] ?? false) {
            $uiPatchProps['density'] = [
                'type' => ['string', 'null'],
                'description' => 'Table row density preset ("compact", "comfortable", or "spacious"), or null to leave unchanged.',
                'enum' => [...$densityValues, null],
            ];
        }

        if ($this->columnLayoutCapabilities['wrap'] ?? false) {
            $uiPatchProps['wrap'] = [
                'type' => ['string', 'null'],
                'description' => 'Table-wide cell text wrap mode ("truncate", "wrap", or "nowrap"), or null to leave unchanged.',
                'enum' => [...$wrapValues, null],
            ];

            $exposedColumnKeys = [];
            foreach ($this->columns as $col) {
                $colKey = is_string($col['key'] ?? null) ? $col['key'] : '';
                if ($colKey !== '') {
                    $exposedColumnKeys[] = $colKey;
                }
            }

            if ($exposedColumnKeys !== []) {
                $columnWrapProps = [];
                foreach ($exposedColumnKeys as $colKey) {
                    $columnWrapProps[$colKey] = [
                        'type' => 'string',
                        'enum' => $wrapValues,
                    ];
                }
                $uiPatchProps['column_wrap'] = [
                    'type' => ['object', 'null'],
                    'description' => 'Optional per-column text wrap overrides keyed by column key (e.g. {"notes": "wrap"}). Use only when the user names specific columns to wrap/truncate.',
                    'additionalProperties' => false,
                    'properties' => $columnWrapProps,
                ];
            }
        }

        if ($uiPatchProps !== []) {
            $uiPatchProps['reset_layout'] = [
                'type' => 'boolean',
                'description' => 'Set true ONLY when the user asks to reset column order, pinning, density, or wrap back to table defaults.',
            ];
        }

        return $uiPatchProps;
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
