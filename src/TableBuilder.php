<?php

declare(strict_types=1);

namespace Tabula;

use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Tabula\Actions\Action;
use Tabula\Actions\ActionGroup;
use Tabula\Charts\ChartSeries;
use Tabula\Columns\Column;
use Tabula\Columns\ColumnGroup;
use Tabula\Columns\ColumnSet;
use Tabula\Columns\ComputedColumn;
use Tabula\Columns\FormulaColumn;
use Tabula\Contracts\FormulaColumnProvider;
use Tabula\Contracts\TablePlugin;
use Tabula\DataSources\EloquentDataSource;
use Tabula\DataSources\QueryBuilderDataSource;
use Tabula\Exceptions\FormulaSyntaxException;
use Tabula\Filters\Filter;
use Tabula\Filters\FilterPreset;
use Tabula\Formulas\FormulaColumnsConfig;
use Tabula\Formulas\FormulaParser;
use Tabula\Formulas\FormulaReferenceContext;
use Tabula\Formulas\FormulaReferenceResolver;
use Tabula\Formulas\FormulaSqlCompiler;
use Tabula\Grouping\RowGroup;
use Tabula\Hygiene\HygieneManager;
use Tabula\Imports\ImportColumn;
use Tabula\Imports\ImportConfig;
use Tabula\Plugins\FormulaColumnsPlugin;
use Tabula\Query\TableQueryContext;
use Tabula\Security\PolicyResolver;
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

    /** @var WeakMap<Request, array<string, array<string, true>>>|null */
    private static ?WeakMap $hygieneRowIdCache = null;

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

    /** @var array<string, string> */
    private array $schemaFingerprintParts = [];

    /** @var array<string, string> */
    private array $tenantScopeTokens = [];

    /** @var list<ImportColumn> */
    private array $importColumns = [];

    /** @var list<\Closure(Model, array<string, mixed>, Request, bool): mixed> */
    private array $importAfterRowHooks = [];

    /** @var list<string> */
    private array $extraSearchColumns = [];

    private ?FormulaColumnsConfig $formulaColumnsConfig = null;

    private ?FormulaColumnProvider $formulaColumnProvider = null;

    private ?FormulaReferenceContext $formulaReferenceContext = null;

    /** @var array<string, true> */
    private array $staticColumnKeys = [];

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function __construct(
        private readonly AbstractTable $table,
        private readonly TableConfig $config,
        private readonly Request $request,
    ) {
        $this->ingestColumns($table->columns(), $request);
        $this->staticColumnKeys = $this->columnKeys;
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
        $this->appendHygieneFilterPresets();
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

        $formulaPlugins = [];

        foreach ($plugins as $plugin) {
            if ($plugin instanceof FormulaColumnsPlugin) {
                $formulaPlugins[] = $plugin;

                continue;
            }

            $plugin->apply($builder, $table, $request);
        }

        foreach ($formulaPlugins as $plugin) {
            $plugin->apply($builder, $table, $request);
        }

        $builder->resolveFormulaColumns();

        return $builder;
    }

    public static function flushRequestCache(?Request $request = null): void
    {
        if (self::$requestCache !== null) {
            if ($request === null) {
                self::$requestCache = null;
            } else {
                unset(self::$requestCache[$request]);
            }
        }

        if (self::$hygieneRowIdCache !== null) {
            if ($request === null) {
                self::$hygieneRowIdCache = null;
            } else {
                unset(self::$hygieneRowIdCache[$request]);
            }
        }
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

    public function hasStaticColumn(string $key): bool
    {
        return isset($this->staticColumnKeys[$key]);
    }

    public function addSchemaFingerprintPart(string $namespace, string $fingerprint): self
    {
        $this->schemaFingerprintParts[$namespace] = $fingerprint;

        return $this;
    }

    public function schemaFingerprint(): ?string
    {
        if ($this->schemaFingerprintParts === []) {
            return null;
        }

        $parts = $this->schemaFingerprintParts;
        ksort($parts);

        return hash('sha256', json_encode($parts, JSON_THROW_ON_ERROR));
    }

    public function addTenantScopeToken(string $namespace, string $token): self
    {
        $this->tenantScopeTokens[$namespace] = $token;

        return $this;
    }

    /**
     * @return array<string, string>
     */
    public function tenantScopeTokens(): array
    {
        if ($this->tenantScopeTokens === []) {
            return [];
        }

        $tokens = $this->tenantScopeTokens;
        ksort($tokens);

        return $tokens;
    }

    /**
     * @param  \Closure(Model, array<string, mixed>, Request, bool): mixed|null  $afterRowHook
     */
    public function addImportColumn(ImportColumn $column, ?\Closure $afterRowHook = null): self
    {
        $key = $column->getKey();

        foreach ($this->importColumns as $existing) {
            if ($existing->getKey() === $key) {
                return $this;
            }
        }

        $this->importColumns[] = $column;

        if ($afterRowHook !== null) {
            $this->importAfterRowHooks[] = $afterRowHook;
        }

        return $this;
    }

    /**
     * @return list<ImportColumn>
     */
    public function importColumns(): array
    {
        return $this->importColumns;
    }

    /**
     * @return list<\Closure(Model, array<string, mixed>, Request, bool): mixed>
     */
    public function importAfterRowHooks(): array
    {
        return $this->importAfterRowHooks;
    }

    public function resolveImportConfig(?ImportConfig $base = null): ?ImportConfig
    {
        $config = $base ?? $this->table->import();

        if ($config === null) {
            return null;
        }

        if ($this->importColumns === [] && $this->importAfterRowHooks === []) {
            return $config;
        }

        return $config
            ->withAddedColumns($this->importColumns)
            ->withAppendedAfterRowHooks($this->importAfterRowHooks);
    }

    public function addSearchColumn(string $columnKey): self
    {
        if ($columnKey !== '' && ! in_array($columnKey, $this->extraSearchColumns, true)) {
            $this->extraSearchColumns[] = $columnKey;
        }

        return $this;
    }

    /**
     * @return list<string>
     */
    public function extraSearchColumns(): array
    {
        return $this->extraSearchColumns;
    }

    public function setFormulaColumnsConfig(?FormulaColumnsConfig $config): self
    {
        $this->formulaColumnsConfig = $config;

        return $this;
    }

    public function formulaColumnsConfig(): ?FormulaColumnsConfig
    {
        return $this->formulaColumnsConfig;
    }

    public function setFormulaColumnProvider(?FormulaColumnProvider $provider): self
    {
        $this->formulaColumnProvider = $provider;

        return $this;
    }

    public function formulaColumnProvider(): ?FormulaColumnProvider
    {
        return $this->formulaColumnProvider;
    }

    public function setFormulaReferenceContext(?FormulaReferenceContext $context): self
    {
        $this->formulaReferenceContext = $context;

        return $this;
    }

    public function formulaReferenceContext(): ?FormulaReferenceContext
    {
        return $this->formulaReferenceContext;
    }

    /**
     * Resolve per-request formula reference allowlists, dependencies, and fail-closed access checks.
     */
    private function resolveFormulaColumns(): void
    {
        $hasFormulas = $this->formulaColumnsConfig !== null;

        if (! $hasFormulas) {
            foreach ($this->columns as $column) {
                if ($column instanceof FormulaColumn) {
                    $hasFormulas = true;

                    break;
                }
            }
        }

        if (! $hasFormulas) {
            return;
        }

        $refContext = FormulaReferenceResolver::resolve($this, $this->request, $this->formulaColumnsConfig);
        $this->formulaReferenceContext = $refContext;
        $staticRefContext = null;

        $container = Container::getInstance();
        $parser = $container->bound(FormulaParser::class) ? $container->make(FormulaParser::class) : new FormulaParser;
        $compiler = $container->bound(FormulaSqlCompiler::class) ? $container->make(FormulaSqlCompiler::class) : new FormulaSqlCompiler;
        $sqlDriver = $this->resolveSqlDriverName();
        $timezone = $this->config->resolveTimezone($this->request);

        foreach ($this->columns as $column) {
            if (! $column instanceof FormulaColumn) {
                continue;
            }

            // Developer-declared FormulaColumns in PHP code may reference ->sensitive() columns governed by ExportGovernance;
            // dynamic user/AI formulas (formulaId !== null) remain strictly blocked from ->sensitive() columns.
            $effectiveRefContext = $column->getFormulaId() === null
                ? ($staticRefContext ??= FormulaReferenceResolver::resolve($this, $this->request, $this->formulaColumnsConfig, excludeFlaggedSensitive: false))
                : $refContext;

            try {
                $ast = $column->parsedAst($parser);
            } catch (FormulaSyntaxException) {
                $column->bindResolvedContext($this->request, $effectiveRefContext, accessible: false, sqlCompilable: false, timezone: $timezone);

                continue;
            }

            $accessible = true;
            $deps = [];
            $eagerLoads = [];

            foreach ($ast->referencedColumns as $refKey) {
                $targetCol = $effectiveRefContext->column($refKey);

                if ($targetCol === null) {
                    $accessible = false;

                    break;
                }

                if ($targetCol->hasJsonPath()) {
                    $baseCol = explode('->', (string) $targetCol->getJsonPath(), 2)[0];

                    if ($baseCol !== '') {
                        $deps[] = $baseCol;
                    }
                } elseif (
                    ! $targetCol->usesDotRelation()
                    && ! $targetCol->isRelationAggregate()
                    && ! $targetCol->isSubqueryAlias()
                    && $targetCol->getValueResolver() === null
                    && ($targetCol->getMeta()['custom_field_storage'] ?? null) !== 'eav'
                    && ! ($targetCol instanceof ComputedColumn)
                ) {
                    $attr = $targetCol->getAttribute();

                    if ($attr !== '') {
                        $deps[] = $attr;
                    }
                }

                foreach ($targetCol->getSelectColumns() as $sc) {
                    $deps[] = $sc;
                }

                foreach ($targetCol->getEagerLoads() as $el) {
                    $eagerLoads[] = $el;
                }
            }

            $sqlCompilable = $accessible
                && $column->shouldCompileToSql()
                && $sqlDriver !== null
                && $compiler->canCompile($ast, $effectiveRefContext, $sqlDriver);

            $column->bindResolvedContext($this->request, $effectiveRefContext, $accessible, $sqlCompilable, $timezone);

            if ($accessible) {
                if ($deps !== []) {
                    $column->dependsOn(array_values(array_unique($deps)));
                }

                if ($eagerLoads !== []) {
                    $column->dependsOnEagerLoads(array_values(array_unique($eagerLoads)));
                }
            }
        }
    }

    private function resolveSqlDriverName(): ?string
    {
        $ds = $this->table->dataSource();

        if ($ds !== null && ! $ds->capabilities()->summaries) {
            return null;
        }

        if ($ds instanceof QueryBuilderDataSource) {
            try {
                return $ds->connectionDriverName();
            } catch (\Throwable) {
                return null;
            }
        }

        if ($ds !== null && ! ($ds instanceof EloquentDataSource)) {
            return null;
        }

        try {
            return $this->table->query()->getConnection()->getDriverName();
        } catch (\Throwable) {
            return null;
        }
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

    private function appendHygieneFilterPresets(): void
    {
        $hygiene = $this->table->dataHygiene();
        $duplicates = $this->table->duplicateDetection();

        if ($hygiene === null && $duplicates === null) {
            return;
        }

        $table = $this->table;
        $config = $this->config;
        $tableName = $table->name();
        $rowKey = $config->getRowKey();

        if ($hygiene !== null
            && ! $this->hasFilterPreset('_hygiene_issues')
            && PolicyResolver::authorizeHygiene($table, $config, $this->request, 'issues')
        ) {
            $this->filterPresets[] = $this->makeHygienePreset(
                key: '_hygiene_issues',
                label: $this->translateHygieneLabel('tabula::tabula.hygiene.preset_issues', 'Only hygiene issues'),
                icon: 'alertCircle',
                scope: 'issues',
                table: $table,
                config: $config,
                tableName: $tableName,
                rowKey: $rowKey,
            );
        }

        if ($duplicates !== null
            && ! $this->hasFilterPreset('_hygiene_duplicates')
            && PolicyResolver::authorizeHygiene($table, $config, $this->request, 'duplicates')
        ) {
            $this->filterPresets[] = $this->makeHygienePreset(
                key: '_hygiene_duplicates',
                label: $this->translateHygieneLabel('tabula::tabula.hygiene.preset_duplicates', 'Duplicate candidates'),
                icon: 'gitMerge',
                scope: 'duplicates',
                table: $table,
                config: $config,
                tableName: $tableName,
                rowKey: $rowKey,
            );
        }
    }

    private function hasFilterPreset(string $key): bool
    {
        foreach ($this->filterPresets as $existing) {
            if ($existing->getKey() === $key) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function makeHygienePreset(
        string $key,
        string $label,
        string $icon,
        string $scope,
        AbstractTable $table,
        TableConfig $config,
        string $tableName,
        string $rowKey,
    ): FilterPreset {
        return FilterPreset::make($key, $label)
            ->icon($icon)
            ->authorize(static fn (Request $req): bool => PolicyResolver::authorizeHygiene($table, $config, $req, $scope))
            ->query(static function (object $query, TableQueryContext $context) use ($scope, $tableName, $rowKey): void {
                $ids = array_keys(self::resolveHygieneRowIdSet($context->request, $tableName, $scope));

                if ($ids === []) {
                    $query->whereRaw('1 = 0');

                    return;
                }

                $column = $query instanceof EloquentBuilder
                    ? $query->getModel()->qualifyColumn($rowKey)
                    : $rowKey;

                if (count($ids) <= 900) {
                    $query->whereIn($column, $ids);

                    return;
                }

                $chunks = array_chunk($ids, 900);
                $query->where(static function (object $sub) use ($column, $chunks): void {
                    foreach ($chunks as $index => $chunk) {
                        if ($index === 0) {
                            $sub->whereIn($column, $chunk);
                        } else {
                            $sub->orWhereIn($column, $chunk);
                        }
                    }
                });
            })
            ->matches(static function (mixed $row, TableQueryContext $context) use ($scope, $tableName, $rowKey): bool {
                $idSet = self::resolveHygieneRowIdSet($context->request, $tableName, $scope);

                if ($idSet === []) {
                    return false;
                }

                $id = data_get($row, $rowKey);

                return is_scalar($id) && isset($idSet[(string) $id]);
            });
    }

    /**
     * @return array<string, true>
     */
    private static function resolveHygieneRowIdSet(Request $request, string $tableName, string $scope): array
    {
        $manager = self::resolveHygieneManager();
        $tenantScope = $manager->resolveTenantScope($request);
        $cacheKey = $tableName."\0".($tenantScope ?? '')."\0".$scope;

        self::$hygieneRowIdCache ??= new WeakMap;
        $bucket = self::$hygieneRowIdCache[$request] ?? [];

        if (isset($bucket[$cacheKey])) {
            return $bucket[$cacheKey];
        }

        $store = $manager->store();
        $ids = [];

        if ($store->isServerBacked()) {
            $rawIds = $scope === 'duplicates'
                ? $store->listDuplicateRowIds($tableName, $tenantScope)
                : $store->listIssueRowIds($tableName, $tenantScope);

            foreach ($rawIds as $id) {
                $ids[(string) $id] = true;
            }
        }

        $bucket = self::$hygieneRowIdCache[$request] ?? [];
        $bucket[$cacheKey] = $ids;
        self::$hygieneRowIdCache[$request] = $bucket;

        return $ids;
    }

    private static function resolveHygieneManager(): HygieneManager
    {
        $container = Container::getInstance();

        return $container->bound(HygieneManager::class)
            ? $container->make(HygieneManager::class)
            : new HygieneManager($container->bound(TabulaManager::class) ? $container->make(TabulaManager::class) : null);
    }

    private function translateHygieneLabel(string $key, string $fallback): string
    {
        $container = Container::getInstance();

        if (! $container->bound('translator')) {
            return $fallback;
        }

        $translated = trans($key);

        return is_string($translated) && $translated !== '' && $translated !== $key
            ? $translated
            : $fallback;
    }
}
