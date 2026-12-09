<?php

declare(strict_types=1);

namespace Tabula\Query;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Tabula\AbstractTable;
use Tabula\Actions\Action;
use Tabula\Actions\ActionGroup;
use Tabula\Actions\QuickCreateConfig;
use Tabula\Actions\SelectionConfig;
use Tabula\Ai\AiActionCatalogBuilder;
use Tabula\Ai\AiChartCapabilityGate;
use Tabula\Ai\AiCompareRowsSettingsResolver;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\Bridges\AiApprovalBridge;
use Tabula\Ai\ConditionalFormattingBridge;
use Tabula\Ai\Formulas\AiFormulaBridge;
use Tabula\Ai\Prompts\AiPromptLibraryManager;
use Tabula\Ai\Prompts\Stores\DatabaseAiPromptLibraryStore;
use Tabula\Ai\Prompts\Stores\PromptStoreSupport;
use Tabula\Broadcasting\TableBroadcastHelper;
use Tabula\Charts\ChartSeries;
use Tabula\Columns\Column;
use Tabula\Columns\ColumnGroup;
use Tabula\Columns\ColumnSet;
use Tabula\Columns\ComputedColumn;
use Tabula\Components\CellComponent;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\ComponentInteraction;
use Tabula\Components\ExpandableRow;
use Tabula\Components\RowComponent;
use Tabula\Contracts\ProvidesFormulaBridgeConfig;
use Tabula\Contracts\RowKeyEncoder;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Enums\ActionType;
use Tabula\Enums\ActionVariant;
use Tabula\Enums\ChartType;
use Tabula\Enums\ExpandMode;
use Tabula\Enums\PaginationMode;
use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\Filters\Filter;
use Tabula\Filters\FilterPreset;
use Tabula\Filters\QueryBuilderFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Grouping\RowGroup;
use Tabula\Routing\SubTableScopeToken;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\PolicyResolver;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\Security\RowLockManager;
use Tabula\Snapshots\SnapshotManager;
use Tabula\Support\ContainerConfig;
use Tabula\Support\ScalarNormalizer;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\TabulaManager;
use Tabula\Views\ColumnPreferences;
use Tabula\Views\Modes\TableView;
use Tabula\Views\Modes\TableViewMode;
use Throwable;
use WeakMap;

/**
 * Serializes table schema, dynamic state, encrypted row keys, pagination metadata, and endpoints into the frozen v1 wire envelope.
 */
final class TablePayloadSerializer
{
    /** @var WeakMap<Request, array<string, array{schema: array<string, mixed>, hash: string, builder: TableBuilder}>>|null */
    private static ?WeakMap $schemaCache = null;

    public function __construct(
        private readonly RowKeyEncoderManager $rowKeyEncoders,
        private readonly TableRouteRegistry $routeRegistry,
        private readonly ?PreferenceManager $preferenceManager = null,
        private readonly ?SubTableScopeToken $scopeTokens = null,
        private readonly ?RowLockManager $rowLocks = null,
        private readonly ?AiCompareRowsSettingsResolver $compareSettingsResolver = null,
        private readonly ?AiActionCatalogBuilder $actionCatalogBuilder = null,
        private readonly ?ConditionalFormattingBridge $formattingBridge = null,
        private readonly ?SnapshotManager $snapshotManager = null,
        private readonly ?AiPromptLibraryManager $promptLibraryManager = null,
    ) {}

    public static function flushRequestCache(?Request $request = null): void
    {
        if (self::$schemaCache === null) {
            return;
        }

        if ($request === null) {
            self::$schemaCache = null;

            return;
        }

        unset(self::$schemaCache[$request]);
    }

    /**
     * @return array{
     *     contract_version: int,
     *     schema_hash: string,
     *     schema: array<string, mixed>|null,
     *     dynamic: array<string, mixed>,
     *     data: list<array<string, mixed>>,
     *     summaries: array<string, mixed>,
     *     groups: list<array<string, mixed>>,
     *     charts: array<string, mixed>,
     *     meta: array<string, mixed>,
     *     state: array<string, mixed>,
     *     endpoints: array<string, string|null>,
     *     debug: array<string, mixed>|null,
     * }
     */
    public function serialize(
        AbstractTable $table,
        TableConfig $config,
        TableQueryState $state,
        TableExecutionResult $execution,
        Request $request,
        bool $includeSchema = true,
    ): array {
        $builder = TableBuilder::resolve($table, $config, $request);

        $context = $execution->context;
        $resolvedSchema = $this->resolveSchemaAndHash(
            table: $table,
            config: $config,
            state: $state,
            request: $request,
            builder: $builder,
            visibleColumns: $context->visibleColumns,
            visibleFilters: $context->visibleFilters,
        );
        $schema = $resolvedSchema['schema'];
        $schemaHash = $resolvedSchema['hash'];

        $ifNoneMatch = $request->header('If-None-Match-Schema');

        if (is_string($ifNoneMatch) && trim($ifNoneMatch, "\" \t\n\r\0\x0B") === $schemaHash) {
            $includeSchema = false;
        }

        $data = $this->serializeRows(
            $table,
            $config,
            $builder,
            $context,
            $execution,
            $request,
            broadcastEnabled: $schema['broadcast'] !== null,
        );
        $dynamic = $this->buildDynamic($table, $config, $builder, $state, $execution, $context->visibleColumns, $context->visibleFilters, $request, $data);
        $endpoints = $this->routeRegistry->endpointsFor($table, $config, $request);
        $meta = $execution->result->toMetaArray();

        if (! array_key_exists('date_window', $meta)) {
            $activeMode = TableQueryEngine::resolveActiveViewMode($context);

            if ($activeMode !== null && $activeMode->isDatePaginated()) {
                $meta['date_window'] = DateWindowResolver::resolveMeta($context, $activeMode);
            }
        }

        if (! array_key_exists('grid_pagination', $meta) && $config->getPaginationMode() !== PaginationMode::None) {
            $gridPagination = TableQueryEngine::resolveGridPaginationMeta(
                $context,
                (int) ($meta['per_page'] ?? $state->perPage),
            );

            if ($gridPagination !== null) {
                $meta['grid_pagination'] = $gridPagination;
            }
        }

        return [
            'contract_version' => TabulaManager::CONTRACT_VERSION,
            'schema_hash' => $schemaHash,
            'schema' => $includeSchema ? $schema : null,
            'dynamic' => $dynamic,
            'data' => $data,
            'summaries' => $execution->summaries,
            'groups' => $execution->groups,
            'charts' => $execution->charts,
            'meta' => $meta,
            'state' => $state->toArray(),
            'endpoints' => $endpoints,
            'debug' => $execution->debug,
        ];
    }

    public function computeSchemaHash(
        AbstractTable $table,
        TableConfig $config,
        TableQueryState $state,
        Request $request,
    ): string {
        return $this->resolveSchemaAndHash($table, $config, $state, $request)['hash'];
    }

    /**
     * @param  list<Column<mixed>>|null  $visibleColumns
     * @param  list<Filter<Model>>|null  $visibleFilters
     * @return array{schema: array<string, mixed>, hash: string}
     */
    private function resolveSchemaAndHash(
        AbstractTable $table,
        TableConfig $config,
        TableQueryState $state,
        Request $request,
        ?TableBuilder $builder = null,
        ?array $visibleColumns = null,
        ?array $visibleFilters = null,
    ): array {
        self::$schemaCache ??= new WeakMap;

        $builder ??= TableBuilder::resolve($table, $config, $request);

        $visibleColumns ??= array_values(array_filter(
            $builder->columns(),
            static fn (Column $col): bool => $col->isVisible($request),
        ));
        $visibleFilters ??= array_values(array_filter(
            $builder->filters(),
            static fn (Filter $filter): bool => $filter->isVisible($request),
        ));

        $colSig = '';

        foreach ($visibleColumns as $col) {
            $colSig .= spl_object_id($col).',';
        }

        $filterSig = '';
        $hasActiveAsyncFilter = false;

        foreach ($visibleFilters as $filter) {
            $filterSig .= spl_object_id($filter).',';

            if (! $hasActiveAsyncFilter && $filter instanceof SelectFilter && $filter->isAsync()) {
                $submittedVal = $state->filters[$filter->getKey()] ?? null;

                if ($submittedVal !== null && $submittedVal !== '' && $submittedVal !== []) {
                    $hasActiveAsyncFilter = true;
                }
            }
        }

        $asyncFilterHash = $hasActiveAsyncFilter
            ? hash('sha256', json_encode($state->filters, JSON_THROW_ON_ERROR))
            : '';

        $cacheKey = implode("\0", [
            spl_object_id($this),
            spl_object_id($table),
            spl_object_id($config),
            spl_object_id($builder),
            (string) ($state->view ?? ''),
            $state->mode,
            (string) ($state->tab ?? ''),
            (string) ($state->groupBy ?? ''),
            $state->timezone,
            app()->getLocale(),
            $colSig,
            $filterSig,
            $asyncFilterHash,
        ]);

        $bucket = self::$schemaCache[$request] ?? [];

        if (isset($bucket[$cacheKey])) {
            return [
                'schema' => $bucket[$cacheKey]['schema'],
                'hash' => $bucket[$cacheKey]['hash'],
            ];
        }

        $schema = $this->buildSchema($table, $config, $builder, $state, $visibleColumns, $visibleFilters, $request);
        $hash = hash('sha256', json_encode($schema, JSON_THROW_ON_ERROR));

        $bucket = self::$schemaCache[$request] ?? [];
        $bucket[$cacheKey] = [
            'schema' => $schema,
            'hash' => $hash,
            'builder' => $builder,
        ];
        self::$schemaCache[$request] = $bucket;

        return [
            'schema' => $schema,
            'hash' => $hash,
        ];
    }

