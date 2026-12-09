<?php

declare(strict_types=1);

namespace Tabula\Console;

use Illuminate\Console\Command;
use Tabula\Alerts\AlertManager;
use Tabula\Exports\ExportStatusManager;
use Tabula\Exports\Governance\ExportApprovalManager;
use Tabula\Exports\Governance\ExportAuditLogger;
use Tabula\Exports\Governance\ExportQuotaManager;
use Tabula\Imports\ImportPreviewService;
use Tabula\Jobs\RunBulkActionJob;
use Tabula\Snapshots\SnapshotManager;

/**
 * Cleans up expired exports, temporary import uploads/error reports, expired shareable snapshots, completed/expired bulk batches, aged alert run logs, and export governance artifacts.
 */
final class PruneCommand extends Command
{
    protected $signature = 'tabula:prune';

    protected $description = 'Prune expired Tabula exports, temporary import files, shareable snapshots, completed/expired bulk batches, aged alert runs, and export governance artifacts.';

    public function handle(
        ExportStatusManager $exports,
        ImportPreviewService $imports,
        SnapshotManager $snapshots,
        ExportApprovalManager $approvals,
        ExportQuotaManager $quotas,
        ExportAuditLogger $audits,
        ?AlertManager $alerts = null,
    ): int {
        $prunedApprovals = $approvals->pruneExpired();
        $prunedExports = $exports->pruneExpired();
        $prunedImports = $imports->pruneExpired();
        $prunedSnapshots = $snapshots->pruneExpired();
        $prunedBatches = RunBulkActionJob::pruneBatches();
        $prunedQuotaEvents = $quotas->pruneExpired();
        $prunedAuditRows = $audits->pruneConfiguredRetention();
        $prunedAlertRuns = $alerts?->pruneRuns() ?? 0;

        $message = sprintf(
            'Pruned %d export(s), %d import artifact(s), %d snapshot(s), %d bulk batch(es), and %d alert run(s).',
            $prunedExports,
            $prunedImports,
            $prunedSnapshots,
            $prunedBatches,
            $prunedAlertRuns,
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
