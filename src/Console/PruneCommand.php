<?php

declare(strict_types=1);

namespace Tabula\Console;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Container\Container;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tabula\Ai\TokenBudgets\AiTokenBudgetManager;
use Tabula\Alerts\AlertManager;
use Tabula\Approvals\ApprovalManager;
use Tabula\Approvals\Stores\DatabaseApprovalStore;
use Tabula\Automations\RowTriggers\RowTriggerManager;
use Tabula\Automations\RowTriggers\Stores\DatabaseRowTriggerStore;
use Tabula\Comments\CommentManager;
use Tabula\Comments\Stores\DatabaseCommentStore;
use Tabula\Exports\ExportStatusManager;
use Tabula\Exports\Governance\ExportApprovalManager;
use Tabula\Exports\Governance\ExportAuditLogger;
use Tabula\Exports\Governance\ExportQuotaManager;
use Tabula\Feeds\FeedTokenManager;
use Tabula\Feeds\Stores\DatabaseFeedTokenStore;
use Tabula\FrozenSnapshots\FrozenSnapshotManager;
use Tabula\History\ChangeHistoryManager;
use Tabula\Hygiene\HygieneManager;
use Tabula\Hygiene\Stores\DatabaseHygieneStore;
use Tabula\Imports\ImportPreviewService;
use Tabula\Imports\Ingestion\FilesystemDiskIngestionSource;
use Tabula\Imports\Ingestion\ImportIngestionManager;
use Tabula\Imports\Profiles\ImportMappingProfileManager;
use Tabula\Imports\Profiles\Stores\CacheImportMappingProfileStore;
use Tabula\Jobs\RunBulkActionJob;
use Tabula\Portals\PartnerPortalManager;
use Tabula\Portals\Stores\DatabasePartnerPortalStore;
use Tabula\Security\BreakGlass\PiiRevealAuditManager;
use Tabula\Snapshots\SnapshotManager;
use Tabula\Support\ContainerConfig;
use Throwable;

/**
 * Cleans up expired exports, temporary import uploads/error reports, expired shareable snapshots, completed/expired bulk batches, aged alert run logs, export governance artifacts, aged terminal approval requests, expired AI token usage rows, feeds, partner portals/sessions, trigger runs, and hygiene records.
 */
final class PruneCommand extends Command
{
    protected $signature = 'tabula:prune {--dry-run : Report how many records would be pruned without deleting them}';

    protected $description = 'Prune expired Tabula exports, temporary import files, shareable snapshots, completed/expired bulk batches, aged alert runs, export governance artifacts, aged approval requests, expired AI token usage rows, feeds, partner portals, trigger runs, and hygiene records.';

