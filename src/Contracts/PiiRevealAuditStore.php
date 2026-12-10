<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Tabula\Security\BreakGlass\PiiRevealAuditRecord;

/**
 * Contract for swappable break-glass PII reveal audit persistence drivers.
 */
interface PiiRevealAuditStore
{
    public function record(PiiRevealAuditRecord $record): void;

    public function pruneOlderThan(int $retentionDays): int;
}
