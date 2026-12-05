<?php

declare(strict_types=1);

namespace Tabula\Console;

use Illuminate\Console\Command;
use Tabula\Exports\ExportStatusManager;
use Tabula\Imports\ImportPreviewService;
use Tabula\Jobs\RunBulkActionJob;
use Tabula\Snapshots\SnapshotManager;

/**
 * Cleans up expired exports, temporary import uploads/error reports, expired shareable snapshots, and completed/expired bulk batches.
 */
final class PruneCommand extends Command
{
    protected $signature = 'tabula:prune';

    protected $description = 'Prune expired Tabula exports, temporary import files, shareable snapshots, and completed/expired bulk batches.';

    public function handle(
        ExportStatusManager $exports,
        ImportPreviewService $imports,
        SnapshotManager $snapshots,
    ): int {
        $prunedExports = $exports->pruneExpired();
        $prunedImports = $imports->pruneExpired();
        $prunedSnapshots = $snapshots->pruneExpired();
        $prunedBatches = RunBulkActionJob::pruneBatches();

        $this->info(sprintf(
            'Pruned %d export(s), %d import artifact(s), %d snapshot(s), and %d bulk batch(es).',
            $prunedExports,
            $prunedImports,
            $prunedSnapshots,
            $prunedBatches,
        ));

        return self::SUCCESS;
    }
}
