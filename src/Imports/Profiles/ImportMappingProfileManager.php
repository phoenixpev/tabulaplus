<?php

declare(strict_types=1);

namespace Tabula\Imports\Profiles;

use Illuminate\Container\Container;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Tabula\Contracts\ImportMappingProfileStore;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Enums\ImportProfileVisibility;
use Tabula\Exceptions\ImportMappingProfileQuotaException;
use Tabula\Imports\ImportConfig;
use Tabula\Imports\Profiles\Stores\ArrayImportMappingProfileStore;
use Tabula\Imports\Profiles\Stores\CacheImportMappingProfileStore;
use Tabula\Imports\Profiles\Stores\DatabaseImportMappingProfileStore;
use Tabula\Imports\Profiles\Stores\NullImportMappingProfileStore;
use Tabula\Support\AbstractDriverManager;
use Tabula\Support\ContainerConfig;
use Tabula\Support\ScalarNormalizer;
use Tabula\TabulaManager;

/**
 * Resolves built-in and custom ImportMappingProfileStore drivers, tenant scope, and quota limits.
 */
final class ImportMappingProfileManager extends AbstractDriverManager
{
    private ?ArrayImportMappingProfileStore $arrayStore = null;

    public function __construct(
        ?TabulaManager $tabula = null,
        private readonly ?PreferenceManager $preferenceManager = null,
    ) {
        parent::__construct($tabula);
    }

    public function driver(?string $name = null): ImportMappingProfileStore
    {
        $tabula = $this->resolveTabulaManager();

        $fakeStore = $tabula->fakeImportProfileStore();

        if ($fakeStore instanceof ArrayImportMappingProfileStore) {
            return $fakeStore;
        }

        $driverName = strtolower(trim($name ?? $this->configString('tabula.imports.profiles.driver', 'null')));

        if ($driverName === '') {
            $driverName = 'null';
        }

        $driverConfig = $this->driverConfig('tabula.imports.profiles.drivers', $driverName);

        $custom = $this->resolveCustomExtension(
            $tabula->importProfileStoreExtensions(),
            $driverName,
            ImportMappingProfileStore::class,
            'import mapping profile store',
            $driverConfig,
        );

        if ($custom !== null) {
            return $custom;
        }

        $scopeResolver = fn (Request $request): ?string => $this->resolveTenantScope($request);

        return match ($driverName) {
            'null' => new NullImportMappingProfileStore,
            'array' => $this->arrayStore ??= new ArrayImportMappingProfileStore(scopeResolver: $scopeResolver),
            'cache' => new CacheImportMappingProfileStore(
                cacheStore: $this->resolveCacheStoreName($driverConfig),
                ttlDays: $this->resolveTtlDays($driverConfig),
                scopeResolver: $scopeResolver,
            ),
            'database' => new DatabaseImportMappingProfileStore(
                connection: $this->resolveDatabaseConnection($driverConfig),
                table: $this->resolveDatabaseTable($driverConfig),
                scopeResolver: $scopeResolver,
            ),
            default => throw new InvalidArgumentException("Unsupported import mapping profile store [{$driverName}]."),
        };
    }

    public function resolveForTable(?ImportConfig $importConfig): ImportMappingProfileStore
    {
        $tabula = $this->resolveTabulaManager();
        $fakeStore = $tabula->fakeImportProfileStore();

        if ($fakeStore instanceof ArrayImportMappingProfileStore) {
            return $fakeStore;
        }

        $profileConfig = $importConfig?->getMappingProfileConfig();

        if ($profileConfig === null) {
            return new NullImportMappingProfileStore;
        }

        return $this->driver($profileConfig->getDriver());
    }

    public function resolveTenantScope(Request $request): ?string
    {
        $configured = ContainerConfig::get('tabula.imports.profiles.scope_resolver')
            ?? ContainerConfig::get('tabula.imports.profiles.drivers.database.scope_resolver');

        if ($configured !== null) {
            $resolved = $this->invokeScopeResolver($configured, $request);

            if ($resolved !== null) {
                return $resolved;
            }
        }

        $preferenceScope = $this->resolvePreferenceManager()->resolveTenantScope($request);

        if ($preferenceScope !== null) {
            return $preferenceScope;
        }

        $tabulaResolver = $this->resolveTabulaManager()->tenantResolver();

        if ($tabulaResolver !== null) {
            return $this->invokeScopeResolver($tabulaResolver, $request);
        }

        return null;
    }

