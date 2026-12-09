<?php

declare(strict_types=1);

namespace Tabula\Exports\Governance;

use Illuminate\Http\Request;
use InvalidArgumentException;
use Tabula\Contracts\ExportQuotaStore;
use Tabula\Exceptions\ExportGovernanceException;
use Tabula\Security\ActorResolver;
use Tabula\Support\AbstractDriverManager;
use Tabula\Support\ContainerConfig;
use Throwable;

/**
 * Resolves cache, database, or custom ExportQuotaStore and enforces fail-closed export quota lifecycle.
 */
final class ExportQuotaManager extends AbstractDriverManager
{
    public function store(?string $driver = null): ExportQuotaStore
    {
        $driverName = $driver ?? ContainerConfig::string('tabula.exports.governance.quota_store', 'cache');
        $tabula = $this->resolveTabulaManager();

        $custom = $this->resolveCustomExtension(
            $tabula->exportQuotaStoreExtensions(),
            $driverName,
            ExportQuotaStore::class,
            'export quota store',
        );

        if ($custom !== null) {
            return $custom;
        }

        return match ($driverName) {
            'cache' => new CacheExportQuotaStore(
                cacheStore: ContainerConfig::nullableString('tabula.exports.governance.quota_cache_store'),
            ),
            'database' => new DatabaseExportQuotaStore(
                connection: ContainerConfig::nullableString('tabula.exports.governance.quota_database_connection'),
                table: ContainerConfig::string('tabula.exports.governance.quota_table', 'tabula_export_quota_events'),
                cacheStore: ContainerConfig::nullableString('tabula.exports.governance.quota_cache_store'),
            ),
            default => throw new InvalidArgumentException("Unsupported export quota store [{$driverName}]."),
        };
    }

    public function reserve(
        string $exportId,
        string $tableName,
        string $actorId,
        ?string $tenantScope,
        int $rowCount,
        ExportQuotaConfig $quotaConfig,
        Request $request,
    ): QuotaDecision {
        $rules = $quotaConfig->getRules();

        if ($rules === [] || $quotaConfig->isExempt($request)) {
            return new QuotaDecision(allowed: true);
        }

        try {
            return $this->store()->reserve($exportId, $tableName, $actorId, $tenantScope, $rowCount, $rules);
        } catch (Throwable $e) {
            if (ContainerConfig::bool('tabula.exports.governance.quota_fail_closed', true)) {
                throw new ExportGovernanceException(
                    trans('tabula::tabula.errors.export_quota_unavailable'),
                    'export_quota_unavailable',
                    503,
                    $e,
                );
            }

            return new QuotaDecision(allowed: true);
        }
    }

    public function commit(string $exportId, ?int $actualRowCount = null): void
    {
        try {
            $this->store()->commit($exportId, $actualRowCount);
        } catch (Throwable) {
            // Do not fail an already-completed export if post-commit tracking encounters a transient error.
        }
    }

    public function release(string $exportId): void
    {
        try {
            $this->store()->release($exportId);
        } catch (Throwable) {
            // Release is best-effort idempotent cleanup.
        }
    }

    public function snapshot(
        ExportQuotaConfig $quotaConfig,
        Request $request,
        ActorResolver $actorResolver,
        ExportGovernanceEvaluator $evaluator,
    ): ?QuotaSnapshot {
        $rules = $quotaConfig->getRules();

        if ($rules === [] || $quotaConfig->isExempt($request)) {
            return null;
        }

        $actorId = $actorResolver->resolve($request);
        $tenantScope = $evaluator->resolveTenantScope($request);

        try {
            return $this->store()->snapshot($actorId, $tenantScope, $rules);
        } catch (Throwable $e) {
            if (ContainerConfig::bool('tabula.exports.governance.quota_fail_closed', true)) {
                throw new ExportGovernanceException(
                    trans('tabula::tabula.errors.export_quota_unavailable'),
                    'export_quota_unavailable',
                    503,
                    $e,
                );
            }

            return null;
        }
    }

    public function pruneExpired(): int
    {
        $pruned = 0;

        try {
            $pruned += $this->store('cache')->pruneExpired();
        } catch (Throwable) {
            // Ignore unconfigured cache store.
        }

        try {
            $pruned += $this->store('database')->pruneExpired();
        } catch (Throwable) {
            // Optional database table may not exist.
        }

        $configured = ContainerConfig::string('tabula.exports.governance.quota_store', 'cache');

        if (! in_array($configured, ['cache', 'database'], true)) {
            try {
                $pruned += $this->store($configured)->pruneExpired();
            } catch (Throwable) {
                // Ignore custom driver cleanup failures.
            }
        }

        return $pruned;
    }
}
