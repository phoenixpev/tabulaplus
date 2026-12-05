<?php

declare(strict_types=1);

namespace Tabula\Drivers\State;

use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use InvalidArgumentException;
use Tabula\Contracts\StateStore;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\TableConfig;
use Tabula\TabulaManager;

/**
 * Resolves built-in and custom StateStore drivers for persisting table query state.
 */
final class StateManager
{
    public function __construct(
        private readonly ?TabulaManager $tabula = null,
        private readonly ?PreferenceManager $preferences = null,
    ) {}

    public function driver(?string $name = null): StateStore
    {
        $driverName = $name ?? $this->configString('tabula.state.driver', 'url');
        $tabula = $this->resolveTabulaManager();
        $extensions = $tabula->stateDriverExtensions();
        $driverConfig = $this->driverConfig($driverName);

        if (isset($extensions[$driverName])) {
            $resolved = ($extensions[$driverName])(Container::getInstance(), $driverConfig);

            if (! $resolved instanceof StateStore) {
                throw new InvalidArgumentException(sprintf(
                    'Custom state driver [%s] must implement %s.',
                    $driverName,
                    StateStore::class,
                ));
            }

            return $resolved;
        }

        return match ($driverName) {
            'url' => new UrlStateStore,
            'session' => new SessionStateStore(
                keyPrefix: is_string($driverConfig['key_prefix'] ?? null) ? $driverConfig['key_prefix'] : 'tabula.state',
                persistPage: (bool) ($driverConfig['persist_page'] ?? false),
            ),
            'database' => new DatabaseStateStore(
                connection: is_string($driverConfig['connection'] ?? null) && $driverConfig['connection'] !== ''
                    ? $driverConfig['connection']
                    : null,
                table: is_string($driverConfig['table'] ?? null) && $driverConfig['table'] !== ''
                    ? $driverConfig['table']
                    : 'tabula_user_states',
                preferences: $this->preferences ?? new PreferenceManager($tabula),
            ),
            default => throw new InvalidArgumentException("Unsupported state driver [{$driverName}]."),
        };
    }

    public function resolveForTable(TableConfig $config): StateStore
    {
        return $this->driver($config->getStateDriver());
    }

    /**
     * @return array<string, mixed>
     */
    private function driverConfig(string $driverName): array
    {
        $repo = $this->resolveConfig();

        if ($repo === null) {
            return [];
        }

        $cfg = $repo->get("tabula.state.drivers.{$driverName}", []);

        return is_array($cfg) ? $cfg : [];
    }

    private function configString(string $key, string $default): string
    {
        $value = $this->resolveConfig()?->get($key, $default);

        return is_string($value) && $value !== '' ? $value : $default;
    }

    private function resolveConfig(): ?ConfigRepository
    {
        $container = Container::getInstance();

        if (! $container->bound('config')) {
            return null;
        }

        $repo = $container->make('config');

        return $repo instanceof ConfigRepository ? $repo : null;
    }

    private function resolveTabulaManager(): TabulaManager
    {
        if ($this->tabula !== null) {
            return $this->tabula;
        }

        $container = Container::getInstance();

        return $container->bound(TabulaManager::class)
            ? $container->make(TabulaManager::class)
            : new TabulaManager($container);
    }
}
