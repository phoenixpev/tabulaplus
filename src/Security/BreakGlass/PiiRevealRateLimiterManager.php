<?php

declare(strict_types=1);

namespace Tabula\Security\BreakGlass;

use InvalidArgumentException;
use Tabula\Contracts\PiiRevealRateLimiter;
use Tabula\Exceptions\PiiRevealRateLimitException;
use Tabula\Support\AbstractDriverManager;
use Tabula\Support\ContainerConfig;
use Throwable;

/**
 * Resolves built-in and custom PiiRevealRateLimiter drivers with configurable fail-closed error handling.
 */
final class PiiRevealRateLimiterManager extends AbstractDriverManager
{
    private ?ArrayPiiRevealRateLimiter $defaultArrayLimiter = null;

    public function driver(?string $name = null): PiiRevealRateLimiter
    {
        $driverName = strtolower(trim($name ?? $this->configString('tabula.security.break_glass.rate_limit.driver', 'cache')));

        if ($driverName === '') {
            $driverName = 'cache';
        }

        $tabula = $this->resolveTabulaManager();

        $custom = $this->resolveCustomExtension(
            $tabula->piiRevealRateLimiterExtensions(),
            $driverName,
            PiiRevealRateLimiter::class,
            'PII reveal rate limiter',
        );

        if ($custom !== null) {
            return $custom;
        }

        return match ($driverName) {
            'null' => new NullPiiRevealRateLimiter,
            'array' => $this->defaultArrayLimiter ??= new ArrayPiiRevealRateLimiter,
            'cache' => new CachePiiRevealRateLimiter(
                cacheStore: ContainerConfig::nullableString('tabula.security.break_glass.rate_limit.cache_store'),
            ),
            default => throw new InvalidArgumentException("Unsupported PII reveal rate limiter [{$driverName}]."),
        };
    }

    public function attempt(PiiRevealQuotaContext $context, ?string $driver = null): PiiRevealQuotaStatus
    {
        try {
            return $this->driver($driver)->attempt($context);
        } catch (PiiRevealRateLimitException $e) {
            if (ContainerConfig::bool('tabula.security.break_glass.rate_limit.fail_closed', true)) {
                throw $e;
            }

            return new PiiRevealQuotaStatus(
                allowed: true,
                limit: null,
                remaining: null,
                retryAfter: null,
                resetAt: null,
                scope: $context->scope,
            );
        } catch (Throwable $e) {
            if (ContainerConfig::bool('tabula.security.break_glass.rate_limit.fail_closed', true)) {
                throw PiiRevealRateLimitException::unavailable($e);
            }

            return new PiiRevealQuotaStatus(
                allowed: true,
                limit: null,
                remaining: null,
                retryAfter: null,
                resetAt: null,
                scope: $context->scope,
            );
        }
    }
}
