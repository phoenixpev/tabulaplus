<?php

declare(strict_types=1);

namespace Tabula\Hygiene\Stores;

use Carbon\CarbonImmutable;
use Tabula\Contracts\HygieneStore;
use Tabula\Enums\HygieneSeverity;
use Tabula\Hygiene\DuplicateClusterData;
use Tabula\Hygiene\HygieneIssueData;
use Tabula\Hygiene\HygieneScanner;
use Tabula\Hygiene\HygieneSummaryData;

/**
 * In-memory HygieneStore driver intended for automated tests and isolated evaluations.
 */
final class ArrayHygieneStore implements HygieneStore
{
    /** @var array<string, list<HygieneIssueData>> */
    private array $issues = [];

    /** @var array<string, array<string, DuplicateClusterData>> */
    private array $clusters = [];

    /** @var array<string, array{scanned_rows: int, truncated: bool, last_scanned_at: CarbonImmutable}> */
    private array $meta = [];

    /** @var array<string, array<string, mixed>> */
    private array $scanStatuses = [];

    public function isServerBacked(): bool
    {
        return true;
    }

    public function clear(): void
    {
        $this->issues = [];
        $this->clusters = [];
        $this->meta = [];
        $this->scanStatuses = [];
    }

    public function getSummary(string $tableName, ?string $tenantScope): ?HygieneSummaryData
    {
        $scopeKey = $this->scopeKey($tableName, $tenantScope);

        if (! isset($this->meta[$scopeKey]) && ! isset($this->issues[$scopeKey]) && ! isset($this->clusters[$scopeKey])) {
            return null;
        }

        return $this->recomputeSummary($scopeKey);
    }

    public function replaceIssues(
        string $tableName,
        ?string $tenantScope,
        array $issues,
        int $scannedRows,
        bool $truncated,
        CarbonImmutable $scannedAt,
    ): HygieneSummaryData {
        $scopeKey = $this->scopeKey($tableName, $tenantScope);
        $deduped = [];

        foreach ($issues as $issue) {
            $deduped[$issue->rowId."\0".$issue->ruleKey] = $issue;
        }

        $this->issues[$scopeKey] = array_values($deduped);
        $this->meta[$scopeKey] = [
            'scanned_rows' => max(0, $scannedRows),
            'truncated' => $truncated,
            'last_scanned_at' => $scannedAt->utc(),
        ];

        return $this->recomputeSummary($scopeKey);
    }

    public function replaceClusters(
        string $tableName,
        ?string $tenantScope,
        array $clusters,
        int $scannedRows,
        bool $truncated,
        CarbonImmutable $scannedAt,
    ): HygieneSummaryData {
        $scopeKey = $this->scopeKey($tableName, $tenantScope);
        $existing = $this->clusters[$scopeKey] ?? [];
        $next = [];

        // Preserve dismissed clusters across rescans so user dismissals are never lost.
        foreach ($existing as $key => $cluster) {
            if ($cluster->isDismissed()) {
                $next[$key] = $cluster;
            }
        }

        foreach ($clusters as $cluster) {
            $prior = $existing[$cluster->clusterKey] ?? null;

            if ($prior !== null && $prior->isDismissed()) {
                $next[$cluster->clusterKey] = new DuplicateClusterData(
                    tableName: $tableName,
                    tenantScope: $tenantScope,
                    clusterKey: $cluster->clusterKey,
                    score: $cluster->score,
                    rowIds: $cluster->rowIds,
                    matchedRules: $cluster->matchedRules,
                    status: 'dismissed',
                    dismissedBy: $prior->dismissedBy,
                    dismissReason: $prior->dismissReason,
                    dismissedAt: $prior->dismissedAt,
                    scannedAt: $scannedAt->utc(),
                );
            } else {
                $next[$cluster->clusterKey] = new DuplicateClusterData(
                    tableName: $tableName,
                    tenantScope: $tenantScope,
                    clusterKey: $cluster->clusterKey,
                    score: $cluster->score,
                    rowIds: $cluster->rowIds,
                    matchedRules: $cluster->matchedRules,
                    status: 'open',
                    scannedAt: $scannedAt->utc(),
                );
            }
        }

        $this->clusters[$scopeKey] = $next;
        $this->meta[$scopeKey] = [
            'scanned_rows' => max(0, $scannedRows),
            'truncated' => $truncated,
            'last_scanned_at' => $scannedAt->utc(),
        ];

        return $this->recomputeSummary($scopeKey);
    }

    public function listIssues(
        string $tableName,
        ?string $tenantScope,
        ?HygieneSeverity $severity = null,
        ?string $ruleKey = null,
        int $page = 1,
        int $perPage = 20,
    ): array {
        $scopeKey = $this->scopeKey($tableName, $tenantScope);
        $safePage = max(1, $page);
        $safePerPage = max(1, min(50, $perPage));
        $filtered = [];

        foreach ($this->issues[$scopeKey] ?? [] as $issue) {
            if ($severity !== null && $issue->severity !== $severity) {
                continue;
            }

            if ($ruleKey !== null && $ruleKey !== '' && $issue->ruleKey !== $ruleKey) {
                continue;
            }

            $filtered[] = $issue;
        }

        usort($filtered, static function (HygieneIssueData $a, HygieneIssueData $b): int {
            $sev = $b->severity->rank() <=> $a->severity->rank();

            if ($sev !== 0) {
                return $sev;
            }

            $row = strcmp($a->rowId, $b->rowId);

            return $row !== 0 ? $row : strcmp($a->ruleKey, $b->ruleKey);
        });

        $total = count($filtered);
        $offset = ($safePage - 1) * $safePerPage;
        $slice = array_slice($filtered, $offset, $safePerPage);

        return [
            'data' => $slice,
            'total' => $total,
            'current_page' => $safePage,
            'per_page' => $safePerPage,
            'has_more' => ($offset + count($slice)) < $total,
        ];
    }

