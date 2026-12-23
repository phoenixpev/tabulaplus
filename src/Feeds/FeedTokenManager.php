<?php

declare(strict_types=1);

namespace Tabula\Feeds;

use Illuminate\Http\Request;
use InvalidArgumentException;
use Tabula\Automations\OwnerAuthorizationGuard;
use Tabula\Contracts\FeedTokenStore;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Feeds\Stores\ArrayFeedTokenStore;
use Tabula\Feeds\Stores\CacheFeedTokenStore;
use Tabula\Feeds\Stores\DatabaseFeedTokenStore;
use Tabula\Feeds\Stores\NullFeedTokenStore;
use Tabula\Support\AbstractDriverManager;
use Tabula\Support\ContainerConfig;
use Tabula\TabulaManager;

/**
 * Resolves built-in (null, array, cache, database), fake, and custom FeedTokenStore drivers plus tenant scope.
 */
final class FeedTokenManager extends AbstractDriverManager
{
    private ?ArrayFeedTokenStore $arrayStore = null;

    public function __construct(
        ?TabulaManager $tabula = null,
        ?PreferenceManager $preferenceManager = null,
    ) {
        parent::__construct($tabula);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function driver(?string $name = null, array $options = []): FeedTokenStore
    {
        $tabula = $this->resolveTabulaManager();
        $fake = $tabula->fakeFeedTokenStore();

        if ($fake !== null && ($name === null || trim($name) === '' || strtolower(trim($name)) === 'array')) {
            return $fake;
        }

        $driverName = strtolower(trim(
            ($name !== null && $name !== '')
                ? $name
                : $this->configString('tabula.feeds.driver', 'cache'),
        ));

        if ($driverName === '') {
            $driverName = 'cache';
        }

        $driverConfig = array_merge(
            $this->driverConfig('tabula.feeds.drivers', $driverName),
            $options,
        );

        $custom = $this->resolveCustomExtension(
            $tabula->feedTokenStoreExtensions(),
            $driverName,
            FeedTokenStore::class,
            'feed token store',
            $driverConfig,
        );

        if ($custom !== null) {
            return $custom;
        }

        return match ($driverName) {
            'null' => new NullFeedTokenStore,
            'array' => $this->arrayStore ??= new ArrayFeedTokenStore,
            'cache' => new CacheFeedTokenStore(
                cacheStore: is_string($driverConfig['cache_store'] ?? null) && $driverConfig['cache_store'] !== ''
                    ? $driverConfig['cache_store']
                    : null,
                prefix: is_string($driverConfig['prefix'] ?? null) && $driverConfig['prefix'] !== ''
                    ? $driverConfig['prefix']
                    : 'tabula:feeds',
                pruneAfterDays: ContainerConfig::int('tabula.feeds.prune_after_days', 30, min: 1),
            ),
            'database' => new DatabaseFeedTokenStore(
                connection: is_string($driverConfig['connection'] ?? null) && $driverConfig['connection'] !== ''
                    ? $driverConfig['connection']
                    : null,
                table: is_string($driverConfig['table'] ?? null) && $driverConfig['table'] !== ''
                    ? $driverConfig['table']
                    : 'tabula_data_feeds',
            ),
            default => throw new InvalidArgumentException("Unsupported feed token store [{$driverName}]."),
        };
    }

    public function resolveForConfig(?FeedConfig $config): FeedTokenStore
    {
        if ($config === null) {
            return new NullFeedTokenStore;
        }

        return $this->driver($config->getStore());
    }

    public function isServerBacked(?string $driver = null): bool
    {
        try {
            return $this->driver($driver)->isServerBacked();
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    public function resolveTenantScope(Request $request): ?string
    {
        $dbConfig = $this->driverConfig('tabula.feeds.drivers', 'database');

        return OwnerAuthorizationGuard::resolveTenantScope(
            $request,
            $dbConfig['scope_resolver'] ?? $this->resolveTabulaManager()->tenantResolver(),
        );
    }

    public function resetArrayStore(): void
    {
        $this->arrayStore?->flush();
        $this->arrayStore = null;
    }
}
