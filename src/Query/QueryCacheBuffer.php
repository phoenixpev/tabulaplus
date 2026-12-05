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
    /** @var array<string, mixed> */
    private array $hits = [];

    /** @var array<string, array{key: string, value: mixed, ttl: int}> */
    private array $pendingWrites = [];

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
        if (array_key_exists($key, $this->hits)) {
            return;
        }

        $store = $this->resolveStore();

        if ($store === null) {
            return;
        }

        $value = $store->get($key);

        if ($value !== null) {
            $this->hits[$key] = $value;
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

        foreach ($this->pendingWrites as $entry) {
            $store->put($entry['key'], $entry['value'], $entry['ttl']);
        }

        $this->pendingWrites = [];
    }

    private function resolveStore(): ?CacheRepository
    {
        $container = Container::getInstance();

        if (! $container->bound('cache')) {
            return null;
        }

        $factory = $container->make('cache');

        if ($factory instanceof CacheFactory) {
            return $factory->store();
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
