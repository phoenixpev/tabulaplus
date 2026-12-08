<?php

declare(strict_types=1);

namespace Tabula\Query;

use BackedEnum;
use DateTimeInterface;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Database\Eloquent\Model;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Security\ActorResolver;
use UnitEnum;

/**
 * Buffers cache reads before and cache writes after read-only/timeout-guarded query transactions with scoped keys.
 */
final class QueryCacheBuffer
{
    public function __construct(
        private readonly ?string $tableName = null,
        private readonly ?string $storeName = null,
    ) {}

    /** @var array<string, mixed> */
    private array $hits = [];

    /** @var array<string, true> */
    private array $misses = [];

    /** @var array<string, array{key: string, value: mixed, ttl: int}> */
    private array $pendingWrites = [];

    private ?CacheRepository $resolvedStore = null;

    private bool $storeResolved = false;

    public static function buildScopedKey(
        TableQueryContext $context,
        string $prefix,
        string $segment,
        bool $includeTab,
    ): string {
        $tableContext = $context->table->context();

        $routeParams = [];

        foreach ($tableContext->routeParameters() as $key => $value) {
            $routeParams[(string) $key] = self::normalizeRouteParam($value);
        }

        ksort($routeParams);

        $parents = [];

        foreach ($tableContext->parents() as $key => $value) {
            $parents[(string) $key] = self::normalizeParent($value);
        }

        ksort($parents);

        $filters = self::normalizeArray($context->state->filters);

        $container = Container::getInstance();

        /** @var PreferenceManager $preferenceManager */
        $preferenceManager = $container->bound(PreferenceManager::class)
            ? $container->make(PreferenceManager::class)
            : new PreferenceManager;

        /** @var ActorResolver $actorResolver */
        $actorResolver = $container->bound(ActorResolver::class)
            ? $container->make(ActorResolver::class)
            : new ActorResolver;

        $payload = [
            $context->table::class,
            $context->table->name(),
            $segment,
            $routeParams,
            $tableContext->scopeToken(),
            $parents,
            $preferenceManager->resolveTenantScope($context->request),
            $actorResolver->resolve($context->request),
            $context->state->search,
            $filters,
            $includeTab ? $context->state->tab : null,
            $context->state->filterPresets,
        ];

        return $prefix.hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    }

    public function preload(string $key): void
    {
        if (array_key_exists($key, $this->hits) || isset($this->misses[$key])) {
            return;
        }

        $store = $this->resolveStore();

        if ($store === null) {
            return;
        }

        $value = $store->get($key);

        if ($value !== null) {
            $this->hits[$key] = $value;
        } else {
            $this->misses[$key] = true;
        }
    }

    /**
     * Batch-preload multiple cache keys in a single store round-trip while tracking misses.
     *
     * @param  list<string>  $keys
     */
    public function preloadMany(array $keys): void
    {
        if ($keys === []) {
            return;
        }

        $missing = [];

        foreach ($keys as $key) {
            if (! is_string($key) || $key === '') {
                continue;
            }

            if (array_key_exists($key, $this->hits) || isset($this->misses[$key])) {
                continue;
            }

            $missing[$key] = $key;
        }

        if ($missing === []) {
            return;
        }

        $store = $this->resolveStore();

        if ($store === null) {
            return;
        }

        $missingList = array_values($missing);
        $values = method_exists($store, 'many')
            ? $store->many($missingList)
            : iterator_to_array($store->getMultiple($missingList));

        foreach ($missingList as $key) {
            $value = is_array($values) ? ($values[$key] ?? null) : null;

            if ($value !== null) {
                $this->hits[$key] = $value;
            } else {
                $this->misses[$key] = true;
            }
        }
    }

    /**
     * @template T
     *
     * @param  callable(): T  $resolver
     * @return T
     */
    public function resolveOrDefer(string $key, int $ttlSeconds, callable $resolver): mixed
    {
        if (array_key_exists($key, $this->hits)) {
            /** @var T $cached */
            $cached = $this->hits[$key];

            return $cached;
        }

        $value = $resolver();

        if ($ttlSeconds > 0 && $this->resolveStore() !== null) {
            $this->pendingWrites[$key] = [
                'key' => $key,
                'value' => $value,
                'ttl' => $ttlSeconds,
            ];
        }

        return $value;
    }

