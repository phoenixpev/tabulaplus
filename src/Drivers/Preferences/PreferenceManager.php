<?php

declare(strict_types=1);

namespace Tabula\Drivers\Preferences;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Tabula\Contracts\PreferenceStore;
use Tabula\Support\AbstractDriverManager;
use Tabula\TableConfig;
use Tabula\TabulaManager;
use Tabula\Views\SavedViewData;

/**
 * Resolves built-in and custom PreferenceStore drivers, guest fallbacks, tenant scope, and view edit permissions.
 */
final class PreferenceManager extends AbstractDriverManager
{
    public function driver(?string $name = null): PreferenceStore
    {
        $driverName = $name ?? $this->configString('tabula.preferences.driver', 'client');
        $tabula = $this->resolveTabulaManager();
        $driverConfig = $this->driverConfig('tabula.preferences.drivers', $driverName);

        $custom = $this->resolveCustomExtension(
            $tabula->preferenceDriverExtensions(),
            $driverName,
            PreferenceStore::class,
            'preference driver',
            $driverConfig,
        );

        if ($custom !== null) {
            return $custom;
        }

        return match ($driverName) {
            'null' => new NullPreferenceStore,
            'client' => new ClientPreferenceStore(
                storagePrefix: is_string($driverConfig['storage_prefix'] ?? null) ? $driverConfig['storage_prefix'] : 'tabula',
            ),
            'session' => new SessionPreferenceStore(
                keyPrefix: is_string($driverConfig['key_prefix'] ?? null) ? $driverConfig['key_prefix'] : 'tabula.prefs',
            ),
            'database' => new DatabasePreferenceStore(
                connection: is_string($driverConfig['connection'] ?? null) && $driverConfig['connection'] !== ''
                    ? $driverConfig['connection']
                    : null,
                preferencesTable: is_string($driverConfig['preferences_table'] ?? null) && $driverConfig['preferences_table'] !== ''
                    ? $driverConfig['preferences_table']
                    : 'tabula_user_preferences',
                viewsTable: is_string($driverConfig['views_table'] ?? null) && $driverConfig['views_table'] !== ''
                    ? $driverConfig['views_table']
                    : 'tabula_saved_views',
                scopeResolver: $this->resolveScopeResolver($driverConfig, $tabula),
            ),
            default => throw new InvalidArgumentException("Unsupported preference driver [{$driverName}]."),
        };
    }

    public function resolveForTable(TableConfig $config): PreferenceStore
    {
        return $this->driver($config->getPreferenceDriver());
    }

    public function resolveEffectiveDriverName(TableConfig $config, Request $request): string
    {
        $configured = $config->getPreferenceDriver();

        if ($configured === 'database' && $request->user() === null) {
            return 'client';
        }

        return $configured;
    }

    public function resolveTenantScope(Request $request): ?string
    {
        $driverConfig = $this->driverConfig('tabula.preferences.drivers', 'database');

        return (new DatabasePreferenceStore(
            scopeResolver: $this->resolveScopeResolver($driverConfig, $this->resolveTabulaManager()),
        ))->resolveTenantScope($request);
    }

    public function isViewOwner(SavedViewData $view, Request $request): bool
    {
        if ($view->isPreset) {
            return false;
        }

        if ($view->ownerType === null || $view->ownerId === null || $view->ownerType === '' || $view->ownerId === '') {
            return false;
        }

        $user = $request->user();

        if ($user !== null) {
            $ownerType = $user instanceof Model ? $user->getMorphClass() : $user::class;
            $identifier = $user->getAuthIdentifier();

            if (! is_scalar($identifier) || (string) $identifier === '') {
                return false;
            }

            return $view->ownerType === $ownerType && $view->ownerId === (string) $identifier;
        }

        return $request->hasSession()
            && $view->ownerType === 'session'
            && $request->session()->getId() !== ''
            && hash_equals($request->session()->getId(), $view->ownerId);
    }

    public function canEditView(SavedViewData $view, Request $request, TableConfig $config): bool
    {
        if ($view->isPreset) {
            return false;
        }

        $isOwner = $this->isViewOwner($view, $request);

        if ($view->isLocked) {
            return $isOwner || $config->canManageLockedViews($request);
        }

        return $isOwner;
    }

    public function countOwnedViews(PreferenceStore $store, Request $request, string $tableName): int
    {
        if ($store instanceof DatabasePreferenceStore) {
            return $store->countOwnedViews($request, $tableName);
        }

        $count = 0;

        foreach ($store->listViews($request, $tableName) as $view) {
            if ($this->isViewOwner($view, $request)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @param  array<string, mixed>  $driverConfig
     */
    private function resolveScopeResolver(array $driverConfig, TabulaManager $tabula): mixed
    {
        $configured = $driverConfig['scope_resolver'] ?? null;

        if (is_string($configured)) {
            $trimmed = trim($configured);

            return $trimmed !== '' ? $trimmed : $tabula->tenantResolver();
        }

        return $configured ?? $tabula->tenantResolver();
    }
}