    public function listClusters(
        string $tableName,
        ?string $tenantScope,
        bool $includeDismissed = false,
        int $limit = 50,
    ): array {
        $scopeKey = $this->scopeKey($tableName, $tenantScope);
        $items = [];

        foreach ($this->clusters[$scopeKey] ?? [] as $cluster) {
            if (! $includeDismissed && $cluster->isDismissed()) {
                continue;
            }

            $items[] = $cluster;
        }

        usort($items, static function (DuplicateClusterData $a, DuplicateClusterData $b): int {
            $cmp = $b->score <=> $a->score;

            return $cmp !== 0 ? $cmp : strcmp($a->clusterKey, $b->clusterKey);
        });

        return array_slice($items, 0, max(1, $limit));
    }

    public function findCluster(string $tableName, ?string $tenantScope, string $clusterKey): ?DuplicateClusterData
    {
        $scopeKey = $this->scopeKey($tableName, $tenantScope);

        return $this->clusters[$scopeKey][$clusterKey] ?? null;
    }

    public function dismissCluster(
        string $tableName,
        ?string $tenantScope,
        string $clusterKey,
        string $actorId,
        ?string $reason,
        CarbonImmutable $dismissedAt,
    ): ?DuplicateClusterData {
        $scopeKey = $this->scopeKey($tableName, $tenantScope);
        $cluster = $this->clusters[$scopeKey][$clusterKey] ?? null;

        if ($cluster === null) {
            return null;
        }

        $updated = $cluster->withDismissal($actorId, $reason, $dismissedAt);
        $this->clusters[$scopeKey][$clusterKey] = $updated;

        return $updated;
    }

    public function restoreCluster(
        string $tableName,
        ?string $tenantScope,
        string $clusterKey,
    ): ?DuplicateClusterData {
        $scopeKey = $this->scopeKey($tableName, $tenantScope);
        $cluster = $this->clusters[$scopeKey][$clusterKey] ?? null;

        if ($cluster === null) {
            return null;
        }

        $updated = $cluster->restored();
        $this->clusters[$scopeKey][$clusterKey] = $updated;

        return $updated;
    }

    public function listIssueRowIds(string $tableName, ?string $tenantScope): array
    {
        $scopeKey = $this->scopeKey($tableName, $tenantScope);
        $ids = [];

        foreach ($this->issues[$scopeKey] ?? [] as $issue) {
            $ids[$issue->rowId] = true;
        }

        return array_map('strval', array_keys($ids));
    }

    public function listDuplicateRowIds(string $tableName, ?string $tenantScope): array
    {
        $scopeKey = $this->scopeKey($tableName, $tenantScope);
        $ids = [];

        foreach ($this->clusters[$scopeKey] ?? [] as $cluster) {
            if ($cluster->isDismissed()) {
                continue;
            }

            foreach ($cluster->rowIds as $rowId) {
                $ids[$rowId] = true;
            }
        }

        return array_map('strval', array_keys($ids));
    }

    public function putScanStatus(string $scanId, array $status, int $ttlMinutes = 60): void
    {
        $this->scanStatuses[$scanId] = $status;
    }

    public function getScanStatus(string $scanId): ?array
    {
        return $this->scanStatuses[$scanId] ?? null;
    }

    public function prune(CarbonImmutable $olderThan): int
    {
        $cutoff = $olderThan->utc();
        $deleted = 0;

        foreach ($this->issues as $scopeKey => $list) {
            $kept = [];

            foreach ($list as $issue) {
                if ($issue->scannedAt->lt($cutoff)) {
                    $deleted++;
                } else {
                    $kept[] = $issue;
                }
            }

            $this->issues[$scopeKey] = $kept;
        }

        foreach ($this->clusters as $scopeKey => $map) {
            foreach ($map as $clusterKey => $cluster) {
                if ($cluster->scannedAt !== null && $cluster->scannedAt->lt($cutoff)) {
                    unset($this->clusters[$scopeKey][$clusterKey]);
                    $deleted++;
                }
            }
        }

        return $deleted;
    }

    private function scopeKey(string $tableName, ?string $tenantScope): string
    {
        return $tableName."\0".($tenantScope === null ? '__tabula_null__' : 't:'.$tenantScope);
    }

    private function recomputeSummary(string $scopeKey): HygieneSummaryData
    {
        $issues = $this->issues[$scopeKey] ?? [];
        $openClusters = 0;
        $uniqueDupRows = [];

        foreach ($this->clusters[$scopeKey] ?? [] as $cluster) {
            if ($cluster->isDismissed()) {
                continue;
            }

            $openClusters++;

            foreach ($cluster->rowIds as $rowId) {
                $uniqueDupRows[$rowId] = true;
            }
        }

        $meta = $this->meta[$scopeKey] ?? null;

        return HygieneScanner::buildSummaryFromIssues(
            issues: $issues,
            scannedRows: $meta['scanned_rows'] ?? 0,
            truncated: $meta['truncated'] ?? false,
            scannedAt: $meta['last_scanned_at'] ?? CarbonImmutable::now('UTC'),
            duplicateClustersCount: $openClusters,
            duplicateRowsCount: count($uniqueDupRows),
        );
    }
}
