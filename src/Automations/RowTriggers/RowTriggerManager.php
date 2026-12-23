<?php

declare(strict_types=1);

namespace Tabula\Automations\RowTriggers;

use Illuminate\Http\Request;
use InvalidArgumentException;
use Tabula\Automations\OwnerAuthorizationGuard;
use Tabula\Automations\RowTriggers\Stores\ArrayRowTriggerStore;
use Tabula\Automations\RowTriggers\Stores\CacheRowTriggerStore;
use Tabula\Automations\RowTriggers\Stores\DatabaseRowTriggerStore;
use Tabula\Automations\RowTriggers\Stores\NullRowTriggerStore;
use Tabula\Contracts\RowTriggerStore;
use Tabula\Support\AbstractDriverManager;
use Tabula\Support\ContainerConfig;
use Tabula\TabulaManager;

/**
 * Resolves built-in (null, array, cache, database), fake, and custom RowTriggerStore drivers plus tenant scope.
 */
final class RowTriggerManager extends AbstractDriverManager
{
    private ?ArrayRowTriggerStore $arrayStore = null;

    public function __construct(?TabulaManager $tabula = null)
    {
        parent::__construct($tabula);
    }

    public function store(?string $name = null): RowTriggerStore
    {
        $tabula = $this->resolveTabulaManager();
        $fake = $tabula->fakeRowTriggerStore();

        if ($name === null || trim($name) === '') {
            if ($fake !== null) {
                return $fake;
            }

            $driverName = strtolower(trim($this->configString('tabula.row_triggers.store', 'cache')));
        } else {
            $driverName = strtolower(trim($name));

            if ($driverName === 'array' && $fake !== null) {
                return $fake;
            }
        }

        $driverConfig = $this->driverConfig('tabula.row_triggers.drivers', $driverName);

        $custom = $this->resolveCustomExtension(
            $tabula->rowTriggerStoreExtensions(),
            $driverName,
            RowTriggerStore::class,
            'row trigger store',
            $driverConfig,
        );

        if ($custom !== null) {
            return $custom;
        }

        return match ($driverName) {
            'null' => new NullRowTriggerStore,
            'array' => $this->arrayStore ??= new ArrayRowTriggerStore,
            'cache' => new CacheRowTriggerStore(
                cacheStore: ContainerConfig::nullableString('tabula.row_triggers.cache_store'),
            ),
            'database' => new DatabaseRowTriggerStore(
                connection: is_string($driverConfig['connection'] ?? null) && $driverConfig['connection'] !== ''
                    ? $driverConfig['connection']
                    : null,
                runsTable: is_string($driverConfig['runs_table'] ?? null) && $driverConfig['runs_table'] !== ''
                    ? $driverConfig['runs_table']
                    : 'tabula_trigger_runs',
                cacheStore: ContainerConfig::nullableString('tabula.row_triggers.cache_store'),
            ),
            default => throw new InvalidArgumentException("Unsupported row trigger store [{$driverName}]."),
        };
    }

    public function driver(?string $name = null): RowTriggerStore
    {
        return $this->store($name);
    }

    public function resolveTenantScope(Request $request): ?string
    {
        return OwnerAuthorizationGuard::resolveTenantScope(
            $request,
            ContainerConfig::get('tabula.row_triggers.drivers.database.scope_resolver'),
        );
    }

    public function resetArrayStore(): void
    {
        $this->arrayStore?->flush();
        $this->arrayStore = null;
    }
}
