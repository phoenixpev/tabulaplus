<?php

declare(strict_types=1);

namespace Tabula\Query;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Actions\Action;
use Tabula\Actions\ActionGroup;
use Tabula\Actions\SelectionConfig;
use Tabula\Columns\Column;
use Tabula\Columns\ColumnSet;
use Tabula\Components\ComponentInteraction;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\Filters\Filter;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\TabulaManager;
use Tabula\Views\ColumnPreferences;

/**
 * Serializes table schema, dynamic state, encrypted row keys, pagination metadata, and endpoints into the frozen v1 wire envelope.
 */
final class TablePayloadSerializer
{
    public function __construct(
        private readonly RowKeyEncoderManager $rowKeyEncoders,
        private readonly TableRouteRegistry $routeRegistry,
        private readonly ?PreferenceManager $preferenceManager = null,
    ) {}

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

        foreach ($builder->columns() as $column) {
            $column->assertValidEditableConfiguration();
        }

        $context = $execution->context;
        $schema = $this->buildSchema($table, $config, $builder, $state, $context->visibleColumns, $context->visibleFilters, $request);
        $schemaHash = hash('sha256', json_encode($schema, JSON_THROW_ON_ERROR));

        $ifNoneMatch = $request->header('If-None-Match-Schema');

        if (is_string($ifNoneMatch) && trim($ifNoneMatch, "\" \t\n\r\0\x0B") === $schemaHash) {
            $includeSchema = false;
        }

        $dynamic = $this->buildDynamic($table, $config, $builder, $state, $context->visibleColumns, $context->visibleFilters, $request);
        $data = $this->serializeRows($table, $config, $builder, $context, $execution, $request);
        $endpoints = $this->routeRegistry->endpointsFor($table, $config, $request);

        return [
            'contract_version' => TabulaManager::CONTRACT_VERSION,
            'schema_hash' => $schemaHash,
            'schema' => $includeSchema ? $schema : null,
            'dynamic' => $dynamic,
            'data' => $data,
            'summaries' => $execution->summaries,
            'groups' => $execution->groups,
            'charts' => $execution->charts,
            'meta' => $execution->result->toMetaArray(),
            'state' => $state->toArray(),
            'endpoints' => $endpoints,
            'debug' => $execution->debug,
        ];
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

