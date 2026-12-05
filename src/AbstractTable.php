<?php

declare(strict_types=1);

namespace Tabula;

use BadMethodCallException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Inertia\Inertia;
use RuntimeException;
use Tabula\Actions\Action;
use Tabula\Actions\ActionGroup;
use Tabula\Actions\EmptyState;
use Tabula\Actions\QuickCreateConfig;
use Tabula\Charts\ChartSeries;
use Tabula\Columns\Column;
use Tabula\Columns\ColumnGroup;
use Tabula\Columns\ColumnSet;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\RowComponent;
use Tabula\Contracts\DataSource;
use Tabula\Exports\ExportConfig;
use Tabula\Filters\Filter;
use Tabula\Filters\FilterPreset;
use Tabula\Grouping\RowGroup;
use Tabula\Imports\ImportConfig;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableRequestValidator;
use Tabula\Query\TableResponseCache;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Search\SearchConfig;
use Tabula\Security\PolicyResolver;
use Tabula\Tabs\TableTab;
use Tabula\Views\Modes\TableViewMode;
use Tabula\Views\PresetView;

/**
 * Stateless, Octane-safe base class defining a server-driven table's query, schema, and lifecycle hooks.
 *
 * @template TRow of mixed = Model
 */
abstract class AbstractTable
{
    private ?TableContext $context = null;

    private ?string $urlPrefixOverride = null;

    private ?string $routePrefixOverride = null;

    final public function context(): TableContext
    {
        return $this->context ?? TableContext::empty();
    }

    final public function withContext(TableContext $context): static
    {
        $clone = clone $this;
        $clone->context = $context;

        return $clone;
    }

    public function name(): string
    {
        if (str_contains(static::class, '@anonymous')) {
            return 'table';
        }

        $basename = class_basename(static::class);

        if (strlen($basename) > 5 && str_ends_with($basename, 'Table')) {
            $basename = substr($basename, 0, -5);
        }

        return Str::snake($basename);
    }

    /**
     * Base Eloquent query scoped via $this->context() and eager loads.
     *
     * @return Builder<Model>
     */
    public function query(): Builder
    {
        throw new BadMethodCallException(sprintf(
            'Table [%s] must implement query() or dataSource().',
            static::class,
        ));
    }

    /**
     * Optional non-Eloquent data source adapter.
     *
     * @return DataSource<TRow>|null
     */
    public function dataSource(): ?DataSource
    {
        return null;
    }

    /**
     * @return list<Column<TRow>|ColumnGroup>
     */
    abstract public function columns(): array;

    public function authorize(Request $request): bool
    {
        return true;
    }

    /**
     * @return list<Filter<Model>>
     */
    public function filters(): array
    {
        return [];
    }

    /**
     * @return list<TableTab>
     */
    public function tabs(): array
    {
        return [];
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::auto();
    }

    /**
     * Table-level toolbar header actions.
     *
     * @return list<Action<TRow>|ActionGroup>
     */
    public function headerActions(): array
    {
        return [];
    }

    /**
     * Single-row actions rendered per row.
     *
     * @return list<Action<TRow>|ActionGroup>
     */
    public function rowActions(): array
    {
        return [];
    }

    /**
     * Bulk actions operating on selected rows or select-all-matching sets.
     *
     * @return list<Action<TRow>|ActionGroup>
     */
    public function bulkActions(): array
    {
        return [];
    }

    public function quickCreate(): ?QuickCreateConfig
    {
        return null;
    }

    public function emptyState(): ?EmptyState
    {
        return null;
    }

    /**
     * Code-defined immutable preset views merged ahead of user saved views.
     *
     * @return list<PresetView>
     */
    public function presetViews(): array
    {
        return [];
    }

    public function defaultView(Request $request): ?string
    {
        return null;
    }

    /**
     * @return list<ColumnSet>
     */
    public function columnSets(): array
    {
        return [];
    }

    /**
     * @return list<TableViewMode>
     */
    public function viewModes(): array
    {
        return [];
    }

    /**
     * @return list<RowGroup>
     */
    public function groupByOptions(): array
    {
        return [];
    }

    /**
     * @return list<ChartSeries>
     */
    public function charts(): array
    {
        return [];
    }

    /**
     * @return list<FilterPreset>
     */
    public function filterPresets(): array
    {
        return [];
    }

    public function export(): ?ExportConfig
    {
        return null;
    }

    public function import(): ?ImportConfig
    {
        return null;
    }

    public function schemaVersion(): int
    {
        return 1;
    }

    /**
     * Upgrade persisted column preferences or saved-view state from an older schema version.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    public function migrateSavedState(array $state, int $fromVersion): array
    {
        return $state;
    }

    public function configure(TableConfig $config): void {}

    /**
     * @param  Builder<Model>  $query
     */
    public function beforeQuery(Builder $query, TableQueryContext $context): void {}

    /**
     * @param  Collection<int, TRow>  $pageModels
     * @return array<string, mixed>
     */
    public function afterPaginate(Collection $pageModels, TableQueryContext $context): array
    {
        return [];
    }

    /**
     * @param  Collection<int, TRow>  $pageModels
     */
    public function authorizeMany(Collection $pageModels, Request $request): void {}

    /**
     * @param  array<string, mixed>  $serializedRow
     * @param  TRow  $row
     * @return array<string, mixed>
     */
    public function transformRow(array $serializedRow, mixed $row, TableQueryContext $context): array
    {
        return $serializedRow;
    }

    /**
     * @param  TRow  $row
     */
    public function rowTone(mixed $row): ?string
    {
        return null;
    }

