<?php

declare(strict_types=1);

namespace Tabula\Fx;

use Carbon\CarbonImmutable;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Tabula\Automations\OwnerAuthorizationGuard;
use Tabula\Contracts\FxRateProvider;
use Tabula\Fx\Providers\CacheFxRateProvider;
use Tabula\Fx\Providers\NullFxRateProvider;
use Tabula\Fx\Providers\StaticFxRateProvider;
use Tabula\Support\AbstractDriverManager;
use Tabula\Support\ContainerConfig;
use Tabula\TableConfig;

/**
 * Resolves fake, custom, and configured FxRateProvider implementations with optional cache decoration.
 *
 * Holds zero per-request mutable or static state so it is safe under Laravel Octane.
 */
final class FxManager extends AbstractDriverManager
{
    public function driver(?string $name = null, ?Request $request = null): FxRateProvider
    {
        $tabula = $this->resolveTabulaManager();
        $fake = $tabula->fakeFxProvider();
        $requestedRaw = $name !== null ? trim($name) : null;
        $requestedKey = $requestedRaw !== null ? strtolower($requestedRaw) : null;

        if ($fake !== null && ($requestedKey === null || $requestedKey === '' || $requestedKey === 'fake')) {
            return $fake;
        }

        $rawDriverName = ($requestedRaw !== null && $requestedRaw !== '')
            ? $requestedRaw
            : trim($this->configString('tabula.fx.driver', 'null'));

        if ($rawDriverName === '') {
            $rawDriverName = 'null';
        }

        $driverName = strtolower($rawDriverName);
        $driverConfig = $this->driverConfig('tabula.fx.drivers', $driverName);

        $custom = $this->resolveCustomExtension(
            $tabula->fxRateProviderExtensions(),
            $driverName,
            FxRateProvider::class,
            'FX rate provider',
            $driverConfig,
        );

        if ($custom !== null) {
            return $this->decorateWithCache($custom, $request);
        }

        $configuredClass = is_string($driverConfig['driver'] ?? null) ? trim($driverConfig['driver']) : '';

        if ($configuredClass !== '') {
            return $this->decorateWithCache($this->resolveClassProvider($configuredClass), $request);
        }

        if ($driverName === 'null') {
            return new NullFxRateProvider;
        }

        if ($driverName === 'static') {
            return $this->decorateWithCache($this->createStaticProvider($driverConfig), $request);
        }

        $container = Container::getInstance();

        if (class_exists($rawDriverName) || $container->bound($rawDriverName)) {
            return $this->decorateWithCache($this->resolveClassProvider($rawDriverName), $request);
        }

        throw new InvalidArgumentException("Unsupported FX rate provider [{$rawDriverName}].");
    }

    public function resolveForTable(TableConfig $config, ?Request $request = null): FxRateProvider
    {
        $override = $config->getFxConfig()?->getProvider();

        if ($override instanceof FxRateProvider) {
            $fake = $this->resolveTabulaManager()->fakeFxProvider();

            if (
                $override === $fake
                || $override instanceof CacheFxRateProvider
                || $override instanceof NullFxRateProvider
                || $override instanceof StaticFxRateProvider
            ) {
                return $override;
            }

            return $this->decorateWithCache($override, $request);
        }

        if (is_string($override) && trim($override) !== '') {
            return $this->driver(trim($override), $request);
        }

        return $this->driver(null, $request);
    }

    /**
     * @param  array<string, mixed>  $driverConfig
     */
    private function createStaticProvider(array $driverConfig): StaticFxRateProvider
    {
        /** @var array<string, mixed> $rates */
        $rates = is_array($driverConfig['rates'] ?? null) ? $driverConfig['rates'] : [];
        $baseCurrency = is_string($driverConfig['base_currency'] ?? null) && trim($driverConfig['base_currency']) !== ''
            ? trim($driverConfig['base_currency'])
            : null;
        $allowInverse = array_key_exists('allow_inverse', $driverConfig)
            ? (bool) $driverConfig['allow_inverse']
            : true;
        $source = is_string($driverConfig['source'] ?? null) && trim($driverConfig['source']) !== ''
            ? trim($driverConfig['source'])
            : 'static';
        $rawAsOf = $driverConfig['as_of'] ?? null;
        $asOf = ($rawAsOf instanceof CarbonImmutable || (is_string($rawAsOf) && trim($rawAsOf) !== ''))
            ? $rawAsOf
            : null;

        return new StaticFxRateProvider(
            rates: $rates,
            baseCurrency: $baseCurrency,
            allowInverse: $allowInverse,
            source: $source,
            asOf: $asOf,
        );
    }

    private function resolveClassProvider(string $providerClass): FxRateProvider
    {
        $container = Container::getInstance();

        if (! class_exists($providerClass) && ! $container->bound($providerClass)) {
            throw new InvalidArgumentException("Unsupported FX rate provider [{$providerClass}].");
        }

        $resolved = $container->make($providerClass);

        if (! $resolved instanceof FxRateProvider) {
            throw new InvalidArgumentException(sprintf(
                'Configured FX rate provider [%s] must implement %s.',
                $providerClass,
                FxRateProvider::class,
            ));
        }

        return $resolved;
    }

    private function decorateWithCache(FxRateProvider $provider, ?Request $request): FxRateProvider
    {
        if ($provider instanceof CacheFxRateProvider || $provider instanceof NullFxRateProvider) {
            return $provider;
        }

        if (! ContainerConfig::bool('tabula.fx.cache.enabled', true)) {
            return $provider;
        }

        $ttlSeconds = ContainerConfig::int('tabula.fx.cache.ttl_seconds', 3600, 0);
        $staleWhileError = ContainerConfig::bool('tabula.fx.cache.stale_while_error', true);
        $staleTtlSeconds = ContainerConfig::int('tabula.fx.cache.stale_ttl_seconds', 86400, 0);

        if ($ttlSeconds <= 0 && (! $staleWhileError || $staleTtlSeconds <= 0)) {
            return $provider;
        }

        $store = ContainerConfig::nullableString('tabula.fx.cache.store');
        $cache = ContainerConfig::optionalCacheStore($store, 'tabula.cache.store');

        if ($cache === null) {
            return $provider;
        }

        $prefix = ContainerConfig::string('tabula.fx.cache.prefix', 'tabula:fx');
        $tenantScope = ContainerConfig::bool('tabula.fx.cache.vary_by_tenant', false)
            ? $this->resolveTenantScope($request)
            : null;

        return new CacheFxRateProvider(
            inner: $provider,
            cache: $cache,
            ttlSeconds: $ttlSeconds,
            staleWhileError: $staleWhileError,
            staleTtlSeconds: $staleTtlSeconds,
            prefix: $prefix,
            tenantScope: $tenantScope,
        );
    }

    private function resolveTenantScope(?Request $request): ?string
    {
        if ($request === null) {
            return null;
        }

        $managerResolver = $this->resolveTabulaManager()->tenantResolver();

        if (is_string($managerResolver) && $managerResolver !== '' && ! class_exists($managerResolver) && ! Container::getInstance()->bound($managerResolver)) {
            return null;
        }

        return OwnerAuthorizationGuard::resolveTenantScope($request, $managerResolver);
    }
}