    /** @var array<string, string> */
    private array $dryRunSkippedTargets = [];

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
        ?FeedTokenManager $feeds = null,
        ?PartnerPortalManager $portals = null,
        ?RowTriggerManager $rowTriggers = null,
        ?HygieneManager $hygiene = null,
    ): int {
        $dryRun = (bool) $this->option('dry-run');
        $this->dryRunSkippedTargets = [];

        if ($dryRun) {
            $prunedFeeds = $this->pruneFeeds($feeds, dryRun: true);
            $prunedPortals = $this->prunePortals($portals, dryRun: true);
            $prunedTriggerRuns = $this->pruneRowTriggers($rowTriggers, dryRun: true);
            $prunedHygiene = $this->pruneHygiene($hygiene, dryRun: true);

            if ($this->dryRunSkippedTargets !== []) {
                $this->warn(sprintf(
                    'Dry run skipped non-database store counting for: %s (counts reflect database tables only).',
                    implode(', ', array_values($this->dryRunSkippedTargets)),
                ));
            }

            $feedSkipped = isset($this->dryRunSkippedTargets['feeds']);
            $portalsSkipped = isset($this->dryRunSkippedTargets['portals']);

            $feedsSummary = $feedSkipped && $prunedFeeds === 0
                ? 'feeds skipped (non-database store)'
                : ($feedSkipped ? "{$prunedFeeds} feed(s) (non-database store skipped)" : "{$prunedFeeds} feed(s)");
            $portalGrantsSummary = $portalsSkipped && $prunedPortals['grants'] === 0
                ? 'portal grants skipped (non-database store)'
                : ($portalsSkipped ? "{$prunedPortals['grants']} portal grant(s) (non-database store skipped)" : "{$prunedPortals['grants']} portal grant(s)");
            $portalSessionsSummary = $portalsSkipped && $prunedPortals['sessions'] === 0
                ? 'portal sessions skipped (non-database store)'
                : ($portalsSkipped ? "{$prunedPortals['sessions']} portal session(s) (non-database store skipped)" : "{$prunedPortals['sessions']} portal session(s)");

            $this->info(sprintf(
                'Dry run: would prune %s, %s, %s, %d trigger run(s), and %d hygiene record(s) (legacy prune targets skipped in dry-run mode).',
                $feedsSummary,
                $portalGrantsSummary,
                $portalSessionsSummary,
                $prunedTriggerRuns,
                $prunedHygiene,
            ));

            return self::SUCCESS;
        }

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
        $prunedFeeds = $this->pruneFeeds($feeds, dryRun: false);
        $prunedPortals = $this->prunePortals($portals, dryRun: false);
        $prunedTriggerRuns = $this->pruneRowTriggers($rowTriggers, dryRun: false);
        $prunedHygiene = $this->pruneHygiene($hygiene, dryRun: false);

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

        if ($prunedFeeds > 0 || $prunedPortals['grants'] > 0 || $prunedPortals['sessions'] > 0) {
            $message .= sprintf(
                ' External access: %d feed(s), %d portal grant(s), %d portal session(s).',
                $prunedFeeds,
                $prunedPortals['grants'],
                $prunedPortals['sessions'],
            );
        }

        if ($prunedTriggerRuns > 0 || $prunedHygiene > 0) {
            $message .= sprintf(
                ' Automations & hygiene: %d trigger run(s), %d hygiene record(s).',
                $prunedTriggerRuns,
                $prunedHygiene,
            );
        }

        $this->info($message);

        return self::SUCCESS;
    }

    private function pruneFeeds(?FeedTokenManager $feeds, bool $dryRun): int
    {
        if ($feeds === null) {
            return 0;
        }

        $pruneAfterDays = ContainerConfig::int('tabula.feeds.prune_after_days', 30, 1);
        $cutoff = CarbonImmutable::now('UTC')->subDays($pruneAfterDays);
        $store = $feeds->driver();
        $pruned = 0;

        if ($store instanceof DatabaseFeedTokenStore) {
            $connection = ContainerConfig::nullableString('tabula.feeds.drivers.database.connection');
            $table = ContainerConfig::string('tabula.feeds.drivers.database.table', 'tabula_data_feeds');

            if (! Schema::connection($connection)->hasTable($table)) {
                return 0;
            }

            return $dryRun
                ? $this->countExpiredFeeds($connection, $table, $cutoff)
                : $store->pruneExpired($cutoff);
        }

        if ($dryRun && $store->isServerBacked()) {
            $driver = ContainerConfig::string('tabula.feeds.driver', 'cache');
            $this->dryRunSkippedTargets['feeds'] = "feeds (store [{$driver}])";
        } elseif (! $dryRun && $store->isServerBacked()) {
            $pruned += $store->pruneExpired($cutoff);
        }

        $databaseStore = $feeds->driver('database');

        if ($databaseStore instanceof DatabaseFeedTokenStore && $databaseStore !== $store) {
            $connection = ContainerConfig::nullableString('tabula.feeds.drivers.database.connection');
            $table = ContainerConfig::string('tabula.feeds.drivers.database.table', 'tabula_data_feeds');

            if (Schema::connection($connection)->hasTable($table)) {
                $pruned += $dryRun
                    ? $this->countExpiredFeeds($connection, $table, $cutoff)
                    : $databaseStore->pruneExpired($cutoff);
            }
        }

        return $pruned;
    }

    private function countExpiredFeeds(?string $connection, string $table, CarbonImmutable $cutoff): int
    {
        $cutoffSql = $cutoff->utc()->toDateTimeString();

        return DB::connection($connection)->table($table)
            ->where(static function (Builder $query) use ($cutoffSql): void {
                $query->where(static function (Builder $revoked) use ($cutoffSql): void {
                    $revoked->whereNotNull('revoked_at')->where('revoked_at', '<=', $cutoffSql);
                })->orWhere('expires_at', '<=', $cutoffSql);
            })
            ->count();
    }

    /**
     * @return array{grants: int, sessions: int}
     */
    private function prunePortals(?PartnerPortalManager $portals, bool $dryRun): array
    {
        if ($portals === null) {
            return ['grants' => 0, 'sessions' => 0];
        }

        $now = CarbonImmutable::now('UTC');
        $pruneAfterDays = ContainerConfig::int('tabula.partner_portals.prune_after_days', 30, 1);
        $grantCutoff = $now->subDays($pruneAfterDays);
        $sessionCutoff = $now;
        $store = $portals->driver();

        if ($store instanceof DatabasePartnerPortalStore) {
            return $this->pruneDatabasePortals($store, $grantCutoff, $sessionCutoff, $dryRun);
        }

        $result = ['grants' => 0, 'sessions' => 0];

        if ($dryRun && $store->isServerBacked()) {
            $driver = ContainerConfig::string('tabula.partner_portals.driver', 'cache');
            $this->dryRunSkippedTargets['portals'] = "partner portals (store [{$driver}])";
        } elseif (! $dryRun && $store->isServerBacked()) {
            $result = $store->prune($grantCutoff, $sessionCutoff);
        }

        $databaseStore = $portals->driver('database');

        if ($databaseStore instanceof DatabasePartnerPortalStore && $databaseStore !== $store) {
            $dbResult = $this->pruneDatabasePortals($databaseStore, $grantCutoff, $sessionCutoff, $dryRun);
            $result['grants'] += $dbResult['grants'];
            $result['sessions'] += $dbResult['sessions'];
        }

        return $result;
    }

    /**
     * @return array{grants: int, sessions: int}
     */
    private function pruneDatabasePortals(
        DatabasePartnerPortalStore $store,
        CarbonImmutable $grantCutoff,
        CarbonImmutable $sessionCutoff,
        bool $dryRun,
    ): array {
        $schema = Schema::connection($store->getConnectionName());
        $grantsTable = $store->getGrantsTable();
        $sessionsTable = $store->getSessionsTable();

        if (! $schema->hasTable($grantsTable) || ! $schema->hasTable($sessionsTable)) {
            return ['grants' => 0, 'sessions' => 0];
        }

        if (! $dryRun) {
            return $store->prune($grantCutoff, $sessionCutoff);
        }

        $db = DB::connection($store->getConnectionName());
        $grantCutoffSql = $grantCutoff->utc()->format('Y-m-d H:i:s');
        $sessionCutoffSql = $sessionCutoff->utc()->format('Y-m-d H:i:s');

        $grantIds = array_map(
            static fn (mixed $id): string => (string) $id,
            $db->table($grantsTable)
                ->where(static function (Builder $query) use ($grantCutoffSql): void {
                    $query->where('expires_at', '<=', $grantCutoffSql)
                        ->orWhere(static function (Builder $revoked) use ($grantCutoffSql): void {
                            $revoked->whereNotNull('revoked_at')->where('revoked_at', '<=', $grantCutoffSql);
                        });
                })
                ->pluck('id')
                ->all(),
        );

        $sessionCount = $db->table($sessionsTable)
            ->where(static function (Builder $query) use ($sessionCutoffSql, $grantIds): void {
                $query->where('expires_at', '<=', $sessionCutoffSql)
                    ->orWhere(static function (Builder $revoked) use ($sessionCutoffSql): void {
                        $revoked->whereNotNull('revoked_at')->where('revoked_at', '<=', $sessionCutoffSql);
                    });

                if ($grantIds !== []) {
                    $query->orWhereIn('grant_id', $grantIds);
                }
            })
            ->count();

        return [
            'grants' => count($grantIds),
            'sessions' => $sessionCount,
        ];
    }

    private function pruneRowTriggers(?RowTriggerManager $rowTriggers, bool $dryRun): int
    {
        if ($rowTriggers === null) {
            return 0;
        }

        $retentionDays = ContainerConfig::int('tabula.row_triggers.run_history_retention_days', 30, 1);
        $cutoff = CarbonImmutable::now('UTC')->subDays($retentionDays);
        $store = $rowTriggers->store();

        if ($store instanceof DatabaseRowTriggerStore) {
            $connection = ContainerConfig::nullableString('tabula.row_triggers.drivers.database.connection');
            $runsTable = ContainerConfig::string('tabula.row_triggers.drivers.database.runs_table', 'tabula_trigger_runs');

            if (! Schema::connection($connection)->hasTable($runsTable)) {
                return 0;
            }

            return $dryRun
                ? DB::connection($connection)->table($runsTable)->where('executed_at', '<', $cutoff->utc()->toDateTimeString())->count()
                : $store->pruneRuns($cutoff);
        }

        $pruned = 0;

        if (! $dryRun && $store->isServerBacked()) {
            $pruned += $store->pruneRuns($cutoff);
        }

        $databaseStore = $rowTriggers->store('database');

        if ($databaseStore instanceof DatabaseRowTriggerStore && $databaseStore !== $store) {
            $connection = ContainerConfig::nullableString('tabula.row_triggers.drivers.database.connection');
            $runsTable = ContainerConfig::string('tabula.row_triggers.drivers.database.runs_table', 'tabula_trigger_runs');

            if (Schema::connection($connection)->hasTable($runsTable)) {
                $pruned += $dryRun
                    ? DB::connection($connection)->table($runsTable)->where('executed_at', '<', $cutoff->utc()->toDateTimeString())->count()
                    : $databaseStore->pruneRuns($cutoff);
            }
        }

        return $pruned;
    }

    private function pruneHygiene(?HygieneManager $hygiene, bool $dryRun): int
    {
        if ($hygiene === null) {
            return 0;
        }

        $retentionDays = ContainerConfig::int('tabula.hygiene.retention_days', 30, 1);
        $cutoff = CarbonImmutable::now('UTC')->subDays($retentionDays);
        $store = $hygiene->store();

        if ($store instanceof DatabaseHygieneStore) {
            return $dryRun
                ? $this->countAgedHygiene($store, $cutoff)
                : $store->prune($cutoff);
        }

        $pruned = 0;

        if (! $dryRun && $store->isServerBacked()) {
            $pruned += $store->prune($cutoff);
        }

        $databaseStore = $hygiene->store('database');

        if ($databaseStore instanceof DatabaseHygieneStore && $databaseStore !== $store) {
            $pruned += $dryRun
                ? $this->countAgedHygiene($databaseStore, $cutoff)
                : $databaseStore->prune($cutoff);
        }

        return $pruned;
    }

    private function countAgedHygiene(DatabaseHygieneStore $store, CarbonImmutable $cutoff): int
    {
        $cutoffSql = $cutoff->utc()->toDateTimeString();
        $schema = Schema::connection($store->getConnectionName());
        $db = DB::connection($store->getConnectionName());
        $count = 0;

        if ($schema->hasTable($store->getIssuesTable())) {
            $count += $db->table($store->getIssuesTable())->where('scanned_at', '<', $cutoffSql)->count();
        }

        if ($schema->hasTable($store->getClustersTable())) {
            $count += $db->table($store->getClustersTable())->where('scanned_at', '<', $cutoffSql)->count();
        }

        return $count;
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
