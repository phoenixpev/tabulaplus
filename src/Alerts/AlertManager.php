<?php

declare(strict_types=1);

namespace Tabula\Alerts;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Tabula\Automations\OwnerAuthorizationGuard;
use Tabula\Contracts\AlertStore;
use Tabula\Support\AbstractDriverManager;
use Tabula\Support\ContainerConfig;
use Throwable;

/**
 * Resolves built-in ('null', 'database') and custom AlertStore drivers and manages alert history pruning.
 */
final class AlertManager extends AbstractDriverManager
{
    public function driver(?string $name = null): AlertStore
    {
        $driverName = $name ?? $this->configString('tabula.alerts.driver', 'null');
        $tabula = $this->resolveTabulaManager();
        $driverConfig = $this->driverConfig('tabula.alerts.drivers', $driverName);

        $custom = $this->resolveCustomExtension(
            $tabula->alertDriverExtensions(),
            $driverName,
            AlertStore::class,
            'alert driver',
            $driverConfig,
        );

        if ($custom !== null) {
            return $custom;
        }

        return match ($driverName) {
            'null' => new NullAlertStore,
            'database' => new DatabaseAlertStore(
                connection: is_string($driverConfig['connection'] ?? null) && $driverConfig['connection'] !== ''
                    ? $driverConfig['connection']
                    : null,
                alertsTable: is_string($driverConfig['alerts_table'] ?? null) && $driverConfig['alerts_table'] !== ''
                    ? $driverConfig['alerts_table']
                    : 'tabula_table_alerts',
                runsTable: is_string($driverConfig['runs_table'] ?? null) && $driverConfig['runs_table'] !== ''
                    ? $driverConfig['runs_table']
                    : 'tabula_alert_runs',
                scopeResolver: $driverConfig['scope_resolver']
                    ?? ContainerConfig::get('tabula.preferences.drivers.database.scope_resolver'),
            ),
            default => throw new InvalidArgumentException("Unsupported alert driver [{$driverName}]."),
        };
    }

    public function resolveTenantScope(Request $request): ?string
    {
        $driverConfig = $this->driverConfig('tabula.alerts.drivers', 'database');

        return OwnerAuthorizationGuard::resolveTenantScope(
            $request,
            $driverConfig['scope_resolver'] ?? null,
        );
    }

    public function pruneRuns(?int $retentionDays = null): int
    {
        try {
            $store = $this->driver();

            if (! $store->isServerBacked()) {
                return 0;
            }

            $days = $retentionDays ?? ContainerConfig::int('tabula.alerts.run_history_retention_days', 30, 1);

            return $store->pruneRuns(CarbonImmutable::now('UTC')->subDays($days));
        } catch (Throwable) {
            return 0;
        }
    }
}
