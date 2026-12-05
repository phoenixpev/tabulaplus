<?php

declare(strict_types=1);

namespace Tabula\Routing;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteGroup;
use Illuminate\Routing\Router;
use Illuminate\Support\Str;
use Tabula\AbstractTable;
use Tabula\Http\Controllers\TableActionController;
use Tabula\Http\Controllers\TableExportController;
use Tabula\Http\Controllers\TableGetController;
use Tabula\Http\Controllers\TableImportController;
use Tabula\Http\Controllers\TablePageController;
use Tabula\Http\Controllers\TableSetController;

/**
 * Fluent route builder returned by Route::table() supporting Mode A (API-only) and Mode B (Inertia page + data).
 */
final class PendingTableRoute
{
    private ?string $namePrefix = null;

    /** @var list<string> */
    private array $middleware = [];

    /** @var array<string, list<string>> */
    private array $endpointMiddleware = [];

    /** @var list<string>|null */
    private ?array $only = null;

    /** @var list<string> */
    private array $except = [];

    /** @var array<string, string> */
    private array $wheres = [];

    private ?string $domain = null;

    private bool $scopeBindings = false;

    private bool $hasPage = false;

    private ?string $inertiaComponent = null;

    private ?Closure $pageProps = null;

    private ?string $inertiaPropKey = null;

    private bool $registered = false;

    /** @var array<int, array<string, mixed>> */
    private array $capturedGroupStack;

    /** @var array<string, mixed> */
    private array $capturedLastGroup;

    /**
     * @param  class-string<AbstractTable>  $tableClass
     */
    public function __construct(
        private readonly Router $router,
        private readonly TableRouteRegistry $registry,
        private readonly string $uri,
        private readonly string $tableClass,
    ) {
        $this->capturedGroupStack = $router->getGroupStack();
        $this->capturedLastGroup = $router->hasGroupStack()
            ? (array) array_last($this->capturedGroupStack)
            : [];
    }

    public function __destruct()
    {
        if (! $this->registered) {
            $this->register();
        }
    }

    public function name(string $prefix): self
    {
        $this->namePrefix = $prefix;

        return $this;
    }

    /**
     * @param  list<string>|string  $middleware
     */
    public function middleware(array|string $middleware): self
    {
        $items = is_array($middleware) ? $middleware : [$middleware];
        $this->middleware = array_values(array_merge($this->middleware, $items));

        return $this;
    }

    /**
     * @param  list<string>|string  $middleware
     */
    public function endpointMiddleware(string $endpoint, array|string $middleware): self
    {
        $items = is_array($middleware) ? $middleware : [$middleware];
        $existing = $this->endpointMiddleware[$endpoint] ?? [];
        $this->endpointMiddleware[$endpoint] = array_values(array_merge($existing, $items));

        return $this;
    }

    /**
     * @param  list<string>  $endpoints
     */
    public function only(array $endpoints): self
    {
        $this->only = array_values($endpoints);

        return $this;
    }

    /**
     * @param  list<string>  $endpoints
     */
    public function except(array $endpoints): self
    {
        $this->except = array_values(array_unique(array_merge($this->except, $endpoints)));

        return $this;
    }

    /**
     * @param  array<string, string>|string  $name
     */
    public function where(array|string $name, ?string $expression = null): self
    {
        if (is_array($name)) {
            $this->wheres = array_merge($this->wheres, $name);

            return $this;
        }

        if ($expression !== null) {
            $this->wheres[$name] = $expression;
        }

        return $this;
    }

    public function domain(?string $domain): self
    {
        $this->domain = $domain;

        return $this;
    }

    public function scopeBindings(bool $enabled = true): self
    {
        $this->scopeBindings = $enabled;

        return $this;
    }

    public function withPage(string $component, ?Closure $props = null, ?string $propKey = null): self
    {
        $this->hasPage = true;
        $this->inertiaComponent = $component;
        $this->pageProps = $props;
        $this->inertiaPropKey = $propKey;

        return $this;
    }

    public function withoutSet(): self
    {
        return $this->except(['set']);
    }

    public function withoutActions(): self
    {
        return $this->except(['action']);
    }

