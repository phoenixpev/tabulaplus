<?php

declare(strict_types=1);

namespace Tabula\Ai\TokenBudgets;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Str;
use Tabula\Ai\DTO\AiTokenUsage;
use Tabula\Contracts\AiTokenBudgetStore;
use Tabula\Support\ContainerConfig;

/**
 * Zero-migration default enabled AiTokenBudgetStore using deadlock-free sorted cache locks and TTL-aligned keys.
 */
final class CacheAiTokenBudgetStore implements AiTokenBudgetStore
{
    public function __construct(
        private readonly ?CacheRepository $cache = null,
        private readonly ?string $prefix = null,
        private readonly ?int $lockSeconds = null,
        private readonly ?int $lockWaitSeconds = null,
    ) {}

    public function reserve(
        array $windows,
        int $estimatedTokens,
        int $reservationTtlSeconds,
        CarbonImmutable $now,
    ): AiTokenBudgetReservation {
        $reservationId = (string) Str::ulid();
        $ttl = max(15, $reservationTtlSeconds);
        $expiresAt = $now->addSeconds($ttl);
        $reserveTokens = max(0, $estimatedTokens);

        if ($windows === []) {
            return new AiTokenBudgetReservation(
                reservationId: $reservationId,
                admitted: true,
                reservedTokens: 0,
                windows: [],
                expiresAt: $expiresAt,
            );
        }

        $cache = $this->resolveCache();

        if ($cache === null) {
            return new AiTokenBudgetReservation(
                reservationId: $reservationId,
                admitted: true,
                reservedTokens: 0,
                windows: $windows,
                expiresAt: $expiresAt,
            );
        }

        $store = $cache->getStore();

        if (! $store instanceof LockProvider) {
            return $this->reserveWithoutLocks($cache, $windows, $reservationId, $reserveTokens, $ttl, $expiresAt, $now);
        }

        $prefix = $this->prefix();

        return $this->withWindowLocks($store, $prefix, $windows, function () use ($cache, $prefix, $windows, $reservationId, $reserveTokens, $expiresAt, $now): AiTokenBudgetReservation {
            $nowTs = $now->getTimestamp();
            $states = [];

            foreach ($windows as $window) {
                $stateKey = $this->stateKey($prefix, $window);
                $states[$stateKey] = $this->pruneExpiredReservations($this->readState($cache, $stateKey), $nowTs);
            }

            foreach (AiTokenBudgetScope::sortWindowsByPriority($windows) as $window) {
                $stateKey = $this->stateKey($prefix, $window);
                $state = $states[$stateKey];
                $activeReserved = $this->sumReservations($state['reservations']);

                if (AiTokenBudgetScope::isBreached($window->limit, $state['used'], $activeReserved, $reserveTokens)) {
                    return new AiTokenBudgetReservation(
                        reservationId: $reservationId,
                        admitted: false,
                        reservedTokens: 0,
                        windows: $windows,
                        expiresAt: $expiresAt,
                        exceededScope: $window->scope,
                        exceededSnapshot: $this->toSnapshot($window, $state, $activeReserved),
                    );
                }
            }

            if ($reserveTokens > 0) {
                foreach ($windows as $window) {
                    $stateKey = $this->stateKey($prefix, $window);
                    $state = $states[$stateKey];
                    $state['reservations'][$reservationId] = [
                        'tokens' => $reserveTokens,
                        'expires_at' => $expiresAt->getTimestamp(),
                    ];
                    $cache->put($stateKey, $state, $this->windowTtlSeconds($window, $now));
                }
            }

            return new AiTokenBudgetReservation(
                reservationId: $reservationId,
                admitted: true,
                reservedTokens: $reserveTokens,
                windows: $windows,
                expiresAt: $expiresAt,
            );
        });
    }

