<?php

declare(strict_types=1);

namespace Tabula\Console;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Tabula\Ai\TokenBudgets\AiTokenBudgetManager;
use Tabula\Exports\ExportStatusManager;
use Tabula\Imports\ImportPreviewService;
use Tabula\Jobs\RunBulkActionJob;
use Tabula\Snapshots\SnapshotManager;
use Tabula\Support\ContainerConfig;

/**
 * Cleans up expired exports, temporary import uploads/error reports, expired shareable snapshots, completed/expired bulk batches, and expired AI token usage rows.
 */
final class PruneCommand extends Command
{
    protected $signature = 'tabula:prune';

    protected $description = 'Prune expired Tabula exports, temporary import files, shareable snapshots, completed/expired bulk batches, and expired AI token usage rows.';

    public function handle(
        ExportStatusManager $exports,
        ImportPreviewService $imports,
        SnapshotManager $snapshots,
        ?AiTokenBudgetManager $tokenBudgets = null,
    ): int {
        $prunedExports = $exports->pruneExpired();
        $prunedImports = $imports->pruneExpired();
        $prunedSnapshots = $snapshots->pruneExpired();
        $prunedBatches = RunBulkActionJob::pruneBatches();
        $prunedTokenUsage = 0;

        if ($tokenBudgets !== null && ContainerConfig::string('tabula.ai.token_budgets.store', 'cache') === 'database') {
            $retentionDays = ContainerConfig::int('tabula.ai.token_budgets.stores.database.retention_days', 90, 0);
            $prunedTokenUsage = $tokenBudgets->driver('database')->pruneExpired($retentionDays, CarbonImmutable::now('UTC'));
        }

        $this->info(sprintf(
            'Pruned %d export(s), %d import artifact(s), %d snapshot(s), %d bulk batch(es), and %d AI token usage row(s).',
            $prunedExports,
            $prunedImports,
            $prunedSnapshots,
            $prunedBatches,
            $prunedTokenUsage,
        ));

        return self::SUCCESS;
    }
}