    public function flushWrites(): void
    {
        if ($this->pendingWrites === []) {
            return;
        }

        $store = $this->resolveStore();

        if ($store === null) {
            $this->pendingWrites = [];

            return;
        }

        $now = time();
        $writtenKeys = [];

        foreach ($this->pendingWrites as $entry) {
            $ttl = max(1, (int) $entry['ttl']);
            $store->put($entry['key'], $entry['value'], $ttl);
            $writtenKeys[$entry['key']] = $now + $ttl;
            unset($this->misses[$entry['key']]);
        }

        if ($this->tableName !== null && $this->tableName !== '') {
            $indexKey = self::indexKey($this->tableName);
            $existing = $store->get($indexKey);
            $index = is_array($existing) ? $existing : [];

            foreach ($index as $key => $expiresAt) {
                if (! is_int($expiresAt) || $expiresAt < $now) {
                    unset($index[$key]);
                }
            }

            foreach ($writtenKeys as $key => $expiresAt) {
                $index[$key] = $expiresAt;
            }

            if ($index !== []) {
                $maxExpiry = max($index);
                $store->put($indexKey, $index, max(60, $maxExpiry - $now));
            }
        }

        $this->pendingWrites = [];
    }

    public static function flushTable(string $tableName, ?string $storeName = null): void
    {
        if ($tableName === '') {
            return;
        }

        $store = self::resolveCacheStore($storeName);

        if ($store === null) {
            return;
        }

        $indexKey = self::indexKey($tableName);
        $index = $store->get($indexKey);

        if (is_array($index)) {
            foreach (array_keys($index) as $key) {
                if (is_string($key) && $key !== '') {
                    $store->forget($key);
                }
            }
        }

        $store->forget($indexKey);
    }

    private static function indexKey(string $tableName): string
    {
        return "tabula:query_cache_index:{$tableName}";
    }

    private function resolveStore(): ?CacheRepository
    {
        if (! $this->storeResolved) {
            $this->resolvedStore = self::resolveCacheStore($this->storeName);
            $this->storeResolved = true;
        }

        return $this->resolvedStore;
    }

    private static function resolveCacheStore(?string $storeName = null): ?CacheRepository
    {
        $container = Container::getInstance();

        if (! $container->bound('cache')) {
            return null;
        }

        $factory = $container->make('cache');

        if ($factory instanceof CacheFactory) {
            $effectiveStore = $storeName;

            if (($effectiveStore === null || $effectiveStore === '') && $container->bound('config')) {
                $configured = $container->make('config')->get('tabula.cache.store');

                if (is_string($configured) && $configured !== '') {
                    $effectiveStore = $configured;
                }
            }

            return $effectiveStore !== null && $effectiveStore !== ''
                ? $factory->store($effectiveStore)
                : $factory->store();
        }

        return $factory instanceof CacheRepository ? $factory : null;
    }

    private static function normalizeRouteParam(mixed $value): mixed
    {
        if ($value instanceof Model) {
            return $value->getRouteKey();
        }

        return self::normalizeScalarOrObject($value);
    }

    private static function normalizeParent(mixed $value): mixed
    {
        if ($value instanceof Model) {
            return $value::class.':'.(string) ($value->getKey() ?? '').':'.(string) $value->getRouteKey();
        }

        return self::normalizeScalarOrObject($value);
    }

    private static function normalizeScalarOrObject(mixed $value): mixed
    {
        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        if ($value instanceof UnitEnum) {
            return $value->name;
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format(DateTimeInterface::ATOM);
        }

        if (is_array($value)) {
            return self::normalizeArray($value);
        }

        if (is_object($value)) {
            return $value::class.':'.hash('sha256', (string) json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR));
        }

        return $value;
    }

    /**
     * @param  array<mixed>  $items
     * @return array<mixed>
     */
    private static function normalizeArray(array $items): array
    {
        $normalized = [];

        foreach ($items as $k => $v) {
            $normalized[$k] = self::normalizeScalarOrObject($v);
        }

        if (! array_is_list($normalized)) {
            ksort($normalized);
        }

        return $normalized;
    }
}
