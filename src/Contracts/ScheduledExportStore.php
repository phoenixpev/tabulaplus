<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Tabula\Exports\ScheduledExportRecord;

/**
 * Pluggable persistence contract for UI-managed recurring table export schedules.
 */
interface ScheduledExportStore
{
    public function isServerBacked(): bool;

    /**
     * @return list<ScheduledExportRecord>
     */
    public function listForUser(Request $request, string $tableName): array;

    public function findForUser(Request $request, string $tableName, string $id): ?ScheduledExportRecord;

    public function findById(string $id): ?ScheduledExportRecord;

    public function countOwned(Request $request, string $tableName): int;

    public function countForTenant(?string $tenantScope): int;

    public function create(Request $request, ScheduledExportRecord $record): ScheduledExportRecord;

    public function update(Request $request, string $tableName, string $id, ScheduledExportRecord $record): ScheduledExportRecord;

    public function delete(Request $request, string $tableName, string $id): void;

    /**
     * @return iterable<ScheduledExportRecord>
     */
    public function cursorDue(CarbonImmutable $now, ?string $tableName = null, ?string $tenantScope = null): iterable;

    public function recordRunResult(string $id, string $status, ?string $error, CarbonImmutable $ranAt, CarbonImmutable $nextRunAt, int $consecutiveFailures): void;

    public function markPaused(string $id, string $status, string $reason, CarbonImmutable $pausedAt): void;
}