    /**
     * Strip all mutation endpoints, interactive actions, and sensitive MaskedTextCell columns for read-only public embeds.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function stripPayloadForEmbed(
        array $payload,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        ?string $embedGetUrl = null,
    ): array {
        $builder = TableBuilder::resolve($table, $config, $request);
        $sensitiveKeys = [];
        $sensitiveAttributes = [];
        $sensitiveChartKeys = [];

        if ($config->shouldEmbedStripSensitiveColumns()) {
            $targets = TableQueryEngine::resolveSensitiveColumnTargets($builder);
            $sensitiveKeys = $targets['keys'];
            $sensitiveAttributes = $targets['attributes'];

            if ($sensitiveAttributes !== []) {
                foreach ($builder->charts() as $chart) {
                    if (! $chart instanceof ChartSeries) {
                        continue;
                    }

                    if (TableQueryEngine::matchesSensitiveTarget($chart->getGroupColumn(), $sensitiveAttributes)
                        || TableQueryEngine::matchesSensitiveTarget($chart->getAggregateColumn(), $sensitiveAttributes)
                        || TableQueryEngine::matchesSensitiveTarget($chart->getJsonPath(), $sensitiveAttributes)) {
                        $sensitiveChartKeys[$chart->getKey()] = true;
                    }
                }
            }
        }

        if (is_array($payload['schema'] ?? null)) {
            $schema = $payload['schema'];

            if ($sensitiveKeys !== [] && is_array($schema['columns'] ?? null)) {
                $schema['columns'] = array_values(array_filter(
                    $schema['columns'],
                    static fn (mixed $col): bool => is_array($col) && ! isset($sensitiveKeys[(string) ($col['key'] ?? '')]),
                ));
            }

            if ($sensitiveKeys !== [] && is_array($schema['column_groups'] ?? null)) {
                $cleanedGroups = [];

                foreach ($schema['column_groups'] as $group) {
                    if (! is_array($group)) {
                        continue;
                    }

                    $groupCols = array_values(array_filter(
                        (array) ($group['columns'] ?? []),
                        static fn (mixed $k): bool => ! isset($sensitiveKeys[(string) $k]),
                    ));

                    if ($groupCols !== []) {
                        $group['columns'] = $groupCols;
                        $cleanedGroups[] = $group;
                    }
                }

                $schema['column_groups'] = $cleanedGroups;
            }

            if ($sensitiveKeys !== [] && is_array($schema['column_sets'] ?? null)) {
                foreach ($schema['column_sets'] as &$set) {
                    if (is_array($set) && is_array($set['columns'] ?? null)) {
                        $set['columns'] = array_values(array_filter(
                            $set['columns'],
                            static fn (mixed $k): bool => ! isset($sensitiveKeys[(string) $k]),
                        ));
                    }
                }
                unset($set);
            }

            if ($sensitiveAttributes !== [] && is_array($schema['group_by_options'] ?? null)) {
                $sensitiveGroupKeys = [];

                foreach ($builder->groupByOptions() as $group) {
                    if (! $group instanceof RowGroup) {
                        continue;
                    }

                    if (TableQueryEngine::matchesSensitiveTarget($group->getKey(), $sensitiveAttributes)
                        || TableQueryEngine::matchesSensitiveTarget($group->getColumn(), $sensitiveAttributes)
                        || TableQueryEngine::matchesSensitiveTarget($group->getJsonPath(), $sensitiveAttributes)) {
                        $sensitiveGroupKeys[$group->getKey()] = true;
                    }
                }

                $schema['group_by_options'] = array_values(array_filter(
                    $schema['group_by_options'],
                    static function (mixed $option) use ($sensitiveGroupKeys, $sensitiveAttributes): bool {
                        if (! is_array($option)) {
                            return false;
                        }

                        $optKey = (string) ($option['key'] ?? '');

                        return ! isset($sensitiveGroupKeys[$optKey])
                            && ! TableQueryEngine::matchesSensitiveTarget($optKey, $sensitiveAttributes);
                    },
                ));
            }

            if ($sensitiveAttributes !== [] && is_array($schema['filters'] ?? null)) {
                $filtersByKey = [];

                foreach ($builder->filters() as $filterObj) {
                    $filtersByKey[$filterObj->getKey()] = $filterObj;
                }

                $cleanedFilters = [];

                foreach ($schema['filters'] as $filterSchema) {
                    if (! is_array($filterSchema)) {
                        continue;
                    }

                    $fKey = (string) ($filterSchema['key'] ?? '');
                    $filterObj = $filtersByKey[$fKey] ?? null;

                    if ($filterObj instanceof QueryBuilderFilter) {
                        $allowedFieldKeys = [];

                        foreach ($filterObj->getFields() as $field) {
                            if (! TableQueryEngine::matchesSensitiveTarget($field->getKey(), $sensitiveAttributes)
                                && ! TableQueryEngine::matchesSensitiveTarget($field->getColumn(), $sensitiveAttributes)
                                && ! TableQueryEngine::matchesSensitiveTarget($field->getJsonPath(), $sensitiveAttributes)) {
                                $allowedFieldKeys[$field->getKey()] = true;
                            }
                        }

                        if (is_array($filterSchema['meta']['fields'] ?? null)) {
                            $filterSchema['meta']['fields'] = array_values(array_filter(
                                $filterSchema['meta']['fields'],
                                static fn (mixed $f): bool => is_array($f) && isset($allowedFieldKeys[(string) ($f['key'] ?? '')]),
                            ));
                        }

                        $cleanedFilters[] = $filterSchema;

                        continue;
                    }

                    if ($filterObj !== null) {
                        if (TableQueryEngine::matchesSensitiveTarget($filterObj->getKey(), $sensitiveAttributes)
                            || TableQueryEngine::matchesSensitiveTarget($filterObj->getColumn(), $sensitiveAttributes)
                            || TableQueryEngine::matchesSensitiveTarget($filterObj->getJsonPath(), $sensitiveAttributes)) {
                            continue;
                        }
                    } elseif (TableQueryEngine::matchesSensitiveTarget($fKey, $sensitiveAttributes)) {
                        continue;
                    }

                    $cleanedFilters[] = $filterSchema;
                }

                $schema['filters'] = $cleanedFilters;
            }

            if ($sensitiveChartKeys !== [] && array_key_exists('charts_enabled', $schema)) {
                $hasNonSensitiveChart = false;

                foreach ($builder->charts() as $chart) {
                    if ($chart instanceof ChartSeries && $chart->isAuthorized($request) && ! isset($sensitiveChartKeys[$chart->getKey()])) {
                        $hasNonSensitiveChart = true;

                        break;
                    }
                }

                $schema['charts_enabled'] = $hasNonSensitiveChart;
            }

            $schema['row_actions'] = [];
            $schema['row_actions_menu'] = [
                'enabled' => false,
                'label' => null,
                'trigger_style' => 'ellipsis',
            ];
            $schema['bulk_actions'] = [];
            $schema['header_actions'] = [];
            $schema['quick_create'] = null;
            $schema['exports'] = null;
            $schema['imports'] = null;
            $schema['locking'] = null;
            $schema['broadcast'] = null;
            $schema['command_palette'] = false;
            $schema['ai'] = null;

            if (array_key_exists('formulas', $schema)) {
                $schema['formulas'] = null;
            }

            if (is_array($schema['row_component'] ?? null)) {
                $schema['row_component']['interactions'] = [];
            }

            if (is_array($schema['view_modes'] ?? null)) {
                foreach ($schema['view_modes'] as &$mode) {
                    if (! is_array($mode) || ! is_array($mode['props'] ?? null)) {
                        continue;
                    }

                    $modeKey = $mode['key'] ?? null;

                    if (array_key_exists('can_move', $mode['props']) || $modeKey === 'kanban') {
                        $mode['props']['can_move'] = false;
                    }

                    if (array_key_exists('can_reschedule', $mode['props']) || $modeKey === 'calendar') {
                        $mode['props']['can_reschedule'] = false;
                    }
                }
                unset($mode);
            }

            $schema['selection'] = [
                'enabled' => false,
                'select_all_matching' => false,
                'pin_selected_rows' => false,
                'summaries' => [],
                'match_columns' => [],
                'match_reason' => null,
            ];

            if (is_array($schema['capabilities'] ?? null)) {
                $schema['capabilities'] = array_merge($schema['capabilities'], [
                    'row_expanding' => false,
                    'row_selection' => false,
                    'select_all_matching' => false,
                    'selection_summaries' => false,
                    'saved_views' => false,
                    'shared_views' => false,
                    'component_interactions' => false,
                    'precognition' => false,
                    'batch_cell_editing' => false,
                    'context_menu' => false,
                    'command_palette' => false,
                    'exports' => false,
                    'imports' => false,
                    'reorderable' => false,
                    'shareable_snapshots' => false,
                    'embed_read_only' => true,
                    'ai_query' => false,
                    'ai_summarize' => false,
                    'ai_import_assist' => false,
                    'ai_column_visibility' => false,
                    'ai_column_layout' => false,
                    'ai_pin_rows' => false,
                    'ai_compare_rows' => false,
                    'ai_actions' => false,
                    'ai_bulk_actions' => false,
                    'ai_batch_edits' => false,
                    'ai_conditional_formatting' => false,
                    'ai_formula_columns' => false,
                    'ai_saved_views' => false,
                    'ai_quick_create' => false,
                    'ai_export_prefill' => false,
                    'ai_schedule_prefill' => false,
                    'ai_alert_prefill' => false,
                    'ai_view_navigation' => false,
                    'ai_multi_turn' => false,
                    'ai_multi_language' => false,
                    'ai_outlier_investigation' => false,
                    'ai_what_if_simulation' => false,
                    'ai_row_drill_down' => false,
                    'ai_approval_triage' => false,
                    'ai_diagnostics' => false,
                    'ai_chart_composer' => false,
                    'ai_copyable_brief' => false,
                    'ai_voice_input' => false,
                    'ai_prompt_library' => false,
                ]);

                if (array_key_exists('formula_columns_manage', $schema['capabilities'])) {
                    $schema['capabilities']['formula_columns_manage'] = false;
                }
            }

            $payload['schema'] = $schema;
            $payload['schema_hash'] = hash('sha256', json_encode($schema, JSON_THROW_ON_ERROR));
        }

        if (is_array($payload['data'] ?? null)) {
            $cleanedRows = [];

            foreach ($payload['data'] as $row) {
                if (! is_array($row)) {
                    continue;
                }

                if ($sensitiveKeys !== []) {
                    foreach ($sensitiveKeys as $sKey => $_) {
                        unset(
                            $row['cells'][$sKey],
                            $row['_cell_meta'][$sKey],
                            $row['_interactions'][$sKey],
                            $row['_component_props'][$sKey],
                        );
                    }
                }

                if (is_array($row['_component_props']['_row'] ?? null)) {
                    unset($row['_component_props']['_row']['detail']);

                    if ($row['_component_props']['_row'] === []) {
                        unset($row['_component_props']['_row']);
                    }
                }

                $row['_expandable'] = false;
                $row['_actions'] = [];
                $row['_bulk_actions'] = [];
                $row['_action_meta'] = [];
                $row['_interactions'] = [];
                $row['_selectable'] = false;
                $row['_unselectable_reason'] = null;
                $row['_selection_cohort'] = [];
                $row['_locked_by'] = null;
                $row['_ref'] = null;
                $row['_version'] = null;
                $cleanedRows[] = $row;
            }

            $payload['data'] = $cleanedRows;
        }

        if ($sensitiveKeys !== [] && is_array($payload['summaries'] ?? null)) {
            foreach ($sensitiveKeys as $sKey => $_) {
                unset($payload['summaries'][$sKey]);
            }
        }

        if ($sensitiveKeys !== [] && is_array($payload['groups'] ?? null)) {
            foreach ($payload['groups'] as &$groupEntry) {
                if (! is_array($groupEntry)) {
                    continue;
                }

                foreach ($sensitiveKeys as $sKey => $_) {
                    if (is_array($groupEntry['summaries'] ?? null)) {
                        unset($groupEntry['summaries'][$sKey]);
                    }

                    if (is_array($groupEntry['subtotals'] ?? null)) {
                        unset($groupEntry['subtotals'][$sKey]);
                    }
                }
            }
            unset($groupEntry);
        }

        if ($sensitiveAttributes !== [] && is_array($payload['charts'] ?? null)) {
            foreach ($payload['charts'] as $chartKey => $chartData) {
                $strKey = (string) $chartKey;
                $meta = is_array($chartData) && is_array($chartData['meta'] ?? null) ? $chartData['meta'] : [];
                $groupBy = is_string($meta['group_by'] ?? null) ? $meta['group_by'] : null;
                $aggCol = is_string($meta['aggregate_column'] ?? null) ? $meta['aggregate_column'] : null;

                if (isset($sensitiveChartKeys[$strKey])
                    || isset($sensitiveKeys[$strKey])
                    || TableQueryEngine::matchesSensitiveTarget($groupBy, $sensitiveAttributes)
                    || TableQueryEngine::matchesSensitiveTarget($aggCol, $sensitiveAttributes)) {
                    unset($payload['charts'][$chartKey]);
                }
            }
        }

        if (is_array($payload['dynamic'] ?? null)) {
            $payload['dynamic']['views'] = [];
            $payload['dynamic']['client_storage_scope'] = null;
            $payload['dynamic']['deep_link'] = null;
            $payload['dynamic']['tab_counts'] = $payload['dynamic']['tab_counts'] ?? [];
            unset($payload['dynamic']['saved_views']);

            if (is_array($payload['dynamic']['prefill'] ?? null)) {
                $rowsPrefilled = ($payload['dynamic']['prefill']['rows_prefilled'] ?? false) === true;
                $payload['dynamic']['prefill'] = $rowsPrefilled
                    ? [
                        'selected_keys' => [],
                        'selection_cohort' => null,
                        'quick_create' => [],
                        'draft_edits' => [],
                        'rows_prefilled' => true,
                    ]
                    : null;
            }

            if ($sensitiveKeys !== [] && is_array($payload['dynamic']['preferences']['columns'] ?? null)) {
                $cols = $payload['dynamic']['preferences']['columns'];

                if (is_array($cols['visible'] ?? null)) {
                    $cols['visible'] = array_values(array_filter(
                        $cols['visible'],
                        static fn (mixed $k): bool => ! isset($sensitiveKeys[(string) $k]),
                    ));
                }

                if (is_array($cols['order'] ?? null)) {
                    $cols['order'] = array_values(array_filter(
                        $cols['order'],
                        static fn (mixed $k): bool => ! isset($sensitiveKeys[(string) $k]),
                    ));
                }

                if (is_array($cols['pinned'] ?? null)) {
                    foreach (['left', 'right'] as $side) {
                        if (is_array($cols['pinned'][$side] ?? null)) {
                            $cols['pinned'][$side] = array_values(array_filter(
                                $cols['pinned'][$side],
                                static fn (mixed $k): bool => ! isset($sensitiveKeys[(string) $k]),
                            ));
                        }
                    }
                }

                if (is_array($cols['widths'] ?? null)) {
                    foreach ($sensitiveKeys as $sKey => $_) {
                        unset($cols['widths'][$sKey]);
                    }
                }

                $payload['dynamic']['preferences']['columns'] = $cols;
            }
        }

        $payload['endpoints'] = [
            'page' => null,
            'get' => $embedGetUrl ?? '',
            'set' => null,
            'action' => null,
            'action_modal' => null,
            'action_status' => null,
            'export' => null,
            'import_template' => null,
            'import_preview' => null,
            'import' => null,
            'filter_options' => null,
            'row_details' => null,
            'scoped' => null,
            'ai_query' => null,
            'ai_chart_resolve' => null,
            'ai_summarize' => null,
            'ai_import_assist' => null,
            'ai_action_propose' => null,
            'ai_action_items' => null,
            'ai_batch_edits' => null,
            'ai_conditional_formatting' => null,
            'ai_formula' => null,
            'ai_saved_views' => null,
            'ai_quick_create' => null,
            'ai_investigate' => null,
            'ai_what_if' => null,
            'ai_approval_triage' => null,
            'ai_diagnose' => null,
            'ai_prompts' => null,
            'ai_prompt_item' => null,
        ];

        return $payload;
    }

    /**
     * Serialize a single model/row into the frozen TableRow envelope.
     *
     * @return array<string, mixed>
     */
    public function serializeRow(
        AbstractTable $table,
        TableConfig $config,
        mixed $row,
        Request $request,
        ?TableQueryContext $context = null,
    ): array {
        $builder = TableBuilder::resolve($table, $config, $request);
        $visibleColumns = $context?->visibleColumns ?? array_values(array_filter(
            $builder->columns(),
            static fn (Column $col): bool => $col->isVisible($request),
        ));

        $timezone = $context?->state->timezone ?? $config->resolveTimezone($request);
        $now = $context?->state->now ?? CarbonImmutable::now('UTC')->toIso8601ZuluString();

        $queryContext = $context ?? new TableQueryContext(
            table: $table,
            config: $config,
            state: new TableQueryState(now: $now, timezone: $timezone),
            request: $request,
            visibleColumns: $visibleColumns,
            visibleFilters: [],
            endpoint: 'set',
        );

        $rowActions = $this->flattenAuthorizedActions($builder->rowActions(), $request);
        $bulkActions = $this->flattenAuthorizedActions($builder->bulkActions(), $request);
        $rowCtx = $this->buildRowContext(
            table: $table,
            config: $config,
            builder: $builder,
            context: $queryContext,
            request: $request,
            rowActions: $rowActions,
            bulkActions: $bulkActions,
            actionAuthManyMaps: [],
            interactionAuthManyMaps: [],
            rowComponent: $table->rowComponent(),
        );

        return $this->serializeSingleRow(
            table: $table,
            config: $config,
            context: $queryContext,
            row: $row,
            request: $request,
            rowCtx: $rowCtx,
        );
    }