    public function withoutExports(): self
    {
        return $this->except(['export']);
    }

    public function withoutImports(): self
    {
        return $this->except(['import']);
    }

    public function register(): void
    {
        if ($this->registered) {
            return;
        }

        $this->registered = true;

        /** @var AbstractTable<mixed> $table */
        $table = Container::getInstance()->make($this->tableClass);
        $localName = $this->namePrefix !== null && $this->namePrefix !== ''
            ? rtrim($this->namePrefix, '.')
            : 'tables.'.$table->name();

        $baseUri = trim($this->uri, '/');
        $dataUri = $baseUri === '' ? 'data' : "{$baseUri}/data";
        $setUri = $baseUri === '' ? 'set' : "{$baseUri}/set";
        $actionUri = $baseUri === '' ? 'action' : "{$baseUri}/action";
        $actionModalUri = "{$actionUri}/{action}/modal";
        $actionStatusUri = "{$actionUri}/{batchId}";
        $exportUri = $baseUri === '' ? 'export' : "{$baseUri}/export";
        $exportDownloadUri = "{$exportUri}/{exportId}/download";
        $exportStatusUri = "{$exportUri}/{exportId}";
        $importUri = $baseUri === '' ? 'import' : "{$baseUri}/import";
        $importTemplateUri = "{$importUri}/template";
        $importPreviewUri = "{$importUri}/preview";
        $importErrorsUri = "{$importUri}/{importId}/errors";
        $importStatusUri = "{$importUri}/{importId}";

        $enabled = $this->resolveEnabledEndpoints();
        $ownAttributes = $this->buildOwnGroupAttributes($localName);

        $groupAttributes = $this->router->getGroupStack() === $this->capturedGroupStack || $this->capturedLastGroup === []
            ? $ownAttributes
            : RouteGroup::merge($ownAttributes, $this->capturedLastGroup);

        $endpoints = [];

        $this->router->group($groupAttributes, function () use (
            $enabled,
            $baseUri,
            $dataUri,
            $setUri,
            $actionUri,
            $actionModalUri,
            $actionStatusUri,
            $exportUri,
            $exportDownloadUri,
            $exportStatusUri,
            $importUri,
            $importTemplateUri,
            $importPreviewUri,
            $importErrorsUri,
            $importStatusUri,
            &$endpoints,
        ): void {
            if ($enabled['page']) {
                $pageRoute = $this->router->get($baseUri, TablePageController::class)->name('page');
                $this->applyRouteOptions($pageRoute, 'page');
                $endpoints['page'] = (string) $pageRoute->getName();
            }

            if ($enabled['get']) {
                $getUri = $this->hasPage ? $dataUri : $baseUri;
                $getRoute = $this->router->get($getUri, TableGetController::class)->name('get');
                $this->applyRouteOptions($getRoute, 'get');
                $endpoints['get'] = (string) $getRoute->getName();
            }

            if ($enabled['set']) {
                $setRoute = $this->router->post($setUri, TableSetController::class)->name('set');
                $this->applyRouteOptions($setRoute, 'set');
                $endpoints['set'] = (string) $setRoute->getName();
            }

            if ($enabled['action']) {
                $actionRoute = $this->router->post($actionUri, [TableActionController::class, 'store'])->name('action');
                $this->applyRouteOptions($actionRoute, 'action');
                $endpoints['action'] = (string) $actionRoute->getName();
            }

            if ($enabled['action.modal']) {
                $modalRoute = $this->router->get($actionModalUri, [TableActionController::class, 'modalProps'])->name('action.modal');
                $this->applyRouteOptions($modalRoute, 'action.modal');
                $endpoints['action.modal'] = (string) $modalRoute->getName();
            }

            if ($enabled['action.status']) {
                $statusRoute = $this->router->get($actionStatusUri, [TableActionController::class, 'status'])->name('action.status');
                $this->applyRouteOptions($statusRoute, 'action.status');
                $endpoints['action.status'] = (string) $statusRoute->getName();
            }

            if ($enabled['export']) {
                $exportRoute = $this->router->post($exportUri, [TableExportController::class, 'store'])->name('export');
                $this->applyRouteOptions($exportRoute, 'export');
                $endpoints['export'] = (string) $exportRoute->getName();
            }

            if ($enabled['export.download']) {
                $exportDownloadRoute = $this->router->get($exportDownloadUri, [TableExportController::class, 'download'])->name('export.download');
                $this->applyRouteOptions($exportDownloadRoute, 'export.download');
                $endpoints['export.download'] = (string) $exportDownloadRoute->getName();
            }

            if ($enabled['export.status']) {
                $exportStatusRoute = $this->router->get($exportStatusUri, [TableExportController::class, 'status'])->name('export.status');
                $this->applyRouteOptions($exportStatusRoute, 'export.status');
                $endpoints['export.status'] = (string) $exportStatusRoute->getName();
            }

            if ($enabled['import.template']) {
                $importTemplateRoute = $this->router->get($importTemplateUri, [TableImportController::class, 'template'])->name('import.template');
                $this->applyRouteOptions($importTemplateRoute, 'import.template');
                $endpoints['import.template'] = (string) $importTemplateRoute->getName();
            }

            if ($enabled['import.preview']) {
                $importPreviewRoute = $this->router->post($importPreviewUri, [TableImportController::class, 'preview'])->name('import.preview');
                $this->applyRouteOptions($importPreviewRoute, 'import.preview');
                $endpoints['import.preview'] = (string) $importPreviewRoute->getName();
            }

            if ($enabled['import.errors']) {
                $importErrorsRoute = $this->router->get($importErrorsUri, [TableImportController::class, 'errors'])->name('import.errors');
                $this->applyRouteOptions($importErrorsRoute, 'import.errors');
                $endpoints['import.errors'] = (string) $importErrorsRoute->getName();
            }

            if ($enabled['import']) {
                $importRoute = $this->router->post($importUri, [TableImportController::class, 'store'])->name('import');
                $this->applyRouteOptions($importRoute, 'import');
                $endpoints['import'] = (string) $importRoute->getName();
            }

            if ($enabled['import.status']) {
                $importStatusRoute = $this->router->get($importStatusUri, [TableImportController::class, 'status'])->name('import.status');
                $this->applyRouteOptions($importStatusRoute, 'import.status');
                $endpoints['import.status'] = (string) $importStatusRoute->getName();
            }
        });

        $this->router->getRoutes()->refreshNameLookups();

        $firstRouteName = reset($endpoints);
        $groupAs = is_string($this->capturedLastGroup['as'] ?? null) ? $this->capturedLastGroup['as'] : '';
        $fullPrefix = is_string($firstRouteName) && str_contains($firstRouteName, '.')
            ? Str::beforeLast($firstRouteName, '.')
            : $groupAs.$localName;

        $this->registry->register(new TableRouteDefinition(
            uri: $this->uri,
            tableClass: $this->tableClass,
            routeNamePrefix: $fullPrefix,
            hasPage: $this->hasPage,
            inertiaComponent: $this->inertiaComponent,
            pageProps: $this->pageProps,
            inertiaPropKey: $this->inertiaPropKey,
            endpoints: $endpoints,
        ));
    }

