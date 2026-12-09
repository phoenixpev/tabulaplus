<?php

declare(strict_types=1);

namespace Tabula;

use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Tabula\Actions\Action;
use Tabula\Actions\ActionGroup;
use Tabula\Charts\ChartSeries;
use Tabula\Columns\Column;
use Tabula\Columns\ColumnGroup;
use Tabula\Columns\ColumnSet;
use Tabula\Contracts\TablePlugin;
use Tabula\Filters\Filter;
use Tabula\Filters\FilterPreset;
use Tabula\Grouping\RowGroup;
use Tabula\Support\ContainerConfig;
use Tabula\Tabs\TableTab;
use Tabula\Views\Modes\TableViewMode;
use Tabula\Views\PresetView;
use WeakMap;

/**
 * Mutable per-request resolution builder allowing TablePlugins to compose columns, filters, actions, presets, and column sets.
 */
final class TableBuilder
{
    /** @var WeakMap<Request, array<string, self>>|null */
    private static ?WeakMap $requestCache = null;

    /** @var list<Column<mixed>> */
    private array $columns = [];

    /** @var array<string, true> */
    private array $columnKeys = [];

    /** @var list<ColumnGroup> */
    private array $columnGroups = [];

    /** @var list<Filter<Model>> */
    private array $filters = [];

    /** @var list<TableTab> */
    private array $tabs = [];

    /** @var list<Action<mixed>|ActionGroup> */
    private array $headerActions = [];

    /** @var list<Action<mixed>|ActionGroup> */
    private array $rowActions = [];

    /** @var list<Action<mixed>|ActionGroup> */
    private array $bulkActions = [];

    /** @var list<PresetView> */
    private array $presetViews = [];

    /** @var list<ColumnSet> */
    private array $columnSets = [];

    /** @var list<TableViewMode> */
    private array $viewModes = [];

    /** @var list<RowGroup> */
    private array $groupByOptions = [];

    /** @var list<ChartSeries> */
    private array $charts = [];

    /** @var list<FilterPreset> */
    private array $filterPresets = [];

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function __construct(
        private readonly AbstractTable $table,
        private readonly TableConfig $config,
        private readonly Request $request,
    ) {
        $this->ingestColumns($table->columns(), $request);
        $this->filters = array_values($table->filters());
        $this->tabs = array_values($table->tabs());
        $this->headerActions = array_values($table->headerActions());
        $this->rowActions = array_values($table->rowActions());
        $this->bulkActions = array_values($table->bulkActions());
        $this->presetViews = array_values($table->presetViews());

        $setsByKey = [];

        foreach ($table->columnSets() as $set) {
            $setsByKey[$set->getKey()] = $set;
        }

        foreach ($config->getColumnSets() as $set) {
            $setsByKey[$set->getKey()] = $set;
        }

        $this->columnSets = array_values($setsByKey);
        $this->viewModes = array_values($table->viewModes());

        $configTree = $config->getTreeView();

        if ($configTree !== null && ! $this->hasViewMode('tree')) {
            $treeMode = clone $configTree;

            if ($this->viewModes === []) {
                $treeMode->default(true);
            }

            $this->viewModes[] = $treeMode;
        }

        $this->groupByOptions = array_values($table->groupByOptions());
        $this->charts = array_values($table->charts());
        $this->filterPresets = array_values($table->filterPresets());
    }

    /**
     * Resolve columns, filters, actions, preset views, and column sets after applying global and per-table plugins.
     *
     * @param  AbstractTable<mixed>  $table
     */
    public static function resolve(AbstractTable $table, TableConfig $config, Request $request): self
    {
        self::$requestCache ??= new WeakMap;

        $cacheKey = spl_object_id($table).'|'.spl_object_id($config);
        $bucket = self::$requestCache[$request] ?? [];

        if (isset($bucket[$cacheKey])) {
            return $bucket[$cacheKey];
        }

        $builder = self::buildResolved($table, $config, $request);

        foreach ($builder->columns() as $column) {
            $column->assertValidEditableConfiguration();
        }

        $bucket = self::$requestCache[$request] ?? [];
        $bucket[$cacheKey] = $builder;
        self::$requestCache[$request] = $bucket;

        return $builder;
    }

