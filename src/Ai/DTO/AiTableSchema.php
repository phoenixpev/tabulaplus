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
     * @param  list<array<string, mixed>>  $viewModes
     * @param  list<int>  $perPageOptions
     * @param  list<array{key: string, label: string, hidden_by_default: bool}>  $toggleableColumns
     * @param  list<array{key: string, label: string, columns: list<string>}>  $columnSets
     * @param  array{ordering?: bool, pinning?: bool, density?: bool, wrap?: bool, resize?: bool}  $columnLayoutCapabilities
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
     * @param  list<string>  $allowedResponseLocales
     * @param  array<string, mixed>|null  $exportPrefillSchema
     * @param  array<string, mixed>|null  $schedulePrefillSchema
     * @param  array<string, mixed>|null  $alertPrefillSchema
     * @param  array<string, array<string, array<string, mixed>>>  $viewOptionSchemas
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
        public bool $columnVisibilityEnabled = false,
        public array $toggleableColumns = [],
        public array $columnSets = [],
        public bool $columnLayoutEnabled = false,
        public array $columnLayoutCapabilities = [
            'ordering' => false,
            'pinning' => false,
            'density' => false,
            'wrap' => false,
            'resize' => false,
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
        public bool $multiLanguageEnabled = false,
        public string $responseLocaleMode = 'table_locale',
        public array $allowedResponseLocales = [],
        public string $tableDirection = 'ltr',
        public ?array $exportPrefillSchema = null,
        public ?array $schedulePrefillSchema = null,
        public ?array $alertPrefillSchema = null,
        public bool $viewNavigationEnabled = false,
        public array $viewOptionSchemas = [],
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
        public bool $unitGroundingEnabled = false,
        public bool $valueHintsEnabled = false,
        public bool $clarificationChipsEnabled = false,
        public int $maxClarifications = 3,
        public float $clarificationConfidenceThreshold = 0.6,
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
            columnVisibilityEnabled: $this->columnVisibilityEnabled,
            toggleableColumns: $this->toggleableColumns,
            columnSets: $this->columnSets,
            columnLayoutEnabled: $this->columnLayoutEnabled,
            columnLayoutCapabilities: $this->columnLayoutCapabilities,
            orderableColumns: $this->orderableColumns,
            pinnableColumns: $this->pinnableColumns,
            defaultDensity: $this->defaultDensity,
            defaultWrapMode: $this->defaultWrapMode,
            pinRowsEnabled: $this->pinRowsEnabled,
            maxPinRows: $this->maxPinRows,
            queryEnabled: $enabled,
            compareRowsEnabled: $this->compareRowsEnabled,
            compareRowsMin: $this->compareRowsMin,
            compareRowsMax: $this->compareRowsMax,
            compareColumns: $this->compareColumns,
            compareDefaultHighlightDifferencesOnly: $this->compareDefaultHighlightDifferencesOnly,
            formulaSchema: $this->formulaSchema,
            multiLanguageEnabled: $this->multiLanguageEnabled,
            responseLocaleMode: $this->responseLocaleMode,
            allowedResponseLocales: $this->allowedResponseLocales,
            tableDirection: $this->tableDirection,
            exportPrefillSchema: $this->exportPrefillSchema,
            schedulePrefillSchema: $this->schedulePrefillSchema,
            alertPrefillSchema: $this->alertPrefillSchema,
            viewNavigationEnabled: $this->viewNavigationEnabled,
            viewOptionSchemas: $this->viewOptionSchemas,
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
            unitGroundingEnabled: $this->unitGroundingEnabled,
            valueHintsEnabled: $this->valueHintsEnabled,
            clarificationChipsEnabled: $this->clarificationChipsEnabled,
            maxClarifications: $this->maxClarifications,
            clarificationConfidenceThreshold: $this->clarificationConfidenceThreshold,
        );
    }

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

        if ($this->rowDrillDownEnabled) {
            $data['row_drill_down'] = [
                'can_open_detail' => $this->canOpenDetail,
                'can_focus_link_bus' => $this->canFocusLinkBus,
                'presentation' => $this->detailPresentation,
                'detail_tabs' => $this->detailTabs,
                'sub_tables' => $this->subTables,
                'linked_tables' => $this->linkedTables,
            ];
        }

        if ($this->chartComposerEnabled) {
            $data['chart_composer_enabled'] = true;
            $data['chart_dimensions'] = $this->chartDimensions;
            $data['chart_metrics'] = $this->chartMetrics;
            $data['allowed_chart_types'] = $this->allowedChartTypes;
            $data['max_chart_buckets'] = $this->maxChartBuckets;
            $data['allow_series_breakdown'] = $this->allowSeriesBreakdown;
        }

        if ($this->unitGroundingEnabled) {
            $data['unit_grounding_enabled'] = true;
        }

        if ($this->valueHintsEnabled) {
            $data['value_hints_enabled'] = true;
        }

        if ($this->clarificationChipsEnabled) {
            $data['clarification_chips_enabled'] = true;
            $data['max_clarifications'] = $this->maxClarifications;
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
        $proposedStateProps = $this->buildStatePatchProperties(
            includeDateWindow: true,
            includeViewNavigation: $this->viewNavigationEnabled,
            includePresentationFields: true,
        );

        $visibilityUiProps = $this->queryEnabled ? $this->buildVisibilityUiPatchJsonProperties() : [];
        $layoutUiProps = $this->queryEnabled ? $this->buildLayoutUiPatchJsonProperties() : [];
        $uiPatchProps = array_merge($visibilityUiProps, $layoutUiProps);

        $supportsChartProposal = $this->chartComposerEnabled
            && $this->chartDimensions !== []
            && $this->allowedChartTypes !== [];

        $proposedStateSchema = $this->queryEnabled
            ? $this->toProposedStateJsonSchema()
            : [
                'type' => 'object',
                'description' => 'Query state changes are disabled for this table; always emit an empty object {}.',
                'additionalProperties' => false,
                'properties' => new stdClass,
            ];

        $rootRequired = ['explanation', 'proposed_state'];

        if ($this->pinRowsEnabled && ! $this->queryEnabled && ! $this->rowDrillDownEnabled) {
            $rootRequired[] = 'row_pinning';
        }

        if ($this->rowDrillDownEnabled && ! $this->queryEnabled && ! $this->pinRowsEnabled) {
            $rootRequired[] = 'row_drill_down';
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

        if ($this->clarificationChipsEnabled) {
            $maxClarifications = max(1, min(3, $this->maxClarifications));
            $rootProperties['clarifications'] = [
                'type' => 'array',
                'description' => 'Optional clarification chips. Emit ONLY when the prompt is genuinely ambiguous '
                    .'(e.g. whether a money value is in minor or major units, which of two similar columns, or the unit of a bare number). '
                    ."Ask at most {$maxClarifications} short questions, each with 2..4 mutually exclusive options. "
                    .'Use state_patch with schema-allowed keys for a concrete interpretation and/or prompt_patch (<=120 chars) to add resolution detail. '
                    .'Leave [] when the request is unambiguous, and NEVER ask for data already present in the schema.',
                'items' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['question', 'options'],
                    'properties' => [
                        'question' => ['type' => 'string', 'maxLength' => 160],
                        'options' => [
                            'type' => 'array',
                            'minItems' => 2,
                            'maxItems' => 4,
                            'items' => [
                                'type' => 'object',
                                'additionalProperties' => false,
                                'required' => ['label'],
                                'properties' => [
                                    'label' => ['type' => 'string', 'maxLength' => 60],
                                    'prompt_patch' => ['type' => ['string', 'null'], 'maxLength' => 120],
                                    'state_patch' => [
                                        'type' => ['object', 'null'],
                                        'description' => 'Optional concrete query-state delta using the same keys as proposed_state.',
                                        'additionalProperties' => false,
                                        'properties' => $proposedStateProps === [] ? new stdClass : $proposedStateProps,
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ];
        }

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
            $rootRequired[] = 'response_locale';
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
     * Generate a strict Draft 2020-12 JSON Schema for a TableQueryState patch object.
     *
     * @return array<string, mixed>
     */
    public function toProposedStateJsonSchema(): array
    {
        $props = $this->buildStatePatchProperties(
            includeDateWindow: true,
            includeViewNavigation: $this->viewNavigationEnabled,
            includePresentationFields: true,
        );

        $visibilityUiProps = $this->queryEnabled ? $this->buildVisibilityUiPatchJsonProperties() : [];
        $layoutUiProps = $this->queryEnabled ? $this->buildLayoutUiPatchJsonProperties() : [];

        $supportsChartProposal = $this->chartComposerEnabled
            && $this->chartDimensions !== []
            && $this->allowedChartTypes !== [];

        $description = $supportsChartProposal
            ? 'Target table state patch (filters, sort, search, tab, group_by, mode, date_*, per_page). May be {} for chart-only requests; populate filters/date window/group_by alongside chart_proposal when the prompt asks for both.'
            : 'Target table state patch implementing every filter, sort, search, tab, group_by, mode, or per_page mentioned in explanation; in merge mode, include only fields requested by the user.';

        if ($visibilityUiProps !== [] && $layoutUiProps !== []) {
            $description .= ' For pure column-visibility, ColumnSet, or layout-only prompts (column order, pinning, density, text wrap, or layout reset), leave proposed_state empty ({}) and populate ui_patch.';
        } elseif ($visibilityUiProps !== []) {
            $description .= ' For pure column-visibility or ColumnSet requests, leave proposed_state empty ({}) and populate ui_patch.';
        } elseif ($layoutUiProps !== []) {
            $description .= ' For layout-only prompts (column order, pinning, density, text wrap, or layout reset), leave proposed_state as {} and populate ui_patch.';
        }

        return [
            'type' => 'object',
            'description' => $description,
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
    public function toSavedViewOutputJsonSchema(AiSavedViewContext $context, ?AiFormattingSchema $formattingSchema = null): array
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

        if ($context->allowFormattingRules && $formattingSchema !== null) {
            $formattingMax = max(1, $context->formattingMaxRules);
            $formattingOutput = $formattingSchema->toOutputJsonSchema($formattingMax);
            $properties['formatting_rules'] = [
                'type' => ['array', 'null'],
                'maxItems' => $formattingMax,
                'items' => $formattingOutput['properties']['proposed_rules']['items'],
            ];
            $properties['formatting_merge_mode'] = [
                'type' => ['string', 'null'],
                'enum' => ['merge', 'replace', null],
            ];
        }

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

        $compareProps['date_start'] = $proposedStateProps['date_start'] ?? [
            'type' => ['string', 'null'],
            'format' => 'date',
        ];
        $compareProps['date_end'] = $proposedStateProps['date_end'] ?? [
            'type' => ['string', 'null'],
            'format' => 'date',
        ];
        $compareProps['date_period'] = $proposedStateProps['date_period'] ?? [
            'type' => ['string', 'null'],
            'enum' => [...DateWindowResolver::PERIODS, null],
        ];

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

        if ($this->columnLayoutCapabilities['resize'] ?? false) {
            $widthProps = [];

            foreach ($this->columns as $col) {
                $colKey = is_string($col['key'] ?? null) ? $col['key'] : '';

                if ($colKey === '' || ($col['resizable'] ?? true) === false) {
                    continue;
                }

                $parsedMin = self::parseNumericPx($col['min_width'] ?? null);
                $parsedMax = self::parseNumericPx($col['max_width'] ?? null);
                $minPx = max(40, $parsedMin ?? 40);
                $maxPx = min(1200, $parsedMax ?? 1200);
                $maxPx = max($minPx, $maxPx);

                $widthProps[$colKey] = [
                    'type' => 'number',
                    'minimum' => $minPx,
                    'maximum' => $maxPx,
                ];
            }

            if ($widthProps !== []) {
                $uiPatchProps['column_widths'] = [
                    'type' => 'object',
                    'description' => 'Per-column pixel widths keyed by column key. Omit columns the user did not resize.',
                    'additionalProperties' => false,
                    'properties' => $widthProps,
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

    public static function parseNumericPx(mixed $raw): ?int
    {
        if (is_int($raw)) {
            return $raw > 0 ? $raw : null;
        }

        if (is_float($raw)) {
            return is_finite($raw) && $raw > 0 ? (int) round($raw) : null;
        }

        if (! is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);

        if ($trimmed === '' || preg_match('/^(\d+(?:\.\d+)?)(?:px)?$/i', $trimmed, $matches) !== 1) {
            return null;
        }

        $parsed = (float) $matches[1];

        return is_finite($parsed) && $parsed > 0 ? (int) round($parsed) : null;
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
        return $this->buildStatePatchProperties(
            includeDateWindow: true,
            includeViewNavigation: false,
            includePresentationFields: $includePresentationFields,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function buildStatePatchProperties(
        bool $includeDateWindow,
        bool $includeViewNavigation = false,
        bool $includePresentationFields = true,
    ): array {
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

        if ($includePresentationFields && $includeViewNavigation && $this->viewOptionSchemas !== []) {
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
            'type' => ($this->queryEnabled || $this->pinRowsEnabled) ? ['object', 'null'] : 'object',
            'description' => 'Optional target-row rule to open a single matching row detail panel/sub-table and/or focus it on the cross-table link bus. Emit null when the user is only filtering/sorting the grid. NEVER invent row IDs or keys; identify the target row strictly via filter_state, search, sort, tab, filter_presets, and date fields.',
            'additionalProperties' => false,
            'required' => ['action'],
            'properties' => $drillDownProps,
        ];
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
