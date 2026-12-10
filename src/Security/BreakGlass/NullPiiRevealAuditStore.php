<?php

declare(strict_types=1);

namespace Tabula\Security\BreakGlass;

use Tabula\Contracts\PiiRevealAuditStore;

/**
 * No-op PiiRevealAuditStore for event-only break-glass deployments requiring zero storage.
 */
final class NullPiiRevealAuditStore implements PiiRevealAuditStore
{
    public function record(PiiRevealAuditRecord $record): void {}

    public function pruneOlderThan(int $retentionDays): int
    {
        return 0;
    }
}