    /**
     * Batch-serialize an ordered iterable of row models using a single hoisted context and lock batch.
     *
     * @param  iterable<mixed>  $models
     * @param  array<string, array{user_id: string|int, name: string, expires_at: string}|null>|null  $rowLockMap
     * @return list<array<string, mixed>>
     */
    public function serializeRowModels(
        AbstractTable $table,
        TableConfig $config,
        TableQueryState $state,
        iterable $models,
        Request $request,
        ?TableBuilder $builder = null,
        ?array $rowLockMap = null,
        bool $includeEagerDetails = true,
    ): array {
        $pageModels = $models instanceof Collection ? $models : Collection::make($models);

        if ($pageModels->isEmpty()) {
            return [];
        }

        $builder ??= TableBuilder::resolve($table, $config, $request);
        $visibleColumns = array_values(array_filter(
            $builder->columns(),
            static fn (Column $col): bool => $col->isVisible($request),
        ));

        $context = new TableQueryContext(
            table: $table,
            config: $config,
            state: $state,
            request: $request,
            visibleColumns: $visibleColumns,
            visibleFilters: [],
            endpoint: 'set',
        );

        return $this->serializeBatchRows(
            $table,
            $config,
            $builder,
            $context,
            $pageModels,
            $request,
            rowLockMap: $rowLockMap,
            includeEagerDetails: $includeEagerDetails,
        );
    }

    public function resolveRowVersion(TableConfig $config, mixed $row): ?string
    {
        return $this->resolveRowVersionFromColumn($config->getVersionColumn(), $row);
    }

    private function resolveRowVersionFromColumn(?string $versionColumn, mixed $row): ?string
    {
        if ($versionColumn === null) {
            return null;
        }

        $rawVersion = data_get($row, $versionColumn);

        if ($rawVersion instanceof DateTimeInterface) {
            return CarbonImmutable::instance($rawVersion)->utc()->toIso8601String();
        }

        if ($rawVersion !== null) {
            return (string) $rawVersion;
        }

        return null;
    }

