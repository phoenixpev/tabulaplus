<?php

declare(strict_types=1);

namespace Tabula;

use BadMethodCallException;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Container;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\Pagination\Paginator;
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
use Tabula\Alerts\AlertConfig;
use Tabula\Automations\RowTriggers\RowTriggerConfig;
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
use Tabula\Hygiene\DataHygieneConfig;
use Tabula\Hygiene\DuplicateDetectionConfig;
use Tabula\Imports\ImportConfig;
use Tabula\Portals\DTO\PartnerPortalGrantRecord;
use Tabula\Portals\PartnerPortalService;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TablePrefill;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableRequestValidator;
use Tabula\Query\TableResponseCache;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Search\SearchConfig;
use Tabula\Security\PolicyResolver;
use Tabula\Security\UnauthorizedMessageResolver;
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

    /** @var array<class-string<self>, string> */
    private static array $resolvedNames = [];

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
        $class = static::class;

        if (isset(self::$resolvedNames[$class])) {
            return self::$resolvedNames[$class];
        }

        if (str_contains($class, '@anonymous')) {
            return 'table';
        }

        $basename = class_basename($class);

        if (strlen($basename) > 5 && str_ends_with($basename, 'Table')) {
            $basename = substr($basename, 0, -5);
        }

        return self::$resolvedNames[$class] = Str::snake($basename);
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

    public function prefill(Request $request): ?TablePrefill
    {
        return null;
    }

    public function resolvePrefill(Request $request): ?TablePrefill
    {
        $context = $this->context();

        if ($context->hasMaterializedPrefill()) {
            return $context->prefill();
        }

        $merged = null;

        foreach ([
            $this->prefill($request),
            $context->resolvePrefillCallback($request),
            $context->prefill(),
        ] as $candidate) {
            if (! $candidate instanceof TablePrefill || $candidate->isEmpty()) {
                continue;
            }

            $merged = $merged === null ? $candidate : $merged->merge($candidate);
        }

        return $merged;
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

    public function alerts(): ?AlertConfig
    {
        return null;
    }

    public function rowTriggers(): ?RowTriggerConfig
    {
        return null;
    }

    public function duplicateDetection(): ?DuplicateDetectionConfig
    {
        return null;
    }

    public function dataHygiene(): ?DataHygieneConfig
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

    /**
     * @param  TablePrefill|Closure(Request): (?TablePrefill)  $prefill
     */
    public function withPrefill(TablePrefill|Closure $prefill): static
    {
        if ($prefill instanceof Closure) {
            return $this->withContext($this->context()->withPrefillCallback($prefill));
        }

        return $this->withContext($this->context()->withPrefill($prefill));
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function withFilters(array $filters): static
    {
        return $this->withContext($this->context()->updatePrefill(
            static fn (TablePrefill $prefill): TablePrefill => $prefill->withFilters(
                array_replace($prefill->filters, $filters),
            ),
        ));
    }

    public function withSearch(string $search): static
    {
        return $this->withContext($this->context()->updatePrefill(
            static fn (TablePrefill $prefill): TablePrefill => $prefill->withSearch($search),
        ));
    }

    /**
     * @param  string|array<int|string, mixed>  $sort
     */
    public function withSort(string|array $sort, string $direction = 'asc'): static
    {
        return $this->withContext($this->context()->updatePrefill(
            static fn (TablePrefill $prefill): TablePrefill => $prefill->withSort($sort, $direction),
        ));
    }

    public function withTab(string $tab): static
    {
        return $this->withContext($this->context()->updatePrefill(
            static fn (TablePrefill $prefill): TablePrefill => $prefill->withTab($tab),
        ));
    }

    public function withPage(int $page): static
    {
        return $this->withContext($this->context()->updatePrefill(
            static fn (TablePrefill $prefill): TablePrefill => $prefill->withPage($page),
        ));
    }

    public function withPerPage(int $perPage): static
    {
        return $this->withContext($this->context()->updatePrefill(
            static fn (TablePrefill $prefill): TablePrefill => $prefill->withPerPage($perPage),
        ));
    }

    public function withView(string $view): static
    {
        return $this->withContext($this->context()->updatePrefill(
            static fn (TablePrefill $prefill): TablePrefill => $prefill->withView($view),
        ));
    }

    public function withMode(string $mode): static
    {
        return $this->withContext($this->context()->updatePrefill(
            static fn (TablePrefill $prefill): TablePrefill => $prefill->withMode($mode),
        ));
    }

    public function withGroupBy(string $groupBy): static
    {
        return $this->withContext($this->context()->updatePrefill(
            static fn (TablePrefill $prefill): TablePrefill => $prefill->withGroupBy($groupBy),
        ));
    }

    /**
     * @param  list<string>  $presets
     */
    public function withFilterPresets(array $presets): static
    {
        return $this->withContext($this->context()->updatePrefill(
            static fn (TablePrefill $prefill): TablePrefill => $prefill->withFilterPresets($presets),
        ));
    }

    /**
     * @param  array<string, mixed>  $state
     */
    public function withQueryState(array $state): static
    {
        return $this->withContext($this->context()->updatePrefill(
            static fn (TablePrefill $prefill): TablePrefill => $prefill->withQueryState($state),
        ));
    }

    /**
     * @param  iterable<mixed>|LengthAwarePaginator<int, mixed>|Paginator<int, mixed>|CursorPaginator<int, mixed>  $rows
     */
    public function withRows(
        iterable|LengthAwarePaginator|Paginator|CursorPaginator $rows,
        ?int $total = null,
    ): static {
        return $this->withContext($this->context()->updatePrefill(
            static fn (TablePrefill $prefill): TablePrefill => $prefill->withRows($rows, $total),
        ));
    }

    /**
     * @param  iterable<mixed>  $rowsOrIds
     */
    public function withSelectedRows(iterable $rowsOrIds): static
    {
        return $this->withContext($this->context()->updatePrefill(
            static fn (TablePrefill $prefill): TablePrefill => $prefill->withSelectedRows($rowsOrIds),
        ));
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function withQuickCreateValues(array $values): static
    {
        return $this->withContext($this->context()->updatePrefill(
            static fn (TablePrefill $prefill): TablePrefill => $prefill->withQuickCreateValues(
                array_replace($prefill->quickCreateValues, $values),
            ),
        ));
    }

    /**
     * @param  array<mixed>  $drafts
     */
    public function withDraftEdits(array $drafts): static
    {
        return $this->withContext($this->context()->updatePrefill(
            static fn (TablePrefill $prefill): TablePrefill => $prefill->withDraftEdits($drafts),
        ));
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
        $table = $this->resolveTableWithRouteContext($request);

        $config = $table->resolveConfig();

        if (! PolicyResolver::authorizeTable($table, $config, $request)) {
            throw UnauthorizedMessageResolver::exception($request, 'view this table');
        }

        $prefill = $table->resolvePrefill($request);
        $table = $table->withContext($table->context()->withMaterializedPrefill($prefill));

        $builder = TableBuilder::resolve($table, $config, $request);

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

        if ($config->usesResponseCache() && $prefill?->rows === null) {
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
     * Create a scoped interactive partner portal grant and return its record and one-time URL.
     *
     * @param  array<string, mixed>  $scopeValues
     * @param  list<string>|null  $allowedColumns
     * @param  list<string>|null  $allowedEditableColumns
     * @param  list<string>|null  $allowedActions
     * @param  list<string>|null  $allowedExportFormats
     * @param  array<string, mixed>  $routeParams
     * @param  array<string, mixed>  $metadata
     * @return array{grant: PartnerPortalGrantRecord, url: string}
     */
    public static function createPartnerPortal(
        array $scopeValues,
        string $label,
        ?string $recipientEmail = null,
        ?array $allowedColumns = null,
        ?array $allowedEditableColumns = null,
        ?array $allowedActions = null,
        bool $allowAttachmentsView = false,
        bool $allowAttachmentsUpload = false,
        bool $allowAttachmentsDelete = false,
        bool $allowCommentsView = false,
        bool $allowCommentsCreate = false,
        bool $allowExports = false,
        ?array $allowedExportFormats = null,
        ?bool $requireOtp = null,
        ?int $ttlDays = null,
        ?int $maxUses = null,
        ?int $rateLimitPerMinute = null,
        array $routeParams = [],
        ?string $routePrefix = null,
        ?string $tenantScope = null,
        ?string $createdByActorId = null,
        array $metadata = [],
        ?Request $request = null,
    ): array {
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

        if (! $config->allowsPartnerPortal()) {
            throw new AuthorizationException(sprintf('Partner portals are not enabled on table [%s].', static::class));
        }

        /** @var PartnerPortalService $service */
        $service = $container->make(PartnerPortalService::class);

        return $service->createGrant(
            table: $table,
            config: $config,
            scopeValues: $scopeValues,
            label: $label,
            options: [
                'recipient_email' => $recipientEmail,
                'allowed_columns' => $allowedColumns,
                'allowed_editable_columns' => $allowedEditableColumns,
                'allowed_actions' => $allowedActions,
                'allow_attachments_view' => $allowAttachmentsView,
                'allow_attachments_upload' => $allowAttachmentsUpload,
                'allow_attachments_delete' => $allowAttachmentsDelete,
                'allow_comments_view' => $allowCommentsView,
                'allow_comments_create' => $allowCommentsCreate,
                'allow_exports' => $allowExports,
                'allowed_export_formats' => $allowedExportFormats,
                'require_otp' => $requireOtp,
                'ttl_days' => $ttlDays,
                'max_uses' => $maxUses,
                'rate_limit_per_minute' => $rateLimitPerMinute,
                'route_params' => $routeParams,
                'tenant_scope' => $tenantScope,
                'created_by_actor_id' => $createdByActorId,
                'metadata' => $metadata,
            ],
            request: $request,
        );
    }

    /**
     * Wrap initial table hydration inside Inertia::defer() for heavy reporting tables.
     */
    public function toDeferredInertiaProp(Request $request, ?string $group = null): mixed
    {
        if (! class_exists(Inertia::class)) {
            throw new RuntimeException('Inertia is required to create a deferred table prop.');
        }

        $table = $this->resolveTableWithRouteContext($request);

        $config = $table->resolveConfig();

        if (! PolicyResolver::authorizeTable($table, $config, $request)) {
            throw UnauthorizedMessageResolver::exception($request, 'view this table');
        }

        return Inertia::defer(
            static fn (): array => $table->toInertiaProp($request),
            $group ?? 'default',
        );
    }

    private function resolveTableWithRouteContext(Request $request): static
    {
        if ($this->context === null) {
            return $this->withContext(TableContext::fromRequest($request));
        }

        if (! $this->context->hasBoundRouteContext()) {
            return $this->withContext(
                $this->context->withRouteParams(TableContext::fromRequest($request)->routeParameters()),
            );
        }

        return $this;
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
