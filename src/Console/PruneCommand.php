<?php

declare(strict_types=1);

namespace Tabula\Console;

use Illuminate\Console\Command;
use Tabula\Exports\ExportStatusManager;
use Tabula\Exports\Governance\ExportApprovalManager;
use Tabula\Exports\Governance\ExportAuditLogger;
use Tabula\Exports\Governance\ExportQuotaManager;
use Tabula\Imports\ImportPreviewService;
use Tabula\Jobs\RunBulkActionJob;
use Tabula\Snapshots\SnapshotManager;

/**
 * Cleans up expired exports, temporary import uploads/error reports, expired shareable snapshots, completed/expired bulk batches, and export governance artifacts.
 */
final class PruneCommand extends Command
{
    protected $signature = 'tabula:prune';

    protected $description = 'Prune expired Tabula exports, temporary import files, shareable snapshots, and completed/expired bulk batches.';

    public function handle(
        ExportStatusManager $exports,
        ImportPreviewService $imports,
        SnapshotManager $snapshots,
        ExportApprovalManager $approvals,
        ExportQuotaManager $quotas,
        ExportAuditLogger $audits,
    ): int {
        $prunedApprovals = $approvals->pruneExpired();
        $prunedExports = $exports->pruneExpired();
        $prunedImports = $imports->pruneExpired();
        $prunedSnapshots = $snapshots->pruneExpired();
        $prunedBatches = RunBulkActionJob::pruneBatches();
        $prunedQuotaEvents = $quotas->pruneExpired();
        $prunedAuditRows = $audits->pruneConfiguredRetention();

        $message = sprintf(
            'Pruned %d export(s), %d import artifact(s), %d snapshot(s), and %d bulk batch(es).',
            $prunedExports,
            $prunedImports,
            $prunedSnapshots,
            $prunedBatches,
        );

        if ($prunedApprovals > 0 || $prunedQuotaEvents > 0 || $prunedAuditRows > 0) {
            $message .= sprintf(
                ' Governance: %d approval(s), %d quota event(s), %d audit record(s).',
                $prunedApprovals,
                $prunedQuotaEvents,
                $prunedAuditRows,
            );
        }

        $this->info($message);

        return self::SUCCESS;
    }
}
