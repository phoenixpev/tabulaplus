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
use Illuminate\Support\Facades\URL;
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
     * @return array<string, string|null>
     */
    public function endpointsFor(AbstractTable $table, TableConfig $config, Request $request): array
    {
        $definition = $this->resolveForTable($table::class, $config->getRouteNamePrefix());

        if ($definition === null) {
            return [];
        }

        $normalizedParams = $this->normalizeRouteParameters($table->context()->routeParameters());
        $routes = $this->router->getRoutes();
        $urls = [];

        foreach ($definition->endpoints as $capability => $routeName) {
            if (in_array($capability, ['export.status', 'export.download', 'import.status', 'import.errors'], true)) {
                continue;
            }

            $route = $routes->getByName($routeName);

            if ($route === null) {
                continue;
            }

            $routeParams = [];
            $placeholders = [];

            foreach ($route->parameterNames() as $paramName) {
                if (array_key_exists($paramName, $normalizedParams)) {
                    $routeParams[$paramName] = $normalizedParams[$paramName];

                    continue;
                }

                if ($paramName === 'action') {
                    $sentinel = 'tabulaphaction';
                    $routeParams[$paramName] = $sentinel;
                    $placeholders[$sentinel] = '{action}';
                } elseif ($paramName === 'batchId') {
                    $sentinel = 'tabulaphbatchid';
                    $routeParams[$paramName] = $sentinel;
                    $placeholders[$sentinel] = '{batchId}';
                }
            }

            $absolute = $route->getDomain() !== null;
            $url = route($routeName, $routeParams, $absolute);

            foreach ($placeholders as $sentinel => $template) {
                $url = str_replace($sentinel, $template, $url);
            }

            $key = match ($capability) {
                'action.modal' => 'action_modal',
                'action.status' => 'action_status',
                'import.template' => 'import_template',
                'import.preview' => 'import_preview',
                default => $capability,
            };

            $urls[$key] = $url;
        }

        return [
            'page' => $urls['page'] ?? null,
            'get' => $urls['get'] ?? '',
            'set' => $urls['set'] ?? null,
            'action' => $urls['action'] ?? null,
            'action_modal' => $urls['action_modal'] ?? null,
            'action_status' => $urls['action_status'] ?? null,
            'export' => $urls['export'] ?? null,
            'import_template' => $urls['import_template'] ?? null,
            'import_preview' => $urls['import_preview'] ?? null,
            'import' => $urls['import'] ?? null,
            'filter_options' => $urls['filter_options'] ?? null,
            'row_details' => $urls['row_details'] ?? null,
            'scoped' => $urls['scoped'] ?? null,
        ];
    }

    public function actionStatusUrl(AbstractTable $table, TableConfig $config, string $batchId): ?string
    {
        return $this->buildCapabilityUrl($table, $config, 'action.status', ['batchId' => $batchId]);
    }

    public function exportStatusUrl(AbstractTable $table, TableConfig $config, string $exportId): ?string
    {
        return $this->buildCapabilityUrl($table, $config, 'export.status', ['exportId' => $exportId]);
    }

    public function exportDownloadSignedUrl(AbstractTable $table, TableConfig $config, string $exportId, int $ttlMinutes): ?string
    {
        return $this->buildSignedCapabilityUrl($table, $config, 'export.download', ['exportId' => $exportId], $ttlMinutes);
    }

    public function importStatusUrl(AbstractTable $table, TableConfig $config, string $importId): ?string
    {
        return $this->buildCapabilityUrl($table, $config, 'import.status', ['importId' => $importId]);
    }

    public function importErrorsSignedUrl(AbstractTable $table, TableConfig $config, string $importId, int $ttlMinutes): ?string
    {
        return $this->buildSignedCapabilityUrl($table, $config, 'import.errors', ['importId' => $importId], $ttlMinutes);
    }

    /**
     * @param  array<string, string>  $capabilityParams
     */
    private function buildCapabilityUrl(AbstractTable $table, TableConfig $config, string $capability, array $capabilityParams): ?string
    {
        $definition = $this->resolveForTable($table::class, $config->getRouteNamePrefix());

        if ($definition === null || ! isset($definition->endpoints[$capability])) {
            return null;
        }

        $routeName = $definition->endpoints[$capability];
        $route = $this->router->getRoutes()->getByName($routeName);

        if ($route === null) {
            return null;
        }

        $normalizedParams = $this->normalizeRouteParameters($table->context()->routeParameters());
        $routeParams = [];

        foreach ($route->parameterNames() as $paramName) {
            if (array_key_exists($paramName, $capabilityParams)) {
                $routeParams[$paramName] = $capabilityParams[$paramName];
            } elseif (array_key_exists($paramName, $normalizedParams)) {
                $routeParams[$paramName] = $normalizedParams[$paramName];
            }
        }

        return route($routeName, $routeParams, $route->getDomain() !== null);
    }

    /**
     * @param  array<string, string>  $capabilityParams
     */
    private function buildSignedCapabilityUrl(
        AbstractTable $table,
        TableConfig $config,
        string $capability,
        array $capabilityParams,
        int $ttlMinutes,
    ): ?string {
        $definition = $this->resolveForTable($table::class, $config->getRouteNamePrefix());

        if ($definition === null || ! isset($definition->endpoints[$capability])) {
            return null;
        }

        $routeName = $definition->endpoints[$capability];
        $route = $this->router->getRoutes()->getByName($routeName);

        if ($route === null) {
            return null;
        }

        $normalizedParams = $this->normalizeRouteParameters($table->context()->routeParameters());
        $routeParams = [];

        foreach ($route->parameterNames() as $paramName) {
            if (array_key_exists($paramName, $capabilityParams)) {
                $routeParams[$paramName] = $capabilityParams[$paramName];
            } elseif (array_key_exists($paramName, $normalizedParams)) {
                $routeParams[$paramName] = $normalizedParams[$paramName];
            }
        }

        return URL::temporarySignedRoute(
            $routeName,
            now()->addMinutes(max(1, $ttlMinutes)),
            $routeParams,
            $route->getDomain() !== null,
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function normalizeRouteParameters(array $params): array
    {
        $normalized = [];

        foreach ($params as $key => $value) {
            $normalized[(string) $key] = $this->normalizeRouteParameter($value);
        }

        return $normalized;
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
        $routeName = $request->route()?->getName();
        $definition = $this->findByRouteName($routeName);

        if ($definition === null) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        $context = TableContext::fromRequest($request);

        // Strip Tabula's own capability route parameters so host routeScope matches base table endpoints.
        if ($routeName === ($definition->endpoints['action.modal'] ?? null)) {
            $context = $context->withoutRouteParams(['action']);
        } elseif ($routeName === ($definition->endpoints['action.status'] ?? null)) {
            $context = $context->withoutRouteParams(['batchId']);
        } elseif (in_array($routeName, [
            $definition->endpoints['export.status'] ?? null,
            $definition->endpoints['export.download'] ?? null,
        ], true)) {
            $context = $context->withoutRouteParams(['exportId']);
        } elseif (in_array($routeName, [
            $definition->endpoints['import.status'] ?? null,
            $definition->endpoints['import.errors'] ?? null,
        ], true)) {
            $context = $context->withoutRouteParams(['importId']);
        }

        /** @var AbstractTable<mixed> $table */
        $table = Container::getInstance()->make($definition->tableClass);
        $table = $table
            ->withContext($context)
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