    /**
     * @param  TRow  $row
     */
    public function rowUrl(mixed $row, Request $request): ?string
    {
        return null;
    }

    /**
     * @return RowComponent<TRow>|null
     */
    public function rowComponent(): ?RowComponent
    {
        return null;
    }

    public function withUrlPrefix(string $prefix): static
    {
        $clone = clone $this;
        $clone->urlPrefixOverride = $prefix;

        return $clone;
    }

    public function forRoutePrefix(string $prefix): static
    {
        $clone = clone $this;
        $clone->routePrefixOverride = $prefix;

        return $clone;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function withRouteParams(array $params): static
    {
        return $this->withContext($this->context()->withRouteParams($params));
    }

    public function resolveConfig(): TableConfig
    {
        $config = TableConfig::make();
        $this->configure($config);

        if ($this->urlPrefixOverride !== null) {
            $config->urlParamPrefix($this->urlPrefixOverride);
        }

        if ($this->routePrefixOverride !== null) {
            $config->routeNamePrefix($this->routePrefixOverride);
        }

        return $config;
    }

    /**
     * @return array<string, mixed>
     */
    public function toInertiaProp(Request $request): array
    {
        $table = $this->context === null
            ? $this->withContext(TableContext::fromRequest($request))
            : $this;

        $config = $table->resolveConfig();

        if (! PolicyResolver::authorizeTable($table, $config, $request)) {
            throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
        }

        $builder = TableBuilder::resolve($table, $config, $request);

        foreach ($builder->columns() as $column) {
            $column->assertValidEditableConfiguration();
        }

        $encryptHistory = $config->getEncryptInertiaHistory();
        $shouldEncryptHistory = $encryptHistory === true
            || ($encryptHistory === 'auto' && $this->hasVisibleMaskedTextCell($builder, $request));

        if ($shouldEncryptHistory && class_exists(Inertia::class)) {
            Inertia::encryptHistory();
        }

        $container = Container::getInstance();

        /** @var TableRequestValidator $validator */
        $validator = $container->make(TableRequestValidator::class);
        $state = $validator->validate($table, $config, $request, isWebPageVisit: true);

        /** @var TableQueryEngine $engine */
        $engine = $container->make(TableQueryEngine::class);

        /** @var TablePayloadSerializer $serializer */
        $serializer = $container->make(TablePayloadSerializer::class);

        if ($config->usesResponseCache()) {
            /** @var TableResponseCache $cache */
            $cache = $container->make(TableResponseCache::class);
            $schemaHash = $serializer->computeSchemaHash($table, $config, $state, $request);

            return $cache->rememberPayload(
                table: $table,
                config: $config,
                state: $state,
                request: $request,
                schemaHash: $schemaHash,
                includeSchema: true,
                producer: static function () use ($engine, $serializer, $table, $config, $state, $request): array {
                    $execution = $engine->execute($table, $config, $state, $request, ['endpoint' => 'inertia']);

                    return $serializer->serialize($table, $config, $state, $execution, $request, includeSchema: true);
                },
            );
        }

        $execution = $engine->execute($table, $config, $state, $request, ['endpoint' => 'inertia']);

        return $serializer->serialize($table, $config, $state, $execution, $request, includeSchema: true);
    }

    /**
     * Flush cached query payloads and tags configured via TableConfig::cache().
     */
    public static function flushCache(): void
    {
        $container = Container::getInstance();

        /** @var static $table */
        $table = $container->make(static::class);
        $config = $table->resolveConfig();

        TableResponseCache::flushIfConfigured($table, $config);
    }

    /**
     * Generate a temporary signed read-only public embed URL for this table.
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $routeParams
     */
    public static function signedEmbedUrl(
        array $params = [],
        ?int $ttlMinutes = null,
        ?string $snapshotId = null,
        array $routeParams = [],
        ?string $routePrefix = null,
    ): string {
        $container = Container::getInstance();

        /** @var static $table */
        $table = $container->make(static::class);

        if ($routePrefix !== null) {
            $table = $table->forRoutePrefix($routePrefix);
        }

        if ($routeParams !== []) {
            $table = $table->withRouteParams($routeParams);
        }

        $config = $table->resolveConfig();

        if (! $config->allowsPublicEmbed()) {
            throw new AuthorizationException(sprintf('Public embed is not enabled on table [%s].', static::class));
        }

        $url = $container->make(TableRouteRegistry::class)->embedSignedUrl(
            table: $table,
            config: $config,
            queryParams: $params,
            ttlMinutes: $ttlMinutes,
            snapshotId: $snapshotId,
            routeParams: $routeParams,
        );

        if ($url === null) {
            throw new RuntimeException(sprintf('No Route::table() embed route registered for table [%s].', static::class));
        }

        return $url;
    }

    /**
     * Wrap initial table hydration inside Inertia::defer() for heavy reporting tables.
     */
    public function toDeferredInertiaProp(Request $request, ?string $group = null): mixed
    {
        if (! class_exists(Inertia::class)) {
            throw new RuntimeException('Inertia is required to create a deferred table prop.');
        }

        $table = $this->context === null
            ? $this->withContext(TableContext::fromRequest($request))
            : $this;

        $config = $table->resolveConfig();

        if (! PolicyResolver::authorizeTable($table, $config, $request)) {
            throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
        }

        return Inertia::defer(
            static fn (): array => $table->toInertiaProp($request),
            $group ?? 'default',
        );
    }

    private function hasVisibleMaskedTextCell(TableBuilder $builder, Request $request): bool
    {
        foreach ($builder->columns() as $column) {
            if ($column->isVisible($request) && $column->getComponent() instanceof MaskedTextCell) {
                return true;
            }
        }

        return false;
    }
}
