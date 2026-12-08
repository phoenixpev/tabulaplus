<?php

declare(strict_types=1);

namespace Tabula\Support;

use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

/**
 * Container-safe configuration and cache repository lookup helpers.
 *
 * @internal
 */
final class ContainerConfig
{
    public static function config(): ?ConfigRepository
    {
        $container = Container::getInstance();

        if (! $container->bound('config')) {
            return null;
        }

        $repo = $container->make('config');

        return $repo instanceof ConfigRepository ? $repo : null;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $repo = self::config();

        return $repo !== null ? $repo->get($key, $default) : $default;
    }

    public static function string(string $key, string $default = ''): string
    {
        $value = self::get($key, $default);

        return is_string($value) && $value !== '' ? $value : $default;
    }

    public static function nullableString(string $key): ?string
    {
        $value = self::get($key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    public static function int(string $key, int $default = 0, ?int $min = null): int
    {
        $value = self::get($key, $default);
        $resolved = is_int($value) || is_numeric($value) ? (int) $value : $default;

        return $min !== null ? max($min, $resolved) : $resolved;
    }

    public static function bool(string $key, bool $default = false): bool
    {
        $value = self::get($key, $default);

        return is_bool($value) ? $value : $default;
    }

    /**
     * @param  array<mixed>  $default
     * @return array<mixed>
     */
    public static function array(string $key, array $default = []): array
    {
        $value = self::get($key, $default);

        return is_array($value) ? $value : $default;
    }

    public static function cacheStore(?string $store = null, ?string $configKey = null): CacheRepository
    {
        $repo = self::optionalCacheStore($store, $configKey);

        if ($repo !== null) {
            return $repo;
        }

        /** @var CacheFactory $factory */
        $factory = Container::getInstance()->make('cache');
        $effectiveStore = is_string($store) && $store !== ''
            ? $store
            : ($configKey !== null && $configKey !== '' ? self::nullableString($configKey) : null);

        return $factory->store($effectiveStore);
    }

    public static function optionalCacheStore(?string $store = null, ?string $configKey = null): ?CacheRepository
    {
        $container = Container::getInstance();

        if (! $container->bound('cache')) {
            return null;
        }

        $factory = $container->make('cache');
        $effectiveStore = is_string($store) && $store !== '' ? $store : null;

        if ($effectiveStore === null && $configKey !== null && $configKey !== '') {
            $effectiveStore = self::nullableString($configKey);
        }

        if ($factory instanceof CacheFactory) {
            return $effectiveStore !== null ? $factory->store($effectiveStore) : $factory->store();
        }

        return $factory instanceof CacheRepository ? $factory : null;
    }
}