    /**
     * Resolve columns, filters, actions, preset views, and column sets for diagnostic inspection
     * without enforcing editable configuration validation or populating the request cache.
     *
     * @internal
     *
     * @param  AbstractTable<mixed>  $table
     */
    public static function resolveForDiagnostics(AbstractTable $table, TableConfig $config, Request $request): self
    {
        return self::buildResolved($table, $config, $request);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private static function buildResolved(AbstractTable $table, TableConfig $config, Request $request): self
    {
        $builder = new self($table, $config, $request);

        $plugins = array_merge(
            self::resolveGlobalPlugins(),
            $config->getPlugins(),
        );

        foreach ($plugins as $plugin) {
            $plugin->apply($builder, $table, $request);
        }

        return $builder;
    }

    public static function flushRequestCache(?Request $request = null): void
    {
        if (self::$requestCache === null) {
            return;
        }

        if ($request === null) {
            self::$requestCache = null;

            return;
        }

        unset(self::$requestCache[$request]);
    }

    public function config(): TableConfig
    {
        return $this->config;
    }

    /**
     * @return AbstractTable<mixed>
     */
    public function table(): AbstractTable
    {
        return $this->table;
    }

    public function request(): Request
    {
        return $this->request;
    }

    /**
     * @return list<Column<mixed>>
     */
    public function columns(): array
    {
        return $this->columns;
    }

    public function hasColumn(string $key): bool
    {
        return isset($this->columnKeys[$key]);
    }

    /**
     * @param  Column<mixed>  $column
     */
    public function addColumn(Column $column): self
    {
        $key = $column->getKey();

        if (! isset($this->columnKeys[$key])) {
            $this->columns[] = $column;
            $this->columnKeys[$key] = true;
        }

        return $this;
    }

    /**
     * @param  Column<mixed>  $column
     */
    public function prependColumn(Column $column): self
    {
        $key = $column->getKey();

        if (! isset($this->columnKeys[$key])) {
            array_unshift($this->columns, $column);
            $this->columnKeys[$key] = true;
        }

        return $this;
    }

    /**
     * @param  list<Column<mixed>>  $columns
     */
    public function addColumns(array $columns): self
    {
        foreach ($columns as $column) {
            $this->addColumn($column);
        }

        return $this;
    }

    public function removeColumn(string $key): self
    {
        if (! isset($this->columnKeys[$key])) {
            return $this;
        }

        unset($this->columnKeys[$key]);
        $this->columns = array_values(array_filter(
            $this->columns,
            static fn (Column $column): bool => $column->getKey() !== $key,
        ));

        return $this;
    }

    /**
     * @return list<ColumnGroup>
     */
    public function columnGroups(): array
    {
        return $this->columnGroups;
    }

    public function addColumnGroup(ColumnGroup $group): self
    {
        foreach ($this->columnGroups as $existing) {
            if ($existing->getKey() === $group->getKey()) {
                return $this;
            }
        }

        if ($group->isVisible($this->request)) {
            $this->columnGroups[] = $group;

            foreach ($group->flattenColumns($this->request) as $leaf) {
                $this->addColumn($leaf);
            }
        }

        return $this;
    }

    /**
     * @return list<TableTab>
     */
    public function tabs(): array
    {
        return $this->tabs;
    }

    public function hasTab(string $key): bool
    {
        foreach ($this->tabs as $tab) {
            if ($tab->getKey() === $key) {
                return true;
            }
        }

        return false;
    }

    public function addTab(TableTab $tab): self
    {
        if (! $this->hasTab($tab->getKey())) {
            $this->tabs[] = $tab;
        }

        return $this;
    }

    public function removeTab(string $key): self
    {
        $this->tabs = array_values(array_filter(
            $this->tabs,
            static fn (TableTab $tab): bool => $tab->getKey() !== $key,
        ));

        return $this;
    }

    /**
     * @return list<Filter<Model>>
     */
    public function filters(): array
    {
        return $this->filters;
    }

    public function hasFilter(string $key): bool
    {
        foreach ($this->filters as $filter) {
            if ($filter->getKey() === $key) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  Filter<Model>  $filter
     */
    public function addFilter(Filter $filter): self
    {
        if (! $this->hasFilter($filter->getKey())) {
            $this->filters[] = $filter;
        }

        return $this;
    }

    /**
     * @param  list<Filter<Model>>  $filters
     */
    public function addFilters(array $filters): self
    {
        foreach ($filters as $filter) {
            $this->addFilter($filter);
        }

        return $this;
    }

    public function removeFilter(string $key): self
    {
        $this->filters = array_values(array_filter(
            $this->filters,
            static fn (Filter $filter): bool => $filter->getKey() !== $key,
        ));

        return $this;
    }

    /**
     * @return list<Action<mixed>|ActionGroup>
     */
    public function headerActions(): array
    {
        return $this->headerActions;
    }

    /**
     * @param  Action<mixed>|ActionGroup  $action
     */
    public function addHeaderAction(Action|ActionGroup $action): self
    {
        if (! $this->hasActionKey($this->headerActions, $action->getKey())) {
            $this->headerActions[] = $action;
        }

        return $this;
    }

    public function removeHeaderAction(string $key): self
    {
        $this->headerActions = $this->filterActions($this->headerActions, $key);

        return $this;
    }

    /**
     * @return list<Action<mixed>|ActionGroup>
     */
    public function rowActions(): array
    {
        return $this->rowActions;
    }

    /**
     * @param  Action<mixed>|ActionGroup  $action
     */
    public function addRowAction(Action|ActionGroup $action): self
    {
        if (! $this->hasActionKey($this->rowActions, $action->getKey())) {
            $this->rowActions[] = $action;
        }

        return $this;
    }

    public function removeRowAction(string $key): self
    {
        $this->rowActions = $this->filterActions($this->rowActions, $key);

        return $this;
    }

    /**
     * @return list<Action<mixed>|ActionGroup>
     */
    public function bulkActions(): array
    {
        return $this->bulkActions;
    }

    /**
     * @param  Action<mixed>|ActionGroup  $action
     */
    public function addBulkAction(Action|ActionGroup $action): self
    {
        if (! $this->hasActionKey($this->bulkActions, $action->getKey())) {
            $this->bulkActions[] = $action;
        }

        return $this;
    }

    public function removeBulkAction(string $key): self
    {
        $this->bulkActions = $this->filterActions($this->bulkActions, $key);

        return $this;
    }

    /**
     * @return list<PresetView>
     */
    public function presetViews(): array
    {
        return $this->presetViews;
    }

    public function addPresetView(PresetView $view): self
    {
        foreach ($this->presetViews as $existing) {
            if ($existing->getId() === $view->getId()) {
                return $this;
            }
        }

        $this->presetViews[] = $view;

        return $this;
    }

    /**
     * @return list<ColumnSet>
     */
    public function columnSets(): array
    {
        return $this->columnSets;
    }

    public function addColumnSet(ColumnSet $set): self
    {
        foreach ($this->columnSets as $existing) {
            if ($existing->getKey() === $set->getKey()) {
                return $this;
            }
        }

        $this->columnSets[] = $set;

        return $this;
    }

    /**
     * @return list<TableViewMode>
     */
    public function viewModes(): array
    {
        return $this->viewModes;
    }

    public function hasViewMode(string $key): bool
    {
        foreach ($this->viewModes as $mode) {
            if ($mode->key() === $key) {
                return true;
            }
        }

        return false;
    }

    public function addViewMode(TableViewMode $mode): self
    {
        if (! $this->hasViewMode($mode->key())) {
            $this->viewModes[] = $mode;
        }

        return $this;
    }

    public function removeViewMode(string $key): self
    {
        $this->viewModes = array_values(array_filter(
            $this->viewModes,
            static fn (TableViewMode $mode): bool => $mode->key() !== $key,
        ));

        return $this;
    }

    /**
     * @return list<RowGroup>
     */
    public function groupByOptions(): array
    {
        return $this->groupByOptions;
    }

    public function addGroupByOption(RowGroup $group): self
    {
        foreach ($this->groupByOptions as $existing) {
            if ($existing->getKey() === $group->getKey()) {
                return $this;
            }
        }

        $this->groupByOptions[] = $group;

        return $this;
    }

    public function removeGroupByOption(string $key): self
    {
        $this->groupByOptions = array_values(array_filter(
            $this->groupByOptions,
            static fn (RowGroup $group): bool => $group->getKey() !== $key,
        ));

        return $this;
    }

    /**
     * @return list<ChartSeries>
     */
    public function charts(): array
    {
        return $this->charts;
    }

    public function addChart(ChartSeries $chart): self
    {
        foreach ($this->charts as $existing) {
            if ($existing->getKey() === $chart->getKey()) {
                return $this;
            }
        }

        $this->charts[] = $chart;

        return $this;
    }

    public function removeChart(string $key): self
    {
        $this->charts = array_values(array_filter(
            $this->charts,
            static fn (ChartSeries $chart): bool => $chart->getKey() !== $key,
        ));

        return $this;
    }

    /**
     * @return list<FilterPreset>
     */
    public function filterPresets(): array
    {
        return $this->filterPresets;
    }

    public function addFilterPreset(FilterPreset $preset): self
    {
        foreach ($this->filterPresets as $existing) {
            if ($existing->getKey() === $preset->getKey()) {
                return $this;
            }
        }

        $this->filterPresets[] = $preset;

        return $this;
    }

    public function removeFilterPreset(string $key): self
    {
        $this->filterPresets = array_values(array_filter(
            $this->filterPresets,
            static fn (FilterPreset $preset): bool => $preset->getKey() !== $key,
        ));

        return $this;
    }

    /**
     * @param  list<Column<mixed>|ColumnGroup>  $items
     */
    private function ingestColumns(array $items, Request $request): void
    {
        foreach ($items as $item) {
            if ($item instanceof ColumnGroup) {
                if (! $item->isVisible($request)) {
                    continue;
                }

                $this->columnGroups[] = $item;

                foreach ($item->flattenColumns($request) as $leaf) {
                    $this->addColumn($leaf);
                }

                continue;
            }

            if ($item instanceof Column) {
                $this->addColumn($item);
            }
        }
    }

    /**
     * @param  list<Action<mixed>|ActionGroup>  $items
     */
    private function hasActionKey(array $items, string $key): bool
    {
        foreach ($items as $item) {
            if ($item->getKey() === $key) {
                return true;
            }

            if ($item instanceof ActionGroup) {
                foreach ($item->getActions() as $child) {
                    if ($child->getKey() === $key) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * @param  list<Action<mixed>|ActionGroup>  $items
     * @return list<Action<mixed>|ActionGroup>
     */
    private function filterActions(array $items, string $key): array
    {
        return array_values(array_filter(
            $items,
            static fn (Action|ActionGroup $item): bool => $item->getKey() !== $key,
        ));
    }

    /**
     * @return list<TablePlugin>
     */
    private static function resolveGlobalPlugins(): array
    {
        $configured = ContainerConfig::array('tabula.plugins');

        if ($configured === []) {
            return [];
        }

        $container = Container::getInstance();
        $plugins = [];

        foreach ($configured as $entry) {
            if ($entry instanceof TablePlugin) {
                $plugins[] = $entry;

                continue;
            }

            if (is_string($entry) && $entry !== '') {
                $resolved = $container->make($entry);

                if (! $resolved instanceof TablePlugin) {
                    throw new InvalidArgumentException(sprintf(
                        'Configured plugin [%s] must implement %s.',
                        $entry,
                        TablePlugin::class,
                    ));
                }

                $plugins[] = $resolved;
            }
        }

        return $plugins;
    }
}
