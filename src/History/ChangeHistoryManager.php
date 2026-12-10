<?php

declare(strict_types=1);

namespace Tabula\History;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Tabula\Contracts\ChangeHistoryDriver;
use Tabula\History\Drivers\ArrayChangeHistoryDriver;
use Tabula\History\Drivers\DatabaseChangeHistoryDriver;
use Tabula\History\Drivers\NullChangeHistoryDriver;
use Tabula\History\Drivers\OwenItAuditingHistoryDriver;
use Tabula\History\Drivers\SpatieActivityLogHistoryDriver;
use Tabula\Support\AbstractDriverManager;
use Tabula\Support\ContainerConfig;

/**
 * Resolves built-in, fake, and custom ChangeHistoryDriver implementations and handles tenant/retention helpers.
 */
final class ChangeHistoryManager extends AbstractDriverManager
{
    private ?ChangeHistoryDriver $fakeDriver = null;

    public function driver(?string $name = null): ChangeHistoryDriver
    {
        if ($this->fakeDriver !== null && $name === null) {
            return $this->fakeDriver;
        }

        $driverName = strtolower(trim($name ?? $this->configString('tabula.change_history.driver', 'null')));

        if ($this->fakeDriver !== null && $driverName === 'array') {
            return $this->fakeDriver;
        }

        $tabula = $this->resolveTabulaManager();
        $driverConfig = $this->driverConfig('tabula.change_history.drivers', $driverName);

        $custom = $this->resolveCustomExtension(
            $tabula->changeHistoryDriverExtensions(),
            $driverName,
            ChangeHistoryDriver::class,
            'change history driver',
            $driverConfig,
        );

        if ($custom !== null) {
            return $custom;
        }

        return match ($driverName) {
            'null' => new NullChangeHistoryDriver,
            'array' => new ArrayChangeHistoryDriver,
            'database' => new DatabaseChangeHistoryDriver(
                connection: is_string($driverConfig['connection'] ?? null) && $driverConfig['connection'] !== ''
                    ? $driverConfig['connection']
                    : null,
                table: is_string($driverConfig['table'] ?? null) && $driverConfig['table'] !== ''
                    ? $driverConfig['table']
                    : 'tabula_change_history',
            ),
            'spatie' => new SpatieActivityLogHistoryDriver(
                logName: is_string($driverConfig['log_name'] ?? null) && $driverConfig['log_name'] !== ''
                    ? $driverConfig['log_name']
                    : null,
                modelClass: is_string($driverConfig['model'] ?? null) && $driverConfig['model'] !== ''
                    ? $driverConfig['model']
                    : null,
                recordTabulaWrites: (bool) ($driverConfig['record_tabula_writes'] ?? false),
            ),
            'owen_it' => new OwenItAuditingHistoryDriver(
                modelClass: is_string($driverConfig['model'] ?? null) && $driverConfig['model'] !== ''
                    ? $driverConfig['model']
                    : null,
            ),
            default => throw new InvalidArgumentException("Unsupported change history driver [{$driverName}]."),
        };
    }

    public function fake(?ArrayChangeHistoryDriver $driver = null): ArrayChangeHistoryDriver
    {
        $instance = $driver ?? new ArrayChangeHistoryDriver;
        $this->fakeDriver = $instance;

        return $instance;
    }

    public function clearFake(): void
    {
        $this->fakeDriver = null;
    }

    public function hasFake(): bool
    {
        return $this->fakeDriver !== null;
    }

    public function resolveEffectiveDriverName(?ChangeHistoryConfig $config = null): string
    {
        $configured = $config?->getDriver();

        if ($configured !== null && $configured !== '') {
            return $configured;
        }

        if ($this->fakeDriver !== null) {
            return 'array';
        }

        return strtolower(trim($this->configString('tabula.change_history.driver', 'null')));
    }

    public function resolveTenantScope(?Request $request = null, ?ChangeHistoryConfig $historyConfig = null): ?string
    {
        if ($request === null) {
            return null;
        }

        $resolver = $historyConfig?->getTenantScopeResolver()
            ?? ContainerConfig::get('tabula.change_history.drivers.database.scope_resolver')
            ?? ContainerConfig::get('tabula.approvals.drivers.database.scope_resolver')
            ?? ContainerConfig::get('tabula.preferences.drivers.database.scope_resolver')
            ?? $this->resolveTabulaManager()->tenantResolver();

        if ($resolver === null) {
            return null;
        }

        if (is_callable($resolver)) {
            $resolved = $resolver($request);

            return is_scalar($resolved) && (string) $resolved !== '' ? (string) $resolved : null;
        }

        if (is_string($resolver) && class_exists($resolver)) {
            $instance = app($resolver);

            if (is_callable($instance)) {
                $resolved = $instance($request);

                return is_scalar($resolved) && (string) $resolved !== '' ? (string) $resolved : null;
            }
        }

        return null;
    }

    public function pruneConfiguredRetention(): int
    {
        $retentionDays = ContainerConfig::get('tabula.change_history.retention_days');

        if ($retentionDays === null || ! is_numeric($retentionDays) || (int) $retentionDays < 1) {
            return 0;
        }

        $cutoff = CarbonImmutable::now('UTC')->subDays((int) $retentionDays);
        $pruned = 0;

        $configuredDriverName = strtolower(trim($this->configString('tabula.change_history.driver', 'null')));

        if ($configuredDriverName !== 'database') {
            $pruned += $this->driver()->pruneBefore($cutoff);
        }

        $dbDriver = $this->driver('database');

        if ($dbDriver instanceof DatabaseChangeHistoryDriver && $dbDriver->tableExists()) {
            $pruned += $dbDriver->pruneBefore($cutoff);
        }

        return $pruned;
    }
}
