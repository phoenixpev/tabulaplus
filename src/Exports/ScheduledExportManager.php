<?php

declare(strict_types=1);

namespace Tabula\Exports;

use Illuminate\Http\Request;
use InvalidArgumentException;
use Tabula\Automations\OwnerAuthorizationGuard;
use Tabula\Contracts\ScheduledExportStore;
use Tabula\Support\AbstractDriverManager;
use Tabula\Support\ContainerConfig;

/**
 * Resolves built-in ('null', 'database') and custom ScheduledExportStore drivers.
 */
final class ScheduledExportManager extends AbstractDriverManager
{
    public function driver(?string $name = null): ScheduledExportStore
    {
        $driverName = $name ?? $this->configString('tabula.scheduled_reports.driver', 'null');
        $tabula = $this->resolveTabulaManager();
        $driverConfig = $this->driverConfig('tabula.scheduled_reports.drivers', $driverName);

        $custom = $this->resolveCustomExtension(
            $tabula->scheduledExportDriverExtensions(),
            $driverName,
            ScheduledExportStore::class,
            'scheduled export driver',
            $driverConfig,
        );

        if ($custom !== null) {
            return $custom;
        }

        return match ($driverName) {
            'null' => new NullScheduledExportStore,
            'database' => new DatabaseScheduledExportStore(
                connection: is_string($driverConfig['connection'] ?? null) && $driverConfig['connection'] !== ''
                    ? $driverConfig['connection']
                    : null,
                table: is_string($driverConfig['table'] ?? null) && $driverConfig['table'] !== ''
                    ? $driverConfig['table']
                    : 'tabula_scheduled_exports',
                scopeResolver: $driverConfig['scope_resolver']
                    ?? ContainerConfig::get('tabula.preferences.drivers.database.scope_resolver'),
            ),
            default => throw new InvalidArgumentException("Unsupported scheduled export driver [{$driverName}]."),
        };
    }

    public function resolveTenantScope(Request $request): ?string
    {
        $driverConfig = $this->driverConfig('tabula.scheduled_reports.drivers', 'database');

        return OwnerAuthorizationGuard::resolveTenantScope(
            $request,
            $driverConfig['scope_resolver'] ?? null,
        );
    }
}
