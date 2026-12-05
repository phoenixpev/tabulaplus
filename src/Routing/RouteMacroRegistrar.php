<?php

declare(strict_types=1);

namespace Tabula\Routing;

use Illuminate\Routing\Router;
use Tabula\AbstractTable;

/**
 * Registers the Route::table() macro on Laravel's Router.
 */
final class RouteMacroRegistrar
{
    public function register(Router $router, TableRouteRegistry $registry): void
    {
        $router::macro('table', function (string $uri, string $tableClass) use ($registry): PendingTableRoute {
            /** @var Router $this */
            /** @var class-string<AbstractTable> $tableClass */
            return new PendingTableRoute($this, $registry, $uri, $tableClass);
        });
    }
}
