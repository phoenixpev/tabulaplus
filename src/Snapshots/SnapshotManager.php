<?php

declare(strict_types=1);

namespace Tabula\Snapshots;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tabula\AbstractTable;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Support\ContainerConfig;
use Tabula\Support\IndexedCacheStore;
use Tabula\TableConfig;
use Throwable;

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
        $driverName = $driver ?? ContainerConfig::string('tabula.snapshots.driver', 'cache');

        return match ($driverName) {
            'cache' => $this->makeCacheStore(ContainerConfig::nullableString('tabula.snapshots.cache_store')),
            'database' => new DatabaseSnapshotStore(
                connection: ContainerConfig::nullableString('tabula.snapshots.connection'),
                table: ContainerConfig::string('tabula.snapshots.table', 'tabula_shareable_snapshots'),
            ),
            default => throw new InvalidArgumentException("Unsupported snapshot driver [{$driverName}]."),
        };
    }

    public function isStoreAvailable(?string $driver = null): bool
    {
        try {
            $this->store($driver);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $state
     */
    public function create(AbstractTable $table, TableConfig $config, Request $request, array $state): string
    {
        return $this->createWithMetadata($table, $config, $request, $state)['id'];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $state
     * @return array{id: string, expires_at: CarbonImmutable, tenant_scope: string|null}
     */
    public function createWithMetadata(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        array $state,
    ): array {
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

        return [
            'id' => $id,
            'expires_at' => $expiresAt,
            'tenant_scope' => $tenantScope,
        ];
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
        } catch (Throwable) {
            // Database store table may not be published/migrated if using cache snapshots.
        }

        return $pruned;
    }

    private function makeCacheStore(?string $cacheStore): ShareableSnapshotStore
    {
        $store = new IndexedCacheStore(
            indexKey: 'tabula:snapshots:index',
            entryPrefix: 'tabula:snapshot:',
            cacheStore: $cacheStore,
        );

        return new class($store) implements ShareableSnapshotStore
        {
            public function __construct(
                private readonly IndexedCacheStore $store,
            ) {}

            public function put(
                string $id,
                string $tableName,
                ?string $ownerType,
                ?string $ownerId,
                ?string $tenantScope,
                array $state,
                CarbonImmutable $expiresAt,
            ): void {
                $this->store->put($id, [
                    'id' => $id,
                    'table_name' => $tableName,
                    'owner_type' => $ownerType,
                    'owner_id' => $ownerId,
                    'tenant_scope' => $tenantScope,
                    'state' => $state,
                ], $expiresAt);
            }

            public function get(string $id, string $tableName): ?array
            {
                $record = $this->store->get($id);

                if (! is_array($record) || ($record['table_name'] ?? null) !== $tableName) {
                    return null;
                }

                return [
                    'id' => (string) $record['id'],
                    'table_name' => (string) $record['table_name'],
                    'tenant_scope' => is_string($record['tenant_scope'] ?? null) ? $record['tenant_scope'] : null,
                    'state' => is_array($record['state'] ?? null) ? $record['state'] : [],
                    'expires_at' => (string) $record['expires_at'],
                ];
            }

            public function delete(string $id): void
            {
                $this->store->delete($id);
            }

            public function pruneExpired(): int
            {
                return $this->store->pruneExpired();
            }
        };
    }
}