    public function reconcile(
        AiTokenBudgetReservation $reservation,
        AiTokenUsage $usage,
        int $billableTokens,
        CarbonImmutable $now,
        array $context = [],
    ): array {
        $cache = $this->resolveCache();

        if ($cache === null || $reservation->windows === []) {
            return array_map(
                fn (AiTokenBudgetWindow $window): AiTokenBudgetSnapshot => $this->toSnapshot($window, $this->emptyState(), 0),
                $reservation->windows,
            );
        }

        $prefix = $this->prefix();
        $store = $cache->getStore();

        if (! $store instanceof LockProvider) {
            return $this->reconcileWithoutLocks($cache, $prefix, $reservation, $usage, $billableTokens, $now);
        }

        return $this->withWindowLocks($store, $prefix, $reservation->windows, function () use ($cache, $prefix, $reservation, $usage, $billableTokens, $now): array {
            $reconciledKey = "{$prefix}:v1:reconciled:{$reservation->reservationId}";
            $maxTtl = $this->maxWindowTtlSeconds($reservation->windows, $now);
            $nowTs = $now->getTimestamp();

            if (! $cache->add($reconciledKey, 1, $maxTtl)) {
                $snapshots = [];

                foreach ($reservation->windows as $window) {
                    $state = $this->pruneExpiredReservations($this->readState($cache, $this->stateKey($prefix, $window)), $nowTs);
                    $snapshots[] = $this->toSnapshot($window, $state, $this->sumReservations($state['reservations']));
                }

                return $snapshots;
            }

            $snapshots = [];

            foreach ($reservation->windows as $window) {
                $stateKey = $this->stateKey($prefix, $window);
                $state = $this->pruneExpiredReservations($this->readState($cache, $stateKey), $nowTs);
                unset($state['reservations'][$reservation->reservationId]);

                $state['used'] += max(0, $billableTokens);
                $state['prompt'] += max(0, $usage->inputTokens);
                $state['completion'] += max(0, $usage->outputTokens);
                $state['total'] += max(0, $usage->totalTokens);
                $state['thought'] += max(0, $usage->thoughtTokens);
                $state['cached'] += max(0, $usage->cachedTokens);
                $state['requests'] += 1;

                $cache->put($stateKey, $state, $this->windowTtlSeconds($window, $now));
                $snapshots[] = $this->toSnapshot($window, $state, $this->sumReservations($state['reservations']));
            }

            return $snapshots;
        });
    }

    public function release(AiTokenBudgetReservation $reservation, CarbonImmutable $now): void
    {
        $cache = $this->resolveCache();

        if ($cache === null || $reservation->windows === []) {
            return;
        }

        $prefix = $this->prefix();
        $store = $cache->getStore();

        if (! $store instanceof LockProvider) {
            $this->releaseWithoutLocks($cache, $prefix, $reservation);

            return;
        }

        $this->withWindowLocks($store, $prefix, $reservation->windows, function () use ($cache, $prefix, $reservation, $now): void {
            $nowTs = $now->getTimestamp();

            foreach ($reservation->windows as $window) {
                $stateKey = $this->stateKey($prefix, $window);
                $raw = $cache->get($stateKey);

                if (! is_array($raw)) {
                    continue;
                }

                $state = $this->normalizeState($raw);
                $hadTarget = isset($state['reservations'][$reservation->reservationId]);
                $beforeCount = count($state['reservations']);
                $state = $this->pruneExpiredReservations($state, $nowTs);
                unset($state['reservations'][$reservation->reservationId]);

                if ($hadTarget || count($state['reservations']) !== $beforeCount) {
                    $cache->put($stateKey, $state, $this->windowTtlSeconds($window, $now));
                }
            }
        });
    }

    public function snapshot(AiTokenBudgetWindow $window, CarbonImmutable $now): AiTokenBudgetSnapshot
    {
        $cache = $this->resolveCache();

        if ($cache === null) {
            return $this->toSnapshot($window, $this->emptyState(), 0);
        }

        $prefix = $this->prefix();
        $stateKey = $this->stateKey($prefix, $window);

        if (! $cache->getStore() instanceof LockProvider) {
            return $this->snapshotWithoutLocks($cache, $stateKey, $window);
        }

        $state = $this->pruneExpiredReservations($this->readState($cache, $stateKey), $now->getTimestamp());

        return $this->toSnapshot($window, $state, $this->sumReservations($state['reservations']));
    }

