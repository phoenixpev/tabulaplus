<?php

declare(strict_types=1);

namespace Tabula\Security\BreakGlass;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Cache;
use Tabula\Contracts\PiiRevealRateLimiter;
use Tabula\Security\HmacSivCipher;
use Tabula\Support\ContainerConfig;

/**
 * Atomic lock-protected fixed-window cache rate limiter using HMAC-digested actor/tenant subjects.
 */
final class CachePiiRevealRateLimiter implements PiiRevealRateLimiter
{
    private const string KEY_PREFIX = 'tabula:bg:rl:';

    private const string LOCK_PREFIX = 'tabula:bg:rl:lock:';

    public function __construct(
        private readonly ?string $cacheStore = null,
    ) {}

    public function attempt(PiiRevealQuotaContext $context): PiiRevealQuotaStatus
    {
        $cache = $this->cache();
        [$digest, $decay, $windowIndex, $retryAfter, $resetAt] = $this->resolveWindow($context);
        $cacheKey = self::KEY_PREFIX."{$digest}:{$decay}:{$windowIndex}";
        $lockKey = self::LOCK_PREFIX."{$digest}:{$decay}:{$windowIndex}";

        $store = $cache->getStore();
        $lock = $store instanceof LockProvider ? $store->lock($lockKey, 10) : null;
        $lock?->block(5);

        try {
            $used = (int) $cache->get($cacheKey, 0);

            if ($context->maxReveals <= 0 || $used >= $context->maxReveals) {
                return new PiiRevealQuotaStatus(
                    allowed: false,
                    limit: max(0, $context->maxReveals),
                    remaining: 0,
                    retryAfter: $retryAfter,
                    resetAt: $resetAt,
                    scope: $context->scope,
                );
            }

            $newUsed = $used + 1;
            $cache->put($cacheKey, $newUsed, $retryAfter + 5);

            return new PiiRevealQuotaStatus(
                allowed: true,
                limit: $context->maxReveals,
                remaining: max(0, $context->maxReveals - $newUsed),
                retryAfter: null,
                resetAt: $resetAt,
                scope: $context->scope,
            );
        } finally {
            $lock?->release();
        }
    }

    public function status(PiiRevealQuotaContext $context): PiiRevealQuotaStatus
    {
        $cache = $this->cache();
        [$digest, $decay, $windowIndex, $retryAfter, $resetAt] = $this->resolveWindow($context);
        $cacheKey = self::KEY_PREFIX."{$digest}:{$decay}:{$windowIndex}";

        $used = (int) $cache->get($cacheKey, 0);
        $allowed = $context->maxReveals > 0 && $used < $context->maxReveals;

        return new PiiRevealQuotaStatus(
            allowed: $allowed,
            limit: max(0, $context->maxReveals),
            remaining: max(0, $context->maxReveals - $used),
            retryAfter: $allowed ? null : $retryAfter,
            resetAt: $resetAt,
            scope: $context->scope,
        );
    }

    /**
     * @return array{0: string, 1: int, 2: int, 3: int, 4: string}
     */
    private function resolveWindow(PiiRevealQuotaContext $context): array
    {
        $decay = max(1, $context->decaySeconds);
        $nowTs = CarbonImmutable::now('UTC')->getTimestamp();
        $windowIndex = intdiv($nowTs, $decay);
        $windowEnd = ($windowIndex + 1) * $decay;
        $retryAfter = max(1, $windowEnd - $nowTs);
        $resetAt = CarbonImmutable::createFromTimestampUTC($windowEnd)->toIso8601ZuluString();

        $rawKey = ContainerConfig::string('app.key', '');
        $masterKey = ($rawKey !== '' ? HmacSivCipher::decodeKeyMaterial($rawKey) : null)
            ?? 'tabula-pii-reveal-quota-fallback';
        $macKey = hash_hkdf('sha256', $masterKey, 32, 'tabula-pii-reveal-quota-v1');
        $digest = hash_hmac('sha256', $context->subjectKey(), $macKey);

        return [$digest, $decay, $windowIndex, $retryAfter, $resetAt];
    }

    private function cache(): CacheRepository
    {
        return $this->cacheStore !== null && $this->cacheStore !== ''
            ? Cache::store($this->cacheStore)
            : Cache::store();
    }
}