        return $this->serializeSingleRow(
            table: $table,
            config: $config,
            builder: $builder,
            context: $queryContext,
            row: $row,
            request: $request,
            rowActions: $rowActions,
            bulkActions: $bulkActions,
            actionAuthManyMaps: [],
            interactionAuthManyMaps: [],
            timezone: $timezone,
            now: $now,
        );
    }

    public function resolveRowVersion(TableConfig $config, mixed $row): ?string
    {
        $versionColumn = $config->getVersionColumn();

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

        $filterSchemas = array_map(
            static fn (Filter $filter): array => $filter->toSchema($request),
            $visibleFilters,
        );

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

        $emptyStateSchema = $table->emptyState()?->toSchema($request) ?? [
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
        $exportsEnabled = $exportConfig !== null && $exportConfig->isAuthorized($request);

        $importConfig = $table->import();
        $importsEnabled = $importConfig !== null && $importConfig->isAuthorized($request);

        $columnSetSchemas = [];

        foreach ($builder->columnSets() as $set) {
            if ($set instanceof ColumnSet && $set->isVisible($request)) {
                $columnSetSchemas[] = $set->toSchema($visibleColumnKeys);
            }
        }

        return [
            'name' => $table->name(),
            'schema_version' => $table->schemaVersion(),
            'inertia_prop' => $config->getInertiaPropName() ?? "{$table->name()}Table",
            'url_param_prefix' => $config->getUrlParamPrefix(),
            'transport' => $config->getTransport()->value,
            'row_key' => $config->getRowKey(),
            'pagination_mode' => $config->getPaginationMode()->value,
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
                'keyboard_navigation' => $config->allowsKeyboardNavigation(),
                'row_expanding' => false,
                'row_selection' => $rowSelectionEnabled,
                'select_all_matching' => $selectAllMatchingEnabled,
                'selection_summaries' => $selectionSummaryKeys !== [],
                'saved_views' => $savedViewsEnabled,
                'shared_views' => $sharedViewsEnabled,
                'component_interactions' => $hasInteractions,
                'precognition' => true,
                'batch_cell_editing' => false,
                'row_pinning' => false,
                'highlight_search' => $config->highlightsSearch(),
                'context_menu' => false,
                'exports' => $exportsEnabled,
                'imports' => $importsEnabled,
                'printable' => false,
                'reorderable' => false,
                'shareable_snapshots' => $config->allowsShareableSnapshots(),
            ],
            'locale' => $locale,
            'dir' => in_array($primaryLocale, $rtlLocales, true) ? 'rtl' : 'ltr',
            'timezone' => $state->timezone,
            'i18n' => [],
            'view_modes' => [
                [
                    'key' => 'table',
                    'label' => 'Table',
                    'icon' => 'table',
                    'component' => 'tabula:view-table',
                    'default' => true,
                    'props' => [],
                ],
            ],
            'group_by_options' => [],
            'column_sets' => $columnSetSchemas,
            'charts_enabled' => false,
            'filter_layout' => $config->getFilterLayout()->value,
            'selection' => $selectionSchema,
            'quick_create' => $table->quickCreate()?->toSchema($request),
            'mobile_layout' => [
                'mode' => 'scroll',
                'breakpoint' => 'md',
            ],
            'broadcast' => null,
            'poll_interval_ms' => null,
            'default_density' => $config->getDefaultDensity()->value,
            'column_groups' => [],
            'tabs' => [],
            'header_actions' => $this->serializeActionsSchema($builder->headerActions(), $request, forBulk: false),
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
            'row_actions' => $this->serializeActionsSchema($builder->rowActions(), $request, forBulk: false),
            'bulk_actions' => $this->serializeActionsSchema($bulkActionItems, $request, forBulk: true),
            'exports' => $exportsEnabled ? $exportConfig->toSchema() : null,
            'imports' => $importsEnabled ? $importConfig->toSchema() : null,
            'preference_driver' => $effectivePreferenceDriver,
            'state_driver' => $config->getStateDriver(),
        ];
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
     * @return array<string, mixed>
     */
    private function buildDynamic(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        TableQueryState $state,
        array $visibleColumns,
        array $visibleFilters,
        Request $request,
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
                ->migrateAndSanitize($table, $config, $visibleColumns, $visibleFilters)
                ->toWireArray();
        }

        if ($config->allowsSavedViews()) {
            foreach ($store->listViews($request, $table->name()) as $savedView) {
                $canEdit = $preferenceManager->canEditView($savedView, $request, $config);
                $views[] = $savedView
                    ->withCanEdit($canEdit)
                    ->migrateAndSanitize($table, $config, $visibleColumns, $visibleFilters)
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
            'tab_counts' => [],
            'views' => $views,
            'preferences' => $effectivePrefs->toDynamicArray($config, $state->perPage),
            'client_storage_scope' => $clientStorageScope,
        ];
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
    ): array {
        $pageModels = $execution->result->rows;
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

        $timezone = $context->state->timezone;
        $now = $context->state->now;
        $rows = [];

        foreach ($pageModels as $row) {
            $rows[] = $this->serializeSingleRow(
                table: $table,
                config: $config,
                builder: $builder,
                context: $context,
                row: $row,
                request: $request,
                rowActions: $rowActions,
                bulkActions: $bulkActions,
                actionAuthManyMaps: $actionAuthManyMaps,
                interactionAuthManyMaps: $interactionAuthManyMaps,
                timezone: $timezone,
                now: $now,
            );
        }

        return $rows;
    }

    /**
     * @param  list<Action<mixed>>  $rowActions
     * @param  list<Action<mixed>>  $bulkActions
     * @param  array<string, array<string|int, bool>>  $actionAuthManyMaps
     * @param  array<string, array<string, array<string|int, bool>>>  $interactionAuthManyMaps
     * @return array<string, mixed>
     */
    private function serializeSingleRow(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        TableQueryContext $context,
        mixed $row,
        Request $request,
        array $rowActions,
        array $bulkActions,
        array $actionAuthManyMaps,
        array $interactionAuthManyMaps,
        string $timezone,
        string $now,
    ): array {
        $encoder = $this->rowKeyEncoders->encoder($config->getRowKeyEncoder());
        $tableScope = $this->rowKeyEncoders->tableScope($table);
        $routeScope = $this->rowKeyEncoders->routeScope($table);
        $actorScope = $this->rowKeyEncoders->actorScope($request);

        $rowKeyColumn = $config->getRowKey();
        $rawKey = data_get($row, $rowKeyColumn);

        if ((! is_int($rawKey) && ! is_string($rawKey)) || $rawKey === '') {
            throw InvalidRowKeyException::malformed();
        }

        $encodedKey = $encoder->encode(
            $rawKey,
            $tableScope,
            $routeScope,
            $actorScope,
        );

        $version = $this->resolveRowVersion($config, $row);
        $rowComponent = $table->rowComponent();

        $cells = [];
        $componentProps = [];
        $cellMeta = [];
        $interactionsMap = [];

        foreach ($context->visibleColumns as $column) {
            $colKey = $column->getKey();
            $rawValue = $column->extractValue($row);
            $component = $column->getComponent();

            $cells[$colKey] = $component->serializeValue($rawValue, $row);
            $rowProps = $component->rowProps($row, $rawValue, $request);

            if ($rowProps !== []) {
                $componentProps[$colKey] = $rowProps;
            }

            $resolvedCellMeta = $column->resolveCellMeta($row, $rawValue, $timezone, $now);

            if ($resolvedCellMeta !== []) {
                $cellMeta[$colKey] = $resolvedCellMeta;
            }

            $allowedColInteractions = [];

            foreach ($component->interactions() as $interaction) {
                $intName = $interaction->getName();
                $batchMap = $interactionAuthManyMaps[$colKey][$intName] ?? null;

                if ($this->resolveAuthorizedFromBatchOrCallback($batchMap, $rawKey, $encodedKey, fn (): bool => $interaction->isAuthorized($request, $row))) {
                    $allowedColInteractions[] = $intName;
                }
            }

            if ($allowedColInteractions !== []) {
                $interactionsMap[$colKey] = $allowedColInteractions;
            }
        }

        if ($rowComponent !== null) {
            $rowCompProps = $rowComponent->rowProps($row, $request);

            if ($rowCompProps !== []) {
                $componentProps['_row'] = $rowCompProps;
            }

            $allowedRowInteractions = [];

            foreach ($rowComponent->interactions() as $interaction) {
                if (! $interaction instanceof ComponentInteraction) {
                    continue;
                }

                $intName = $interaction->getName();
                $batchMap = $interactionAuthManyMaps['_row'][$intName] ?? null;

                if ($this->resolveAuthorizedFromBatchOrCallback($batchMap, $rawKey, $encodedKey, fn (): bool => $interaction->isAuthorized($request, $row))) {
                    $allowedRowInteractions[] = $intName;
                }
            }

            if ($allowedRowInteractions !== []) {
                $interactionsMap['_row'] = $allowedRowInteractions;
            }
        }

        $selectionConfig = $config->getSelectionConfig();
        $rowSelectionEnabled = $this->isRowSelectionEnabled($config, $selectionConfig, $builder->bulkActions());

        $isSelectable = $rowSelectionEnabled
            ? ($selectionConfig === null || $selectionConfig->isRowSelectable($row, $request))
            : false;

        $unselectableReason = ($rowSelectionEnabled && ! $isSelectable && $selectionConfig !== null)
            ? $selectionConfig->unselectableReason($row, $request)
            : null;

        $selectionCohort = $selectionConfig !== null ? $selectionConfig->resolveCohort($row) : [];

        foreach ($bulkActions as $bulkAction) {
            if ($bulkAction->hasCohortConstraint()) {
                $selectionCohort = array_merge($selectionCohort, $bulkAction->resolveCohort($row));
            }
        }

        $allowedBulkActions = [];

        foreach ($bulkActions as $bulkAction) {
            if ($bulkAction->isRowEligible($row, $request) && $bulkAction->isAuthorized($request, $row)) {
                $allowedBulkActions[] = $bulkAction->getKey();
            }
        }

        $allowedRowActions = [];
        $actionMeta = [];

        foreach ($rowActions as $rowAction) {
            $actionKey = $rowAction->getKey();
            $batchMap = $actionAuthManyMaps[$actionKey] ?? null;

            if (! $this->resolveAuthorizedFromBatchOrCallback($batchMap, $rawKey, $encodedKey, fn (): bool => $rowAction->isAuthorized($request, $row))) {
                continue;
            }

            $allowedRowActions[] = $actionKey;
            $meta = $rowAction->resolveRowMeta($row, $request);

            if ($meta !== []) {
                $actionMeta[$actionKey] = $meta;
            }
        }

        $serializedRow = [
            '_key' => $encodedKey,
            '_ref' => null,
            '_version' => $version,
            '_tone' => $table->rowTone($row),
            '_url' => $table->rowUrl($row, $request),
            '_expandable' => false,
            '_pinned' => null,
            '_locked_by' => null,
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
     * @param  callable(): bool  $fallback
     */
    private function resolveAuthorizedFromBatchOrCallback(
        ?array $batchMap,
        string|int $rawKey,
        string $encodedKey,
        callable $fallback,
    ): bool {
        if ($batchMap !== null) {
            if (array_key_exists($encodedKey, $batchMap)) {
                return (bool) $batchMap[$encodedKey];
            }

            if (array_key_exists($rawKey, $batchMap)) {
                return (bool) $batchMap[$rawKey];
            }
        }

        return $fallback();
    }

    /**
     * @param  list<Action<mixed>|ActionGroup>  $items
     * @return list<array<string, mixed>>
     */
    private function serializeActionsSchema(array $items, Request $request, bool $forBulk): array
    {
        $schemas = [];

        foreach ($items as $item) {
            if ($item instanceof ActionGroup) {
                $groupSchema = $item->toSchema($request, $forBulk);

                if ($groupSchema !== null) {
                    $schemas[] = $groupSchema;
                }

                continue;
            }

            if ($item instanceof Action && $item->isAuthorizedForSchema($request)) {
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
        $container = Container::getInstance();

        if (! $container->bound('config')) {
            return ['ar', 'he', 'fa', 'ur'];
        }

        /** @var ConfigRepository $repo */
        $repo = $container->make('config');
        $locales = $repo->get('tabula.localization.rtl_locales', ['ar', 'he', 'fa', 'ur']);

        if (! is_array($locales)) {
            return ['ar', 'he', 'fa', 'ur'];
        }

        return array_values(array_map('strval', $locales));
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
}
