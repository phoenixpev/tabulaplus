<?php

declare(strict_types=1);

namespace Tabula\Exports\Governance;

use Tabula\Contracts\ExportAuditStore;

/**
 * Zero-overhead no-op ExportAuditStore used when audit_store is 'event_only'.
 */
final class NullExportAuditStore implements ExportAuditStore
{
    public function record(ExportAuditContext $audit): void {}

    public function updateStatus(string $exportId, array $attributes): void {}

    public function recordDownload(string $exportId, string $actorId, ?string $ip): void {}

    public function pruneOlderThan(int $retentionDays): int
    {
        return 0;
    }
}
