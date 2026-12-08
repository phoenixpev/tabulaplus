<?php

declare(strict_types=1);

namespace Tabula\Drivers\State;

use InvalidArgumentException;
use Tabula\Contracts\StateStore;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Support\AbstractDriverManager;
use Tabula\TableConfig;
use Tabula\TabulaManager;

/**
 * Resolves built-in and custom StateStore drivers for persisting table query state.
 */
final class StateManager extends AbstractDriverManager
{
    public function __construct(
        ?TabulaManager $tabula = null,
        private readonly ?PreferenceManager $preferences = null,
    ) {
        parent::__construct($tabula);
    }

    public function driver(?string $name = null): StateStore
    {
        $driverName = $name ?? $this->configString('tabula.state.driver', 'url');
        $tabula = $this->resolveTabulaManager();
        $driverConfig = $this->driverConfig('tabula.state.drivers', $driverName);

        $custom = $this->resolveCustomExtension(
            $tabula->stateDriverExtensions(),
            $driverName,
            StateStore::class,
            'state driver',
            $driverConfig,
        );

        if ($custom !== null) {
            return $custom;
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
}
