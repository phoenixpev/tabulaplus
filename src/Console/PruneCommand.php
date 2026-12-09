<?php

declare(strict_types=1);

namespace Tabula\Console;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Tabula\Approvals\ApprovalManager;
use Tabula\Approvals\Stores\DatabaseApprovalStore;
use Tabula\Exports\ExportStatusManager;
use Tabula\Imports\ImportPreviewService;
use Tabula\Jobs\RunBulkActionJob;
use Tabula\Snapshots\SnapshotManager;
use Tabula\Support\ContainerConfig;

/**
 * Cleans up expired exports, temporary import uploads/error reports, expired shareable snapshots, completed/expired bulk batches, and aged terminal approval requests.
 */
final class PruneCommand extends Command
{
    protected $signature = 'tabula:prune';

    protected $description = 'Prune expired Tabula exports, temporary import files, shareable snapshots, completed/expired bulk batches, and aged approval requests.';

    public function handle(
        ExportStatusManager $exports,
        ImportPreviewService $imports,
        SnapshotManager $snapshots,
        ApprovalManager $approvals,
    ): int {
        $prunedExports = $exports->pruneExpired();
        $prunedImports = $imports->pruneExpired();
        $prunedSnapshots = $snapshots->pruneExpired();
        $prunedBatches = RunBulkActionJob::pruneBatches();
        $prunedApprovals = $this->pruneApprovals($approvals);

        $this->info(sprintf(
            'Pruned %d export(s), %d import artifact(s), %d snapshot(s), %d bulk batch(es), and %d approval request(s).',
            $prunedExports,
            $prunedImports,
            $prunedSnapshots,
            $prunedBatches,
            $prunedApprovals,
        ));

        return self::SUCCESS;
    }

    private function pruneApprovals(ApprovalManager $approvals): int
    {
        $retentionDays = ContainerConfig::get('tabula.approvals.retention_days');

        if ($retentionDays === null || ! is_numeric($retentionDays) || (int) $retentionDays < 1) {
            return 0;
        }

        $cutoff = CarbonImmutable::now('UTC')->subDays((int) $retentionDays);
        $store = $approvals->driver();

        if ($store instanceof DatabaseApprovalStore) {
            return $store->tableExists() ? $store->pruneCompletedBefore($cutoff) : 0;
        }

        $pruned = $store->pruneCompletedBefore($cutoff);
        $databaseStore = $approvals->driver('database');

        if ($databaseStore instanceof DatabaseApprovalStore && $databaseStore->tableExists()) {
            $pruned += $databaseStore->pruneCompletedBefore($cutoff);
        }

        return $pruned;
    }
}
