<?php

declare(strict_types=1);

namespace Tabula;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Str;
use ReflectionFunction;
use ReflectionNamedType;
use Tabula\Query\TablePrefill;

/**
 * Immutable route-parameter and parent-model context bound to a cloned AbstractTable instance.
 */
final readonly class TableContext
{
    /**
     * @param  array<string, mixed>  $routeParameters
     * @param  array<string, mixed>  $parents
     * @param  list<array{type: string, key: string, row_key: string}>  $scopeChain
     */
    public function __construct(
        private array $routeParameters = [],
        private array $parents = [],
        private ?string $scopeToken = null,
        private ?string $rootTableClass = null,
        private ?string $rootRoutePrefix = null,
        private array $scopeChain = [],
        private ?TablePrefill $prefill = null,
        private ?Closure $prefillCallback = null,
        private bool $prefillMaterialized = false,
        private bool $boundRouteContext = false,
    ) {}

    public static function empty(): self
    {
        return new self;
    }

    public static function fromRequest(Request $request): self
    {
        $route = $request->route();

        if (! $route instanceof Route) {
            return new self(boundRouteContext: true);
        }

        /** @var array<string, mixed> $parameters */
        $parameters = $route->parameters();

        return new self(routeParameters: $parameters, boundRouteContext: true);
    }

    public function route(string $key, mixed $default = null): mixed
    {
        return array_key_exists($key, $this->routeParameters)
            ? $this->routeParameters[$key]
            : $default;
    }

    public function parent(string $key, mixed $default = null): mixed
    {
        return array_key_exists($key, $this->parents)
            ? $this->parents[$key]
            : $default;
    }

    public function withParent(string $key, mixed $model): self
    {
        $parents = $this->parents;
        $parents[$key] = $model;

        return new self(
            routeParameters: $this->routeParameters,
            parents: $parents,
            scopeToken: $this->scopeToken,
            rootTableClass: $this->rootTableClass,
            rootRoutePrefix: $this->rootRoutePrefix,
            scopeChain: $this->scopeChain,
            prefill: $this->prefill,
            prefillCallback: $this->prefillCallback,
            prefillMaterialized: $this->prefillMaterialized,
            boundRouteContext: $this->boundRouteContext,
        );
    }

    /**
     * Bind a parent model under its table class, table name, singular table name, and model snake name.
     *
     * @param  AbstractTable<mixed>  $parentTable
     */
    public function withBoundParent(AbstractTable $parentTable, mixed $model): self
    {
        $parents = $this->parents;
        $parents[$parentTable::class] = $model;

        $tableName = $parentTable->name();
        $parents[$tableName] = $model;
        $parents[Str::singular($tableName)] = $model;

        if ($model instanceof Model) {
            $parents[Str::snake(class_basename($model::class))] = $model;
        }

        return new self(
            routeParameters: $this->routeParameters,
            parents: $parents,
            scopeToken: $this->scopeToken,
            rootTableClass: $this->rootTableClass,
            rootRoutePrefix: $this->rootRoutePrefix,
            scopeChain: $this->scopeChain,
            prefill: $this->prefill,
            prefillCallback: $this->prefillCallback,
            prefillMaterialized: $this->prefillMaterialized,
            boundRouteContext: $this->boundRouteContext,
        );
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function withRouteParams(array $params): self
    {
        return new self(
            routeParameters: array_merge($this->routeParameters, $params),
            parents: $this->parents,
            scopeToken: $this->scopeToken,
            rootTableClass: $this->rootTableClass,
            rootRoutePrefix: $this->rootRoutePrefix,
            scopeChain: $this->scopeChain,
            prefill: $this->prefill,
            prefillCallback: $this->prefillCallback,
            prefillMaterialized: $this->prefillMaterialized,
            boundRouteContext: true,
        );
    }

    /**
     * @param  list<string>  $keys
     */
    public function withoutRouteParams(array $keys): self
    {
        if ($keys === []) {
            return $this->boundRouteContext
                ? $this
                : new self(
                    routeParameters: $this->routeParameters,
                    parents: $this->parents,
                    scopeToken: $this->scopeToken,
                    rootTableClass: $this->rootTableClass,
                    rootRoutePrefix: $this->rootRoutePrefix,
                    scopeChain: $this->scopeChain,
                    prefill: $this->prefill,
                    prefillCallback: $this->prefillCallback,
                    prefillMaterialized: $this->prefillMaterialized,
                    boundRouteContext: true,
                );
        }

        $params = $this->routeParameters;

        foreach ($keys as $key) {
            unset($params[$key]);
        }

        return new self(
            routeParameters: $params,
            parents: $this->parents,
            scopeToken: $this->scopeToken,
            rootTableClass: $this->rootTableClass,
            rootRoutePrefix: $this->rootRoutePrefix,
            scopeChain: $this->scopeChain,
            prefill: $this->prefill,
            prefillCallback: $this->prefillCallback,
            prefillMaterialized: $this->prefillMaterialized,
            boundRouteContext: true,
        );
    }

    /**
     * @param  list<array{type: string, key: string, row_key: string}>  $scopeChain
     */
    public function withScope(
        string $scopeToken,
        string $rootTableClass,
        ?string $rootRoutePrefix,
        array $scopeChain,
    ): self {
        return new self(
            routeParameters: $this->routeParameters,
            parents: $this->parents,
            scopeToken: $scopeToken,
            rootTableClass: $rootTableClass,
            rootRoutePrefix: $rootRoutePrefix,
            scopeChain: $scopeChain,
            prefill: $this->prefill,
            prefillCallback: $this->prefillCallback,
            prefillMaterialized: $this->prefillMaterialized,
            boundRouteContext: true,
        );
    }

    public function prefill(): ?TablePrefill
    {
        return $this->prefill;
    }

    public function withPrefill(?TablePrefill $prefill): self
    {
        return new self(
            routeParameters: $this->routeParameters,
            parents: $this->parents,
            scopeToken: $this->scopeToken,
            rootTableClass: $this->rootTableClass,
            rootRoutePrefix: $this->rootRoutePrefix,
            scopeChain: $this->scopeChain,
            prefill: $prefill,
            prefillCallback: null,
            prefillMaterialized: false,
            boundRouteContext: $this->boundRouteContext,
        );
    }

    public function withPrefillCallback(?Closure $callback): self
    {
        return new self(
            routeParameters: $this->routeParameters,
            parents: $this->parents,
            scopeToken: $this->scopeToken,
            rootTableClass: $this->rootTableClass,
            rootRoutePrefix: $this->rootRoutePrefix,
            scopeChain: $this->scopeChain,
            prefill: null,
            prefillCallback: $callback,
            prefillMaterialized: false,
            boundRouteContext: $this->boundRouteContext,
        );
    }

    /**
     * @param  Closure(TablePrefill): TablePrefill  $updater
     */
    public function updatePrefill(Closure $updater): self
    {
        $current = $this->prefill ?? TablePrefill::make();
        $updated = $updater($current);

        return new self(
            routeParameters: $this->routeParameters,
            parents: $this->parents,
            scopeToken: $this->scopeToken,
            rootTableClass: $this->rootTableClass,
            rootRoutePrefix: $this->rootRoutePrefix,
            scopeChain: $this->scopeChain,
            prefill: $updated instanceof TablePrefill ? $updated : $current,
            prefillCallback: $this->prefillCallback,
            prefillMaterialized: false,
            boundRouteContext: $this->boundRouteContext,
        );
    }

    public function resolvePrefillCallback(Request $request): ?TablePrefill
    {
        if ($this->prefillCallback === null) {
            return null;
        }

        $callback = $this->prefillCallback;
        $reflection = new ReflectionFunction($callback);
        $params = $reflection->getParameters();

        if ($params === []) {
            $result = $callback();
        } else {
            $firstType = $params[0]->getType();

            if (! $firstType instanceof ReflectionNamedType || $firstType->getName() === Request::class) {
                $result = $callback($request);
            } else {
                $result = Container::getInstance()->call($callback, [
                    'request' => $request,
                ]);
            }
        }

        return $result instanceof TablePrefill ? $result : null;
    }

    public function withMaterializedPrefill(?TablePrefill $prefill): self
    {
        return new self(
            routeParameters: $this->routeParameters,
            parents: $this->parents,
            scopeToken: $this->scopeToken,
            rootTableClass: $this->rootTableClass,
            rootRoutePrefix: $this->rootRoutePrefix,
            scopeChain: $this->scopeChain,
            prefill: $prefill,
            prefillCallback: null,
            prefillMaterialized: true,
            boundRouteContext: $this->boundRouteContext,
        );
    }

    public function hasMaterializedPrefill(): bool
    {
        return $this->prefillMaterialized;
    }

    public function hasBoundRouteContext(): bool
    {
        return $this->boundRouteContext;
    }

    public function scopeToken(): ?string
    {
        return $this->scopeToken;
    }

    public function rootTableClass(): ?string
    {
        return $this->rootTableClass;
    }

    public function rootRoutePrefix(): ?string
    {
        return $this->rootRoutePrefix;
    }

    /**
     * @return list<array{type: string, key: string, row_key: string}>
     */
    public function scopeChain(): array
    {
        return $this->scopeChain;
    }

    /**
     * @return array<string, mixed>
     */
    public function routeParameters(): array
    {
        return $this->routeParameters;
    }

    /**
     * @return array<string, mixed>
     */
    public function parents(): array
    {
        return $this->parents;
    }
}
