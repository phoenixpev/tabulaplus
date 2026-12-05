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
use Tabula\Columns\Column;
use Tabula\Enums\PinPosition;
use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\Filters\Filter;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\TableConfig;
use Tabula\TabulaManager;

/**
 * Serializes table schema, dynamic state, encrypted row keys, pagination metadata, and endpoints into the frozen v1 wire envelope.
 */
final class TablePayloadSerializer
{
    public function __construct(
        private readonly RowKeyEncoderManager $rowKeyEncoders,
        private readonly TableRouteRegistry $routeRegistry,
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
     *     endpoints: array<string, string>,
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
        $context = $execution->context;
        $schema = $this->buildSchema($table, $config, $state, $context->visibleColumns, $context->visibleFilters, $request);
        $schemaHash = hash('sha256', json_encode($schema, JSON_THROW_ON_ERROR));

        $ifNoneMatch = $request->header('If-None-Match-Schema');

        if (is_string($ifNoneMatch) && trim($ifNoneMatch, "\" \t\n\r\0\x0B") === $schemaHash) {
            $includeSchema = false;
        }

        $dynamic = $this->buildDynamic($table, $config, $state, $context->visibleColumns, $request);
        $data = $this->serializeRows($table, $config, $context, $execution, $request);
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
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  list<Filter<Model>>  $visibleFilters
     * @return array<string, mixed>
     */
    private function buildSchema(
        AbstractTable $table,
        TableConfig $config,
        TableQueryState $state,
        array $visibleColumns,
        array $visibleFilters,
        Request $request,
    ): array {
        $searchConfig = $table->search();
        $rowComponent = $table->rowComponent();

        $hasInteractions = $rowComponent !== null && $rowComponent->interactions() !== [];
        $columnSchemas = [];

        foreach ($visibleColumns as $column) {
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
                'row_selection' => $config->allowsRowSelection(),
                'select_all_matching' => $config->allowsSelectAllMatching(),
                'selection_summaries' => false,
                'saved_views' => $config->allowsSavedViews(),
                'shared_views' => $config->allowsSharedViews(),
                'component_interactions' => $hasInteractions,
                'precognition' => true,
                'batch_cell_editing' => false,
                'row_pinning' => false,
                'highlight_search' => $config->highlightsSearch(),
                'context_menu' => false,
                'exports' => false,
                'imports' => false,
                'printable' => false,
                'reorderable' => false,
                'shareable_snapshots' => false,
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
            'column_sets' => [],
            'charts_enabled' => false,
            'filter_layout' => 'toolbar',
            'selection' => [
                'enabled' => $config->allowsRowSelection(),
                'select_all_matching' => $config->allowsSelectAllMatching(),
                'summaries' => [],
                'match_columns' => [],
                'match_reason' => null,
            ],
            'quick_create' => null,
            'mobile_layout' => [
                'mode' => 'scroll',
                'breakpoint' => 'md',
            ],
            'broadcast' => null,
            'poll_interval_ms' => null,
            'default_density' => $config->getDefaultDensity()->value,
            'column_groups' => [],
            'tabs' => [],
            'header_actions' => [],
            'empty_state' => [
                'heading' => trans('tabula::tabula.empty.heading'),
                'description' => trans('tabula::tabula.empty.description'),
                'icon' => 'inbox',
                'action' => null,
                'filtered_heading' => trans('tabula::tabula.empty.filtered_heading'),
                'filtered_description' => trans('tabula::tabula.empty.filtered_description'),
            ],
            'search' => $searchConfig?->toSchema(),
            'row_component' => $rowComponent !== null
                ? [
                    'name' => $rowComponent->component(),
                    'props' => $rowComponent->schemaProps($request),
                    'interactions' => $rowComponent->interactions(),
                ]
                : null,
            'columns' => $columnSchemas,
            'filters' => $filterSchemas,
            'row_actions' => [],
            'bulk_actions' => [],
            'exports' => null,
            'preference_driver' => $config->getPreferenceDriver(),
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
     * @return array<string, mixed>
     */
    private function buildDynamic(
        AbstractTable $table,
        TableConfig $config,
        TableQueryState $state,
        array $visibleColumns,
        Request $request,
    ): array {
        $defaultVisible = [];
        $order = [];
        $leftPinned = [];
        $rightPinned = [];

        foreach ($visibleColumns as $column) {
            $key = $column->getKey();
            $order[] = $key;

            if (! $column->isHiddenByDefault()) {
                $defaultVisible[] = $key;
            }

            if ($column->getDefaultPin() === PinPosition::Left) {
                $leftPinned[] = $key;
            } elseif ($column->getDefaultPin() === PinPosition::Right) {
                $rightPinned[] = $key;
            }
        }

        $routeScope = $this->rowKeyEncoders->routeScope($table);
        $routePart = $routeScope !== '' ? substr(hash('sha256', $routeScope), 0, 12) : 'global';
        $user = $request->user();
        $userPart = $user !== null
            ? 'u_'.substr(hash('sha256', (string) $user->getAuthIdentifier()), 0, 12)
            : 'guest';

        return [
            'tab_counts' => [],
            'views' => [],
            'preferences' => [
                'density' => $config->getDefaultDensity()->value,
                'per_page' => $state->perPage,
                'columns' => [
                    'visible' => $defaultVisible,
                    'order' => $order,
                    'pinned' => [
                        'left' => $leftPinned,
                        'right' => $rightPinned,
                    ],
                    'widths' => [],
                ],
            ],
            'client_storage_scope' => "{$routePart}:{$userPart}",
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function serializeRows(
        AbstractTable $table,
        TableConfig $config,
        TableQueryContext $context,
        TableExecutionResult $execution,
        Request $request,
    ): array {
        $encoder = $this->rowKeyEncoders->encoder($config->getRowKeyEncoder());
        $tableScope = $this->rowKeyEncoders->tableScope($table);
        $routeScope = $this->rowKeyEncoders->routeScope($table);
        $actorScope = $this->rowKeyEncoders->actorScope($request);

        $rowKeyColumn = $config->getRowKey();
        $versionColumn = $config->getVersionColumn();
        $rowComponent = $table->rowComponent();
        $selectable = $config->allowsRowSelection();

        $rows = [];

        foreach ($execution->result->rows as $row) {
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

            $version = null;

            if ($versionColumn !== null) {
                $rawVersion = data_get($row, $versionColumn);

                if ($rawVersion instanceof DateTimeInterface) {
                    $version = CarbonImmutable::instance($rawVersion)->utc()->toIso8601String();
                } elseif ($rawVersion !== null) {
                    $version = (string) $rawVersion;
                }
            }

            $cells = [];
            $componentProps = [];

            foreach ($context->visibleColumns as $column) {
                $colKey = $column->getKey();
                $rawValue = $column->extractValue($row);
                $component = $column->getComponent();

                $cells[$colKey] = $component->serializeValue($rawValue, $row);
                $rowProps = $component->rowProps($row, $rawValue, $request);

                if ($rowProps !== []) {
                    $componentProps[$colKey] = $rowProps;
                }
            }

            if ($rowComponent !== null) {
                $rowCompProps = $rowComponent->rowProps($row, $request);

                if ($rowCompProps !== []) {
                    $componentProps['_row'] = $rowCompProps;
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
                '_selectable' => $selectable,
                '_unselectable_reason' => null,
                '_selection_cohort' => [],
                '_bulk_actions' => [],
                '_actions' => [],
                '_action_meta' => [],
                '_interactions' => [],
                '_component_props' => $componentProps,
                '_cell_meta' => [],
                'cells' => $cells,
                'meta' => [],
            ];

            $rows[] = $table->transformRow($serializedRow, $row, $context);
        }

        return $rows;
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
}
