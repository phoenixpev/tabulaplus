<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Tabula\Exports\Governance\QuotaDecision;
use Tabula\Exports\Governance\QuotaRule;
use Tabula\Exports\Governance\QuotaSnapshot;

/**
 * Pluggable quota reservation, commit, release, snapshot, and pruning contract.
 */
interface ExportQuotaStore
{
    /**
     * Atomically check caps and reserve quota for $exportId, or return a QuotaDecision with allowed=false.
     *
     * @param  list<QuotaRule>  $rules
     */
    public function reserve(
        string $exportId,
        string $tableName,
        string $actorId,
        ?string $tenantScope,
        int $rowCount,
        array $rules,
    ): QuotaDecision;

    /**
     * Transition a reservation to committed (e.g., on sync start or queued job completion).
     */
    public function commit(string $exportId, ?int $actualRowCount = null): void;

    /**
     * Release a reservation (e.g., on approval rejection, expiry, or pre-stream job failure).
     */
    public function release(string $exportId): void;

    /**
     * Read current usage snapshot for modal UI (read-only; never mutates counters).
     *
     * @param  list<QuotaRule>  $rules
     */
    public function snapshot(string $actorId, ?string $tenantScope, array $rules): QuotaSnapshot;

    /**
     * Prune expired quota records/windows; returns count pruned.
     */
    public function pruneExpired(): int;
}
