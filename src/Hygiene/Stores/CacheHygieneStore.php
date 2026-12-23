<?php

declare(strict_types=1);

namespace Tabula\Hygiene\Stores;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Tabula\Contracts\HygieneStore;
use Tabula\Enums\HygieneSeverity;
use Tabula\Hygiene\DuplicateClusterData;
use Tabula\Hygiene\HygieneIssueData;
use Tabula\Hygiene\HygieneScanner;
use Tabula\Hygiene\HygieneSummaryData;
use Tabula\Support\ContainerConfig;

/**
 * Zero-migration cache-backed HygieneStore driver (default when hygiene is enabled).
 */
final class CacheHygieneStore implements HygieneStore
{
    public function __construct(
        private readonly ?string $cacheStore = null,
        private readonly ?int $ttlSeconds = null,
        private readonly string $prefix = 'tabula:hygiene',
    ) {}

    public function isServerBacked(): bool
    {
        return true;
    }

    public function getSummary(string $tableName, ?string $tenantScope): ?HygieneSummaryData
    {
        $raw = $this->cache()->get($this->key($tableName, $tenantScope, 'summary'));

        return is_array($raw) ? HygieneSummaryData::fromArray($raw) : null;
    }

    public function replaceIssues(
        string $tableName,
        ?string $tenantScope,
        array $issues,
        int $scannedRows,
        bool $truncated,
        CarbonImmutable $scannedAt,
    ): HygieneSummaryData {
        $deduped = [];

        foreach ($issues as $issue) {
            $deduped[$issue->rowId."\0".$issue->ruleKey] = $issue->toArray();
        }

        $cache = $this->cache();
        $ttl = $this->resolveTtlSeconds();
        $cache->put($this->key($tableName, $tenantScope, 'issues'), array_values($deduped), $ttl);
        $cache->put($this->key($tableName, $tenantScope, 'meta'), [
            'scanned_rows' => max(0, $scannedRows),
            'truncated' => $truncated,
            'last_scanned_at' => $scannedAt->utc()->toIso8601String(),
        ], $ttl);

        return $this->recomputeAndStoreSummary($tableName, $tenantScope);
    }

    public function replaceClusters(
        string $tableName,
        ?string $tenantScope,
        array $clusters,
        int $scannedRows,
        bool $truncated,
        CarbonImmutable $scannedAt,
    ): HygieneSummaryData {
        $existing = $this->loadClusterMap($tableName, $tenantScope);
        $next = [];

        foreach ($existing as $clusterKey => $cluster) {
            if ($cluster->isDismissed()) {
                $next[$clusterKey] = $cluster->toArray();
            }
        }

        foreach ($clusters as $cluster) {
            $prior = $existing[$cluster->clusterKey] ?? null;

            if ($prior !== null && $prior->isDismissed()) {
                $next[$cluster->clusterKey] = (new DuplicateClusterData(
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
                ))->toArray();
            } else {
                $next[$cluster->clusterKey] = (new DuplicateClusterData(
                    tableName: $tableName,
                    tenantScope: $tenantScope,
                    clusterKey: $cluster->clusterKey,
                    score: $cluster->score,
                    rowIds: $cluster->rowIds,
                    matchedRules: $cluster->matchedRules,
                    status: 'open',
                    scannedAt: $scannedAt->utc(),
                ))->toArray();
            }
        }

        $cache = $this->cache();
        $ttl = $this->resolveTtlSeconds();
        $cache->put($this->key($tableName, $tenantScope, 'clusters'), $next, $ttl);
        $cache->put($this->key($tableName, $tenantScope, 'meta'), [
            'scanned_rows' => max(0, $scannedRows),
            'truncated' => $truncated,
            'last_scanned_at' => $scannedAt->utc()->toIso8601String(),
        ], $ttl);

        return $this->recomputeAndStoreSummary($tableName, $tenantScope);
    }

