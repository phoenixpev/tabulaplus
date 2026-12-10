<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use ReflectionFunction;
use ReflectionNamedType;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Support\ContainerConfig;
use Tabula\Support\ScalarNormalizer;
use Tabula\TabulaManager;

/**
 * Shared tenant scope resolver for AI token budgets, telemetry, and feedback.
 *
 * @internal
 */
final class AiTenantResolver
{
    public static function resolve(
        AiConfig $aiConfig,
        Request $request,
        ?TabulaManager $tabula = null,
        ?PreferenceManager $preferenceManager = null,
    ): ?string {
        $tableResolver = $aiConfig->getTenantResolver();

        if ($tableResolver !== null) {
            return self::normalizeTenantId(self::invokeResolver($tableResolver, $request));
        }

        $managerResolver = self::resolveTabulaManager($tabula)?->tenantResolver();

        if ($managerResolver !== null) {
            return self::normalizeTenantId(self::invokeResolver($managerResolver, $request));
        }

        $configResolver = ContainerConfig::get('tabula.ai.token_budgets.tenant_resolver');

        if ($configResolver !== null && (! is_string($configResolver) || trim($configResolver) !== '')) {
            return self::normalizeTenantId(self::invokeResolver($configResolver, $request));
        }

        return self::normalizeTenantId(self::resolvePreferenceManager($preferenceManager, $tabula)?->resolveTenantScope($request));
    }

    public static function evaluateRequestCallback(Closure $callback, Request $request): mixed
    {
        $reflection = new ReflectionFunction($callback);
        $params = $reflection->getParameters();

        if ($params === []) {
            return $callback();
        }

        $firstType = $params[0]->getType();

        if (count($params) >= 2) {
            if ($firstType instanceof ReflectionNamedType && ($firstType->getName() === Request::class || is_a($request, $firstType->getName()))) {
                return $callback($request, $request->user());
            }

            return $callback($request->user(), $request);
        }

        if ($firstType instanceof ReflectionNamedType && $firstType->getName() !== Request::class && ! is_a($request, $firstType->getName())) {
            return $callback($request->user(), $request);
        }

        if ($firstType === null && $params[0]->getName() === 'user') {
            return $callback($request->user());
        }

        return $callback($request);
    }

    public static function normalizeTenantId(mixed $value): ?string
    {
        $stringValue = ScalarNormalizer::toNullableString($value, allowBool: false);

        if ($stringValue === null) {
            return null;
        }

        $cleaned = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', '', $stringValue));

        return $cleaned !== '' ? mb_substr($cleaned, 0, 128) : null;
    }

    private static function invokeResolver(mixed $resolver, Request $request): mixed
    {
        if ($resolver instanceof Closure) {
            return self::evaluateRequestCallback($resolver, $request);
        }

        if (is_string($resolver) && trim($resolver) !== '') {
            $instance = Container::getInstance()->make(trim($resolver));

            if ($instance instanceof Closure) {
                return self::evaluateRequestCallback($instance, $request);
            }

            return is_callable($instance) ? $instance($request) : null;
        }

        return is_callable($resolver) ? $resolver($request) : null;
    }

    private static function resolveTabulaManager(?TabulaManager $tabula): ?TabulaManager
    {
        if ($tabula !== null) {
            return $tabula;
        }

        $container = Container::getInstance();

        return $container->bound(TabulaManager::class)
            ? $container->make(TabulaManager::class)
            : null;
    }

    private static function resolvePreferenceManager(?PreferenceManager $preferenceManager, ?TabulaManager $tabula): ?PreferenceManager
    {
        if ($preferenceManager !== null) {
            return $preferenceManager;
        }

        $container = Container::getInstance();

        if ($container->bound(PreferenceManager::class)) {
            return $container->make(PreferenceManager::class);
        }

        $manager = self::resolveTabulaManager($tabula);

        return $manager !== null ? new PreferenceManager($manager) : null;
    }
}
