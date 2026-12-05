<?php

declare(strict_types=1);

namespace Tabula;

use Illuminate\Http\Request;
use Illuminate\Routing\Route;

/**
 * Immutable route-parameter and parent-model context bound to a cloned AbstractTable instance.
 */
final readonly class TableContext
{
    /**
     * @param  array<string, mixed>  $routeParameters
     * @param  array<string, mixed>  $parents
     */
    public function __construct(
        private array $routeParameters = [],
        private array $parents = [],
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
        );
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
