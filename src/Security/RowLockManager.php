<?php

declare(strict_types=1);

namespace Tabula\Security;

use Carbon\CarbonImmutable;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Http\Request;

/**
 * Atomic Cache::lock()-backed soft row locking for authenticated concurrent editors.
 */
final class RowLockManager
{
    public function __construct(
        private readonly ?ActorResolver $actorResolver = null,
    ) {}

    /**
     * @return array{
     *     status: 'acquired'|'advisory'|'locked'|'disabled',
     *     locked_by: array{user_id: string|int, name: string, expires_at: string}|null,
     *     expires_at: string|null,
     * }
     */
    public function acquire(
        string $tableName,
        string|int $rawRowId,
        Request $request,
        int $ttlSeconds = 60,
        bool $blockOtherEditors = false,
    ): array {
        $actor = $this->resolveAuthenticatedActor($request);

        if ($actor === null) {
            return ['status' => 'disabled', 'locked_by' => null, 'expires_at' => null];
        }

        $ttl = max(5, $ttlSeconds);

        return $this->withRowMutex($tableName, $rawRowId, function (CacheRepository $store) use ($tableName, $rawRowId, $actor, $ttl, $blockOtherEditors): array {
            $key = $this->payloadKey($tableName, $rawRowId);
            $existing = $this->readValidPayload($store, $key);

            if ($existing !== null && (string) $existing['user_id'] !== (string) $actor['user_id']) {
                return [
                    'status' => $blockOtherEditors ? 'locked' : 'advisory',
                    'locked_by' => $existing,
                    'expires_at' => $existing['expires_at'],
                ];
            }

            $expiresAt = CarbonImmutable::now('UTC')->addSeconds($ttl)->toIso8601ZuluString();
            $payload = [
                'user_id' => $actor['user_id'],
                'name' => $actor['name'],
                'expires_at' => $expiresAt,
            ];

            $store->put($key, $payload, $ttl);

            return [
                'status' => 'acquired',
                'locked_by' => null,
                'expires_at' => $expiresAt,
            ];
        });
    }

    /**
     * @return array{
     *     status: 'acquired'|'locked'|'expired'|'disabled',
     *     locked_by: array{user_id: string|int, name: string, expires_at: string}|null,
     *     expires_at: string|null,
     * }
     */
    public function heartbeat(
        string $tableName,
        string|int $rawRowId,
        Request $request,
        int $ttlSeconds = 60,
        bool $blockOtherEditors = false,
    ): array {
        $actor = $this->resolveAuthenticatedActor($request);

        if ($actor === null) {
            return ['status' => 'disabled', 'locked_by' => null, 'expires_at' => null];
        }

        $ttl = max(5, $ttlSeconds);

        return $this->withRowMutex($tableName, $rawRowId, function (CacheRepository $store) use ($tableName, $rawRowId, $actor, $ttl): array {
            $key = $this->payloadKey($tableName, $rawRowId);
            $existing = $this->readValidPayload($store, $key);

            if ($existing !== null && (string) $existing['user_id'] !== (string) $actor['user_id']) {
                return [
                    'status' => 'locked',
                    'locked_by' => $existing,
                    'expires_at' => $existing['expires_at'],
                ];
            }

            $expiresAt = CarbonImmutable::now('UTC')->addSeconds($ttl)->toIso8601ZuluString();
            $payload = [
                'user_id' => $actor['user_id'],
                'name' => $actor['name'],
                'expires_at' => $expiresAt,
            ];

            $store->put($key, $payload, $ttl);

            return [
                'status' => 'acquired',
                'locked_by' => null,
                'expires_at' => $expiresAt,
            ];
        });
    }

    public function release(string $tableName, string|int $rawRowId, Request $request): bool
    {
        $actor = $this->resolveAuthenticatedActor($request);

        if ($actor === null) {
            return false;
        }

        return $this->withRowMutex($tableName, $rawRowId, function (CacheRepository $store) use ($tableName, $rawRowId, $actor): bool {
            $key = $this->payloadKey($tableName, $rawRowId);
            $existing = $this->readValidPayload($store, $key);

            if ($existing === null) {
                return true;
            }

            if ((string) $existing['user_id'] !== (string) $actor['user_id']) {
                return false;
            }

            $store->forget($key);

            return true;
        });
    }

    /**
     * Inspect whether another authenticated user currently holds an active lock on the row.
     *
     * @return array{user_id: string|int, name: string, expires_at: string}|null
     */
    public function otherHolder(string $tableName, string|int $rawRowId, Request $request): ?array
    {
        $actor = $this->resolveAuthenticatedActor($request);

        if ($actor === null) {
            return null;
        }

        $store = $this->resolveStore();
        $existing = $this->readValidPayload($store, $this->payloadKey($tableName, $rawRowId));

        if ($existing === null || (string) $existing['user_id'] === (string) $actor['user_id']) {
            return null;
        }

        return $existing;
    }

