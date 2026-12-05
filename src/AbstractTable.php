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
use Tabula\Actions\Action;
use Tabula\Actions\ActionGroup;
use Tabula\Actions\EmptyState;
use Tabula\Actions\QuickCreateConfig;
use Tabula\Columns\Column;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\RowComponent;
use Tabula\Contracts\DataSource;
use Tabula\Filters\Filter;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableRequestValidator;
use Tabula\Search\SearchConfig;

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
     * @return list<Column<TRow>>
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

    public function schemaVersion(): int
    {
        return 1;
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

        if (! $table->authorize($request)) {
            throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
        }

        $config = $table->resolveConfig();

        foreach ($table->columns() as $column) {
            $column->assertValidEditableConfiguration();
        }

        $encryptHistory = $config->getEncryptInertiaHistory();
        $shouldEncryptHistory = $encryptHistory === true
            || ($encryptHistory === 'auto' && $this->hasVisibleMaskedTextCell($table, $request));

        if ($shouldEncryptHistory && class_exists(Inertia::class)) {
            Inertia::encryptHistory();
        }

        $container = Container::getInstance();

        /** @var TableRequestValidator $validator */
        $validator = $container->make(TableRequestValidator::class);
        $state = $validator->validate($table, $config, $request, isWebPageVisit: true);

        /** @var TableQueryEngine $engine */
        $engine = $container->make(TableQueryEngine::class);
        $execution = $engine->execute($table, $config, $state, $request, ['endpoint' => 'inertia']);

        /** @var TablePayloadSerializer $serializer */
        $serializer = $container->make(TablePayloadSerializer::class);

        return $serializer->serialize($table, $config, $state, $execution, $request, includeSchema: true);
    }

    private function hasVisibleMaskedTextCell(AbstractTable $table, Request $request): bool
    {
        foreach ($table->columns() as $column) {
            if ($column->isVisible($request) && $column->getComponent() instanceof MaskedTextCell) {
                return true;
            }
        }

        return false;
    }
}
