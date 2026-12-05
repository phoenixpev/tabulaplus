<?php

declare(strict_types=1);

namespace Tabula\Routing;

use BackedEnum;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tabula\AbstractTable;
use Tabula\Exceptions\AmbiguousTableRouteException;
use Tabula\TableConfig;
use Tabula\TableContext;
use Tabula\TabulaManager;
use UnitEnum;

/**
 * Singleton registry mapping Route::table() definitions by route name and table class.
 */
final class TableRouteRegistry
{
    /** @var array<string, TableRouteDefinition> */
    private array $byRouteName = [];

    /** @var array<string, list<TableRouteDefinition>> */
    private array $byTableClass = [];

    /** @var array<string, TableRouteDefinition> */
    private array $byTableAndPrefix = [];

    public function __construct(
        private readonly Router $router,
    ) {}

    public function register(TableRouteDefinition $definition): void
    {
        $compoundKey = "{$definition->tableClass}::{$definition->routeNamePrefix}";
        $this->byTableAndPrefix[$compoundKey] = $definition;

        $existing = $this->byTableClass[$definition->tableClass] ?? [];
        $updated = [];
        $replaced = false;

        foreach ($existing as $item) {
            if ($item->routeNamePrefix === $definition->routeNamePrefix) {
                $updated[] = $definition;
                $replaced = true;
            } else {
                $updated[] = $item;
            }
        }

        if (! $replaced) {
            $updated[] = $definition;
        }

        $this->byTableClass[$definition->tableClass] = $updated;

        foreach ($definition->endpoints as $routeName) {
            $this->byRouteName[$routeName] = $definition;
        }
    }

    public function findByRouteName(?string $routeName): ?TableRouteDefinition
    {
        if ($routeName === null || $routeName === '') {
            return null;
        }

        return $this->byRouteName[$routeName] ?? null;
    }

    /**
     * @param  class-string<AbstractTable>  $tableClass
     */
    public function resolveForTable(string $tableClass, ?string $routeNamePrefix = null): ?TableRouteDefinition
    {
        if ($routeNamePrefix !== null && $routeNamePrefix !== '') {
            return $this->byTableAndPrefix["{$tableClass}::{$routeNamePrefix}"] ?? null;
        }

        $definitions = $this->byTableClass[$tableClass] ?? [];

        if ($definitions === []) {
            return null;
        }

        if (count($definitions) > 1) {
            $prefixes = array_values(array_map(
                static fn (TableRouteDefinition $definition): string => $definition->routeNamePrefix,
                $definitions,
            ));

            throw AmbiguousTableRouteException::forTable($tableClass, $prefixes);
        }

        return $definitions[0];
    }

    /**
     * @return array<string, string>
     */
    public function endpointsFor(AbstractTable $table, TableConfig $config, Request $request): array
    {
        $definition = $this->resolveForTable($table::class, $config->getRouteNamePrefix());

        if ($definition === null) {
            return [];
        }

        $params = $table->context()->routeParameters();
        $normalizedParams = [];

        foreach ($params as $key => $value) {
            $normalizedParams[(string) $key] = $this->normalizeRouteParameter($value);
        }

        $routes = $this->router->getRoutes();
        $urls = [];

        foreach ($definition->endpoints as $capability => $routeName) {
            $route = $routes->getByName($routeName);

            if ($route === null) {
                continue;
            }

            $routeParams = [];

            foreach ($route->parameterNames() as $paramName) {
                if (array_key_exists($paramName, $normalizedParams)) {
                    $routeParams[$paramName] = $normalizedParams[$paramName];
                }
            }

            $absolute = $route->getDomain() !== null;
            $urls[$capability] = route($routeName, $routeParams, $absolute);
        }

        return $urls;
    }

    public function contractMismatchResponse(Request $request): ?JsonResponse
    {
        $header = $request->header('X-Tabula-Contract');

        if ($header === null || $header === (string) TabulaManager::CONTRACT_VERSION) {
            return null;
        }

        return response()->json([
            'message' => trans('tabula::tabula.errors.contract_mismatch'),
            'code' => 'contract_mismatch',
        ], 409);
    }

    /**
     * Resolve and authorize a fresh AbstractTable instance for the matched route.
     *
     * @return array{0: TableRouteDefinition, 1: AbstractTable<mixed>}
     */
    public function resolveAuthorizedTable(Request $request): array
    {
        $definition = $this->findByRouteName($request->route()?->getName());

        if ($definition === null) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        /** @var AbstractTable<mixed> $table */
        $table = Container::getInstance()->make($definition->tableClass);
        $table = $table
            ->withContext(TableContext::fromRequest($request))
            ->forRoutePrefix($definition->routeNamePrefix);

        if (! $table->authorize($request)) {
            throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
        }

        return [$definition, $table];
    }

    private function normalizeRouteParameter(mixed $value): mixed
    {
        if ($value instanceof Model) {
            return $value->getRouteKey();
        }

        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        if ($value instanceof UnitEnum) {
            return $value->name;
        }

        return $value;
    }
}
