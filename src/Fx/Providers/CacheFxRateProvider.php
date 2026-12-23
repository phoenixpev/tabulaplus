<?php

declare(strict_types=1);

namespace Tabula\Fx\Providers;

use Carbon\CarbonImmutable;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Log;
use Tabula\Contracts\FxRateProvider;
use Tabula\Fx\FxRateKey;
use Tabula\Fx\FxRateQuote;
use Throwable;

/**
 * Caching decorator for FxRateProvider with batched lookups, TTL expiry, and stale-while-error fallback.
 *
 * Holds zero per-request mutable/static state so it is safe under Laravel Octane.
 */
final class CacheFxRateProvider implements FxRateProvider
{
    public function __construct(
        private readonly FxRateProvider $inner,
        private readonly CacheRepository $cache,
        private readonly int $ttlSeconds = 3600,
        private readonly bool $staleWhileError = true,
        private readonly int $staleTtlSeconds = 86400,
        private readonly string $prefix = 'tabula:fx',
        private readonly ?string $tenantScope = null,
    ) {}

    public function rate(string $from, string $to, ?CarbonImmutable $asOf = null): ?FxRateQuote
    {
        $key = FxRateKey::make($from, $to, $asOf);
        $resolved = $this->rates([
            ['from' => $from, 'to' => $to, 'as_of' => $asOf],
        ]);

        return $resolved[$key] ?? null;
    }

    /**
     * @param  array<int|string, array{from: string, to: string, as_of?: CarbonImmutable|null}>  $requests
     * @return array<string, FxRateQuote|null>
     */
    public function rates(array $requests): array
    {
        $results = [];
        $uniqueRequests = [];
        $freshKeyMap = [];

        foreach ($requests as $request) {
            $from = FxRateKey::normalizeCurrency($request['from']);
            $to = FxRateKey::normalizeCurrency($request['to']);
            $asOf = $request['as_of'] ?? null;
            $rateKey = FxRateKey::make($from, $to, $asOf);

            if (array_key_exists($rateKey, $results) || array_key_exists($rateKey, $uniqueRequests)) {
                continue;
            }

            if ($from === '' || $to === '') {
                $results[$rateKey] = null;

                continue;
            }

            if ($from === $to) {
                $results[$rateKey] = FxRateQuote::identity($from, $asOf);

                continue;
            }

            $uniqueRequests[$rateKey] = [
                'from' => $from,
                'to' => $to,
                'as_of' => $asOf,
            ];
            $freshKeyMap[$rateKey] = $this->freshCacheKey($rateKey);
        }

        if ($uniqueRequests === []) {
            return $results;
        }

        $misses = [];

        if ($this->ttlSeconds > 0) {
            $cachedFresh = [];

            foreach ($this->cache->getMultiple(array_values($freshKeyMap)) as $cacheKey => $raw) {
                $cachedFresh[(string) $cacheKey] = $raw;
            }

            foreach ($uniqueRequests as $rateKey => $request) {
                $cacheKey = $freshKeyMap[$rateKey];
                $raw = $cachedFresh[$cacheKey] ?? null;
                $quote = is_array($raw) ? FxRateQuote::fromMetaArray($raw) : null;

                if ($quote !== null) {
                    $results[$rateKey] = $quote->withStale(false);
                } else {
                    $misses[$rateKey] = $request;
                }
            }
        } else {
            $misses = $uniqueRequests;
        }

        if ($misses === []) {
            return $results;
        }

        try {
            $fetched = $this->inner->rates(array_values($misses));
        } catch (Throwable $e) {
            return $this->resolveStaleFallback($results, $misses, $e);
        }

        $staleTtl = max($this->ttlSeconds, $this->staleTtlSeconds);
        $freshWrites = [];
        $staleWrites = [];

        foreach ($misses as $rateKey => $unusedRequest) {
            $quote = $fetched[$rateKey] ?? null;

            if ($quote instanceof FxRateQuote) {
                $payload = $quote->withStale(false)->toMetaArray();

                if (! $quote->isStale && $this->ttlSeconds > 0) {
                    $freshWrites[$freshKeyMap[$rateKey]] = $payload;
                }

                if ($this->staleWhileError && $staleTtl > 0) {
                    $staleWrites[$this->staleCacheKey($rateKey)] = $payload;
                }

                $results[$rateKey] = $quote;
            } else {
                $results[$rateKey] = null;
            }
        }

        if ($freshWrites !== []) {
            $this->cache->setMultiple($freshWrites, $this->ttlSeconds);
        }

        if ($staleWrites !== []) {
            $this->cache->setMultiple($staleWrites, $staleTtl);
        }

        return $results;
    }

    public function freshCacheKey(string $rateKey): string
    {
        return $this->baseCacheKey($rateKey).':fresh';
    }

    public function staleCacheKey(string $rateKey): string
    {
        return $this->baseCacheKey($rateKey).':stale';
    }

    private function baseCacheKey(string $rateKey): string
    {
        $prefix = trim($this->prefix) !== '' ? trim($this->prefix) : 'tabula:fx';
        $tenant = $this->tenantScope !== null ? trim($this->tenantScope) : '';
        $tenantSegment = $tenant !== '' ? ':t:'.sha1($tenant) : '';

        return "{$prefix}{$tenantSegment}:{$rateKey}";
    }

    /**
     * @param  array<string, FxRateQuote|null>  $results
     * @param  array<string, array{from: string, to: string, as_of: CarbonImmutable|null}>  $misses
     * @return array<string, FxRateQuote|null>
     */
    private function resolveStaleFallback(array $results, array $misses, Throwable $exception): array
    {
        if (! $this->staleWhileError) {
            $this->logWarning('FX rate provider failed and stale fallback is disabled.', [
                'provider' => $this->inner::class,
                'exception' => $exception::class,
                'error' => $exception->getMessage(),
                'pair_count' => count($misses),
                'pairs' => array_keys($misses),
            ]);

            foreach ($misses as $rateKey => $unusedRequest) {
                $results[$rateKey] = null;
            }

            return $results;
        }

        $staleKeyMap = [];

        foreach (array_keys($misses) as $rateKey) {
            $staleKeyMap[$rateKey] = $this->staleCacheKey($rateKey);
        }

        $cachedStale = [];

        foreach ($this->cache->getMultiple(array_values($staleKeyMap)) as $cacheKey => $raw) {
            $cachedStale[(string) $cacheKey] = $raw;
        }

        $staleHits = 0;

        foreach ($staleKeyMap as $rateKey => $cacheKey) {
            $raw = $cachedStale[$cacheKey] ?? null;
            $quote = is_array($raw) ? FxRateQuote::fromMetaArray($raw) : null;

            if ($quote !== null) {
                $staleHits++;
            }

            $results[$rateKey] = $quote?->withStale(true);
        }

        $this->logWarning('FX rate provider failed; falling back to stale cache.', [
            'provider' => $this->inner::class,
            'exception' => $exception::class,
            'error' => $exception->getMessage(),
            'pair_count' => count($misses),
            'stale_hits' => $staleHits,
            'stale_misses' => count($misses) - $staleHits,
        ]);

        return $results;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function logWarning(string $message, array $context): void
    {
        $container = Container::getInstance();

        if (! $container->bound('log')) {
            return;
        }

        try {
            if (Log::getFacadeApplication() !== null) {
                Log::warning($message, $context);
            } else {
                $logger = $container->make('log');

                if (is_object($logger) && method_exists($logger, 'warning')) {
                    $logger->warning($message, $context);
                }
            }
        } catch (Throwable) {
            // Ignore logging failures in unit tests or degraded runtimes.
        }
    }
}
