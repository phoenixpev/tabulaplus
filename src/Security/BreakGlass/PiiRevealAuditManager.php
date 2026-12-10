<?php

declare(strict_types=1);

namespace Tabula\Security\BreakGlass;

use InvalidArgumentException;
use Tabula\Contracts\PiiRevealAuditStore;
use Tabula\Exceptions\PiiRevealAuditException;
use Tabula\Support\AbstractDriverManager;
use Tabula\Support\ContainerConfig;
use Throwable;

/**
 * Resolves built-in and custom PiiRevealAuditStore drivers and enforces fail-closed audit writes and retention pruning.
 */
final class PiiRevealAuditManager extends AbstractDriverManager
{
    private ?ArrayPiiRevealAuditStore $defaultArrayStore = null;

    public function store(?string $driver = null): PiiRevealAuditStore
    {
        $driverName = strtolower(trim($driver ?? $this->configString('tabula.security.break_glass.audit_store', 'log')));

        if ($driverName === '') {
            $driverName = 'log';
        }

        $tabula = $this->resolveTabulaManager();

        $custom = $this->resolveCustomExtension(
            $tabula->piiRevealAuditStoreExtensions(),
            $driverName,
            PiiRevealAuditStore::class,
            'PII reveal audit store',
        );

        if ($custom !== null) {
            return $custom;
        }

        return match ($driverName) {
            'null', 'event_only' => new NullPiiRevealAuditStore,
            'log' => new LogPiiRevealAuditStore(
                channel: ContainerConfig::nullableString('tabula.security.break_glass.log_channel'),
            ),
            'array' => $this->defaultArrayStore ??= new ArrayPiiRevealAuditStore,
            'database' => new DatabasePiiRevealAuditStore(
                connection: ContainerConfig::nullableString('tabula.security.break_glass.database_connection'),
                table: ContainerConfig::string('tabula.security.break_glass.audit_table', 'tabula_pii_reveal_audits'),
            ),
            default => throw new InvalidArgumentException("Unsupported PII reveal audit store [{$driverName}]."),
        };
    }

    public function driver(?string $name = null): PiiRevealAuditStore
    {
        return $this->store($name);
    }

    public function record(PiiRevealAuditRecord $record, ?string $driver = null, bool $failClosed = true): void
    {
        try {
            $store = $this->store($driver);

            if ($store instanceof NullPiiRevealAuditStore) {
                return;
            }

            $store->record($record);
        } catch (PiiRevealAuditException $e) {
            if ($failClosed) {
                throw $e;
            }
        } catch (Throwable $e) {
            if ($failClosed) {
                throw PiiRevealAuditException::writeFailed($driver ?? 'configured', $e);
            }
        }
    }

    public function pruneConfiguredRetention(): int
    {
        $days = ContainerConfig::get('tabula.security.break_glass.retention_days', 365);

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
            // Optional database table may not be published/migrated.
        }

        $configured = strtolower(trim(ContainerConfig::string('tabula.security.break_glass.audit_store', 'log')));

        if (! in_array($configured, ['null', 'event_only', 'log', 'database', ''], true)) {
            try {
                $pruned += $this->store($configured)->pruneOlderThan($retentionDays);
            } catch (Throwable) {
                // Ignore custom/array driver failures during scheduled pruning.
            }
        }

        return $pruned;
    }
}
