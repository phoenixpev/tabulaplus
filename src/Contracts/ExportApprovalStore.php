<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Tabula\Enums\ExportApprovalStatus;
use Tabula\Exports\Governance\ExportApprovalRecord;

/**
 * Pluggable approval envelope persistence and atomic state transition contract.
 */
interface ExportApprovalStore
{
    public function put(ExportApprovalRecord $record): void;

    public function get(string $exportId): ?ExportApprovalRecord;

    /**
     * Atomically transition status from pending_approval -> approved|rejected|expired.
     * Returns null if record missing, expired (when approving/rejecting), or already resolved.
     */
    public function transition(
        string $exportId,
        ExportApprovalStatus $toStatus,
        string $decidedByActorId,
        ?string $decisionNote = null,
    ): ?ExportApprovalRecord;

    public function pruneExpired(): int;
}
