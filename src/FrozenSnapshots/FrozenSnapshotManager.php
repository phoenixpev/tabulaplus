<?php

declare(strict_types=1);

namespace Tabula\FrozenSnapshots;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Tabula\AbstractTable;
use Tabula\Contracts\FrozenSnapshotBlobStorage;
use Tabula\Contracts\FrozenSnapshotStore;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\FrozenSnapshots\Storage\ArrayFrozenSnapshotBlobStorage;
use Tabula\FrozenSnapshots\Storage\FilesystemFrozenSnapshotBlobStorage;
use Tabula\FrozenSnapshots\Stores\ArrayFrozenSnapshotStore;
use Tabula\FrozenSnapshots\Stores\DatabaseFrozenSnapshotStore;
use Tabula\FrozenSnapshots\Stores\NullFrozenSnapshotStore;
use Tabula\Support\AbstractDriverManager;
use Tabula\Support\ContainerConfig;
use Tabula\Support\ScalarNormalizer;
use Tabula\TabulaManager;

/**
 * Resolves built-in and custom FrozenSnapshotStore and FrozenSnapshotBlobStorage drivers plus tenant scope.
 */
final class FrozenSnapshotManager extends AbstractDriverManager
{
    private ?ArrayFrozenSnapshotStore $arrayStore = null;

    private ?ArrayFrozenSnapshotBlobStorage $arrayBlobs = null;

    public function __construct(
        ?TabulaManager $tabula = null,
        private readonly ?PreferenceManager $preferenceManager = null,
    ) {
        parent::__construct($tabula);
    }

    public function store(?string $driver = null): FrozenSnapshotStore
    {
        $driverName = strtolower(trim($driver ?? $this->configString('tabula.frozen_snapshots.driver', 'null')));
        $tabula = $this->resolveTabulaManager();
        $driverConfig = $this->driverConfig('tabula.frozen_snapshots.drivers', $driverName);

        $custom = $this->resolveCustomExtension(
            $tabula->frozenSnapshotStoreExtensions(),
            $driverName,
            FrozenSnapshotStore::class,
            'frozen snapshot store',
            $driverConfig,
        );

        if ($custom !== null) {
            return $custom;
        }

        return match ($driverName) {
            'null' => new NullFrozenSnapshotStore,
            'array' => $this->arrayStore ??= new ArrayFrozenSnapshotStore,
            'database' => new DatabaseFrozenSnapshotStore(
                connection: is_string($driverConfig['connection'] ?? null) && $driverConfig['connection'] !== ''
                    ? $driverConfig['connection']
                    : null,
                table: is_string($driverConfig['table'] ?? null) && $driverConfig['table'] !== ''
                    ? $driverConfig['table']
                    : 'tabula_frozen_snapshots',
            ),
            default => throw new InvalidArgumentException("Unsupported frozen snapshot store [{$driverName}]."),
        };
    }

    public function blobs(?string $driver = null, ?string $disk = null): FrozenSnapshotBlobStorage
    {
        $driverName = strtolower(trim($driver ?? $this->configString('tabula.frozen_snapshots.blob.driver', 'filesystem')));
        $tabula = $this->resolveTabulaManager();
        $blobConfig = ContainerConfig::array('tabula.frozen_snapshots.blob');

        $custom = $this->resolveCustomExtension(
            $tabula->frozenSnapshotBlobStorageExtensions(),
            $driverName,
            FrozenSnapshotBlobStorage::class,
            'frozen snapshot blob storage',
            $blobConfig,
        );

        if ($custom !== null) {
            return $custom;
        }

        return match ($driverName) {
            'array' => $this->arrayBlobs ??= new ArrayFrozenSnapshotBlobStorage,
            'filesystem' => new FilesystemFrozenSnapshotBlobStorage(
                disk: $disk !== null && $disk !== ''
                    ? $disk
                    : (is_string($blobConfig['disk'] ?? null) && $blobConfig['disk'] !== '' ? $blobConfig['disk'] : 'local'),
                wormObjectLock: (bool) ($blobConfig['worm_object_lock'] ?? false),
                wormLockMode: is_string($blobConfig['worm_lock_mode'] ?? null) && $blobConfig['worm_lock_mode'] !== ''
                    ? strtoupper($blobConfig['worm_lock_mode'])
                    : 'GOVERNANCE',
            ),
            default => throw new InvalidArgumentException("Unsupported frozen snapshot blob storage [{$driverName}]."),
        };
    }

