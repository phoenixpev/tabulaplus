<?php

declare(strict_types=1);

namespace Tabula\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Support\Str;
use Tabula\Exceptions\InvalidUndoTokenException;

/**
 * Single-use, actor- and table-bound undo token store coordinated atomically via Cache::lock().
 */
final class UndoTokenStore
{
    /**
     * @param  array<string, mixed>  $payload
     * @return array{token: string, label: string, expires_at: string}
     */
    public function issue(
        string $actorId,
        string $tableName,
        string $actionKey,
        ?string $columnKey,
        string $handler,
        array $payload,
        string $label,
        int $ttlSeconds,
    ): array {
        $ttl = max(1, $ttlSeconds);
        $token = (string) Str::ulid();
        $expiresAt = CarbonImmutable::now('UTC')->addSeconds($ttl)->toIso8601String();

        $cache = $this->resolveCacheRepository();
        $cache->put($this->entryKey($token), [
            'actor_id' => $actorId,
            'table_name' => $tableName,
            'action_key' => $actionKey,
            'column_key' => $columnKey,
            'handler' => $handler,
            'payload' => $payload,
            'expires_at' => $expiresAt,
        ], $ttl);

        return [
            'token' => $token,
            'label' => $label,
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * Atomically verify ownership and consume a single-use undo token.
     *
     * @return array{
     *     actor_id: string,
     *     table_name: string,
     *     action_key: string,
     *     column_key: string|null,
     *     handler: string,
     *     payload: array<string, mixed>,
     *     expires_at: string,
     * }
     */
    public function consume(string $token, string $actorId, string $tableName): array
    {
        if (trim($token) === '') {
            throw InvalidUndoTokenException::missingOrExpired();
        }

        $cache = $this->resolveCacheRepository();
        $entryKey = $this->entryKey($token);
        $store = $cache->getStore();
        $lock = $store instanceof LockProvider ? $store->lock("tabula:undo:lock:{$token}", 10) : null;

        if ($lock !== null && ! $lock->get()) {
            throw InvalidUndoTokenException::missingOrExpired();
        }

        try {
            $entry = $cache->get($entryKey);

            if (! is_array($entry)) {
                throw InvalidUndoTokenException::missingOrExpired();
            }

            if (($entry['actor_id'] ?? null) !== $actorId || ($entry['table_name'] ?? null) !== $tableName) {
                throw InvalidUndoTokenException::unauthorized();
            }

            $cache->forget($entryKey);

            /** @var array{actor_id: string, table_name: string, action_key: string, column_key: string|null, handler: string, payload: array<string, mixed>, expires_at: string} $entry */
            return $entry;
        } finally {
            $lock?->release();
        }
    }

    private function entryKey(string $token): string
    {
        return "tabula:undo:{$token}";
    }

    private function resolveCacheRepository(): CacheRepository
    {
        $container = Container::getInstance();

        /** @var CacheFactory $factory */
        $factory = $container->make('cache');
        $storeName = null;

        if ($container->bound('config')) {
            /** @var ConfigRepository $config */
            $config = $container->make('config');
            $configured = $config->get('tabula.undo.cache_store');

            if (is_string($configured) && $configured !== '') {
                $storeName = $configured;
            }
        }

        return $factory->store($storeName);
    }
}
