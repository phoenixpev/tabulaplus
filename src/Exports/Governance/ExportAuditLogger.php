<?php

declare(strict_types=1);

namespace Tabula\Exports\Governance;

use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Tabula\Contracts\ExportAuditStore;
use Tabula\Support\AbstractDriverManager;
use Tabula\Support\ContainerConfig;
use Throwable;

/**
 * Resolves event_only (NullExportAuditStore), database, or custom ExportAuditStore and manages compliance audit recording and retention pruning.
 */
final class ExportAuditLogger extends AbstractDriverManager
{
    public function store(?string $driver = null): ExportAuditStore
    {
        $driverName = $driver ?? ContainerConfig::string('tabula.exports.governance.audit_store', 'event_only');
        $tabula = $this->resolveTabulaManager();

        $custom = $this->resolveCustomExtension(
            $tabula->exportAuditStoreExtensions(),
            $driverName,
            ExportAuditStore::class,
            'export audit store',
        );

        if ($custom !== null) {
            return $custom;
        }

        return match ($driverName) {
            'event_only', 'null' => new NullExportAuditStore,
            'database' => new DatabaseExportAuditStore(
                connection: ContainerConfig::nullableString('tabula.exports.governance.audit_database_connection'),
                table: ContainerConfig::string('tabula.exports.governance.audit_table', 'tabula_export_audits'),
            ),
            default => throw new InvalidArgumentException("Unsupported export audit store [{$driverName}]."),
        };
    }

    public function record(ExportAuditContext $audit, ?string $statusOverride = null, ?string $driver = null): void
    {
        $resolvedDriver = $driver ?? $audit->auditStore;
        $store = $this->store($resolvedDriver);

        if ($store instanceof NullExportAuditStore) {
            return;
        }

        $store->record($audit);

        if ($statusOverride !== null) {
            $store->updateStatus($audit->exportId, ['status' => $statusOverride]);
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function updateStatus(string $exportId, array $attributes, ?string $driver = null): void
    {
        $store = $this->resolveEffectiveStoreForUpdate($driver);

        if ($store instanceof NullExportAuditStore) {
            return;
        }

        $store->updateStatus($exportId, $attributes);
    }

    public function recordDownload(string $exportId, string $actorId, ?string $ip, ?string $driver = null): void
    {
        $store = $this->resolveEffectiveStoreForUpdate($driver);

        if ($store instanceof NullExportAuditStore) {
            return;
        }

        $store->recordDownload($exportId, $actorId, $ip);
    }

    public function pruneConfiguredRetention(): int
    {
        $days = ContainerConfig::get('tabula.exports.governance.audit_retention_days');

        if (! is_int($days) && ! is_numeric($days)) {
            return 0;
        }

        $retentionDays = (int) $days;

        if ($retentionDays < 1) {
            return 0;
        }

        $pruned = 0;

        try {
            $pruned += $this->store('database')->pruneOlderThan($retentionDays);
        } catch (Throwable) {
            // Optional database table may not exist.
        }

        $configured = ContainerConfig::string('tabula.exports.governance.audit_store', 'event_only');

        if (! in_array($configured, ['event_only', 'null', 'database'], true)) {
            try {
                $pruned += $this->store($configured)->pruneOlderThan($retentionDays);
            } catch (Throwable) {
                // Ignore custom audit driver failures during pruning.
            }
        }

        return $pruned;
    }

    private function resolveEffectiveStoreForUpdate(?string $driver): ExportAuditStore
    {
        if ($driver !== null) {
            return $this->store($driver);
        }

        $configured = $this->store();

        if (! $configured instanceof NullExportAuditStore) {
            return $configured;
        }

        // If a table opted into store: 'database' per-table while global config is 'event_only', update if table exists.
        try {
            $conn = ContainerConfig::nullableString('tabula.exports.governance.audit_database_connection');
            $table = ContainerConfig::string('tabula.exports.governance.audit_table', 'tabula_export_audits');

            if (Schema::connection($conn)->hasTable($table)) {
                return $this->store('database');
            }
        } catch (Throwable) {
            // Ignore when DB is unavailable.
        }

        return $configured;
    }
}
