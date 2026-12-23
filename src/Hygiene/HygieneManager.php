<?php

declare(strict_types=1);

namespace Tabula\Hygiene;

use Illuminate\Http\Request;
use InvalidArgumentException;
use Tabula\Automations\OwnerAuthorizationGuard;
use Tabula\Contracts\HygieneStore;
use Tabula\Hygiene\Stores\ArrayHygieneStore;
use Tabula\Hygiene\Stores\CacheHygieneStore;
use Tabula\Hygiene\Stores\DatabaseHygieneStore;
use Tabula\Hygiene\Stores\NullHygieneStore;
use Tabula\Support\AbstractDriverManager;
use Tabula\Support\ContainerConfig;
use Tabula\TabulaManager;

/**
 * Resolves built-in (null, array, cache, database), fake, and custom HygieneStore drivers plus tenant scope.
 */
final class HygieneManager extends AbstractDriverManager
{
    private ?ArrayHygieneStore $arrayStore = null;

    public function __construct(?TabulaManager $tabula = null)
    {
        parent::__construct($tabula);
    }

    public function store(?string $name = null): HygieneStore
    {
        $tabula = $this->resolveTabulaManager();
        $fake = $tabula->fakeHygieneStore();

        if ($name === null || trim($name) === '') {
            if ($fake !== null) {
                return $fake;
            }

            $driverName = strtolower(trim($this->configString('tabula.hygiene.store', 'cache')));
        } else {
            $driverName = strtolower(trim($name));

            if ($driverName === 'array' && $fake !== null) {
                return $fake;
            }
        }

        $driverConfig = $this->driverConfig('tabula.hygiene.drivers', $driverName);

        $custom = $this->resolveCustomExtension(
            $tabula->hygieneStoreExtensions(),
            $driverName,
            HygieneStore::class,
            'hygiene store',
            $driverConfig,
        );

        if ($custom !== null) {
            return $custom;
        }

        return match ($driverName) {
            'null' => new NullHygieneStore,
            'array' => $this->arrayStore ??= new ArrayHygieneStore,
            'cache' => new CacheHygieneStore(
                cacheStore: ContainerConfig::nullableString('tabula.hygiene.cache_store'),
                ttlSeconds: ContainerConfig::int('tabula.hygiene.cache_ttl_seconds', 300, min: 1),
            ),
            'database' => new DatabaseHygieneStore(
                connection: is_string($driverConfig['connection'] ?? null) && $driverConfig['connection'] !== ''
                    ? $driverConfig['connection']
                    : null,
                issuesTable: is_string($driverConfig['issues_table'] ?? null) && $driverConfig['issues_table'] !== ''
                    ? $driverConfig['issues_table']
                    : 'tabula_hygiene_issues',
                clustersTable: is_string($driverConfig['clusters_table'] ?? null) && $driverConfig['clusters_table'] !== ''
                    ? $driverConfig['clusters_table']
                    : 'tabula_duplicate_clusters',
                cacheStore: ContainerConfig::nullableString('tabula.hygiene.cache_store'),
            ),
            default => throw new InvalidArgumentException("Unsupported hygiene store [{$driverName}]."),
        };
    }

    public function driver(?string $name = null): HygieneStore
    {
        return $this->store($name);
    }

    public function resolveTenantScope(Request $request): ?string
    {
        return OwnerAuthorizationGuard::resolveTenantScope(
            $request,
            ContainerConfig::get('tabula.hygiene.drivers.database.scope_resolver'),
        );
    }

    public function resetArrayStore(): void
    {
        $this->arrayStore?->clear();
        $this->arrayStore = null;
    }
}
