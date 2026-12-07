<?php

declare(strict_types=1);

namespace Tabula\Security;

use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tabula\Drivers\Preferences\PreferenceManager;

/**
 * Atomic Cache::lock()-backed Idempotency-Key deduplication store scoped by (actor_id, table_name, endpoint, path, tenant_scope, key).
 */
final class IdempotencyStore
{
    public function __construct(
        private readonly ActorResolver $actorResolver = new ActorResolver,
        private readonly ?PreferenceManager $preferenceManager = null,
    ) {}

    /**
     * @param  callable(): Response  $callback
     */
    public function execute(
        Request $request,
        string $tableName,
        string $endpoint,
        callable $callback,
    ): Response {
        if (! $this->isEnabled() || $this->isPrecognition($request)) {
            return $callback();
        }

        $rawKey = $request->header('Idempotency-Key');

        if (! is_string($rawKey) || trim($rawKey) === '') {
            return $callback();
        }

        $key = trim($rawKey);
        $actorId = $this->actorResolver->resolve($request);
        $tenantScope = $this->resolvePreferenceManager()->resolveTenantScope($request);
        $payloadHash = $this->hashPayload($request);
        $scopeHash = self::scopeHash($actorId, $tableName, $endpoint, $request->path(), $tenantScope, $key);

        $entryKey = "tabula:idempotency:{$scopeHash}";
        $lockKey = "tabula:idempotency:lock:{$scopeHash}";

        $cache = $this->resolveCacheRepository();
        $ttlSeconds = max(1, $this->configInt('tabula.idempotency.ttl_seconds', 600));
        $lockSeconds = max(1, $this->configInt('tabula.idempotency.lock_seconds', 30));

        $store = $cache->getStore();
        $lock = $store instanceof LockProvider ? $store->lock($lockKey, $lockSeconds) : null;

        if ($lock !== null && ! $lock->get()) {
            return response()->json([
                'message' => trans('tabula::tabula.errors.idempotency_in_flight'),
                'code' => 'idempotency_in_flight',
            ], 409);
        }

        try {
            $cached = $cache->get($entryKey);

            if (is_array($cached) && is_string($cached['payload_hash'] ?? null)) {
                if (! hash_equals($cached['payload_hash'], $payloadHash)) {
                    return response()->json([
                        'message' => trans('tabula::tabula.errors.idempotency_key_reused'),
                        'code' => 'idempotency_key_reused',
                        'errors' => [
                            'idempotency_key' => [trans('tabula::tabula.errors.idempotency_key_reused')],
                        ],
                    ], 422);
                }

                $status = is_int($cached['status'] ?? null) ? $cached['status'] : 200;
                $body = is_array($cached['body'] ?? null) ? $cached['body'] : [];

                $replayed = response()->json($body, $status);
                $replayed->headers->set('Idempotent-Replayed', 'true');

                return $replayed;
            }

            $response = $callback();

            if ($response instanceof JsonResponse) {
                $status = $response->getStatusCode();

                if ($status >= 200 && $status < 300 && $status !== 204) {
                    $cache->put($entryKey, [
                        'payload_hash' => $payloadHash,
                        'status' => $status,
                        'body' => $response->getData(true),
                    ], $ttlSeconds);
                }
            }

            return $response;
        } finally {
            $lock?->release();
        }
    }

    private function isPrecognition(Request $request): bool
    {
        return strtolower((string) $request->header('Precognition')) === 'true';
    }

    private function isEnabled(): bool
    {
        $config = $this->resolveConfig();

        return $config === null ? true : $config->get('tabula.idempotency.enabled', true) === true;
    }

    private function hashPayload(Request $request): string
    {
        $payload = $request->all();
        $sorted = $this->sortRecursive($payload);

        return hash('sha256', json_encode($sorted, JSON_THROW_ON_ERROR));
    }

    public static function scopeHash(
        string $actorId,
        string $tableName,
        string $endpoint,
        string $path,
        ?string $tenantScope,
        string $key,
    ): string {
        return hash('sha256', json_encode([$actorId, $tableName, $endpoint, $path, $tenantScope, $key], JSON_THROW_ON_ERROR));
    }

    private function sortRecursive(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        foreach ($value as $k => $v) {
            $value[$k] = $this->sortRecursive($v);
        }

        return $value;
    }

    private function resolveCacheRepository(): CacheRepository
    {
        $container = Container::getInstance();

        /** @var CacheFactory $factory */
        $factory = $container->make('cache');
        $storeName = $this->resolveConfig()?->get('tabula.idempotency.cache_store');

        return $factory->store(is_string($storeName) && $storeName !== '' ? $storeName : null);
    }

    private function configInt(string $key, int $default): int
    {
        $val = $this->resolveConfig()?->get($key, $default);

        return is_int($val) || is_numeric($val) ? (int) $val : $default;
    }

    private function resolvePreferenceManager(): PreferenceManager
    {
        if ($this->preferenceManager !== null) {
            return $this->preferenceManager;
        }

        $container = Container::getInstance();

        return $container->bound(PreferenceManager::class)
            ? $container->make(PreferenceManager::class)
            : new PreferenceManager;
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
