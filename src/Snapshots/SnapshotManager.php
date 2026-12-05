<?php

declare(strict_types=1);

namespace Tabula\Snapshots;

use Carbon\CarbonImmutable;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tabula\AbstractTable;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\TableConfig;

/**
 * Resolves cache or database ShareableSnapshotStore and handles tenant-safe creation, lookup, and pruning.
 */
final class SnapshotManager
{
    public function __construct(
        private readonly ?PreferenceManager $preferences = null,
    ) {}

    public function store(?string $driver = null): ShareableSnapshotStore
    {
        $config = $this->resolveConfig();
        $driverName = $driver ?? ($config?->get('tabula.snapshots.driver', 'cache') ?? 'cache');

        return match ($driverName) {
            'cache' => new CacheSnapshotStore(
                cacheStore: is_string($config?->get('tabula.snapshots.cache_store'))
                    ? $config->get('tabula.snapshots.cache_store')
                    : null,
            ),
            'database' => new DatabaseSnapshotStore(
                connection: is_string($config?->get('tabula.snapshots.connection'))
                    ? $config->get('tabula.snapshots.connection')
                    : null,
                table: is_string($config?->get('tabula.snapshots.table')) && $config->get('tabula.snapshots.table') !== ''
                    ? $config->get('tabula.snapshots.table')
                    : 'tabula_shareable_snapshots',
            ),
            default => throw new InvalidArgumentException("Unsupported snapshot driver [{$driverName}]."),
        };
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $state
     */
    public function create(AbstractTable $table, TableConfig $config, Request $request, array $state): string
    {
        $id = (string) Str::ulid();
        $user = $request->user();
        $ownerType = null;
        $ownerId = null;

        if ($user !== null) {
            $ownerType = $user instanceof Model ? $user->getMorphClass() : $user::class;
            $identifier = $user->getAuthIdentifier();
            $ownerId = is_scalar($identifier) ? (string) $identifier : null;
        }

        $tenantScope = ($this->preferences ?? new PreferenceManager)->resolveTenantScope($request);
        $expiresAt = CarbonImmutable::now()->addDays(max(1, $config->getShareableSnapshotTtlDays()));

        $this->store()->put(
            id: $id,
            tableName: $table->name(),
            ownerType: $ownerType,
            ownerId: $ownerId,
            tenantScope: $tenantScope,
            state: $state,
            expiresAt: $expiresAt,
        );

        return $id;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array<string, mixed>|null
     */
    public function resolve(string $id, AbstractTable $table, Request $request): ?array
    {
        $record = $this->store()->get($id, $table->name());

        if ($record === null) {
            return null;
        }

        $currentTenant = ($this->preferences ?? new PreferenceManager)->resolveTenantScope($request);

        if ($record['tenant_scope'] !== null && $record['tenant_scope'] !== $currentTenant) {
            return null;
        }

        return $record['state'];
    }

    public function pruneExpired(): int
    {
        $pruned = $this->store('cache')->pruneExpired();

        try {
            $pruned += $this->store('database')->pruneExpired();
        } catch (\Throwable) {
            // Database store table may not be published/migrated if using cache snapshots.
        }

        return $pruned;
    }

    private function resolveConfig(): ?ConfigRepository
    {
        $container = Container::getInstance();

        if (! $container->bound('config')) {
            return null;
        }

        $repo = $container->make('config');

        return $repo instanceof ConfigRepository ? $repo : null;
    }
}