    /**
     * @return array<string, bool>
     */
    private function resolveEnabledEndpoints(): array
    {
        $enabled = [
            'page' => $this->hasPage,
            'get' => true,
            'set' => true,
            'action' => true,
            'action.modal' => true,
            'action.status' => true,
            'export' => true,
            'export.download' => true,
            'export.status' => true,
            'import.template' => true,
            'import.preview' => true,
            'import.errors' => true,
            'import' => true,
            'import.status' => true,
        ];

        if ($this->only !== null) {
            $enabled['page'] = $this->hasPage && in_array('page', $this->only, true);
            $enabled['get'] = in_array('get', $this->only, true);
            $enabled['set'] = in_array('set', $this->only, true);

            $actionGroupEnabled = in_array('action', $this->only, true);
            $enabled['action'] = $actionGroupEnabled;
            $enabled['action.modal'] = $actionGroupEnabled || in_array('action.modal', $this->only, true);
            $enabled['action.status'] = $actionGroupEnabled || in_array('action.status', $this->only, true);

            $exportGroupEnabled = in_array('export', $this->only, true);
            $enabled['export'] = $exportGroupEnabled;
            $enabled['export.download'] = $exportGroupEnabled || in_array('export.download', $this->only, true);
            $enabled['export.status'] = $exportGroupEnabled || in_array('export.status', $this->only, true);

            $importGroupEnabled = in_array('import', $this->only, true);
            $enabled['import'] = $importGroupEnabled;
            $enabled['import.template'] = $importGroupEnabled || in_array('import.template', $this->only, true);
            $enabled['import.preview'] = $importGroupEnabled || in_array('import.preview', $this->only, true);
            $enabled['import.errors'] = $importGroupEnabled || in_array('import.errors', $this->only, true);
            $enabled['import.status'] = $importGroupEnabled || in_array('import.status', $this->only, true);
        }

        if (in_array('page', $this->except, true)) {
            $enabled['page'] = false;
        }

        if (in_array('get', $this->except, true)) {
            $enabled['get'] = false;
        }

        if (in_array('set', $this->except, true)) {
            $enabled['set'] = false;
        }

        if (in_array('action', $this->except, true)) {
            $enabled['action'] = false;
            $enabled['action.modal'] = false;
            $enabled['action.status'] = false;
        }

        if (in_array('action.modal', $this->except, true)) {
            $enabled['action.modal'] = false;
        }

        if (in_array('action.status', $this->except, true)) {
            $enabled['action.status'] = false;
        }

        if (in_array('export', $this->except, true)) {
            $enabled['export'] = false;
            $enabled['export.download'] = false;
            $enabled['export.status'] = false;
        }

        if (in_array('export.download', $this->except, true)) {
            $enabled['export.download'] = false;
        }

        if (in_array('export.status', $this->except, true)) {
            $enabled['export.status'] = false;
        }

        if (in_array('import', $this->except, true)) {
            $enabled['import'] = false;
            $enabled['import.template'] = false;
            $enabled['import.preview'] = false;
            $enabled['import.errors'] = false;
            $enabled['import.status'] = false;
        }

        foreach (['import.template', 'import.preview', 'import.errors', 'import.status'] as $sub) {
            if (in_array($sub, $this->except, true)) {
                $enabled[$sub] = false;
            }
        }

        return $enabled;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildOwnGroupAttributes(string $localName): array
    {
        $attributes = [
            'as' => "{$localName}.",
        ];

        $middleware = array_values(array_unique(array_merge(
            $this->resolveDefaultMiddleware(),
            $this->middleware,
        )));

        if ($middleware !== []) {
            $attributes['middleware'] = $middleware;
        }

        if ($this->domain !== null) {
            $attributes['domain'] = $this->domain;
        }

        return $attributes;
    }

    /**
     * @return list<string>
     */
    private function resolveDefaultMiddleware(): array
    {
        $container = Container::getInstance();

        if (! $container->bound('config')) {
            return ['web'];
        }

        /** @var ConfigRepository $repo */
        $repo = $container->make('config');
        $configured = $repo->get('tabula.routing.middleware', ['web']);

        if (! is_array($configured)) {
            return ['web'];
        }

        return array_values(array_filter(array_map('strval', $configured)));
    }

    private function applyRouteOptions(Route $route, string $endpoint): void
    {
        if ($this->wheres !== []) {
            $route->where($this->wheres);
        }

        if ($this->scopeBindings) {
            $route->scopeBindings();
        }

        if ($endpoint === 'export') {
            $throttle = $this->resolveExportThrottle();

            if ($throttle !== null) {
                $route->middleware("throttle:{$throttle}");
            }
        }

        if (isset($this->endpointMiddleware[$endpoint]) && $this->endpointMiddleware[$endpoint] !== []) {
            $route->middleware($this->endpointMiddleware[$endpoint]);
        }
    }

    private function resolveExportThrottle(): ?string
    {
        $container = Container::getInstance();

        if (! $container->bound('config')) {
            return '10,1';
        }

        /** @var ConfigRepository $repo */
        $repo = $container->make('config');
        $throttle = $repo->get('tabula.routing.export_throttle', '10,1');

        return is_string($throttle) && trim($throttle) !== '' ? trim($throttle) : null;
    }
}