    public function markThresholdNotifiedIfUnset(
        AiTokenBudgetWindow $window,
        int $thresholdPercent,
        CarbonImmutable $now,
    ): bool {
        $cache = $this->resolveCache();

        if ($cache === null) {
            return false;
        }

        $key = $this->thresholdKey($this->prefix(), $window, $thresholdPercent);

        return (bool) $cache->add($key, 1, $this->windowTtlSeconds($window, $now));
    }

    public function pruneExpired(int $retentionDays, CarbonImmutable $now): int
    {
        return 0;
    }

    private function resolveCache(): ?CacheRepository
    {
        if ($this->cache !== null) {
            return $this->cache;
        }

        $storeName = ContainerConfig::nullableString('tabula.ai.token_budgets.stores.cache.cache_store')
            ?? ContainerConfig::nullableString('tabula.ai.cache_store')
            ?? ContainerConfig::nullableString('tabula.cache.store');

        return ContainerConfig::optionalCacheStore($storeName);
    }

    private function prefix(): string
    {
        return $this->prefix ?? ContainerConfig::string('tabula.ai.token_budgets.stores.cache.prefix', 'tabula:ai:budget');
    }

    private function lockSeconds(): int
    {
        return $this->lockSeconds ?? ContainerConfig::int('tabula.ai.token_budgets.stores.cache.lock_seconds', 10, 1);
    }

    private function lockWaitSeconds(): int
    {
        return $this->lockWaitSeconds ?? ContainerConfig::int('tabula.ai.token_budgets.stores.cache.lock_wait_seconds', 3, 1);
    }

    private function stateKey(string $prefix, AiTokenBudgetWindow $window): string
    {
        $subjectHash = hash('sha256', $window->subjectKey);

        return "{$prefix}:v1:state:{$window->scope->value}:{$subjectHash}:{$window->windowKey}";
    }

    private function lockKey(string $prefix, AiTokenBudgetWindow $window): string
    {
        $subjectHash = hash('sha256', $window->subjectKey);

        return "{$prefix}:v1:lock:{$window->scope->value}:{$subjectHash}:{$window->windowKey}";
    }

    private function thresholdKey(string $prefix, AiTokenBudgetWindow $window, int $thresholdPercent): string
    {
        $subjectHash = hash('sha256', $window->subjectKey);

        return "{$prefix}:v1:warn:{$window->scope->value}:{$subjectHash}:{$window->windowKey}:{$thresholdPercent}";
    }

    private function windowTtlSeconds(AiTokenBudgetWindow $window, CarbonImmutable $now): int
    {
        return max(60, ($window->resetAt->getTimestamp() - $now->getTimestamp()) + 300);
    }

    /**
     * @param  list<AiTokenBudgetWindow>  $windows
     */
    private function maxWindowTtlSeconds(array $windows, CarbonImmutable $now): int
    {
        $max = 300;

        foreach ($windows as $window) {
            $max = max($max, $this->windowTtlSeconds($window, $now));
        }

        return $max;
    }

    /**
     * Acquire locks in deterministic lexicographical order and release in reverse order to prevent deadlocks.
     *
     * @template TReturn
     *
     * @param  list<AiTokenBudgetWindow>  $windows
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    private function withWindowLocks(LockProvider $store, string $prefix, array $windows, Closure $callback): mixed
    {
        $lockKeys = [];

        foreach ($windows as $window) {
            $lockKeys[] = $this->lockKey($prefix, $window);
        }

        $lockKeys = array_values(array_unique($lockKeys));
        sort($lockKeys, SORT_STRING);

        $lockSeconds = $this->lockSeconds();
        $waitSeconds = $this->lockWaitSeconds();
        /** @var list<Lock> $acquired */
        $acquired = [];

