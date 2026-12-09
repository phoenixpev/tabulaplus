<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Tabula\Exports\Governance\ExportAuditContext;

/**
 * Pluggable compliance audit ledger contract.
 */
interface ExportAuditStore
{
    public function record(ExportAuditContext $audit): void;

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function updateStatus(string $exportId, array $attributes): void;

    public function recordDownload(string $exportId, string $actorId, ?string $ip): void;

    public function pruneOlderThan(int $retentionDays): int;
}