    public function enforceQuota(
        ImportMappingProfileStore $store,
        ?ImportMappingProfileConfig $config,
        Request $request,
        string $tableName,
        ImportProfileVisibility $targetVisibility,
        bool $isNew,
        ?ImportProfileVisibility $previousVisibility = null,
    ): void {
        if ($targetVisibility === ImportProfileVisibility::Preset) {
            return;
        }

        $tenantScope = $this->resolveTenantScope($request);

        if ($isNew) {
            $maxPerTable = $config?->getMaxProfilesPerTable()
                ?? max(1, ContainerConfig::int('tabula.imports.profiles.max_profiles_per_table', 50));
            $currentTableTotal = count($store->listSystem($tableName, $tenantScope, teamOnly: false));

            if ($currentTableTotal >= $maxPerTable) {
                throw new ImportMappingProfileQuotaException('table', $maxPerTable, $currentTableTotal);
            }

            if ($targetVisibility === ImportProfileVisibility::Personal) {
                $maxUser = $config?->getMaxProfilesPerUser()
                    ?? max(1, ContainerConfig::int('tabula.imports.profiles.max_per_user_per_table', 25));
                $owned = $store->countOwned($request, $tableName, $tenantScope);

                if ($owned >= $maxUser) {
                    throw new ImportMappingProfileQuotaException('user', $maxUser, $owned);
                }
            }
        }

        $enteringTeam = $targetVisibility === ImportProfileVisibility::Team
            && ($isNew || $previousVisibility !== ImportProfileVisibility::Team);

        if ($enteringTeam) {
            $rawTeamLimit = ContainerConfig::get('tabula.imports.profiles.max_team_per_table', 50);
            $maxTeam = $config !== null
                ? $config->getMaxTeamProfiles()
                : (is_numeric($rawTeamLimit) ? max(1, (int) $rawTeamLimit) : null);

            if ($maxTeam !== null) {
                $teamCount = $store->countTeam($tableName, $tenantScope);

                if ($teamCount >= $maxTeam) {
                    throw new ImportMappingProfileQuotaException('team', $maxTeam, $teamCount);
                }
            }
        }
    }

    private function invokeScopeResolver(mixed $resolver, Request $request): ?string
    {
        if (is_string($resolver) && $resolver !== '') {
            $instance = Container::getInstance()->make($resolver);
            $value = is_callable($instance) ? $instance($request) : null;
        } elseif (is_callable($resolver)) {
            $value = $resolver($request);
        } else {
            $value = null;
        }

        $str = ScalarNormalizer::toNullableString($value, allowBool: false);

        return $str !== null && $str !== '' ? $str : null;
    }

    private function resolvePreferenceManager(): PreferenceManager
    {
        if ($this->preferenceManager !== null) {
            return $this->preferenceManager;
        }

        $container = Container::getInstance();

        return $container->bound(PreferenceManager::class)
            ? $container->make(PreferenceManager::class)
            : new PreferenceManager($this->resolveTabulaManager());
    }

    /**
     * @param  array<string, mixed>  $driverConfig
     */
    private function resolveCacheStoreName(array $driverConfig): ?string
    {
        $configured = $driverConfig['cache_store']
            ?? $driverConfig['store']
            ?? ContainerConfig::get('tabula.imports.profiles.cache_store');

        return is_string($configured) && trim($configured) !== '' ? trim($configured) : null;
    }

    /**
     * @param  array<string, mixed>  $driverConfig
     */
    private function resolveTtlDays(array $driverConfig): int
    {
        $raw = $driverConfig['ttl_days']
            ?? ContainerConfig::get('tabula.imports.profiles.ttl_days', 365);

        return is_numeric($raw) ? max(1, (int) $raw) : 365;
    }

    /**
     * @param  array<string, mixed>  $driverConfig
     */
    private function resolveDatabaseConnection(array $driverConfig): ?string
    {
        $configured = $driverConfig['connection']
            ?? ContainerConfig::get('tabula.imports.profiles.connection');

        return is_string($configured) && trim($configured) !== '' ? trim($configured) : null;
    }

    /**
     * @param  array<string, mixed>  $driverConfig
     */
    private function resolveDatabaseTable(array $driverConfig): string
    {
        $configured = $driverConfig['table']
            ?? ContainerConfig::get('tabula.imports.profiles.table', 'tabula_import_mapping_profiles');

        return is_string($configured) && trim($configured) !== ''
            ? trim($configured)
            : 'tabula_import_mapping_profiles';
    }
}