    /**
     * Batch inspect locks for visible rows (omitting any lock owned by the current authenticated user).
     *
     * @param  list<string|int>  $rawRowIds
     * @return array<string, array{user_id: string|int, name: string, expires_at: string}|null>
     */
    public function locksForRows(string $tableName, array $rawRowIds, Request $request): array
    {
        if ($rawRowIds === []) {
            return [];
        }

        $actor = $this->resolveAuthenticatedActor($request);

        if ($actor === null) {
            return [];
        }

        $store = $this->resolveStore();
        $keysByRowId = [];

        foreach ($rawRowIds as $rawId) {
            $rowIdKey = (string) $rawId;

            if (! isset($keysByRowId[$rowIdKey])) {
                $keysByRowId[$rowIdKey] = $this->payloadKey($tableName, $rawId);
            }
        }

        $keyList = array_values($keysByRowId);
        $payloads = method_exists($store, 'many')
            ? $store->many($keyList)
            : iterator_to_array($store->getMultiple($keyList));

        $now = CarbonImmutable::now('UTC');
        $actorUserId = (string) $actor['user_id'];
        $map = [];

        foreach ($keysByRowId as $rowIdKey => $cacheKey) {
            $raw = is_array($payloads) ? ($payloads[$cacheKey] ?? null) : null;
            $payload = $this->validatePayload($store, $cacheKey, $raw, $now);

            $map[$rowIdKey] = ($payload !== null && (string) $payload['user_id'] !== $actorUserId)
                ? $payload
                : null;
        }

        return $map;
    }

    /**
     * @return array{user_id: string|int, name: string}|null
     */
    private function resolveAuthenticatedActor(Request $request): ?array
    {
        $user = $request->user();

        if ($user === null) {
            return null;
        }

        $id = method_exists($user, 'getAuthIdentifier')
            ? $user->getAuthIdentifier()
            : ($this->actorResolver?->resolve($request) ?? null);

        if (! is_int($id) && ! is_string($id)) {
            return null;
        }

        $name = data_get($user, 'name') ?? data_get($user, 'email') ?? ('User #'.(string) $id);

        return [
            'user_id' => $id,
            'name' => (string) $name,
        ];
    }

    /**
     * @template TReturn
     *
     * @param  callable(CacheRepository): TReturn  $callback
     * @return TReturn
     */
    private function withRowMutex(string $tableName, string|int $rawRowId, callable $callback): mixed
    {
        $store = $this->resolveStore();
        $backend = $store->getStore();

        if (! $backend instanceof LockProvider) {
            return $callback($store);
        }

        $mutexKey = 'tabula:row_lock:mutex:'.hash('sha256', "{$tableName}|{$rawRowId}");
        $lock = $backend->lock($mutexKey, 5);

        return $lock->block(2, static fn () => $callback($store));
    }

    private function payloadKey(string $tableName, string|int $rawRowId): string
    {
        return 'tabula:row_lock:'.hash('sha256', "{$tableName}|{$rawRowId}");
    }

    /**
     * @return array{user_id: string|int, name: string, expires_at: string}|null
     */
    private function readValidPayload(CacheRepository $store, string $key): ?array
    {
        return $this->validatePayload($store, $key, $store->get($key), CarbonImmutable::now('UTC'));
    }

    /**
     * Validate a raw lock payload against $now, evicting expired or malformed non-null entries.
     *
     * @return array{user_id: string|int, name: string, expires_at: string}|null
     */
    private function validatePayload(CacheRepository $store, string $key, mixed $raw, CarbonImmutable $now): ?array
    {
        if ($raw === null) {
            return null;
        }

        if (! is_array($raw) || ! isset($raw['user_id'], $raw['name'], $raw['expires_at']) || (! is_int($raw['user_id']) && ! is_string($raw['user_id']))) {
            $store->forget($key);

            return null;
        }

        try {
            if (CarbonImmutable::parse((string) $raw['expires_at'])->lte($now)) {
                $store->forget($key);

                return null;
            }
        } catch (\Throwable) {
            $store->forget($key);

            return null;
        }

        return [
            'user_id' => $raw['user_id'],
            'name' => (string) $raw['name'],
            'expires_at' => (string) $raw['expires_at'],
        ];
    }

    private function resolveStore(): CacheRepository
    {
        $container = Container::getInstance();

        /** @var CacheFactory $cache */
        $cache = $container->make('cache');
        $storeName = null;

        if ($container->bound('config')) {
            /** @var ConfigRepository $config */
            $config = $container->make('config');
            $configured = $config->get('tabula.locking.cache_store');
            $storeName = is_string($configured) && $configured !== '' ? $configured : null;
        }

        return $cache->store($storeName);
    }
}