    public function blobsForConfig(FrozenSnapshotConfig $config): FrozenSnapshotBlobStorage
    {
        return $this->blobs($config->getBlobDriver(), $config->getDisk());
    }

    public function isServerBacked(?string $driver = null): bool
    {
        try {
            return $this->store($driver)->isServerBacked();
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    public function resolveTenantScope(Request $request): ?string
    {
        $dbConfig = $this->driverConfig('tabula.frozen_snapshots.drivers', 'database');
        $scopeResolver = $dbConfig['scope_resolver'] ?? null;

        if ($scopeResolver !== null) {
            return $this->normalizeScope($this->invokeScopeResolver($scopeResolver, $request));
        }

        $managerResolver = $this->resolveTabulaManager()->tenantResolver();

        if ($managerResolver !== null) {
            return $this->normalizeScope($this->invokeScopeResolver($managerResolver, $request));
        }

        return $this->normalizeScope($this->resolvePreferenceManager()->resolveTenantScope($request));
    }

    /**
     * Compute a deterministic scope fingerprint combining normalized route parameters and scoped sub-table chain.
     *
     * @param  AbstractTable<mixed>  $table
     */
    public function resolveScopeFingerprint(AbstractTable $table): ?string
    {
        $context = $table->context();
        $routeParams = $context->routeParameters();
        $scopeChain = $context->scopeChain();

        if ($routeParams === [] && $scopeChain === []) {
            return null;
        }

        $normalizedParams = [];

        foreach ($routeParams as $key => $value) {
            $normalizedParams[(string) $key] = $this->normalizeScopeValue($value);
        }

        ksort($normalizedParams, SORT_STRING);

        return hash('sha256', FrozenSnapshotSigner::canonicalJson([
            'route_parameters' => $normalizedParams,
            'scope_chain' => $scopeChain,
        ]));
    }

    /**
     * Ensure an explicit select projection includes the qualified row key required for keyset pagination and row fingerprinting.
     *
     * @param  EloquentBuilder<Model>  $query
     */
    public function ensureRowKeySelected(EloquentBuilder $query, string $rowKeyCol): string
    {
        $model = $query->getModel();
        $qualifiedKey = $model->qualifyColumn($rowKeyCol);
        $selectedColumns = $query->getQuery()->columns;

        if ($selectedColumns !== null) {
            $tableName = $model->getTable();
            $hasKeySelected = in_array($qualifiedKey, $selectedColumns, true)
                || in_array($rowKeyCol, $selectedColumns, true)
                || in_array('*', $selectedColumns, true)
                || in_array("{$tableName}.*", $selectedColumns, true);

            if (! $hasKeySelected) {
                $query->addSelect($qualifiedKey);
            }
        }

        return $qualifiedKey;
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

    private function invokeScopeResolver(mixed $resolver, Request $request): mixed
    {
        if ($resolver instanceof Closure) {
            return $resolver($request);
        }

        if (is_string($resolver) && $resolver !== '') {
            $instance = Container::getInstance()->make($resolver);

            return is_callable($instance) ? $instance($request) : null;
        }

        return is_callable($resolver) ? $resolver($request) : null;
    }

    private function normalizeScopeValue(mixed $value): mixed
    {
        if ($value instanceof Model) {
            return $value->getRouteKey();
        }

        if (is_array($value)) {
            if (array_is_list($value)) {
                return array_map($this->normalizeScopeValue(...), $value);
            }

            $out = [];

            foreach ($value as $k => $v) {
                $out[(string) $k] = $this->normalizeScopeValue($v);
            }

            ksort($out, SORT_STRING);

            return $out;
        }

        return ScalarNormalizer::enumValue($value);
    }

    private function normalizeScope(mixed $value): ?string
    {
        $normalized = ScalarNormalizer::toNullableString($value, allowBool: false);

        return $normalized !== null && $normalized !== '' ? $normalized : null;
    }
}
