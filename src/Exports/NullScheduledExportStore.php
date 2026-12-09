<?php

declare(strict_types=1);

namespace Tabula\Exports;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use LogicException;
use Tabula\Contracts\ScheduledExportStore;

/**
 * Zero-overhead no-op ScheduledExportStore used when self-service scheduled reports are disabled ('null' driver).
 */
final class NullScheduledExportStore implements ScheduledExportStore
{
    public function isServerBacked(): bool
    {
        return false;
    }

    public function listForUser(Request $request, string $tableName): array
    {
        return [];
    }

    public function findForUser(Request $request, string $tableName, string $id): ?ScheduledExportRecord
    {
        return null;
    }

    public function findById(string $id): ?ScheduledExportRecord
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

    public function create(Request $request, ScheduledExportRecord $record): ScheduledExportRecord
    {
        throw new LogicException('Cannot create scheduled exports with the null driver.');
    }

    public function update(Request $request, string $tableName, string $id, ScheduledExportRecord $record): ScheduledExportRecord
    {
        throw new LogicException('Cannot update scheduled exports with the null driver.');
    }

    public function delete(Request $request, string $tableName, string $id): void {}

    public function cursorDue(CarbonImmutable $now, ?string $tableName = null, ?string $tenantScope = null): iterable
    {
        return [];
    }

    public function recordRunResult(string $id, string $status, ?string $error, CarbonImmutable $ranAt, CarbonImmutable $nextRunAt, int $consecutiveFailures): void {}

    public function markPaused(string $id, string $status, string $reason, CarbonImmutable $pausedAt): void {}
}
