<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Tabula\Alerts\AlertRunRecord;
use Tabula\Alerts\TableAlertRecord;

/**
 * Pluggable persistence contract for UI-managed threshold & delta table alerts and evaluation run logs.
 */
interface AlertStore
{
    public function isServerBacked(): bool;

    /**
     * @return list<TableAlertRecord>
     */
    public function listForUser(Request $request, string $tableName): array;

    public function findForUser(Request $request, string $tableName, string $id): ?TableAlertRecord;

    public function findById(string $id): ?TableAlertRecord;

    public function countOwned(Request $request, string $tableName): int;

    public function countForTenant(?string $tenantScope): int;

    public function create(Request $request, TableAlertRecord $record): TableAlertRecord;

    public function update(Request $request, string $tableName, string $id, TableAlertRecord $record): TableAlertRecord;

    public function delete(Request $request, string $tableName, string $id): void;

    /**
     * @return iterable<TableAlertRecord>
     */
    public function cursorDue(CarbonImmutable $now, ?string $tableName = null, ?string $tenantScope = null): iterable;

    public function recordEvaluation(TableAlertRecord $alert, AlertRunRecord $run, CarbonImmutable $nextRunAt): void;

    /**
     * @return list<AlertRunRecord>
     */
    public function recentRuns(string $alertId, int $limit = 10): array;

    public function markPaused(string $id, string $status, string $reason, CarbonImmutable $pausedAt): void;

    public function pruneRuns(CarbonImmutable $olderThan): int;
}
