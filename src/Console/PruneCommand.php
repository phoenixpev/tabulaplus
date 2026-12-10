<?php

declare(strict_types=1);

namespace Tabula\Console;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Container\Container;
use Tabula\Ai\TokenBudgets\AiTokenBudgetManager;
use Tabula\Alerts\AlertManager;
use Tabula\Approvals\ApprovalManager;
use Tabula\Approvals\Stores\DatabaseApprovalStore;
use Tabula\Comments\CommentManager;
use Tabula\Comments\Stores\DatabaseCommentStore;
use Tabula\Exports\ExportStatusManager;
use Tabula\Exports\Governance\ExportApprovalManager;
use Tabula\Exports\Governance\ExportAuditLogger;
use Tabula\Exports\Governance\ExportQuotaManager;
use Tabula\FrozenSnapshots\FrozenSnapshotManager;
use Tabula\History\ChangeHistoryManager;
use Tabula\Imports\ImportPreviewService;
use Tabula\Imports\Ingestion\FilesystemDiskIngestionSource;
use Tabula\Imports\Ingestion\ImportIngestionManager;
use Tabula\Imports\Profiles\ImportMappingProfileManager;
use Tabula\Imports\Profiles\Stores\CacheImportMappingProfileStore;
use Tabula\Jobs\RunBulkActionJob;
use Tabula\Security\BreakGlass\PiiRevealAuditManager;
use Tabula\Snapshots\SnapshotManager;
use Tabula\Support\ContainerConfig;
use Throwable;

/**
 * Cleans up expired exports, temporary import uploads/error reports, expired shareable snapshots, completed/expired bulk batches, aged alert run logs, export governance artifacts, aged terminal approval requests, and expired AI token usage rows.
 */
final class PruneCommand extends Command
{
    protected $signature = 'tabula:prune';

    protected $description = 'Prune expired Tabula exports, temporary import files, shareable snapshots, completed/expired bulk batches, aged alert runs, export governance artifacts, aged approval requests, and expired AI token usage rows.';

    public function handle(
        ExportStatusManager $exports,
        ImportPreviewService $imports,
        SnapshotManager $snapshots,
        ExportApprovalManager $exportApprovals,
        ExportQuotaManager $quotas,
        ExportAuditLogger $audits,
        ApprovalManager $approvalManager,
        ?AlertManager $alerts = null,
        ?AiTokenBudgetManager $tokenBudgets = null,
        ?ChangeHistoryManager $changeHistory = null,
        ?FrozenSnapshotManager $frozenSnapshots = null,
        ?PiiRevealAuditManager $piiRevealAudits = null,
        ?CommentManager $comments = null,
        ?ImportMappingProfileManager $profileManager = null,
        ?ImportIngestionManager $ingestionManager = null,
    ): int {
        $prunedExportApprovals = $exportApprovals->pruneExpired();
        $prunedExports = $exports->pruneExpired();
        $prunedImports = $imports->pruneExpired();
        $prunedSnapshots = $snapshots->pruneExpired();
        $prunedBatches = RunBulkActionJob::pruneBatches();
        $prunedQuotaEvents = $quotas->pruneExpired();
        $prunedAuditRows = $audits->pruneConfiguredRetention();
        $prunedBreakGlassAudits = $piiRevealAudits?->pruneConfiguredRetention() ?? 0;
        $prunedAlertRuns = $alerts?->pruneRuns() ?? 0;
        $prunedWorkflowApprovals = $this->pruneApprovals($approvalManager);
        $prunedComments = $this->pruneComments($comments);
        $prunedTokenUsage = 0;
        $prunedChangeHistory = $changeHistory?->pruneConfiguredRetention() ?? 0;

        if ($tokenBudgets !== null && ContainerConfig::string('tabula.ai.token_budgets.store', 'cache') === 'database') {
            $retentionDays = ContainerConfig::int('tabula.ai.token_budgets.stores.database.retention_days', 90, 0);
            $prunedTokenUsage = $tokenBudgets->driver('database')->pruneExpired($retentionDays, CarbonImmutable::now('UTC'));
        }

        $prunedFrozenSnapshots = $this->pruneFrozenSnapshots($frozenSnapshots);
        $prunedImportProfiles = $this->pruneImportProfiles($profileManager);
        $prunedIngestionArtifacts = $this->pruneIngestionArtifacts($ingestionManager);

        $message = sprintf(
            'Pruned %d export(s), %d import artifact(s), %d snapshot(s), %d bulk batch(es), %d alert run(s), %d approval request(s), and %d AI token usage row(s).',
            $prunedExports,
            $prunedImports,
            $prunedSnapshots,
            $prunedBatches,
            $prunedAlertRuns,
            $prunedWorkflowApprovals,
            $prunedTokenUsage,
        );

        if ($prunedExportApprovals > 0 || $prunedQuotaEvents > 0 || $prunedAuditRows > 0) {
            $message .= sprintf(
                ' Governance: %d approval(s), %d quota event(s), %d audit record(s).',
                $prunedExportApprovals,
                $prunedQuotaEvents,
                $prunedAuditRows,
            );
        }

        if ($prunedChangeHistory > 0) {
            $message .= sprintf(' Change history: %d record(s).', $prunedChangeHistory);
        }

        if ($prunedFrozenSnapshots > 0) {
            $message .= sprintf(' Frozen snapshots: %d pruned.', $prunedFrozenSnapshots);
        }

        if ($prunedBreakGlassAudits > 0) {
            $message .= sprintf(' Break-glass: %d audit record(s).', $prunedBreakGlassAudits);
        }

        if ($prunedComments > 0) {
            $message .= sprintf(' Comments: %d soft-deleted comment(s).', $prunedComments);
        }

        if ($prunedImportProfiles > 0 || $prunedIngestionArtifacts > 0) {
            $message .= sprintf(
                ' Import automation: %d mapping profile(s), %d ingestion artifact(s).',
                $prunedImportProfiles,
                $prunedIngestionArtifacts,
            );
        }

        $this->info($message);

        return self::SUCCESS;
    }