        try {
            foreach ($lockKeys as $key) {
                $lock = $store->lock($key, $lockSeconds);
                $lock->block($waitSeconds);
                $acquired[] = $lock;
            }

            return $callback();
        } finally {
            for ($i = count($acquired) - 1; $i >= 0; $i--) {
                $acquired[$i]->release();
            }
        }
    }

    /**
     * Atomic increment/decrement fallback for cache stores that do not implement LockProvider.
     *
     * @param  list<AiTokenBudgetWindow>  $windows
     */
    private function reserveWithoutLocks(
        CacheRepository $cache,
        array $windows,
        string $reservationId,
        int $reserveTokens,
        int $ttl,
        CarbonImmutable $expiresAt,
        CarbonImmutable $now,
    ): AiTokenBudgetReservation {
        $prefix = $this->prefix();
        /** @var list<array{key: string, amount: int, ttl: int}> $incremented */
        $incremented = [];

        foreach (AiTokenBudgetScope::sortWindowsByPriority($windows) as $window) {
            $stateKey = $this->stateKey($prefix, $window);
            $windowTtl = $this->windowTtlSeconds($window, $now);
            $usedKey = "{$stateKey}:used";
            $reservedKey = "{$stateKey}:reserved";

            $cache->add($usedKey, 0, $windowTtl);
            $cache->add($reservedKey, 0, $windowTtl);

            $used = max(0, (int) $cache->get($usedKey, 0));

            if ($reserveTokens > 0) {
                $newReserved = max(0, (int) $cache->increment($reservedKey, $reserveTokens));
                $incremented[] = ['key' => $reservedKey, 'amount' => $reserveTokens, 'ttl' => $windowTtl];
                $priorReserved = max(0, $newReserved - $reserveTokens);
            } else {
                $priorReserved = max(0, (int) $cache->get($reservedKey, 0));
            }

            if (AiTokenBudgetScope::isBreached($window->limit, $used, $priorReserved, $reserveTokens)) {
                foreach (array_reverse($incremented) as $rollback) {
                    $afterRollback = (int) $cache->decrement($rollback['key'], $rollback['amount']);

                    if ($afterRollback < 0) {
                        $cache->put($rollback['key'], 0, $rollback['ttl']);
                    }
                }

                return new AiTokenBudgetReservation(
                    reservationId: $reservationId,
                    admitted: false,
                    reservedTokens: 0,
                    windows: $windows,
                    expiresAt: $expiresAt,
                    exceededScope: $window->scope,
                    exceededSnapshot: new AiTokenBudgetSnapshot(
                        scope: $window->scope,
                        windowKey: $window->windowKey,
                        resetAt: $window->resetAt,
                        usedTokens: $used,
                        reservedTokens: $priorReserved,
                        limitTokens: $window->limit,
                    ),
                );
            }
        }

        if ($reserveTokens > 0) {
            $cache->put("{$prefix}:v1:res:{$reservationId}", $reserveTokens, $ttl);
        }

        return new AiTokenBudgetReservation(
            reservationId: $reservationId,
            admitted: true,
            reservedTokens: $reserveTokens,
            windows: $windows,
            expiresAt: $expiresAt,
        );
    }

    /**
     * @return list<AiTokenBudgetSnapshot>
     */
    private function reconcileWithoutLocks(
        CacheRepository $cache,
        string $prefix,
        AiTokenBudgetReservation $reservation,
        AiTokenUsage $usage,
        int $billableTokens,
        CarbonImmutable $now,
    ): array {
        $reconciledKey = "{$prefix}:v1:reconciled:{$reservation->reservationId}";
        $maxTtl = $this->maxWindowTtlSeconds($reservation->windows, $now);

        if (! $cache->add($reconciledKey, 1, $maxTtl)) {
            $snapshots = [];

            foreach ($reservation->windows as $window) {
                $snapshots[] = $this->snapshotWithoutLocks($cache, $this->stateKey($prefix, $window), $window);
            }

            return $snapshots;
        }

        $claimedReserved = max(0, (int) $cache->pull("{$prefix}:v1:res:{$reservation->reservationId}", 0));
        $snapshots = [];

        foreach ($reservation->windows as $window) {
            $stateKey = $this->stateKey($prefix, $window);
            $windowTtl = $this->windowTtlSeconds($window, $now);

            if ($claimedReserved > 0) {
                $afterDec = (int) $cache->decrement("{$stateKey}:reserved", $claimedReserved);

                if ($afterDec < 0) {
                    $cache->put("{$stateKey}:reserved", 0, $windowTtl);
                }
            }

            $this->incrementCounter($cache, "{$stateKey}:used", max(0, $billableTokens), $windowTtl);
            $this->incrementCounter($cache, "{$stateKey}:prompt", max(0, $usage->inputTokens), $windowTtl);
            $this->incrementCounter($cache, "{$stateKey}:completion", max(0, $usage->outputTokens), $windowTtl);
            $this->incrementCounter($cache, "{$stateKey}:total", max(0, $usage->totalTokens), $windowTtl);
            $this->incrementCounter($cache, "{$stateKey}:thought", max(0, $usage->thoughtTokens), $windowTtl);
            $this->incrementCounter($cache, "{$stateKey}:cached", max(0, $usage->cachedTokens), $windowTtl);
            $this->incrementCounter($cache, "{$stateKey}:requests", 1, $windowTtl);

            $snapshots[] = $this->snapshotWithoutLocks($cache, $stateKey, $window);
        }

        return $snapshots;
    }

    private function releaseWithoutLocks(CacheRepository $cache, string $prefix, AiTokenBudgetReservation $reservation): void
    {
        $claimedReserved = max(0, (int) $cache->pull("{$prefix}:v1:res:{$reservation->reservationId}", 0));

        if ($claimedReserved <= 0) {
            return;
        }

        foreach ($reservation->windows as $window) {
            $reservedKey = $this->stateKey($prefix, $window).':reserved';
            $afterDec = (int) $cache->decrement($reservedKey, $claimedReserved);

            if ($afterDec < 0) {
                $cache->put($reservedKey, 0, 300);
            }
        }
    }

    private function snapshotWithoutLocks(CacheRepository $cache, string $stateKey, AiTokenBudgetWindow $window): AiTokenBudgetSnapshot
    {
        return new AiTokenBudgetSnapshot(
            scope: $window->scope,
            windowKey: $window->windowKey,
            resetAt: $window->resetAt,
            usedTokens: max(0, (int) $cache->get("{$stateKey}:used", 0)),
            reservedTokens: max(0, (int) $cache->get("{$stateKey}:reserved", 0)),
            limitTokens: $window->limit,
            promptTokens: max(0, (int) $cache->get("{$stateKey}:prompt", 0)),
            completionTokens: max(0, (int) $cache->get("{$stateKey}:completion", 0)),
            totalTokens: max(0, (int) $cache->get("{$stateKey}:total", 0)),
            thoughtTokens: max(0, (int) $cache->get("{$stateKey}:thought", 0)),
            cachedTokens: max(0, (int) $cache->get("{$stateKey}:cached", 0)),
            requestCount: max(0, (int) $cache->get("{$stateKey}:requests", 0)),
        );
    }

    private function incrementCounter(CacheRepository $cache, string $key, int $amount, int $ttl): void
    {
        $cache->add($key, 0, $ttl);

        if ($amount > 0) {
            $cache->increment($key, $amount);
        }
    }

    /**
     * @return array{
     *     used: int,
     *     prompt: int,
     *     completion: int,
     *     total: int,
     *     thought: int,
     *     cached: int,
     *     requests: int,
     *     reservations: array<string, array{tokens: int, expires_at: int}>
     * }
     */
    private function readState(CacheRepository $cache, string $stateKey): array
    {
        $raw = $cache->get($stateKey);

        return is_array($raw) ? $this->normalizeState($raw) : $this->emptyState();
    }

    /**
     * @return array{
     *     used: int,
     *     prompt: int,
     *     completion: int,
     *     total: int,
     *     thought: int,
     *     cached: int,
     *     requests: int,
     *     reservations: array<string, array{tokens: int, expires_at: int}>
     * }
     */
    private function emptyState(): array
    {
        return [
            'used' => 0,
            'prompt' => 0,
            'completion' => 0,
            'total' => 0,
            'thought' => 0,
            'cached' => 0,
            'requests' => 0,
            'reservations' => [],
        ];
    }

    /**
     * @param  array<mixed>  $raw
     * @return array{
     *     used: int,
     *     prompt: int,
     *     completion: int,
     *     total: int,
     *     thought: int,
     *     cached: int,
     *     requests: int,
     *     reservations: array<string, array{tokens: int, expires_at: int}>
     * }
     */
    private function normalizeState(array $raw): array
    {
        $reservations = [];

        if (is_array($raw['reservations'] ?? null)) {
            foreach ($raw['reservations'] as $id => $entry) {
                if (is_string($id) && is_array($entry)) {
                    $reservations[$id] = [
                        'tokens' => max(0, (int) ($entry['tokens'] ?? 0)),
                        'expires_at' => (int) ($entry['expires_at'] ?? 0),
                    ];
                }
            }
        }

        return [
            'used' => max(0, (int) ($raw['used'] ?? 0)),
            'prompt' => max(0, (int) ($raw['prompt'] ?? 0)),
            'completion' => max(0, (int) ($raw['completion'] ?? 0)),
            'total' => max(0, (int) ($raw['total'] ?? 0)),
            'thought' => max(0, (int) ($raw['thought'] ?? 0)),
            'cached' => max(0, (int) ($raw['cached'] ?? 0)),
            'requests' => max(0, (int) ($raw['requests'] ?? 0)),
            'reservations' => $reservations,
        ];
    }

    /**
     * @param  array{
     *     used: int,
     *     prompt: int,
     *     completion: int,
     *     total: int,
     *     thought: int,
     *     cached: int,
     *     requests: int,
     *     reservations: array<string, array{tokens: int, expires_at: int}>
     * }  $state
     * @return array{
     *     used: int,
     *     prompt: int,
     *     completion: int,
     *     total: int,
     *     thought: int,
     *     cached: int,
     *     requests: int,
     *     reservations: array<string, array{tokens: int, expires_at: int}>
     * }
     */
    private function pruneExpiredReservations(array $state, int $nowTs): array
    {
        foreach ($state['reservations'] as $id => $entry) {
            if ($entry['expires_at'] <= $nowTs) {
                unset($state['reservations'][$id]);
            }
        }

        return $state;
    }

    /**
     * @param  array<string, array{tokens: int, expires_at: int}>  $reservations
     */
    private function sumReservations(array $reservations): int
    {
        $sum = 0;

        foreach ($reservations as $entry) {
            $sum += max(0, $entry['tokens']);
        }

        return $sum;
    }

    /**
     * @param  array{
     *     used: int,
     *     prompt: int,
     *     completion: int,
     *     total: int,
     *     thought: int,
     *     cached: int,
     *     requests: int,
     *     reservations: array<string, array{tokens: int, expires_at: int}>
     * }  $state
     */
    private function toSnapshot(AiTokenBudgetWindow $window, array $state, int $activeReserved): AiTokenBudgetSnapshot
    {
        return new AiTokenBudgetSnapshot(
            scope: $window->scope,
            windowKey: $window->windowKey,
            resetAt: $window->resetAt,
            usedTokens: $state['used'],
            reservedTokens: $activeReserved,
            limitTokens: $window->limit,
            promptTokens: $state['prompt'],
            completionTokens: $state['completion'],
            totalTokens: $state['total'],
            thoughtTokens: $state['thought'],
            cachedTokens: $state['cached'],
            requestCount: $state['requests'],
        );
    }
}