    /**
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  list<Filter<Model>>  $visibleFilters
     * @return array<string, mixed>
     */
    private function buildSchema(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        TableQueryState $state,
        array $visibleColumns,
        array $visibleFilters,
        Request $request,
    ): array {
        $searchConfig = $table->search();
        $rowComponent = $table->rowComponent();

        $hasInteractions = $rowComponent !== null && $rowComponent->interactions() !== [];
        $columnSchemas = [];
        $visibleColumnKeys = [];

        foreach ($visibleColumns as $column) {
            $visibleColumnKeys[] = $column->getKey();
            $columnSchemas[] = $column->toSchema($request);

            if ($column->getComponent()->interactions() !== []) {
                $hasInteractions = true;
            }
        }

        $filterSchemas = [];

        foreach ($visibleFilters as $filter) {
            $filterSchema = $filter->toSchema($request);

            if ($filter instanceof SelectFilter && $filter->isAsync()) {
                $submittedVal = $state->filters[$filter->getKey()] ?? null;

                if ($submittedVal !== null && $submittedVal !== '' && $submittedVal !== []) {
                    $selectedValues = is_array($submittedVal) ? array_values($submittedVal) : [$submittedVal];
                    $filterSchema['options'] = $filter->resolveSelected($selectedValues, $request, $table, $state->filters);
                }
            }

            $filterSchemas[] = $filterSchema;
        }

        $locale = app()->getLocale();
        $primaryLocale = strtolower(explode('_', str_replace('-', '_', $locale))[0]);
        $rtlLocales = $this->resolveRtlLocales();

        $selectionConfig = $config->getSelectionConfig();
        $bulkActionItems = $builder->bulkActions();
        $rowSelectionEnabled = $this->isRowSelectionEnabled($config, $selectionConfig, $bulkActionItems);
        $selectAllMatchingEnabled = $this->isSelectAllMatchingEnabled($config, $selectionConfig);
        $selectionSummaryKeys = array_keys($config->getSelectionSummaries());

        $selectionSchema = $selectionConfig !== null
            ? $selectionConfig->toSchema($rowSelectionEnabled, $selectAllMatchingEnabled, $selectionSummaryKeys)
            : [
                'enabled' => $rowSelectionEnabled,
                'select_all_matching' => $selectAllMatchingEnabled,
                'pin_selected_rows' => $this->resolveDefaultPinSelectedRows(),
                'summaries' => $selectionSummaryKeys,
                'match_columns' => [],
                'match_reason' => null,
            ];

        $rowComponentInteractions = $rowComponent !== null
            ? array_map(
                static fn (mixed $interaction): mixed => $interaction instanceof ComponentInteraction
                    ? $interaction->toSchema()
                    : $interaction,
                $rowComponent->interactions(),
            )
            : [];

        $emptyStateSchema = $table->emptyState()?->toSchema($request, $table, $config) ?? [
            'heading' => trans('tabula::tabula.empty.heading'),
            'description' => trans('tabula::tabula.empty.description'),
            'icon' => 'inbox',
            'action' => null,
            'filtered_heading' => trans('tabula::tabula.empty.filtered_heading'),
            'filtered_description' => trans('tabula::tabula.empty.filtered_description'),
        ];

        $preferenceManager = $this->resolvePreferenceManager();
        $effectivePreferenceDriver = $preferenceManager->resolveEffectiveDriverName($config, $request);
        $savedViewsEnabled = $config->allowsSavedViews() && $effectivePreferenceDriver !== 'null';
        $sharedViewsEnabled = $config->allowsSharedViews()
            && $effectivePreferenceDriver !== 'null'
            && $effectivePreferenceDriver !== 'client'
            && $request->user() !== null;

        $exportConfig = $table->export();
        $exportsEnabled = $exportConfig !== null && PolicyResolver::authorizeExport($exportConfig, $table, $config, $request);

        $importConfig = $table->import();
        $importsEnabled = $importConfig !== null && PolicyResolver::authorizeImport($importConfig, $table, $config, $request);

        $quickCreateConfig = $table->quickCreate();
        $quickCreateAuthorized = $quickCreateConfig instanceof QuickCreateConfig
            && PolicyResolver::authorizeQuickCreate($quickCreateConfig, $table, $config, $request);
        $quickCreateSchema = $quickCreateAuthorized ? $quickCreateConfig->toSchema($request) : null;

        $shareableSnapshotsEnabled = $config->allowsShareableSnapshots()
            && PolicyResolver::authorizeShareableSnapshot($table, $config, $request)
            && $this->resolveSnapshotManager()->isStoreAvailable();

        $aiConfig = $config->getAiConfig();
        $aiQueryEnabled = false;
        $aiSummarizeEnabled = false;
        $aiImportAssistEnabled = false;
        $aiColumnVisibilityEnabled = false;
        $aiColumnLayoutEnabled = false;
        $aiPinRowsEnabled = false;
        $aiCompareRowsEnabled = false;
        $compareSettings = null;
        $aiActionsEnabled = false;
        $aiBulkActionsEnabled = false;
        $aiBatchEditsEnabled = false;
        $aiConditionalFormattingEnabled = false;
        $aiFormulaEnabled = false;
        $aiSavedViewsEnabled = false;
        $aiQuickCreateEnabled = false;
        $aiExportPrefillEnabled = false;
        $aiSchedulePrefillEnabled = false;
        $aiAlertPrefillEnabled = false;
        $aiViewNavigationEnabled = false;
        $aiMultiTurnEnabled = false;
        $aiMultiLanguageEnabled = false;
        $aiOutlierInvestigationEnabled = false;
        $aiWhatIfEnabled = false;
        $aiRowDrillDownCapability = false;
        $aiApprovalTriageEnabled = false;
        $aiDiagnosticsEnabled = false;
        $aiChartComposerEnabled = false;
        $aiCopyableBriefEnabled = false;
        $aiVoiceInputEnabled = false;
        $aiPromptLibraryEnabled = false;
        $aiSchema = null;

        $formattingBridge = $this->formattingBridge ?? new ConditionalFormattingBridge;
        $conditionalFormattingEnabled = $formattingBridge->isFeaturePresent()
            && $formattingBridge->allowsConditionalFormatting($config);

        $formulaBridgeConfig = null;
        $hasNativeFormula = method_exists($builder, 'formulaColumnsConfig') || method_exists($config, 'getFormulaColumnsConfig');
        $hasPluginBridge = false;

        if (! $hasNativeFormula) {
            foreach ($config->getPlugins() as $plugin) {
                if ($plugin instanceof ProvidesFormulaBridgeConfig) {
                    $hasPluginBridge = true;

                    break;
                }
            }
        }

        if ($hasNativeFormula || $hasPluginBridge) {
            $formulaBridgeConfig = Container::getInstance()->make(AiFormulaBridge::class)->resolveConfig($table, $config, $request);
        }

        if ($aiConfig instanceof AiConfig) {
            $aiQueryEnabled = $aiConfig->allowsQuery() && PolicyResolver::authorizeAi($aiConfig, 'query', $table, $config, $request);
            $aiSummarizeEnabled = $aiConfig->allowsSummarize() && PolicyResolver::authorizeAi($aiConfig, 'summarize', $table, $config, $request);
            $aiImportAssistEnabled = $importsEnabled && $aiConfig->allowsImportAssist() && PolicyResolver::authorizeAi($aiConfig, 'import_assist', $table, $config, $request);
            $aiColumnVisibilityEnabled = $aiQueryEnabled && $aiConfig->allowsColumnVisibility() && $config->allowsColumnVisibility();
            $aiColumnLayoutEnabled = $aiQueryEnabled
                && $aiConfig->allowsColumnLayout()
                && ($config->allowsColumnOrdering() || $config->allowsColumnPinning() || $config->allowsDensityToggle() || $config->allowsWrapToggle());
            $aiPinRowsEnabled = $config->allowsRowPinning() && $aiConfig->allowsPinRows() && PolicyResolver::authorizeAi($aiConfig, 'pin_rows', $table, $config, $request);

            if ($aiConfig->allowsCompareRows()) {
                $resolver = $this->compareSettingsResolver ?? new AiCompareRowsSettingsResolver;
                $compareSettings = $resolver->resolve($table, $config, $request, $builder);
                $aiCompareRowsEnabled = $compareSettings !== null
                    && PolicyResolver::authorizeAi($aiConfig, 'compare_rows', $table, $config, $request);

                if (! $aiCompareRowsEnabled) {
                    $compareSettings = null;
                }
            }

            $aiBatchEditsEnabled = $config->allowsBatchCellEditing()
                && $aiConfig->allowsBatchEdits()
                && PolicyResolver::authorizeAi($aiConfig, 'batch_edits', $table, $config, $request);

            if ($table->dataSource() === null) {
                $catalogBuilder = $this->actionCatalogBuilder ?? new AiActionCatalogBuilder;
                $aiActionsEnabled = $aiConfig->allowsActions()
                    && $catalogBuilder->hasAnyCallableAction($table, $config, $aiConfig, $request, 'row');
                $aiBulkActionsEnabled = $aiConfig->allowsBulkActions()
                    && $catalogBuilder->hasAnyCallableAction($table, $config, $aiConfig, $request, 'bulk');
            }

            $aiConditionalFormattingEnabled = $conditionalFormattingEnabled
                && $formattingBridge->canManageConditionalFormatting($config, $request)
                && $aiConfig->allowsConditionalFormatting()
                && PolicyResolver::authorizeAi($aiConfig, 'conditional_formatting', $table, $config, $request);
            $aiFormulaEnabled = $formulaBridgeConfig !== null
                && $formulaBridgeConfig->authorizedToManage
                && $aiConfig->allowsFormulaColumns()
                && PolicyResolver::authorizeAi($aiConfig, 'formula_columns', $table, $config, $request);
            $aiSavedViewsEnabled = $aiConfig->allowsSavedViews() && PolicyResolver::authorizeAi($aiConfig, 'saved_views', $table, $config, $request);

            if ($aiConfig->allowsQuickCreate()
                && $quickCreateAuthorized
                && $quickCreateConfig->getFields() !== []
                && PolicyResolver::authorizeAi($aiConfig, 'quick_create', $table, $config, $request)
            ) {
                $container = Container::getInstance();
                $sanitizer = $container->bound(AiSchemaSanitizer::class)
                    ? $container->make(AiSchemaSanitizer::class)
                    : new AiSchemaSanitizer;
                $aiQuickCreateEnabled = $sanitizer->buildQuickCreateSchema($table, $config, $quickCreateConfig, $aiConfig, $request)->fields !== [];
            }

            $aiExportPrefillEnabled = $exportsEnabled && $aiConfig->allowsExportPrefill() && PolicyResolver::authorizeAi($aiConfig, 'export_prefill', $table, $config, $request);
            $aiSchedulePrefillEnabled = $exportsEnabled && $aiConfig->allowsSchedulePrefill() && PolicyResolver::authorizeAi($aiConfig, 'schedule_prefill', $table, $config, $request);
            $aiAlertPrefillEnabled = $aiConfig->allowsAlertPrefill() && PolicyResolver::authorizeAi($aiConfig, 'alert_prefill', $table, $config, $request);
            $aiViewNavigationEnabled = $aiQueryEnabled && $aiConfig->allowsViewNavigation();
            $aiMultiTurnEnabled = $aiQueryEnabled && $aiConfig->allowsMultiTurn();
            $aiOutlierInvestigationEnabled = $aiConfig->allowsOutlierInvestigation() && PolicyResolver::authorizeAi($aiConfig, 'outlier_investigation', $table, $config, $request);
            $aiWhatIfEnabled = $aiConfig->allowsWhatIfSimulation() && PolicyResolver::authorizeAi($aiConfig, 'what_if_simulation', $table, $config, $request);

            $aiDiagnosticsEnabled = $aiConfig->allowsDiagnostics() && PolicyResolver::authorizeAi($aiConfig, 'diagnostics', $table, $config, $request);
            $aiChartComposerEnabled = AiChartCapabilityGate::isEnabled($table, $config, $aiConfig, $request, $builder);
            $aiCopyableBriefEnabled = $aiSummarizeEnabled && $aiConfig->allowsCopyableBrief();
            $aiVoiceInputEnabled = $aiQueryEnabled && $aiConfig->allowsVoiceInput();

            $hasExpandableRow = $rowComponent instanceof ExpandableRow;
            $linkBusMode = $aiConfig->getRowDrillDownLinkBusMode();
            $serverLinkedTables = $aiConfig->getRowDrillDownLinkedTables();
            $hasServerLinkBus = match ($linkBusMode) {
                'disabled' => false,
                'enabled' => true,
                default => $serverLinkedTables !== [],
            };
            $drillDownAuthorized = $aiConfig->allowsRowDrillDown()
                && PolicyResolver::authorizeAi($aiConfig, 'row_drill_down', $table, $config, $request);
            $aiRowDrillDownCapability = $drillDownAuthorized && ($hasExpandableRow || $hasServerLinkBus);
            $rowDrillDownSchemaActive = $drillDownAuthorized && ($hasExpandableRow || $linkBusMode !== 'disabled');

            $rowDrillDownSchema = null;

            if ($rowDrillDownSchemaActive) {
                $rowDrillDownSchema = [
                    'enabled' => true,
                    'can_open_detail' => $hasExpandableRow,
                    'link_bus_mode' => $linkBusMode,
                    'presentation' => $hasExpandableRow ? $rowComponent->getPresentation()->value : null,
                    'detail_tabs' => $hasExpandableRow ? $this->formatAiOptionList($aiConfig->getRowDrillDownDetailTabs()) : [],
                    'sub_tables' => $hasExpandableRow ? $this->formatAiOptionList($aiConfig->getRowDrillDownSubTables()) : [],
                    'linked_tables' => $linkBusMode !== 'disabled' ? $this->formatAiOptionList($serverLinkedTables) : [],
                ];
            }

            $approvalTriageContext = ($aiConfig->allowsApprovalTriage() && $request->user() !== null)
                ? AiApprovalBridge::resolveContext($table, $config, $aiConfig, $request)
                : null;
            $aiApprovalTriageEnabled = $approvalTriageContext !== null
                && PolicyResolver::authorizeAi($aiConfig, 'approval_triage', $table, $config, $request);

            if ($aiQueryEnabled
                || $aiSummarizeEnabled
                || $aiImportAssistEnabled
                || $aiPinRowsEnabled
                || $aiCompareRowsEnabled
                || $aiActionsEnabled
                || $aiBulkActionsEnabled
                || $aiBatchEditsEnabled
                || $aiConditionalFormattingEnabled
                || $aiFormulaEnabled
                || $aiSavedViewsEnabled
                || $aiQuickCreateEnabled
                || $aiExportPrefillEnabled
                || $aiSchedulePrefillEnabled
                || $aiAlertPrefillEnabled
                || $aiOutlierInvestigationEnabled
                || $aiWhatIfEnabled
                || $rowDrillDownSchemaActive
                || $aiApprovalTriageEnabled
                || $aiDiagnosticsEnabled
                || $aiChartComposerEnabled
            ) {
                $aiMultiLanguageEnabled = $aiConfig->allowsMultiLanguage();
                $aiSchema = [
                    'query' => $aiQueryEnabled,
                    'summarize' => $aiSummarizeEnabled,
                    'import_assist' => $aiImportAssistEnabled,
                    'column_visibility' => $aiColumnVisibilityEnabled,
                    'column_layout' => $aiColumnLayoutEnabled,
                    'pin_rows' => $aiPinRowsEnabled,
                    'pin_rows_max' => $aiPinRowsEnabled ? $aiConfig->getMaxPinRows() : 0,
                    'compare_rows' => $aiCompareRowsEnabled,
                    'compare_rows_min' => $compareSettings?->minRows ?? 2,
                    'compare_rows_max' => $compareSettings?->maxRows ?? 4,
                    'actions' => $aiActionsEnabled,
                    'bulk_actions' => $aiBulkActionsEnabled,
                    'require_typed_confirm_for_danger' => $aiConfig->requiresTypedConfirmForDanger(),
                    'batch_edits' => $aiBatchEditsEnabled,
                    'conditional_formatting' => $aiConditionalFormattingEnabled,
                    'saved_views' => $aiSavedViewsEnabled,
                    'quick_create' => $aiQuickCreateEnabled,
                    'export_prefill' => $aiExportPrefillEnabled,
                    'schedule_prefill' => $aiSchedulePrefillEnabled,
                    'alert_prefill' => $aiAlertPrefillEnabled,
                    'view_navigation' => $aiViewNavigationEnabled,
                    'multi_language' => $aiMultiLanguageEnabled,
                    'outlier_investigation' => $aiOutlierInvestigationEnabled,
                    'diagnostics' => $aiDiagnosticsEnabled,
                    'chart_composer' => $aiChartComposerEnabled,
                    'chart_types' => $aiChartComposerEnabled
                        ? array_values(array_map(
                            static fn (ChartType $type): string => $type->value,
                            $aiConfig->getChartTypes(),
                        ))
                        : [],
                    'copyable_brief' => $aiCopyableBriefEnabled,
                    'copyable_brief_default_snapshot' => $aiCopyableBriefEnabled && $shareableSnapshotsEnabled && $aiConfig->copyableBriefDefaultIncludeSnapshot(),
                    'copyable_brief_audit' => $aiCopyableBriefEnabled && $aiConfig->shouldAuditBriefCopies(),
                    'brief_title' => $aiCopyableBriefEnabled ? $aiConfig->getBriefTitle() : null,
                    'snapshot_ttl_days' => $shareableSnapshotsEnabled ? $config->getShareableSnapshotTtlDays() : null,
                    'voice_input' => $aiVoiceInputEnabled,
                    'voice_auto_submit_to_preview' => $aiVoiceInputEnabled && $aiConfig->allowsVoiceAutoSubmitToPreview(),
                    'voice_max_duration_seconds' => $aiConfig->getVoiceMaxDurationSeconds(),
                    'max_prompt_length' => $aiConfig->getMaxPromptLength(),
                    'max_quick_create_snippet_length' => $aiConfig->getMaxQuickCreateSnippetLength(),
                    'merge_mode' => $aiConfig->getMergeMode(),
                    'formatting_merge_mode' => $aiConfig->getFormattingMergeMode(),
                    'example_prompts' => $aiConfig->getExamplePrompts(),
                    'formatting_example_prompts' => $aiConditionalFormattingEnabled ? $aiConfig->getFormattingExamplePrompts() : [],
                    'quick_create_example_snippets' => $aiConfig->getQuickCreateExampleSnippets(),
                    'allow_row_sample' => $aiConfig->allowsRowSample(),
                    'multi_turn' => $aiMultiTurnEnabled,
                    'max_turns' => $aiMultiTurnEnabled ? $aiConfig->getMaxTurns() : 0,
                    'row_drill_down' => $rowDrillDownSchema,
                ];

                if ($aiBatchEditsEnabled) {
                    $aiSchema['batch_edit_max_changes'] = max(
                        1,
                        min(
                            $config->getMaxChangesPerBatch(),
                            $aiConfig->getMaxBatchEditChanges() ?? $config->getMaxChangesPerBatch(),
                        ),
                    );
                    $aiSchema['batch_edit_example_prompts'] = $aiConfig->getBatchEditExamplePrompts();
                }

                if ($aiFormulaEnabled) {
                    $aiSchema['formula_columns'] = true;
                    $aiSchema['formula_example_prompts'] = $aiConfig->getFormulaExamplePrompts();
                }

                if ($aiMultiLanguageEnabled) {
                    $aiSchema['response_locale_mode'] = $aiConfig->getResponseLocaleMode();
                }

                if ($aiWhatIfEnabled) {
                    $aiSchema['what_if_simulation'] = true;
                    $aiSchema['what_if_example_prompts'] = $aiConfig->getWhatIfSimulationExamplePrompts();
                }

                if ($aiApprovalTriageEnabled) {
                    $aiSchema['approval_triage'] = true;
                    $aiSchema['approval_triage_chain_key'] = $approvalTriageContext->chainKey;
                    $aiSchema['approval_triage_handoff_mode'] = $approvalTriageContext->handoffMode;
                    $aiSchema['approval_triage_example_prompts'] = $aiConfig->getApprovalTriageExamplePrompts();
                }

                if (($aiQueryEnabled || $aiSummarizeEnabled)
                    && $aiConfig->allowsPromptLibrary()
                    && PolicyResolver::authorizeAiPromptLibrary($aiConfig, 'list', $table, $config, $request)) {
                    $aiPromptLibraryEnabled = true;
                    $store = $this->resolvePromptLibraryManager()->resolveForTable($aiConfig);
                    $user = $request->user();
                    $hasActorIdentity = PromptStoreSupport::resolveActorOrSessionOwner($request) !== null;
                    $canSavePrompts = $aiConfig->allowsSavedPrompts()
                        && $store->isWritable()
                        && ! ($store instanceof DatabaseAiPromptLibraryStore && $user === null)
                        && $hasActorIdentity
                        && PolicyResolver::authorizeAiPromptLibrary($aiConfig, 'create', $table, $config, $request);
                    $canSharePrompts = $canSavePrompts
                        && $user !== null
                        && PolicyResolver::authorizeAiPromptLibrary($aiConfig, 'share', $table, $config, $request);

                    $aiSchema['prompt_library'] = [
                        'enabled' => true,
                        'can_save' => $canSavePrompts,
                        'can_share' => $canSharePrompts,
                        'max_saved_prompts' => $aiConfig->getMaxSavedPrompts(),
                        'code_prompt_count' => count($aiConfig->getPromptTemplates()),
                    ];
                }
            }
        }

        $columnSetSchemas = [];

        foreach ($builder->columnSets() as $set) {
            if ($set instanceof ColumnSet && $set->isVisible($request)) {
                $columnSetSchemas[] = $set->toSchema($visibleColumnKeys);
            }
        }

        $columnGroupSchemas = [];

        foreach ($builder->columnGroups() as $group) {
            if ($group instanceof ColumnGroup && $group->isVisible($request)) {
                $groupSchema = $group->toSchema($visibleColumnKeys, $request);

                if ($groupSchema !== null) {
                    $columnGroupSchemas[] = $groupSchema;
                }
            }
        }

        $tabSchemas = [];

        foreach ($builder->tabs() as $tab) {
            if ($tab->isAuthorized($request)) {
                $tabSchemas[] = $tab->toSchema();
            }
        }

        $rowActionsSchema = $this->serializeActionsSchema($builder->rowActions(), $table, $config, $request, forBulk: false);

        if ($config->usesRowActionsMenu() && $rowActionsSchema !== []) {
            $flattenedRowActions = [];

            foreach ($rowActionsSchema as $entry) {
                if (($entry['type'] ?? null) === 'group' && is_array($entry['actions'] ?? null)) {
                    foreach ($entry['actions'] as $child) {
                        $flattenedRowActions[] = $child;
                    }
                } else {
                    $flattenedRowActions[] = $entry;
                }
            }

            if ($flattenedRowActions !== []) {
                $triggerStyle = $config->getRowActionsMenuTriggerStyle();
                $rowActionsSchema = [[
                    'key' => 'row_actions_menu',
                    'label' => $config->getRowActionsMenuLabel() ?? 'Actions',
                    'type' => 'group',
                    'icon' => null,
                    'variant' => ActionVariant::Default->value,
                    'trigger_style' => $triggerStyle,
                    'icon_only' => $triggerStyle === 'ellipsis',
                    'confirm' => null,
                    'fields' => [],
                    'actions' => $flattenedRowActions,
                ]];
            }
        }

        return [
            'name' => $table->name(),
            'schema_version' => $table->schemaVersion(),
            'inertia_prop' => $config->getInertiaPropName() ?? "{$table->name()}Table",
            'url_param_prefix' => $config->getUrlParamPrefix(),
            'url_history_mode' => $config->getUrlHistoryMode(),
            'transport' => $config->getTransport()->value,
            'row_key' => $config->getRowKey(),
            'pagination_mode' => $config->getPaginationMode()->value,
            'auto_load_on_scroll' => $config->shouldAutoLoadOnScroll(),
            'top_scrollbar' => $config->hasTopScrollbar(),
            'max_height' => $config->getMaxHeight() ?? ($config->isVirtualized() ? '600px' : null),
            'virtualization' => [
                'enabled' => $config->isVirtualized(),
                'chunk_size' => $config->getVirtualChunkSize(),
                'row_height' => $config->getVirtualRowHeight(),
            ],
            'per_page_options' => $config->getPerPageOptions(),
            'default_per_page' => $config->getDefaultPerPage(),
            'default_sort' => $this->resolveDefaultSortSchema($config, $visibleColumns),
            'capabilities' => [
                'search' => $searchConfig !== null,
                'multi_sort' => $config->allowsMultiSort(),
                'max_sort_columns' => $config->getMaxSortColumns(),
                'column_visibility' => $config->allowsColumnVisibility(),
                'column_ordering' => $config->allowsColumnOrdering(),
                'column_pinning' => $config->allowsColumnPinning(),
                'column_resizing' => $config->allowsColumnResizing(),
                'density_toggle' => $config->allowsDensityToggle(),
                'wrap_toggle' => $config->allowsWrapToggle(),
                'keyboard_navigation' => $config->allowsKeyboardNavigation(),
                'row_expanding' => $rowComponent instanceof ExpandableRow,
                'row_selection' => $rowSelectionEnabled,
                'select_all_matching' => $selectAllMatchingEnabled,
                'selection_summaries' => $selectionSummaryKeys !== [],
                'saved_views' => $savedViewsEnabled,
                'shared_views' => $sharedViewsEnabled,
                'component_interactions' => $hasInteractions,
                'precognition' => true,
                'batch_cell_editing' => $config->allowsBatchCellEditing(),
                'row_pinning' => $config->allowsRowPinning(),
                'highlight_search' => $config->highlightsSearch(),
                'context_menu' => $config->allowsContextMenu(),
                'command_palette' => $config->allowsCommandPalette(),
                'clipboard_copy' => $config->allowsClipboardCopy(),
                'public_embed' => $config->allowsPublicEmbed(),
                'exports' => $exportsEnabled,
                'imports' => $importsEnabled,
                'printable' => $config->isPrintable(),
                'reorderable' => $config->isReorderable() && PolicyResolver::authorizeReorder($table, $config, $request),
                'shareable_snapshots' => $shareableSnapshotsEnabled,
                'ai_query' => $aiQueryEnabled,
                'ai_summarize' => $aiSummarizeEnabled,
                'ai_import_assist' => $aiImportAssistEnabled,
                'ai_column_visibility' => $aiColumnVisibilityEnabled,
                'ai_column_layout' => $aiColumnLayoutEnabled,
                'ai_pin_rows' => $aiPinRowsEnabled,
                'ai_compare_rows' => $aiCompareRowsEnabled,
                'ai_actions' => $aiActionsEnabled,
                'ai_bulk_actions' => $aiBulkActionsEnabled,
                'ai_batch_edits' => $aiBatchEditsEnabled,
                'ai_conditional_formatting' => $aiConditionalFormattingEnabled,
                'ai_formula_columns' => $aiFormulaEnabled,
                ...($formulaBridgeConfig !== null ? ['formula_columns_manage' => $formulaBridgeConfig->authorizedToManage] : []),
                'ai_saved_views' => $aiSavedViewsEnabled,
                'ai_quick_create' => $aiQuickCreateEnabled,
                'ai_export_prefill' => $aiExportPrefillEnabled,
                'ai_schedule_prefill' => $aiSchedulePrefillEnabled,
                'ai_alert_prefill' => $aiAlertPrefillEnabled,
                'ai_view_navigation' => $aiViewNavigationEnabled,
                'ai_multi_turn' => $aiMultiTurnEnabled,
                'ai_multi_language' => $aiMultiLanguageEnabled,
                'ai_outlier_investigation' => $aiOutlierInvestigationEnabled,
                'ai_what_if_simulation' => $aiWhatIfEnabled,
                'ai_row_drill_down' => $aiRowDrillDownCapability,
                'ai_approval_triage' => $aiApprovalTriageEnabled,
                'ai_diagnostics' => $aiDiagnosticsEnabled,
                'ai_chart_composer' => $aiChartComposerEnabled,
                'ai_copyable_brief' => $aiCopyableBriefEnabled,
                'ai_voice_input' => $aiVoiceInputEnabled,
                'ai_prompt_library' => $aiPromptLibraryEnabled,
            ],
            'locale' => $locale,
            'dir' => in_array($primaryLocale, $rtlLocales, true) ? 'rtl' : 'ltr',
            'timezone' => $state->timezone,
            'i18n' => [],
            'view_modes' => $this->serializeViewModesSchema($builder, $request, $table, $config),
            'group_by_options' => $this->serializeGroupByOptionsSchema($builder, $request),
            'column_sets' => $columnSetSchemas,
            'charts_enabled' => $this->hasAuthorizedCharts($builder, $request),
            'filter_layout' => $config->getFilterLayout()->value,
            'selection' => $selectionSchema,
            'quick_create' => $quickCreateSchema,
            'mobile_layout' => [
                'mode' => $config->getMobileLayoutMode()->value,
                'breakpoint' => $config->getMobileBreakpoint(),
            ],
            'broadcast' => $config->getBroadcastConfig($request),
            'locking' => $config->usesLockOnEdit() && $request->user() !== null
                ? [
                    'enabled' => true,
                    'ttl_seconds' => $config->getLockTtlSeconds(),
                    'heartbeat_seconds' => $config->getLockHeartbeatSeconds(),
                    'block_other_editors' => $config->shouldBlockOtherEditors(),
                ]
                : null,
            'poll_interval_ms' => $config->getPollIntervalMs(),
            'default_density' => $config->getDefaultDensity()->value,
            'column_groups' => $columnGroupSchemas,
            'tabs' => $tabSchemas,
            'filter_presets' => $this->serializeFilterPresetsSchema($builder, $request),
            'header_actions' => $this->serializeActionsSchema($builder->headerActions(), $table, $config, $request, forBulk: false),
            'empty_state' => $emptyStateSchema,
            'search' => $searchConfig?->toSchema(),
            'row_component' => $rowComponent !== null
                ? [
                    'name' => $rowComponent->component(),
                    'props' => $rowComponent->schemaProps($request),
                    'interactions' => $rowComponentInteractions,
                ]
                : null,
            'columns' => $columnSchemas,
            'filters' => $filterSchemas,
            'row_actions' => $rowActionsSchema,
            'row_actions_menu' => [
                'enabled' => $config->usesRowActionsMenu(),
                'label' => $config->getRowActionsMenuLabel(),
                'trigger_style' => $config->getRowActionsMenuTriggerStyle(),
            ],
            'bulk_actions' => $this->serializeActionsSchema($bulkActionItems, $table, $config, $request, forBulk: true),
            'exports' => $exportsEnabled ? $exportConfig->toSchema() : null,
            'imports' => $importsEnabled ? $importConfig->toSchema() : null,
            'preference_driver' => $effectivePreferenceDriver,
            'state_driver' => $config->getStateDriver(),
            'command_palette' => $config->allowsCommandPalette(),
            'ai' => $aiSchema,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function serializeFilterPresetsSchema(TableBuilder $builder, Request $request): array
    {
        $presets = [];

        foreach ($builder->filterPresets() as $preset) {
            if ($preset instanceof FilterPreset && $preset->isAuthorized($request)) {
                $presets[] = $preset->toSchema();
            }
        }

        return $presets;
    }

    /**
     * @return list<array{key: string, label: string}>
     */
    private function serializeGroupByOptionsSchema(TableBuilder $builder, Request $request): array
    {
        $options = [];

        foreach ($builder->groupByOptions() as $group) {
            if ($group instanceof RowGroup && $group->isAuthorized($request)) {
                $options[] = $group->toSchema();
            }
        }

        return $options;
    }

    private function hasAuthorizedCharts(TableBuilder $builder, Request $request): bool
    {
        foreach ($builder->charts() as $chart) {
            if ($chart instanceof ChartSeries && $chart->isAuthorized($request)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  AbstractTable<mixed>|null  $table
     * @return list<array<string, mixed>>
     */
    private function serializeViewModesSchema(
        TableBuilder $builder,
        Request $request,
        ?AbstractTable $table = null,
        ?TableConfig $config = null,
    ): array {
        $authorized = array_values(array_filter(
            $builder->viewModes(),
            static fn (TableViewMode $mode): bool => $mode->isAuthorized($request),
        ));

        if ($authorized === []) {
            return [TableView::make()->default()->toSchema($request, true, $table, $config)];
        }

        $defaultKey = $authorized[0]->key();

        foreach ($authorized as $mode) {
            if ($mode->isDefault()) {
                $defaultKey = $mode->key();

                break;
            }
        }

        return array_map(
            static fn (TableViewMode $mode): array => $mode->toSchema($request, $mode->key() === $defaultKey, $table, $config),
            $authorized,
        );
    }

    /**
     * @param  list<Column<mixed>>  $visibleColumns
     * @return list<array{column: string, direction: string}>
     */
    private function resolveDefaultSortSchema(TableConfig $config, array $visibleColumns): array
    {
        $defaults = [];

        foreach ($visibleColumns as $index => $column) {
            if ($column->isSortable() && $column->hasDefaultSort()) {
                $defaults[] = [
                    'column' => $column->getKey(),
                    'direction' => $column->getDefaultSortDirection(),
                    'priority' => $column->getDefaultSortPriority(),
                    'order' => $index,
                ];
            }
        }

        usort($defaults, static function (array $a, array $b): int {
            $cmp = $a['priority'] <=> $b['priority'];

            return $cmp !== 0 ? $cmp : ($a['order'] <=> $b['order']);
        });

        $mapped = array_map(
            static fn (array $item): array => [
                'column' => $item['column'],
                'direction' => $item['direction'],
            ],
            $defaults,
        );

        if (! $config->allowsMultiSort() && count($mapped) > 1) {
            return [$mapped[0]];
        }

        return $mapped;
    }

    /**
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  list<Filter<Model>>  $visibleFilters
     * @param  list<array<string, mixed>>  $serializedRows
     * @return array<string, mixed>
     */
    private function buildDynamic(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        TableQueryState $state,
        TableExecutionResult $execution,
        array $visibleColumns,
        array $visibleFilters,
        Request $request,
        array $serializedRows = [],
    ): array {
        $preferenceManager = $this->resolvePreferenceManager();
        $store = $preferenceManager->resolveForTable($config);
        $storedPrefs = $store->getPreferences($request, $table->name());
        $effectivePrefs = ($storedPrefs ?? ColumnPreferences::defaults($visibleColumns, $config, $table->schemaVersion()))
            ->reconcile($visibleColumns, $table, $config);

        $views = [];

        foreach ($builder->presetViews() as $preset) {
            if (! $preset->isAuthorized($request)) {
                continue;
            }

            $views[] = $preset
                ->toSavedViewData($table->schemaVersion())
                ->migrateAndSanitize($table, $config, $visibleColumns, $visibleFilters, $request, $builder)
                ->toWireArray();
        }

        if ($config->allowsSavedViews()) {
            foreach ($store->listViews($request, $table->name()) as $savedView) {
                $canEdit = $preferenceManager->canEditView($savedView, $request, $config);
                $views[] = $savedView
                    ->withCanEdit($canEdit)
                    ->migrateAndSanitize($table, $config, $visibleColumns, $visibleFilters, $request, $builder)
                    ->toWireArray();
            }
        }

        $routeScope = $this->rowKeyEncoders->routeScope($table);
        $routePart = $routeScope !== '' ? substr(hash('sha256', $routeScope), 0, 12) : 'global';
        $user = $request->user();
        $userPart = $user !== null
            ? 'u_'.substr(hash('sha256', (string) $user->getAuthIdentifier()), 0, 12)
            : 'guest';
        $tenantScope = $preferenceManager->resolveTenantScope($request);
        $clientStorageScope = $tenantScope !== null
            ? 't_'.substr(hash('sha256', $tenantScope), 0, 12).":{$routePart}:{$userPart}"
            : "{$routePart}:{$userPart}";

        return [
            'tab_counts' => $execution->tabCounts,
            'views' => $views,
            'preferences' => $effectivePrefs->toDynamicArray($config, $state->perPage),
            'client_storage_scope' => $clientStorageScope,
            'deep_link' => $execution->context->endpoint === 'embed'
                ? null
                : $this->resolveDeepLink($table, $config, $builder, $execution->context, $request),
            'prefill' => $this->buildPrefillDynamic($table, $config, $builder, $execution->context, $request, $serializedRows),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $serializedRows
     * @return array{
     *     selected_keys: list<string>,
     *     selection_cohort: array<string, bool|float|int|string|null>|null,
     *     quick_create: array<string, mixed>,
     *     draft_edits: list<array{row_key: string, column: string, interaction: string, value: mixed}>,
     *     rows_prefilled: bool,
     * }|null
     */
    private function buildPrefillDynamic(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        TableQueryContext $context,
        Request $request,
        array $serializedRows,
    ): ?array {
        $prefill = $table->resolvePrefill($request);

        if ($prefill === null || $prefill->isEmpty()) {
            return null;
        }

        $rowsPrefilled = $prefill->rows !== null;

        if ($context->endpoint === 'embed') {
            return $rowsPrefilled
                ? [
                    'selected_keys' => [],
                    'selection_cohort' => null,
                    'quick_create' => [],
                    'draft_edits' => [],
                    'rows_prefilled' => true,
                ]
                : null;
        }

        $serializedByKey = [];

        foreach ($serializedRows as $serializedRow) {
            if (isset($serializedRow['_key']) && is_string($serializedRow['_key'])) {
                $serializedByKey[$serializedRow['_key']] = $serializedRow;
            }
        }

        $encoder = $this->rowKeyEncoders->encoder($config->getRowKeyEncoder());
        $tableScope = $this->rowKeyEncoders->tableScope($table);
        $routeScope = $this->rowKeyEncoders->routeScope($table);
        $actorScope = $this->rowKeyEncoders->actorScope($request);

        $selectionConfig = $config->getSelectionConfig();
        $bulkActionItems = $builder->bulkActions();
        $rowSelectionEnabled = $this->isRowSelectionEnabled($config, $selectionConfig, $bulkActionItems);
        $bulkActions = $rowSelectionEnabled ? $this->flattenAuthorizedActions($bulkActionItems, $request) : [];

        $selectedKeys = [];
        $selectionCohort = null;

        if ($rowSelectionEnabled && $prefill->selectedRows !== []) {
            $seenSelected = [];

            foreach ($prefill->selectedRows as $entry) {
                $target = $this->resolvePrefillRowTarget($entry, $config, $encoder, $tableScope, $routeScope, $actorScope);

                if ($target === null) {
                    continue;
                }

                $encodedKey = $target['encoded_key'];

                if (isset($seenSelected[$encodedKey])) {
                    continue;
                }

                $pageRow = $serializedByKey[$encodedKey] ?? null;

                if ($pageRow !== null) {
                    if (! (bool) ($pageRow['_selectable'] ?? false)) {
                        continue;
                    }

                    /** @var array<string, bool|float|int|string|null> $rowCohort */
                    $rowCohort = is_array($pageRow['_selection_cohort'] ?? null) ? $pageRow['_selection_cohort'] : [];
                } else {
                    if ($target['model'] !== null && $selectionConfig !== null && ! $selectionConfig->isRowSelectable($target['model'], $request)) {
                        continue;
                    }

                    $rowCohort = $target['model'] !== null
                        ? $this->resolvePrefillRowCohort($target['model'], $selectionConfig, $bulkActions)
                        : null;
                }

                if (is_array($rowCohort) && $rowCohort !== []) {
                    if ($selectionCohort === null) {
                        $selectionCohort = $rowCohort;
                    } elseif (! $this->cohortsMatch($selectionCohort, $rowCohort)) {
                        continue;
                    }
                }

                $seenSelected[$encodedKey] = true;
                $selectedKeys[] = $encodedKey;
            }
        }

        $quickCreate = [];
        $quickCreateConfig = $table->quickCreate();

        if (
            $quickCreateConfig !== null
            && $prefill->quickCreateValues !== []
            && PolicyResolver::authorizeQuickCreate($quickCreateConfig, $table, $config, $request)
        ) {
            $allowedFields = [];

            foreach ($quickCreateConfig->getFields() as $field) {
                $allowedFields[$field->getName()] = true;
            }

            foreach ($prefill->quickCreateValues as $fieldKey => $value) {
                $key = (string) $fieldKey;

                if (! isset($allowedFields[$key])) {
                    continue;
                }

                $quickCreate[$key] = $this->normalizePrefillValue($value);
            }
        }

        $draftEdits = [];

        if ($config->allowsBatchCellEditing() && $prefill->draftEdits !== []) {
            $visibleColumnsByKey = [];

            foreach ($context->visibleColumns as $column) {
                $visibleColumnsByKey[$column->getKey()] = $column;
            }

            $dedupedDrafts = [];

            foreach ($prefill->draftEdits as $draft) {
                $colKey = $draft['column'];
                $column = $visibleColumnsByKey[$colKey] ?? null;

                if ($column === null) {
                    continue;
                }

                $component = $column->getComponent();
                $interactionsByName = [];

                foreach ($component->interactions() as $interaction) {
                    if ($component instanceof MaskedTextCell && $interaction->getName() === 'reveal') {
                        continue;
                    }

                    $interactionsByName[$interaction->getName()] = $interaction;
                }

                if ($interactionsByName === []) {
                    continue;
                }

                $explicitInteraction = $draft['interaction'] ?? null;
                $targetInteraction = is_string($explicitInteraction) && $explicitInteraction !== ''
                    ? ($interactionsByName[$explicitInteraction] ?? null)
                    : ($interactionsByName['update'] ?? ($interactionsByName['toggle'] ?? null));

                if ($targetInteraction === null) {
                    continue;
                }

                $target = $this->resolvePrefillRowTarget($draft['row'], $config, $encoder, $tableScope, $routeScope, $actorScope);

                if ($target === null) {
                    continue;
                }

                $encodedKey = $target['encoded_key'];
                $interactionName = $targetInteraction->getName();
                $pageRow = $serializedByKey[$encodedKey] ?? null;

                if ($pageRow !== null) {
                    $allowedInteractions = $pageRow['_interactions'][$colKey] ?? [];

                    if (! is_array($allowedInteractions) || ! in_array($interactionName, $allowedInteractions, true)) {
                        continue;
                    }
                } elseif ($target['model'] instanceof Model) {
                    if (! PolicyResolver::authorizeInteraction($targetInteraction, $table, $config, $request, $target['model'], $column)) {
                        continue;
                    }
                } else {
                    continue;
                }

                $dedupKey = "{$encodedKey}\0{$colKey}\0{$interactionName}";
                $dedupedDrafts[$dedupKey] = [
                    'row_key' => $encodedKey,
                    'column' => $colKey,
                    'interaction' => $interactionName,
                    'value' => $this->normalizePrefillValue($draft['value']),
                ];
            }

            $draftEdits = array_values($dedupedDrafts);
        }

        if ($selectedKeys === [] && $quickCreate === [] && $draftEdits === [] && ! $rowsPrefilled) {
            return null;
        }

        return [
            'selected_keys' => $selectedKeys,
            'selection_cohort' => $selectionCohort,
            'quick_create' => $quickCreate,
            'draft_edits' => $draftEdits,
            'rows_prefilled' => $rowsPrefilled,
        ];
    }

    /**
     * @return array{encoded_key: string, raw_key: string|int, model: mixed}|null
     */
    private function resolvePrefillRowTarget(
        mixed $rowOrId,
        TableConfig $config,
        RowKeyEncoder $encoder,
        string $tableScope,
        string $routeScope,
        ?string $actorScope,
    ): ?array {
        if ($rowOrId instanceof Model || is_object($rowOrId) || is_array($rowOrId)) {
            $rawKey = data_get($rowOrId, $config->getRowKey());

            if ((! is_int($rawKey) && ! is_string($rawKey)) || $rawKey === '') {
                return null;
            }

            return [
                'encoded_key' => $encoder->encode($rawKey, $tableScope, $routeScope, $actorScope),
                'raw_key' => $rawKey,
                'model' => $rowOrId,
            ];
        }

        if (is_string($rowOrId) && str_starts_with($rowOrId, 'tb1_')) {
            try {
                $decoded = $encoder->decode($rowOrId, $tableScope, $routeScope, $actorScope);
            } catch (InvalidRowKeyException) {
                return null;
            }

            return [
                'encoded_key' => $rowOrId,
                'raw_key' => $decoded,
                'model' => null,
            ];
        }

        if (is_int($rowOrId) || is_string($rowOrId)) {
            if ($rowOrId === '') {
                return null;
            }

            return [
                'encoded_key' => $encoder->encode($rowOrId, $tableScope, $routeScope, $actorScope),
                'raw_key' => $rowOrId,
                'model' => null,
            ];
        }

        return null;
    }

    /**
     * @param  list<Action<mixed>>  $bulkActions
     * @return array<string, bool|float|int|string|null>
     */
    private function resolvePrefillRowCohort(
        mixed $row,
        ?SelectionConfig $selectionConfig,
        array $bulkActions,
    ): array {
        $cohort = $selectionConfig !== null ? $selectionConfig->resolveCohort($row) : [];

        foreach ($bulkActions as $bulkAction) {
            if ($bulkAction->hasCohortConstraint()) {
                $cohort = array_merge($cohort, $bulkAction->resolveCohort($row));
            }
        }

        return $cohort;
    }

    /**
     * @param  array<string, bool|float|int|string|null>  $a
     * @param  array<string, bool|float|int|string|null>  $b
     */
    private function cohortsMatch(array $a, array $b): bool
    {
        if (count($a) !== count($b)) {
            return false;
        }

        foreach ($a as $key => $value) {
            if (! array_key_exists($key, $b) || $b[$key] !== $value) {
                return false;
            }
        }

        return true;
    }

    private function normalizePrefillValue(mixed $value): mixed
    {
        $value = ScalarNormalizer::enumValue($value);

        if (is_array($value)) {
            $normalized = [];

            foreach ($value as $k => $v) {
                $normalized[$k] = $this->normalizePrefillValue($v);
            }

            return $normalized;
        }

        return $value;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function serializeRows(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        TableQueryContext $context,
        TableExecutionResult $execution,
        Request $request,
        ?bool $broadcastEnabled = null,
    ): array {
        return $this->serializeBatchRows(
            table: $table,
            config: $config,
            builder: $builder,
            context: $context,
            pageModels: $execution->result->rows,
            request: $request,
            broadcastEnabled: $broadcastEnabled,
        );
    }

    /**
     * @param  Collection<int, mixed>  $pageModels
     * @param  array<string, array{user_id: string|int, name: string, expires_at: string}|null>|null  $rowLockMap
     * @return list<array<string, mixed>>
     */
    private function serializeBatchRows(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        TableQueryContext $context,
        Collection $pageModels,
        Request $request,
        ?bool $broadcastEnabled = null,
        ?array $rowLockMap = null,
        bool $includeEagerDetails = true,
    ): array {
        if ($pageModels->isEmpty()) {
            return [];
        }

        $rowActions = $this->flattenAuthorizedActions($builder->rowActions(), $request);
        $bulkActions = $this->flattenAuthorizedActions($builder->bulkActions(), $request);

        $actionAuthManyMaps = [];

        foreach ($rowActions as $action) {
            if ($action->hasAuthorizeMany()) {
                $actionAuthManyMaps[$action->getKey()] = $action->evaluateAuthorizeMany($request, $pageModels);
            }
        }

        $interactionAuthManyMaps = [];

        foreach ($context->visibleColumns as $column) {
            $colKey = $column->getKey();

            foreach ($column->getComponent()->interactions() as $interaction) {
                if ($interaction->hasAuthorizeMany()) {
                    $interactionAuthManyMaps[$colKey][$interaction->getName()] = $interaction->evaluateAuthorizeMany($request, $pageModels);
                }
            }
        }

        $rowComponent = $table->rowComponent();

        if ($rowComponent !== null) {
            foreach ($rowComponent->interactions() as $interaction) {
                if ($interaction instanceof ComponentInteraction && $interaction->hasAuthorizeMany()) {
                    $interactionAuthManyMaps['_row'][$interaction->getName()] = $interaction->evaluateAuthorizeMany($request, $pageModels);
                }
            }
        }

        if ($rowLockMap === null && $config->usesLockOnEdit() && $request->user() !== null) {
            $rawIds = [];
            $rowKeyCol = $config->getRowKey();

            foreach ($pageModels as $modelItem) {
                $rawId = data_get($modelItem, $rowKeyCol);

                if ((is_int($rawId) || is_string($rawId)) && $rawId !== '') {
                    $rawIds[] = $rawId;
                }
            }

            $rowLockMap = $this->resolveRowLockManager()->locksForRows($table->name(), $rawIds, $request);
        }

        $rowCtx = $this->buildRowContext(
            table: $table,
            config: $config,
            builder: $builder,
            context: $context,
            request: $request,
            rowActions: $rowActions,
            bulkActions: $bulkActions,
            actionAuthManyMaps: $actionAuthManyMaps,
            interactionAuthManyMaps: $interactionAuthManyMaps,
            rowComponent: $rowComponent,
            rowLockMap: $rowLockMap,
            broadcastEnabled: $broadcastEnabled,
            includeEagerDetails: $includeEagerDetails,
        );

        $rows = [];

        foreach ($pageModels as $row) {
            $rows[] = $this->serializeSingleRow(
                table: $table,
                config: $config,
                context: $context,
                row: $row,
                request: $request,
                rowCtx: $rowCtx,
            );
        }

        return $rows;
    }

    /**
     * @param  list<Action<mixed>>  $rowActions
     * @param  list<Action<mixed>>  $bulkActions
     * @param  array<string, array<string|int, bool>>  $actionAuthManyMaps
     * @param  array<string, array<string, array<string|int, bool>>>  $interactionAuthManyMaps
     * @param  RowComponent<mixed>|null  $rowComponent
     * @param  array<string, array{user_id: string|int, name: string, expires_at: string}|null>|null  $rowLockMap
     * @return array{
     *     encoder: RowKeyEncoder,
     *     tableName: string,
     *     tableScope: string,
     *     routeScope: string,
     *     actorScope: string|null,
     *     rowKeyColumn: string,
     *     versionColumn: string|null,
     *     rowComponent: RowComponent<mixed>|null,
     *     isExpandableRow: bool,
     *     isEagerExpandable: bool,
     *     rowInteractions: list<array{interaction: ComponentInteraction<mixed>, name: string, batchMap: array<string|int, bool>|null}>,
     *     columns: list<array{
     *         column: Column<mixed>,
     *         key: string,
     *         component: CellComponent<mixed>,
     *         interactions: list<array{interaction: ComponentInteraction<mixed>, name: string, batchMap: array<string|int, bool>|null}>,
     *     }>,
     *     selectionConfig: SelectionConfig|null,
     *     rowSelectionEnabled: bool,
     *     hasRowPinning: bool,
     *     broadcastEnabled: bool,
     *     usesLockOnEdit: bool,
     *     rowLockManager: RowLockManager|null,
     *     rowLockMap: array<string, array{user_id: string|int, name: string, expires_at: string}|null>|null,
     *     timezone: string,
     *     nowCarbon: CarbonImmutable,
     *     rowActions: list<array{action: Action<mixed>, key: string, batchMap: array<string|int, bool>|null}>,
     *     bulkActions: list<Action<mixed>>,
     *     cohortBulkActions: list<Action<mixed>>,
     * }
     */
    private function buildRowContext(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        TableQueryContext $context,
        Request $request,
        array $rowActions,
        array $bulkActions,
        array $actionAuthManyMaps,
        array $interactionAuthManyMaps,
        ?RowComponent $rowComponent = null,
        ?array $rowLockMap = null,
        ?bool $broadcastEnabled = null,
        bool $includeEagerDetails = true,
    ): array {
        $columns = [];

        foreach ($context->visibleColumns as $column) {
            $colKey = $column->getKey();
            $component = $column->getComponent();
            $colInteractions = [];

            foreach ($component->interactions() as $interaction) {
                $intName = $interaction->getName();
                $colInteractions[] = [
                    'interaction' => $interaction,
                    'name' => $intName,
                    'batchMap' => $interactionAuthManyMaps[$colKey][$intName] ?? null,
                ];
            }

            $columns[] = [
                'column' => $column,
                'key' => $colKey,
                'component' => $component,
                'interactions' => $colInteractions,
            ];
        }

        $rowInteractions = [];

        if ($rowComponent !== null) {
            foreach ($rowComponent->interactions() as $interaction) {
                if (! $interaction instanceof ComponentInteraction) {
                    continue;
                }

                $intName = $interaction->getName();
                $rowInteractions[] = [
                    'interaction' => $interaction,
                    'name' => $intName,
                    'batchMap' => $interactionAuthManyMaps['_row'][$intName] ?? null,
                ];
            }
        }

        $rowActionDescriptors = [];

        foreach ($rowActions as $rowAction) {
            $actionKey = $rowAction->getKey();
            $rowActionDescriptors[] = [
                'action' => $rowAction,
                'key' => $actionKey,
                'batchMap' => $actionAuthManyMaps[$actionKey] ?? null,
            ];
        }

        $cohortBulkActions = [];

        foreach ($bulkActions as $bulkAction) {
            if ($bulkAction->hasCohortConstraint()) {
                $cohortBulkActions[] = $bulkAction;
            }
        }

        $selectionConfig = $config->getSelectionConfig();
        $usesLockOnEdit = $config->usesLockOnEdit() && $request->user() !== null;
        $timezone = $context->state->timezone;
        $now = $context->state->now;
        $nowCarbon = $now !== ''
            ? CarbonImmutable::parse($now)->setTimezone($timezone)
            : CarbonImmutable::now($timezone);

        return [
            'encoder' => $this->rowKeyEncoders->encoder($config->getRowKeyEncoder()),
            'tableName' => $table->name(),
            'tableScope' => $this->rowKeyEncoders->tableScope($table),
            'routeScope' => $this->rowKeyEncoders->routeScope($table),
            'actorScope' => $this->rowKeyEncoders->actorScope($request),
            'rowKeyColumn' => $config->getRowKey(),
            'versionColumn' => $config->getVersionColumn(),
            'rowComponent' => $rowComponent,
            'isExpandableRow' => $rowComponent instanceof ExpandableRow,
            'isEagerExpandable' => $includeEagerDetails && $rowComponent instanceof ExpandableRow && $rowComponent->getMode() === ExpandMode::Eager,
            'rowInteractions' => $rowInteractions,
            'columns' => $columns,
            'selectionConfig' => $selectionConfig,
            'rowSelectionEnabled' => $this->isRowSelectionEnabled($config, $selectionConfig, $builder->bulkActions()),
            'hasRowPinning' => $config->allowsRowPinning(),
            'broadcastEnabled' => $broadcastEnabled ?? ($config->getBroadcastConfig($request) !== null),
            'usesLockOnEdit' => $usesLockOnEdit,
            'rowLockManager' => $usesLockOnEdit && $rowLockMap === null ? $this->resolveRowLockManager() : null,
            'rowLockMap' => $rowLockMap,
            'timezone' => $timezone,
            'nowCarbon' => $nowCarbon,
            'rowActions' => $rowActionDescriptors,
            'bulkActions' => $bulkActions,
            'cohortBulkActions' => $cohortBulkActions,
        ];
    }

    /**
     * @param  array{
     *     encoder: RowKeyEncoder,
     *     tableName: string,
     *     tableScope: string,
     *     routeScope: string,
     *     actorScope: string|null,
     *     rowKeyColumn: string,
     *     versionColumn: string|null,
     *     rowComponent: RowComponent<mixed>|null,
     *     isExpandableRow: bool,
     *     isEagerExpandable: bool,
     *     rowInteractions: list<array{interaction: ComponentInteraction<mixed>, name: string, batchMap: array<string|int, bool>|null}>,
     *     columns: list<array{
     *         column: Column<mixed>,
     *         key: string,
     *         component: CellComponent<mixed>,
     *         interactions: list<array{interaction: ComponentInteraction<mixed>, name: string, batchMap: array<string|int, bool>|null}>,
     *     }>,
     *     selectionConfig: SelectionConfig|null,
     *     rowSelectionEnabled: bool,
     *     hasRowPinning: bool,
     *     broadcastEnabled: bool,
     *     usesLockOnEdit: bool,
     *     rowLockManager: RowLockManager|null,
     *     rowLockMap: array<string, array{user_id: string|int, name: string, expires_at: string}|null>|null,
     *     timezone: string,
     *     nowCarbon: CarbonImmutable,
     *     rowActions: list<array{action: Action<mixed>, key: string, batchMap: array<string|int, bool>|null}>,
     *     bulkActions: list<Action<mixed>>,
     *     cohortBulkActions: list<Action<mixed>>,
     * }  $rowCtx
     * @return array<string, mixed>
     */
    private function serializeSingleRow(
        AbstractTable $table,
        TableConfig $config,
        TableQueryContext $context,
        mixed $row,
        Request $request,
        array $rowCtx,
    ): array {
        $rawKey = data_get($row, $rowCtx['rowKeyColumn']);

        if ((! is_int($rawKey) && ! is_string($rawKey)) || $rawKey === '') {
            throw InvalidRowKeyException::malformed();
        }

        $encodedKey = $rowCtx['encoder']->encode(
            $rawKey,
            $rowCtx['tableScope'],
            $rowCtx['routeScope'],
            $rowCtx['actorScope'],
        );

        $version = $this->resolveRowVersionFromColumn($rowCtx['versionColumn'], $row);
        $rowComponent = $rowCtx['rowComponent'];

        $cells = [];
        $componentProps = [];
        $cellMeta = [];
        $interactionsMap = [];

        foreach ($rowCtx['columns'] as $colMeta) {
            $column = $colMeta['column'];
            $colKey = $colMeta['key'];
            $component = $colMeta['component'];
            $rawValue = $column->extractValue($row);

            $cells[$colKey] = $component->serializeValue($rawValue, $row);
            $rowProps = $component->rowProps($row, $rawValue, $request);

            if ($rowProps !== []) {
                $componentProps[$colKey] = $rowProps;
            }

            $resolvedCellMeta = $column->resolveCellMeta($row, $rawValue, $rowCtx['timezone'], $rowCtx['nowCarbon']);

            if ($resolvedCellMeta !== []) {
                $cellMeta[$colKey] = $resolvedCellMeta;
            }

            $allowedColInteractions = [];

            foreach ($colMeta['interactions'] as $intMeta) {
                $authorized = $this->resolveBatchAuthorization($intMeta['batchMap'], $rawKey, $encodedKey)
                    ?? PolicyResolver::authorizeInteraction($intMeta['interaction'], $table, $config, $request, $row, $column);

                if ($authorized) {
                    $allowedColInteractions[] = $intMeta['name'];
                }
            }

            if ($allowedColInteractions !== []) {
                $interactionsMap[$colKey] = $allowedColInteractions;
            }
        }

        $isExpandable = false;

        if ($rowComponent !== null) {
            $rowCompProps = $rowComponent->rowProps($row, $request);

            if ($rowCompProps !== []) {
                $componentProps['_row'] = $rowCompProps;
            }

            if ($rowCtx['isExpandableRow']) {
                /** @var ExpandableRow<mixed> $expandable */
                $expandable = $rowComponent;
                $isExpandable = PolicyResolver::authorizeExpandableRow($expandable, $table, $config, $request, $row);

                if ($isExpandable && $rowCtx['isEagerExpandable']) {
                    $componentProps['_row']['detail'] = $this->serializeRowDetail(
                        table: $table,
                        config: $config,
                        expandable: $expandable,
                        row: $row,
                        encodedRowKey: $encodedKey,
                        request: $request,
                    );
                }
            }

            $allowedRowInteractions = [];

            foreach ($rowCtx['rowInteractions'] as $intMeta) {
                $authorized = $this->resolveBatchAuthorization($intMeta['batchMap'], $rawKey, $encodedKey)
                    ?? PolicyResolver::authorizeInteraction($intMeta['interaction'], $table, $config, $request, $row);

                if ($authorized) {
                    $allowedRowInteractions[] = $intMeta['name'];
                }
            }

            if ($allowedRowInteractions !== []) {
                $interactionsMap['_row'] = $allowedRowInteractions;
            }
        }

        $selectionConfig = $rowCtx['selectionConfig'];
        $rowSelectionEnabled = $rowCtx['rowSelectionEnabled'];

        $isSelectable = $rowSelectionEnabled
            ? ($selectionConfig === null || $selectionConfig->isRowSelectable($row, $request))
            : false;

        $unselectableReason = ($rowSelectionEnabled && ! $isSelectable && $selectionConfig !== null)
            ? $selectionConfig->unselectableReason($row, $request)
            : null;

        $selectionCohort = $selectionConfig !== null ? $selectionConfig->resolveCohort($row) : [];

        foreach ($rowCtx['cohortBulkActions'] as $bulkAction) {
            $selectionCohort = array_merge($selectionCohort, $bulkAction->resolveCohort($row));
        }

        $allowedBulkActions = [];

        foreach ($rowCtx['bulkActions'] as $bulkAction) {
            if ($bulkAction->isRowEligible($row, $request) && PolicyResolver::authorizeAction($bulkAction, $table, $config, $request, $row)) {
                $allowedBulkActions[] = $bulkAction->getKey();
            }
        }

        $allowedRowActions = [];
        $actionMeta = [];

        foreach ($rowCtx['rowActions'] as $actionDescriptor) {
            $rowAction = $actionDescriptor['action'];
            $authorized = $this->resolveBatchAuthorization($actionDescriptor['batchMap'], $rawKey, $encodedKey)
                ?? PolicyResolver::authorizeAction($rowAction, $table, $config, $request, $row);

            if (! $authorized) {
                continue;
            }

            $actionKey = $actionDescriptor['key'];
            $allowedRowActions[] = $actionKey;
            $meta = $rowAction->resolveRowMeta($row, $request);

            if ($meta !== []) {
                $actionMeta[$actionKey] = $meta;
            }
        }

        $lockedBy = null;

        if ($rowCtx['usesLockOnEdit']) {
            $lockedBy = $rowCtx['rowLockMap'] !== null
                ? ($rowCtx['rowLockMap'][(string) $rawKey] ?? null)
                : $rowCtx['rowLockManager']?->otherHolder($rowCtx['tableName'], $rawKey, $request);
        }

        $serializedRow = [
            '_key' => $encodedKey,
            '_ref' => $rowCtx['broadcastEnabled'] ? TableBroadcastHelper::encodeRef($rowCtx['tableName'], $rawKey) : null,
            '_version' => $version,
            '_tone' => $table->rowTone($row),
            '_url' => $table->rowUrl($row, $request),
            '_expandable' => $isExpandable,
            '_pinned' => $rowCtx['hasRowPinning'] ? $config->resolveRowPin($row, $request) : null,
            '_locked_by' => $lockedBy,
            '_selectable' => $isSelectable,
            '_unselectable_reason' => $unselectableReason,
            '_selection_cohort' => $selectionCohort,
            '_bulk_actions' => $allowedBulkActions,
            '_actions' => $allowedRowActions,
            '_action_meta' => $actionMeta,
            '_interactions' => $interactionsMap,
            '_component_props' => $componentProps,
            '_cell_meta' => $cellMeta,
            'cells' => $cells,
            'meta' => [],
        ];

        return $table->transformRow($serializedRow, $row, $context);
    }

    /**
     * @param  array<string|int, bool>|null  $batchMap
     */
    private function resolveBatchAuthorization(
        ?array $batchMap,
        string|int $rawKey,
        string $encodedKey,
    ): ?bool {
        if ($batchMap === null) {
            return null;
        }

        if (array_key_exists($encodedKey, $batchMap)) {
            return (bool) $batchMap[$encodedKey];
        }

        if (array_key_exists($rawKey, $batchMap)) {
            return (bool) $batchMap[$rawKey];
        }

        return null;
    }

    /**
     * Serialize an expandable row's RowDetail panel including actions and scoped child sub-tables.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  ExpandableRow<mixed>  $expandable
     * @return array{
     *     row_key: string,
     *     version: string|null,
     *     heading: string|null,
     *     sections: list<array<string, mixed>>,
     *     actions: list<array<string, mixed>>,
     *     sub_tables: array<string, array<string, mixed>>,
     * }
     */
    public function serializeRowDetail(
        AbstractTable $table,
        TableConfig $config,
        ExpandableRow $expandable,
        mixed $row,
        string $encodedRowKey,
        Request $request,
    ): array {
        $detail = $expandable->buildDetail($row, $request);
        $version = $this->resolveRowVersion($config, $row);

        $actionsPayload = $this->serializeDetailActions($detail->getActionItems(), $table, $config, $row, $request);

        $parentContext = $table->context();
        $rootTableClass = $parentContext->rootTableClass() ?? $table::class;
        $rootRoutePrefix = $parentContext->rootRoutePrefix() ?? $config->getRouteNamePrefix();
        $container = Container::getInstance();

        $rootTable = $rootTableClass === $table::class
            ? $table
            : $container->make($rootTableClass)->withContext($parentContext)->forRoutePrefix($rootRoutePrefix);

        $rootTableScope = $this->rowKeyEncoders->tableScope($rootTable);
        $rootRouteScope = $this->rowKeyEncoders->routeScope($rootTable);
        $scopeTokenHelper = $this->resolveScopeTokens();

        $subTablesPayload = [];
        $blockedSubTableKeys = [];

        foreach ($detail->getSubTables() as $subKey => $subDef) {
            $chain = $parentContext->scopeChain();
            $chain[] = [
                'type' => 'sub_table',
                'key' => $subKey,
                'row_key' => $encodedRowKey,
            ];

            $scopeToken = $scopeTokenHelper->encode($chain, $rootTableScope, $rootRouteScope);
            $childContext = $parentContext
                ->withPrefill(null)
                ->withBoundParent($table, $row)
                ->withScope($scopeToken, $rootTableClass, $rootRoutePrefix, $chain);

            /** @var AbstractTable<mixed> $subTable */
            $subTable = $container->make($subDef->tableClass)->withContext($childContext);
            $subTable = $subDef->apply($subTable, $row, $request);

            $subTable = $subTable->withContext(
                $subTable->context()
                    ->withBoundParent($table, $row)
                    ->withScope($scopeToken, $rootTableClass, $rootRoutePrefix, $chain),
            );

            $subConfig = $subTable->resolveConfig();

            if (! PolicyResolver::authorizeTable($subTable, $subConfig, $request)) {
                $blockedSubTableKeys[$subKey] = true;

                continue;
            }

            $subTablesPayload[$subKey] = $subTable->toInertiaProp($this->duplicateCleanSubRequest($request));
        }

        $sections = $this->filterUnauthorizedSubTableSections($detail->toSectionsArray(), $blockedSubTableKeys);

        return [
            'row_key' => $encodedRowKey,
            'version' => $version,
            'heading' => $detail->getHeading(),
            'sections' => $sections,
            'actions' => $actionsPayload,
            'sub_tables' => $subTablesPayload,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $sections
     * @param  array<string, bool>  $blockedSubTableKeys
     * @return list<array<string, mixed>>
     */
    private function filterUnauthorizedSubTableSections(array $sections, array $blockedSubTableKeys): array
    {
        if ($blockedSubTableKeys === []) {
            return $sections;
        }

        $filtered = [];

        foreach ($sections as $section) {
            $type = $section['type'] ?? null;

            if ($type === 'sub_table') {
                $subKey = $section['data']['sub_table_key'] ?? null;

                if (is_string($subKey) && isset($blockedSubTableKeys[$subKey])) {
                    continue;
                }
            } elseif ($type === 'tabs' && is_array($section['data']['tabs'] ?? null)) {
                $tabs = [];

                foreach ($section['data']['tabs'] as $tabEntry) {
                    if (! is_array($tabEntry)) {
                        continue;
                    }

                    $tabSections = is_array($tabEntry['sections'] ?? null)
                        ? $this->filterUnauthorizedSubTableSections($tabEntry['sections'], $blockedSubTableKeys)
                        : [];
                    $tabEntry['sections'] = $tabSections;
                    $tabs[] = $tabEntry;
                }

                $section['data']['tabs'] = $tabs;
            }

            $filtered[] = $section;
        }

        return $filtered;
    }

    /**
     * @param  list<Action<mixed>|ActionGroup>  $items
     * @param  AbstractTable<mixed>  $table
     * @return list<array<string, mixed>>
     */
    private function serializeDetailActions(
        array $items,
        AbstractTable $table,
        TableConfig $config,
        mixed $row,
        Request $request,
    ): array {
        $serialized = [];

        foreach ($items as $item) {
            if ($item instanceof ActionGroup) {
                if (! $item->isAuthorized($request)) {
                    continue;
                }

                $children = [];

                foreach ($item->getActions() as $child) {
                    if (PolicyResolver::authorizeAction($child, $table, $config, $request, $row)) {
                        $children[] = $this->serializeDetailSingleAction($child, $row, $request);
                    }
                }

                if ($children !== []) {
                    $groupSchema = $item->toSchema($request, false);

                    if ($groupSchema !== null) {
                        $groupSchema['actions'] = $children;
                        $serialized[] = $groupSchema;
                    }
                }

                continue;
            }

            if ($item instanceof Action && PolicyResolver::authorizeAction($item, $table, $config, $request, $row)) {
                $serialized[] = $this->serializeDetailSingleAction($item, $row, $request);
            }
        }

        return $serialized;
    }

    /**
     * @param  Action<mixed>  $action
     * @return array<string, mixed>
     */
    private function serializeDetailSingleAction(Action $action, mixed $row, Request $request): array
    {
        $schema = $action->toSchema($request, forBulk: false);
        $schema['label'] = $action->getLabel($row, $request);

        if ($action->getType() === ActionType::Route) {
            $meta = $action->resolveRowMeta($row, $request);

            if (isset($meta['url']) && is_string($meta['url'])) {
                $schema['route']['url'] = $meta['url'];
            }

            if (isset($meta['payload']) && is_array($meta['payload'])) {
                $schema['route']['payload'] = $meta['payload'];
            }
        }

        return $schema;
    }

    private function duplicateCleanSubRequest(Request $request): Request
    {
        $subRequest = $request->duplicate(query: []);
        $subRequest->setUserResolver($request->getUserResolver());
        $subRequest->setRouteResolver($request->getRouteResolver());

        if ($request->hasSession()) {
            $subRequest->setLaravelSession($request->session());
        }

        return $subRequest;
    }

    private function resolveScopeTokens(): SubTableScopeToken
    {
        if ($this->scopeTokens !== null) {
            return $this->scopeTokens;
        }

        $container = Container::getInstance();

        return $container->bound(SubTableScopeToken::class)
            ? $container->make(SubTableScopeToken::class)
            : new SubTableScopeToken;
    }

    /**
     * @param  list<Action<mixed>|ActionGroup>  $items
     * @param  AbstractTable<mixed>  $table
     * @return list<array<string, mixed>>
     */
    private function serializeActionsSchema(
        array $items,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        bool $forBulk,
    ): array {
        $schemas = [];

        foreach ($items as $item) {
            if ($item instanceof ActionGroup) {
                if (! $item->isAuthorized($request)) {
                    continue;
                }

                $children = [];

                foreach ($item->getActions() as $child) {
                    if (PolicyResolver::authorizeActionForSchema($child, $table, $config, $request)) {
                        $children[] = $child->toSchema($request, $forBulk);
                    }
                }

                if ($children !== []) {
                    $groupSchema = $item->toSchema($request, $forBulk);

                    if ($groupSchema !== null) {
                        $groupSchema['actions'] = $children;
                        $schemas[] = $groupSchema;
                    }
                }

                continue;
            }

            if ($item instanceof Action && PolicyResolver::authorizeActionForSchema($item, $table, $config, $request)) {
                $schemas[] = $item->toSchema($request, $forBulk);
            }
        }

        return $schemas;
    }

    /**
     * @param  list<Action<mixed>|ActionGroup>  $items
     * @return list<Action<mixed>>
     */
    private function flattenAuthorizedActions(array $items, Request $request): array
    {
        $flat = [];

        foreach ($items as $item) {
            if ($item instanceof ActionGroup) {
                if (! $item->isAuthorized($request)) {
                    continue;
                }

                foreach ($item->getActions() as $child) {
                    $flat[] = $child;
                }

                continue;
            }

            if ($item instanceof Action) {
                $flat[] = $item;
            }
        }

        return $flat;
    }

    /**
     * @param  list<Action<mixed>|ActionGroup>  $bulkActions
     */
    private function isRowSelectionEnabled(
        TableConfig $config,
        ?SelectionConfig $selectionConfig,
        array $bulkActions,
    ): bool {
        if ($config->hasExplicitRowSelection()) {
            return $config->allowsRowSelection();
        }

        return $selectionConfig !== null || $bulkActions !== [];
    }

    private function isSelectAllMatchingEnabled(TableConfig $config, ?SelectionConfig $selectionConfig): bool
    {
        return $config->allowsSelectAllMatching()
            && ($selectionConfig === null || $selectionConfig->getAllowSelectAllMatching() !== false);
    }

    /**
     * @return list<string>
     */
    private function resolveRtlLocales(): array
    {
        $locales = ContainerConfig::get('tabula.localization.rtl_locales', ['ar', 'he', 'fa', 'ur']);

        if (! is_array($locales)) {
            return ['ar', 'he', 'fa', 'ur'];
        }

        return array_values(array_map('strval', $locales));
    }

    private function resolveDefaultPinSelectedRows(): bool
    {
        return ContainerConfig::bool('tabula.defaults.pin_selected_rows', true);
    }

    private function resolvePreferenceManager(): PreferenceManager
    {
        if ($this->preferenceManager !== null) {
            return $this->preferenceManager;
        }

        $container = Container::getInstance();

        return $container->bound(PreferenceManager::class)
            ? $container->make(PreferenceManager::class)
            : new PreferenceManager;
    }

    private function resolveRowLockManager(): RowLockManager
    {
        if ($this->rowLocks !== null) {
            return $this->rowLocks;
        }

        $container = Container::getInstance();

        return $container->bound(RowLockManager::class)
            ? $container->make(RowLockManager::class)
            : new RowLockManager;
    }

    private function resolveSnapshotManager(): SnapshotManager
    {
        if ($this->snapshotManager !== null) {
            return $this->snapshotManager;
        }

        $container = Container::getInstance();

        return $container->bound(SnapshotManager::class)
            ? $container->make(SnapshotManager::class)
            : new SnapshotManager;
    }

    private function resolvePromptLibraryManager(): AiPromptLibraryManager
    {
        if ($this->promptLibraryManager !== null) {
            return $this->promptLibraryManager;
        }

        $container = Container::getInstance();

        return $container->bound(AiPromptLibraryManager::class)
            ? $container->make(AiPromptLibraryManager::class)
            : new AiPromptLibraryManager;
    }

    /**
     * @return array{
     *     highlight_key: string|null,
     *     open_key: string|null,
     *     highlight_row: array<string, mixed>|null,
     *     open_row: array<string, mixed>|null,
     *     open_detail: array<string, mixed>|null,
     * }|null
     */
    private function resolveDeepLink(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        TableQueryContext $context,
        Request $request,
    ): ?array {
        $prefix = $config->getUrlParamPrefix();
        $rawHighlight = $prefix !== null && $prefix !== ''
            ? $request->query("{$prefix}.highlight")
            : $request->query('highlight');
        $rawOpen = $prefix !== null && $prefix !== ''
            ? $request->query("{$prefix}.open")
            : $request->query('open');

        $highlightToken = is_string($rawHighlight) && trim($rawHighlight) !== '' ? trim($rawHighlight) : null;
        $openToken = is_string($rawOpen) && trim($rawOpen) !== '' ? trim($rawOpen) : null;

        if ($highlightToken === null && $openToken === null) {
            return null;
        }

        [$hlModel, $hlRow] = $highlightToken !== null
            ? $this->resolveDeepLinkEntry($highlightToken, $table, $config, $context, $request)
            : [null, null];

        if ($openToken === null) {
            [$openModel, $openRow] = [null, null];
        } elseif ($openToken === $highlightToken) {
            [$openModel, $openRow] = [$hlModel, $hlRow];
        } else {
            [$openModel, $openRow] = $this->resolveDeepLinkEntry($openToken, $table, $config, $context, $request);
        }

        $openDetail = null;
        $rowComponent = $table->rowComponent();

        if ($openModel !== null
            && $openRow !== null
            && $rowComponent instanceof ExpandableRow
            && PolicyResolver::authorizeExpandableRow($rowComponent, $table, $config, $request, $openModel)) {
            $openDetail = $this->serializeRowDetail($table, $config, $rowComponent, $openModel, (string) $openRow['_key'], $request);
        }

        return [
            'highlight_key' => $hlRow !== null ? (string) $hlRow['_key'] : null,
            'open_key' => $openRow !== null ? (string) $openRow['_key'] : null,
            'highlight_row' => $hlRow,
            'open_row' => $openRow,
            'open_detail' => $openDetail,
        ];
    }

    /**
     * @return array{0: mixed, 1: array<string, mixed>|null}
     */
    private function resolveDeepLinkEntry(
        string $encodedKey,
        AbstractTable $table,
        TableConfig $config,
        TableQueryContext $context,
        Request $request,
    ): array {
        try {
            $decodedId = $this->rowKeyEncoders->encoder($config->getRowKeyEncoder())->decode(
                $encodedKey,
                $this->rowKeyEncoders->tableScope($table),
                $this->rowKeyEncoders->routeScope($table),
                $this->rowKeyEncoders->actorScope($request),
            );
        } catch (Throwable) {
            return [null, null];
        }

        $model = $this->loadDeepLinkModel($table, $config, $decodedId, $context, $request);

        if ($model === null) {
            return [null, null];
        }

        try {
            $table->authorizeMany(new Collection([$model]), $request);
        } catch (AuthorizationException) {
            return [null, null];
        }

        return [$model, $this->serializeRow($table, $config, $model, $request, $context)];
    }

    private function loadDeepLinkModel(
        AbstractTable $table,
        TableConfig $config,
        string|int $decodedId,
        TableQueryContext $context,
        Request $request,
    ): mixed {
        $customDs = $table->dataSource();

        if ($customDs !== null) {
            return $customDs->findRow((string) $decodedId, $context);
        }

        $query = $table->query();
        TableQueryEngine::applyReadConnectionToBuilder($query, $config, $request, $table);

        $eagerLoads = [];

        foreach ($context->visibleColumns as $column) {
            foreach ($column->getEagerLoads() as $rel) {
                $eagerLoads[] = $rel;
            }

            if ($column instanceof ComputedColumn) {
                $column->applySelectRaw($query);
            } elseif ($column->isRelationAggregate()) {
                $column->applyAggregate($query);
            }
        }

        if ($eagerLoads !== []) {
            $query->with(array_values(array_unique($eagerLoads)));
        }

        $table->beforeQuery($query, $context);

        return $query->where($query->getModel()->qualifyColumn($config->getRowKey()), $decodedId)->first();
    }

    /**
     * @param  array<string, string>  $map
     * @return list<array{key: string, label: string}>
     */
    private function formatAiOptionList(array $map): array
    {
        $options = [];

        foreach ($map as $key => $label) {
            $options[] = ['key' => $key, 'label' => $label];
        }

        return $options;
    }
}
