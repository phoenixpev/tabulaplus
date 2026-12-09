<?php

declare(strict_types=1);

namespace Tabula\Alerts;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use LogicException;
use Tabula\Contracts\AlertStore;

/**
 * Zero-overhead no-op AlertStore used when table alerts are disabled ('null' driver).
 */
final class NullAlertStore implements AlertStore
{
    public function isServerBacked(): bool
    {
        return false;
    }

    public function listForUser(Request $request, string $tableName): array
    {
        return [];
    }

    public function findForUser(Request $request, string $tableName, string $id): ?TableAlertRecord
    {
        return null;
    }

    public function findById(string $id): ?TableAlertRecord
    {
        return null;
    }

    public function countOwned(Request $request, string $tableName): int
    {
        return 0;
    }

    public function countForTenant(?string $tenantScope): int
    {
        return 0;
    }

    public function create(Request $request, TableAlertRecord $record): TableAlertRecord
    {
        throw new LogicException('Cannot create alerts with the null driver.');
    }

    public function update(Request $request, string $tableName, string $id, TableAlertRecord $record): TableAlertRecord
    {
        throw new LogicException('Cannot update alerts with the null driver.');
    }

    public function delete(Request $request, string $tableName, string $id): void {}

    public function cursorDue(CarbonImmutable $now, ?string $tableName = null, ?string $tenantScope = null): iterable
    {
        return [];
    }

    public function recordEvaluation(TableAlertRecord $alert, AlertRunRecord $run, CarbonImmutable $nextRunAt): void {}

    public function recentRuns(string $alertId, int $limit = 10): array
    {
        return [];
    }

    public function markPaused(string $id, string $status, string $reason, CarbonImmutable $pausedAt): void {}

    public function pruneRuns(CarbonImmutable $olderThan): int
    {
        return 0;
    }
}
