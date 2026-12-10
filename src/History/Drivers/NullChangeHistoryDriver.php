<?php

declare(strict_types=1);

namespace Tabula\History\Drivers;

use Carbon\CarbonImmutable;
use Tabula\Contracts\ChangeHistoryDriver;
use Tabula\History\DTO\ChangeHistoryEntry;
use Tabula\History\DTO\ChangeHistoryFilter;
use Tabula\History\DTO\ChangeHistoryPage;

/**
 * Zero-overhead default no-op change history driver when auditing is disabled.
 */
final class NullChangeHistoryDriver implements ChangeHistoryDriver
{
    public function record(ChangeHistoryEntry $entry): void {}

    public function listForRow(
        string $subjectType,
        string $subjectId,
        ?string $tenantScope,
        ChangeHistoryFilter $filter,
    ): ChangeHistoryPage {
        return new ChangeHistoryPage(entries: []);
    }

    public function findEntry(
        string $entryId,
        string $subjectType,
        string $subjectId,
        ?string $tenantScope,
    ): ?ChangeHistoryEntry {
        return null;
    }

    public function entriesAfter(
        string $entryId,
        string $subjectType,
        string $subjectId,
        ?string $tenantScope,
        int $limit,
    ): array {
        return ['entries' => [], 'truncated' => false];
    }

    public function supportsRecording(): bool
    {
        return false;
    }

    public function pruneBefore(CarbonImmutable $cutoff, ?string $tableName = null): int
    {
        return 0;
    }
}