    private function pruneImportProfiles(?ImportMappingProfileManager $profileManager): int
    {
        if ($profileManager === null || ! Container::getInstance()->bound('cache')) {
            return 0;
        }

        try {
            $store = $profileManager->driver('cache');

            return $store instanceof CacheImportMappingProfileStore ? $store->pruneExpired() : 0;
        } catch (Throwable) {
            return 0;
        }
    }

    private function pruneIngestionArtifacts(?ImportIngestionManager $ingestionManager): int
    {
        $retentionDays = ContainerConfig::get('tabula.imports.ingestion.retention_days');

        if ($ingestionManager === null || $retentionDays === null || ! is_numeric($retentionDays) || (int) $retentionDays < 1) {
            return 0;
        }

        $days = (int) $retentionDays;
        $now = CarbonImmutable::now('UTC');
        $pruned = 0;
        $seenTargets = [];

        foreach ($ingestionManager->collectPipelines() as $pipeline) {
            $config = $pipeline->getConfig();
            $source = $ingestionManager->resolveForConfig($config);

            if (! $source instanceof FilesystemDiskIngestionSource) {
                continue;
            }

            $diskKey = $config->getDisk() ?? ContainerConfig::string('tabula.imports.disk', 'local');
            $targetKey = "{$diskKey}\0{$config->getProcessed()}\0{$config->getFailed()}";

            if (isset($seenTargets[$targetKey])) {
                continue;
            }

            $seenTargets[$targetKey] = true;
            $pruned += $source->pruneAgedArtifacts($config, $days, $now);
        }

        return $pruned;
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

    private function pruneFrozenSnapshots(?FrozenSnapshotManager $frozenSnapshots): int
    {
        if ($frozenSnapshots === null) {
            return 0;
        }

        $driver = ContainerConfig::string('tabula.frozen_snapshots.driver', 'null');

        if (strtolower(trim($driver)) === 'null') {
            return 0;
        }

        $store = $frozenSnapshots->store($driver);

        if (! $store->isServerBacked()) {
            return 0;
        }

        $now = CarbonImmutable::now('UTC');
        $failedTtlHours = ContainerConfig::int('tabula.frozen_snapshots.failed_capture_ttl_hours', 24, 1);
        $failedCutoff = $now->subHours($failedTtlHours);

        $prunedRecords = $store->pruneUnlocked($now, $failedCutoff);

        foreach ($prunedRecords as $record) {
            try {
                $blobDriver = $record->storageDisk === 'array' ? 'array' : null;
                $blobDisk = $record->storageDisk !== 'array' && $record->storageDisk !== ''
                    ? $record->storageDisk
                    : null;
                $frozenSnapshots->blobs($blobDriver, $blobDisk)->delete($record->storagePath);
            } catch (Throwable) {
            }
        }

        return count($prunedRecords);
    }

    private function pruneComments(?CommentManager $comments): int
    {
        if ($comments === null) {
            return 0;
        }

        $retentionDays = ContainerConfig::get('tabula.comments.prune_deleted_after_days');

        if ($retentionDays === null || ! is_numeric($retentionDays) || (int) $retentionDays < 1) {
            return 0;
        }

        $cutoff = CarbonImmutable::now('UTC')->subDays((int) $retentionDays);
        $store = $comments->driver();

        if ($store instanceof DatabaseCommentStore) {
            return $store->commentsTableExists() ? $store->pruneDeletedBefore($cutoff) : 0;
        }

        $pruned = $store->pruneDeletedBefore($cutoff);
        $databaseStore = $comments->driver('database');

        if ($databaseStore instanceof DatabaseCommentStore && $databaseStore->commentsTableExists()) {
            $pruned += $databaseStore->pruneDeletedBefore($cutoff);
        }

        return $pruned;
    }
}
