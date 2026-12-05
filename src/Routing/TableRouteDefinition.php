<?php

declare(strict_types=1);

namespace Tabula\Routing;

use Closure;
use Tabula\AbstractTable;

/**
 * Immutable metadata describing a table's mounted Route::table() endpoints and optional Inertia page config.
 */
final readonly class TableRouteDefinition
{
    /**
     * @param  class-string<AbstractTable>  $tableClass
     * @param  array<string, string>  $endpoints
     */
    public function __construct(
        public string $uri,
        public string $tableClass,
        public string $routeNamePrefix,
        public bool $hasPage = false,
        public ?string $inertiaComponent = null,
        public ?Closure $pageProps = null,
        public ?string $inertiaPropKey = null,
        public array $endpoints = [],
    ) {}
}
