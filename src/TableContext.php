<?php

declare(strict_types=1);

namespace Tabula;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Str;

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
    ) {}

    public static function empty(): self
    {
        return new self;
    }

    public static function fromRequest(Request $request): self
    {
        $route = $request->route();

        if (! $route instanceof Route) {
            return self::empty();
        }

        /** @var array<string, mixed> $parameters */
        $parameters = $route->parameters();

        return new self(routeParameters: $parameters);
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
        );
    }

    /**
     * @param  list<string>  $keys
     */
    public function withoutRouteParams(array $keys): self
    {
        if ($keys === []) {
            return $this;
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
        );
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