    public function listIssues(
        string $tableName,
        ?string $tenantScope,
        ?HygieneSeverity $severity = null,
        ?string $ruleKey = null,
        int $page = 1,
        int $perPage = 20,
    ): array {
        $safePage = max(1, $page);
        $safePerPage = max(1, min(50, $perPage));
        $filtered = [];

        foreach ($this->loadIssues($tableName, $tenantScope) as $issue) {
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
        $items = [];

        foreach ($this->loadClusterMap($tableName, $tenantScope) as $cluster) {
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
        return $this->loadClusterMap($tableName, $tenantScope)[$clusterKey] ?? null;
    }

    public function dismissCluster(
        string $tableName,
        ?string $tenantScope,
        string $clusterKey,
        string $actorId,
        ?string $reason,
        CarbonImmutable $dismissedAt,
    ): ?DuplicateClusterData {
        $map = $this->loadClusterMap($tableName, $tenantScope);
        $cluster = $map[$clusterKey] ?? null;

        if ($cluster === null) {
            return null;
        }

        $updated = $cluster->withDismissal($actorId, $reason, $dismissedAt);
        $serialized = [];

        foreach ($map as $key => $entry) {
            $serialized[$key] = $key === $clusterKey ? $updated->toArray() : $entry->toArray();
        }

        $this->cache()->put($this->key($tableName, $tenantScope, 'clusters'), $serialized, $this->resolveTtlSeconds());
        $this->recomputeAndStoreSummary($tableName, $tenantScope);

        return $updated;
    }

    public function restoreCluster(
        string $tableName,
        ?string $tenantScope,
        string $clusterKey,
    ): ?DuplicateClusterData {
        $map = $this->loadClusterMap($tableName, $tenantScope);
        $cluster = $map[$clusterKey] ?? null;

        if ($cluster === null) {
            return null;
        }

        $updated = $cluster->restored();
        $serialized = [];

        foreach ($map as $key => $entry) {
            $serialized[$key] = $key === $clusterKey ? $updated->toArray() : $entry->toArray();
        }

        $this->cache()->put($this->key($tableName, $tenantScope, 'clusters'), $serialized, $this->resolveTtlSeconds());
        $this->recomputeAndStoreSummary($tableName, $tenantScope);

        return $updated;
    }

    public function listIssueRowIds(string $tableName, ?string $tenantScope): array
    {
        $ids = [];

        foreach ($this->loadIssues($tableName, $tenantScope) as $issue) {
            $ids[$issue->rowId] = true;
        }

        return array_map('strval', array_keys($ids));
    }

    public function listDuplicateRowIds(string $tableName, ?string $tenantScope): array
    {
        $ids = [];

        foreach ($this->loadClusterMap($tableName, $tenantScope) as $cluster) {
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
        $this->cache()->put(
            $this->scanStatusKey($scanId),
            $status,
            max(60, $ttlMinutes * 60),
        );
    }

    public function getScanStatus(string $scanId): ?array
    {
        $raw = $this->cache()->get($this->scanStatusKey($scanId));

        return is_array($raw) ? $raw : null;
    }

    public function prune(CarbonImmutable $olderThan): int
    {
        // Cache driver relies on TTL expiration for cleanup.
        return 0;
    }

    /**
     * @return list<HygieneIssueData>
     */
    private function loadIssues(string $tableName, ?string $tenantScope): array
    {
        $raw = $this->cache()->get($this->key($tableName, $tenantScope, 'issues'));

        if (! is_array($raw)) {
            return [];
        }

        $items = [];

        foreach ($raw as $entry) {
            if (is_array($entry)) {
                $items[] = HygieneIssueData::fromArray($entry);
            }
        }

        return $items;
    }

    /**
     * @return array<string, DuplicateClusterData>
     */
    private function loadClusterMap(string $tableName, ?string $tenantScope): array
    {
        $raw = $this->cache()->get($this->key($tableName, $tenantScope, 'clusters'));

        if (! is_array($raw)) {
            return [];
        }

        $map = [];

        foreach ($raw as $key => $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $cluster = DuplicateClusterData::fromArray($entry);
            $map[is_string($key) ? $key : $cluster->clusterKey] = $cluster;
        }

        return $map;
    }

    private function recomputeAndStoreSummary(string $tableName, ?string $tenantScope): HygieneSummaryData
    {
        $issues = $this->loadIssues($tableName, $tenantScope);
        $openClusters = 0;
        $uniqueDupRows = [];

        foreach ($this->loadClusterMap($tableName, $tenantScope) as $cluster) {
            if ($cluster->isDismissed()) {
                continue;
            }

            $openClusters++;

            foreach ($cluster->rowIds as $rowId) {
                $uniqueDupRows[$rowId] = true;
            }
        }

        $rawMeta = $this->cache()->get($this->key($tableName, $tenantScope, 'meta'));
        $scannedRows = is_array($rawMeta) ? max(0, (int) ($rawMeta['scanned_rows'] ?? 0)) : 0;
        $truncated = is_array($rawMeta) && (bool) ($rawMeta['truncated'] ?? false);
        $lastScannedAt = is_array($rawMeta) && is_string($rawMeta['last_scanned_at'] ?? null)
            ? CarbonImmutable::parse($rawMeta['last_scanned_at'], 'UTC')
            : CarbonImmutable::now('UTC');

        $summary = HygieneScanner::buildSummaryFromIssues(
            issues: $issues,
            scannedRows: $scannedRows,
            truncated: $truncated,
            scannedAt: $lastScannedAt,
            duplicateClustersCount: $openClusters,
            duplicateRowsCount: count($uniqueDupRows),
        );

        $this->cache()->put($this->key($tableName, $tenantScope, 'summary'), $summary->toArray(), $this->resolveTtlSeconds());

        return $summary;
    }

    private function resolveTtlSeconds(): int
    {
        if ($this->ttlSeconds !== null && $this->ttlSeconds > 0) {
            return $this->ttlSeconds;
        }

        return max(60, ContainerConfig::int('tabula.hygiene.cache_ttl_seconds', 300, 60));
    }

    private function cache(): CacheRepository
    {
        $configuredStore = $this->cacheStore ?? ContainerConfig::nullableString('tabula.hygiene.cache_store');

        return ContainerConfig::cacheStore($configuredStore, 'tabula.cache.store');
    }

    private function key(string $tableName, ?string $tenantScope, string $suffix): string
    {
        $scopeToken = $tenantScope === null ? '__tabula_null__' : 't:'.$tenantScope;
        $hash = hash('sha256', $tableName."\0".$scopeToken);

        return "{$this->prefix}:{$hash}:{$suffix}";
    }

    private function scanStatusKey(string $scanId): string
    {
        return "{$this->prefix}:scan:".hash('sha256', $scanId);
    }
}
