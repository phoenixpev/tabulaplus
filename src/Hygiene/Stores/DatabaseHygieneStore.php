<?php

declare(strict_types=1);

namespace Tabula\Hygiene\Stores;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tabula\Contracts\HygieneStore;
use Tabula\Enums\HygieneSeverity;
use Tabula\Hygiene\DuplicateClusterData;
use Tabula\Hygiene\HygieneIssueData;
use Tabula\Hygiene\HygieneSummaryData;
use Tabula\Support\ContainerConfig;

/**
 * Database-backed HygieneStore with explicit NULL tenant_scope match-and-update inside transactions for MySQL safety.
 */
final class DatabaseHygieneStore implements HygieneStore
{
    private const string EMPTY_SUMMARY_SENTINEL = '__empty__';

    private const int EMPTY_SUMMARY_TTL_SECONDS = 60;

    private readonly ?string $connection;

    private readonly string $issuesTable;

    private readonly string $clustersTable;

    private readonly ?string $cacheStore;

    public function __construct(
        ?string $connection = null,
        ?string $issuesTable = null,
        ?string $clustersTable = null,
        ?string $cacheStore = null,
        private readonly string $cachePrefix = 'tabula:hygiene:db',
    ) {
        $this->connection = $connection ?? ContainerConfig::nullableString('tabula.hygiene.drivers.database.connection');
        $this->issuesTable = ($issuesTable !== null && $issuesTable !== '')
            ? $issuesTable
            : ContainerConfig::string('tabula.hygiene.drivers.database.issues_table', 'tabula_hygiene_issues');
        $this->clustersTable = ($clustersTable !== null && $clustersTable !== '')
            ? $clustersTable
            : ContainerConfig::string('tabula.hygiene.drivers.database.clusters_table', 'tabula_duplicate_clusters');
        $this->cacheStore = $cacheStore;
    }

    public function isServerBacked(): bool
    {
        return true;
    }

    public function getConnectionName(): ?string
    {
        return $this->connection;
    }

    public function getIssuesTable(): string
    {
        return $this->issuesTable;
    }

    public function getClustersTable(): string
    {
        return $this->clustersTable;
    }

    public function getSummary(string $tableName, ?string $tenantScope): ?HygieneSummaryData
    {
        $cache = $this->optionalCache();
        $cacheKey = $this->cacheKey($tableName, $tenantScope, 'summary');

        if ($cache !== null) {
            $cached = $cache->get($cacheKey);

            if ($cached === self::EMPTY_SUMMARY_SENTINEL) {
                return null;
            }

            if (is_array($cached)) {
                return HygieneSummaryData::fromArray($cached);
            }
        }

        $summary = $this->computeSummaryFromDb($tableName, $tenantScope);

        if ($cache !== null) {
            if ($summary !== null) {
                $cache->put($cacheKey, $summary->toArray(), $this->resolveCacheTtlSeconds());
            } else {
                $cache->put($cacheKey, self::EMPTY_SUMMARY_SENTINEL, self::EMPTY_SUMMARY_TTL_SECONDS);
            }
        }

        return $summary;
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
            $deduped[$issue->rowId."\0".$issue->ruleKey] = $issue;
        }

        $scannedAtSql = $scannedAt->utc()->toDateTimeString();

        $this->withNullTenantLock($tableName, $tenantScope, 'issues', function () use (
            $tableName,
            $tenantScope,
            $deduped,
            $scannedAtSql,
        ): void {
            $this->db()->transaction(function () use ($tableName, $tenantScope, $deduped, $scannedAtSql): void {
                // MySQL treats NULL as distinct in UNIQUE indexes: always match via explicit whereNull/where inside transaction.
                $query = $this->db()->table($this->issuesTable)
                    ->where('table_name', $tableName);
                $this->applyTenantScope($query, $tenantScope);

                $existingRows = $query->orderBy('id')->lockForUpdate()->get();
                /** @var array<string, object> $existingByKey */
                $existingByKey = [];
                $deleteIds = [];

                foreach ($existingRows as $row) {
                    $key = ((string) $row->row_id)."\0".((string) $row->rule_key);

                    if (isset($existingByKey[$key])) {
                        $deleteIds[] = (string) $row->id;

                        continue;
                    }

                    $existingByKey[$key] = $row;
                }

                $toInsert = [];
                $touchIds = [];

                foreach ($deduped as $key => $issue) {
                    $payload = [
                        'severity' => $issue->severity->value,
                        'column_key' => $issue->columnKey,
                        'message' => $issue->message,
                        'scanned_at' => $scannedAtSql,
                    ];

                    if (isset($existingByKey[$key])) {
                        $existing = $existingByKey[$key];
                        $existingId = (string) $existing->id;
                        $changed = ((string) ($existing->severity ?? '')) !== $issue->severity->value
                            || ($existing->column_key ?? null) !== $issue->columnKey
                            || ((string) ($existing->message ?? '')) !== $issue->message;

                        if ($changed) {
                            $this->db()->table($this->issuesTable)
                                ->where('id', $existingId)
                                ->update($payload);
                        } else {
                            $touchIds[] = $existingId;
                        }

                        unset($existingByKey[$key]);
                    } else {
                        $toInsert[] = [
                            'id' => (string) Str::ulid(),
                            'table_name' => $tableName,
                            'tenant_scope' => $tenantScope,
                            'row_id' => $issue->rowId,
                            'rule_key' => $issue->ruleKey,
                            ...$payload,
                        ];
                    }
                }

                foreach ($existingByKey as $staleRow) {
                    $deleteIds[] = (string) $staleRow->id;
                }

                foreach (array_chunk($touchIds, 500) as $chunk) {
                    $this->db()->table($this->issuesTable)
                        ->whereIn('id', $chunk)
                        ->update(['scanned_at' => $scannedAtSql]);
                }

                foreach (array_chunk($deleteIds, 500) as $chunk) {
                    $this->db()->table($this->issuesTable)->whereIn('id', $chunk)->delete();
                }

                foreach (array_chunk($toInsert, 200) as $chunk) {
                    $this->db()->table($this->issuesTable)->insert($chunk);
                }
            });
        });

        $this->storeMeta($tableName, $tenantScope, $scannedRows, $truncated, $scannedAt);

        return $this->computeAndCacheSummary($tableName, $tenantScope, $scannedRows, $truncated, $scannedAt);
    }

    public function replaceClusters(
        string $tableName,
        ?string $tenantScope,
        array $clusters,
        int $scannedRows,
        bool $truncated,
        CarbonImmutable $scannedAt,
    ): HygieneSummaryData {
        $deduped = [];

        foreach ($clusters as $cluster) {
            $deduped[$cluster->clusterKey] = $cluster;
        }

        $scannedAtSql = $scannedAt->utc()->toDateTimeString();
        $nowSql = CarbonImmutable::now('UTC')->toDateTimeString();

        $this->withNullTenantLock($tableName, $tenantScope, 'clusters', function () use (
            $tableName,
            $tenantScope,
            $deduped,
            $scannedAtSql,
            $nowSql,
        ): void {
            $this->db()->transaction(function () use ($tableName, $tenantScope, $deduped, $scannedAtSql, $nowSql): void {
                // MySQL treats NULL as distinct in UNIQUE indexes: always match via explicit whereNull/where inside transaction.
                $query = $this->db()->table($this->clustersTable)
                    ->where('table_name', $tableName);
                $this->applyTenantScope($query, $tenantScope);

                $existingRows = $query->orderBy('created_at')->orderBy('id')->lockForUpdate()->get();
                /** @var array<string, object> $existingByKey */
                $existingByKey = [];
                $deleteIds = [];

                foreach ($existingRows as $row) {
                    $clusterKey = (string) $row->cluster_key;

                    if (isset($existingByKey[$clusterKey])) {
                        $deleteIds[] = (string) $row->id;

                        continue;
                    }

                    $existingByKey[$clusterKey] = $row;
                }

                $toInsert = [];
                $touchIds = [];
                $normalizeRules = static fn (array $rules): array => array_map(
                    static fn (mixed $rule): array => is_array($rule)
                        ? [
                            'key' => (string) ($rule['key'] ?? ''),
                            'label' => (string) ($rule['label'] ?? ''),
                            'score' => round((float) ($rule['score'] ?? 0.0), 4),
                        ]
                        : [],
                    $rules,
                );

                foreach ($deduped as $clusterKey => $cluster) {
                    $rowIdsJson = json_encode($cluster->rowIds, JSON_THROW_ON_ERROR);
                    $rulesJson = json_encode($cluster->matchedRules, JSON_THROW_ON_ERROR);
                    $score = number_format(round($cluster->score, 4), 4, '.', '');

                    if (isset($existingByKey[$clusterKey])) {
                        // Preserve status/dismissed_* columns on existing records across rescans.
                        $existing = $existingByKey[$clusterKey];
                        $existingId = (string) $existing->id;
                        $existingScore = number_format(round((float) ($existing->score ?? 0.0), 4), 4, '.', '');
                        $existingRowIds = array_map('strval', $this->decodeJsonList($existing->row_ids ?? null));
                        $existingRules = $normalizeRules($this->decodeJsonList($existing->matched_rules ?? null));
                        $targetRules = $normalizeRules($cluster->matchedRules);
                        $changed = $existingScore !== $score
                            || $existingRowIds !== $cluster->rowIds
                            || $existingRules !== $targetRules;

                        if ($changed) {
                            $this->db()->table($this->clustersTable)
                                ->where('id', $existingId)
                                ->update([
                                    'score' => $score,
                                    'row_ids' => $rowIdsJson,
                                    'matched_rules' => $rulesJson,
                                    'scanned_at' => $scannedAtSql,
                                    'updated_at' => $nowSql,
                                ]);
                        } else {
                            $touchIds[] = $existingId;
                        }

                        unset($existingByKey[$clusterKey]);
                    } else {
                        $toInsert[] = [
                            'id' => (string) Str::ulid(),
                            'table_name' => $tableName,
                            'tenant_scope' => $tenantScope,
                            'cluster_key' => $clusterKey,
                            'score' => $score,
                            'row_ids' => $rowIdsJson,
                            'matched_rules' => $rulesJson,
                            'status' => 'open',
                            'dismissed_by' => null,
                            'dismiss_reason' => null,
                            'dismissed_at' => null,
                            'scanned_at' => $scannedAtSql,
                            'created_at' => $nowSql,
                            'updated_at' => $nowSql,
                        ];
                    }
                }

                // Remove stale open clusters while keeping dismissed clusters until pruned.
                foreach ($existingByKey as $staleRow) {
                    if ((string) ($staleRow->status ?? 'open') !== 'dismissed') {
                        $deleteIds[] = (string) $staleRow->id;
                    }
                }

                foreach (array_chunk($touchIds, 500) as $chunk) {
                    $this->db()->table($this->clustersTable)
                        ->whereIn('id', $chunk)
                        ->update([
                            'scanned_at' => $scannedAtSql,
                            'updated_at' => $nowSql,
                        ]);
                }

                foreach (array_chunk($deleteIds, 500) as $chunk) {
                    $this->db()->table($this->clustersTable)->whereIn('id', $chunk)->delete();
                }

                foreach (array_chunk($toInsert, 200) as $chunk) {
                    $this->db()->table($this->clustersTable)->insert($chunk);
                }
            });
        });

        $this->storeMeta($tableName, $tenantScope, $scannedRows, $truncated, $scannedAt);

        return $this->computeAndCacheSummary($tableName, $tenantScope, $scannedRows, $truncated, $scannedAt);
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

        $query = $this->db()->table($this->issuesTable)
            ->where('table_name', $tableName);
        $this->applyTenantScope($query, $tenantScope);

        if ($severity !== null) {
            $query->where('severity', $severity->value);
        }

        if ($ruleKey !== null && $ruleKey !== '') {
            $query->where('rule_key', $ruleKey);
        }

        $total = (clone $query)->count();
        $offset = ($safePage - 1) * $safePerPage;

        $rows = $query
            ->orderByRaw("CASE severity WHEN 'error' THEN 3 WHEN 'warning' THEN 2 ELSE 1 END DESC")
            ->orderBy('row_id')
            ->orderBy('rule_key')
            ->offset($offset)
            ->limit($safePerPage)
            ->get();

        $items = [];

        foreach ($rows as $row) {
            $items[] = $this->hydrateIssue($row);
        }

        return [
            'data' => $items,
            'total' => $total,
            'current_page' => $safePage,
            'per_page' => $safePerPage,
            'has_more' => ($offset + count($items)) < $total,
        ];
    }

    public function listClusters(
        string $tableName,
        ?string $tenantScope,
        bool $includeDismissed = false,
        int $limit = 50,
    ): array {
        $query = $this->db()->table($this->clustersTable)
            ->where('table_name', $tableName);
        $this->applyTenantScope($query, $tenantScope);

        if (! $includeDismissed) {
            $query->where('status', 'open');
        }

        $rows = $query
            ->orderByDesc('score')
            ->orderBy('cluster_key')
            ->limit(max(1, $limit))
            ->get();

        $items = [];

        foreach ($rows as $row) {
            $items[] = $this->hydrateCluster($row);
        }

        return $items;
    }

    public function findCluster(string $tableName, ?string $tenantScope, string $clusterKey): ?DuplicateClusterData
    {
        $query = $this->db()->table($this->clustersTable)
            ->where('table_name', $tableName)
            ->where('cluster_key', $clusterKey);
        $this->applyTenantScope($query, $tenantScope);

        $row = $query->orderBy('id')->first();

        return $row !== null ? $this->hydrateCluster($row) : null;
    }

    public function dismissCluster(
        string $tableName,
        ?string $tenantScope,
        string $clusterKey,
        string $actorId,
        ?string $reason,
        CarbonImmutable $dismissedAt,
    ): ?DuplicateClusterData {
        $cleanReason = $reason !== null ? mb_substr(trim($reason), 0, 255) : null;
        $dismissedAtSql = $dismissedAt->utc()->toDateTimeString();
        $nowSql = CarbonImmutable::now('UTC')->toDateTimeString();

        $updated = $this->db()->transaction(function () use (
            $tableName,
            $tenantScope,
            $clusterKey,
            $actorId,
            $cleanReason,
            $dismissedAtSql,
            $nowSql,
        ): ?DuplicateClusterData {
            $query = $this->db()->table($this->clustersTable)
                ->where('table_name', $tableName)
                ->where('cluster_key', $clusterKey);
            $this->applyTenantScope($query, $tenantScope);

            $rows = $query->orderBy('id')->lockForUpdate()->get();

            if ($rows->isEmpty()) {
                return null;
            }

            $primaryId = (string) $rows->first()->id;
            $extraIds = $rows->skip(1)->pluck('id')->all();

            if ($extraIds !== []) {
                $this->db()->table($this->clustersTable)->whereIn('id', $extraIds)->delete();
            }

            $this->db()->table($this->clustersTable)
                ->where('id', $primaryId)
                ->update([
                    'status' => 'dismissed',
                    'dismissed_by' => $actorId,
                    'dismiss_reason' => $cleanReason,
                    'dismissed_at' => $dismissedAtSql,
                    'updated_at' => $nowSql,
                ]);

            $fresh = $this->db()->table($this->clustersTable)->where('id', $primaryId)->first();

            return $fresh !== null ? $this->hydrateCluster($fresh) : null;
        });

        if ($updated !== null) {
            $this->invalidateSummaryCache($tableName, $tenantScope);
        }

        return $updated;
    }

    public function restoreCluster(
        string $tableName,
        ?string $tenantScope,
        string $clusterKey,
    ): ?DuplicateClusterData {
        $nowSql = CarbonImmutable::now('UTC')->toDateTimeString();

        $updated = $this->db()->transaction(function () use ($tableName, $tenantScope, $clusterKey, $nowSql): ?DuplicateClusterData {
            $query = $this->db()->table($this->clustersTable)
                ->where('table_name', $tableName)
                ->where('cluster_key', $clusterKey);
            $this->applyTenantScope($query, $tenantScope);

            $rows = $query->orderBy('id')->lockForUpdate()->get();

            if ($rows->isEmpty()) {
                return null;
            }

            $primaryId = (string) $rows->first()->id;
            $extraIds = $rows->skip(1)->pluck('id')->all();

            if ($extraIds !== []) {
                $this->db()->table($this->clustersTable)->whereIn('id', $extraIds)->delete();
            }

            $this->db()->table($this->clustersTable)
                ->where('id', $primaryId)
                ->update([
                    'status' => 'open',
                    'dismissed_by' => null,
                    'dismiss_reason' => null,
                    'dismissed_at' => null,
                    'updated_at' => $nowSql,
                ]);

            $fresh = $this->db()->table($this->clustersTable)->where('id', $primaryId)->first();

            return $fresh !== null ? $this->hydrateCluster($fresh) : null;
        });

        if ($updated !== null) {
            $this->invalidateSummaryCache($tableName, $tenantScope);
        }

        return $updated;
    }

    public function listIssueRowIds(string $tableName, ?string $tenantScope): array
    {
        $query = $this->db()->table($this->issuesTable)
            ->where('table_name', $tableName)
            ->distinct();
        $this->applyTenantScope($query, $tenantScope);

        return $query->pluck('row_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->values()
            ->all();
    }

    public function listDuplicateRowIds(string $tableName, ?string $tenantScope): array
    {
        $query = $this->db()->table($this->clustersTable)
            ->where('table_name', $tableName)
            ->where('status', 'open');
        $this->applyTenantScope($query, $tenantScope);

        $ids = [];

        foreach ($query->pluck('row_ids') as $rawRowIds) {
            $decoded = $this->decodeJsonList($rawRowIds);

            foreach ($decoded as $id) {
                if (is_string($id) || is_int($id)) {
                    $ids[(string) $id] = true;
                }
            }
        }

        return array_map('strval', array_keys($ids));
    }

    public function putScanStatus(string $scanId, array $status, int $ttlMinutes = 60): void
    {
        $cache = $this->optionalCache();

        if ($cache === null) {
            return;
        }

        $cache->put(
            $this->scanStatusKey($scanId),
            $status,
            max(60, $ttlMinutes * 60),
        );
    }

    public function getScanStatus(string $scanId): ?array
    {
        $cache = $this->optionalCache();

        if ($cache === null) {
            return null;
        }

        $raw = $cache->get($this->scanStatusKey($scanId));

        return is_array($raw) ? $raw : null;
    }

    public function prune(CarbonImmutable $olderThan): int
    {
        $cutoff = $olderThan->utc()->toDateTimeString();
        $schema = Schema::connection($this->connection);
        $deleted = 0;

        if ($schema->hasTable($this->issuesTable)) {
            $deleted += $this->db()->table($this->issuesTable)
                ->where('scanned_at', '<', $cutoff)
                ->delete();
        }

        if ($schema->hasTable($this->clustersTable)) {
            $deleted += $this->db()->table($this->clustersTable)
                ->where('scanned_at', '<', $cutoff)
                ->delete();
        }

        return $deleted;
    }

    private function db(): ConnectionInterface
    {
        return DB::connection($this->connection);
    }

    private function applyTenantScope(Builder $query, ?string $tenantScope): void
    {
        if ($tenantScope === null) {
            $query->whereNull('tenant_scope');
        } else {
            $query->where('tenant_scope', $tenantScope);
        }
    }

    private function withNullTenantLock(string $tableName, ?string $tenantScope, string $kind, callable $callback): void
    {
        if ($tenantScope === null) {
            $cache = $this->optionalCache();
            $store = $cache?->getStore();

            if ($store instanceof LockProvider) {
                $lockKey = 'tabula:hygiene:upsert:'.hash('sha256', "{$this->issuesTable}\0{$this->clustersTable}\0{$kind}\0{$tableName}");
                $store->lock($lockKey, 60)->block(5, $callback);

                return;
            }
        }

        $callback();
    }

    private function computeSummaryFromDb(string $tableName, ?string $tenantScope): ?HygieneSummaryData
    {
        $meta = $this->loadMeta($tableName, $tenantScope);
        $issueQuery = $this->db()->table($this->issuesTable)->where('table_name', $tableName);
        $this->applyTenantScope($issueQuery, $tenantScope);

        $severityRows = (clone $issueQuery)
            ->selectRaw('severity, COUNT(*) as aggregate_count')
            ->groupBy('severity')
            ->get();

        $ruleRows = (clone $issueQuery)
            ->selectRaw('rule_key, COUNT(*) as aggregate_count')
            ->groupBy('rule_key')
            ->get();

        $errors = 0;
        $warnings = 0;
        $info = 0;

        foreach ($severityRows as $row) {
            $count = (int) ($row->aggregate_count ?? 0);
            match ((string) ($row->severity ?? '')) {
                HygieneSeverity::Error->value => $errors = $count,
                HygieneSeverity::Warning->value => $warnings = $count,
                HygieneSeverity::Info->value => $info = $count,
                default => null,
            };
        }

        $ruleCounts = [];

        foreach ($ruleRows as $row) {
            $key = (string) ($row->rule_key ?? '');

            if ($key !== '') {
                $ruleCounts[$key] = (int) ($row->aggregate_count ?? 0);
            }
        }

        $clusterQuery = $this->db()->table($this->clustersTable)
            ->where('table_name', $tableName)
            ->where('status', 'open');
        $this->applyTenantScope($clusterQuery, $tenantScope);

        $openClusters = $clusterQuery->get(['row_ids']);
        $uniqueDupRows = [];

        foreach ($openClusters as $row) {
            foreach ($this->decodeJsonList($row->row_ids ?? null) as $id) {
                if (is_string($id) || is_int($id)) {
                    $uniqueDupRows[(string) $id] = true;
                }
            }
        }

        $lastIssueScan = (clone $issueQuery)->max('scanned_at');
        $allClusterQuery = $this->db()->table($this->clustersTable)->where('table_name', $tableName);
        $this->applyTenantScope($allClusterQuery, $tenantScope);
        $lastClusterScan = $allClusterQuery->max('scanned_at');

        $lastScannedAt = $meta['last_scanned_at'] ?? null;

        if ($lastScannedAt === null) {
            $candidates = array_filter([
                is_string($lastIssueScan) && $lastIssueScan !== '' ? CarbonImmutable::parse($lastIssueScan, 'UTC') : null,
                is_string($lastClusterScan) && $lastClusterScan !== '' ? CarbonImmutable::parse($lastClusterScan, 'UTC') : null,
            ]);

            if ($candidates !== []) {
                usort($candidates, static fn (CarbonImmutable $a, CarbonImmutable $b): int => $b <=> $a);
                $lastScannedAt = $candidates[0];
            }
        }

        $issuesCount = $errors + $warnings + $info;

        if ($lastScannedAt === null && $issuesCount === 0 && $openClusters->isEmpty()) {
            return null;
        }

        return new HygieneSummaryData(
            issuesCount: $issuesCount,
            errorsCount: $errors,
            warningsCount: $warnings,
            infoCount: $info,
            duplicateClustersCount: $openClusters->count(),
            duplicateRowsCount: count($uniqueDupRows),
            scannedRows: $meta['scanned_rows'] ?? 0,
            truncated: $meta['truncated'] ?? false,
            lastScannedAt: $lastScannedAt,
            stale: false,
            ruleCounts: $ruleCounts,
        );
    }

    private function computeAndCacheSummary(
        string $tableName,
        ?string $tenantScope,
        int $scannedRows,
        bool $truncated,
        CarbonImmutable $scannedAt,
    ): HygieneSummaryData {
        $summary = $this->computeSummaryFromDb($tableName, $tenantScope) ?? new HygieneSummaryData(
            issuesCount: 0,
            errorsCount: 0,
            warningsCount: 0,
            infoCount: 0,
            duplicateClustersCount: 0,
            duplicateRowsCount: 0,
            scannedRows: max(0, $scannedRows),
            truncated: $truncated,
            lastScannedAt: $scannedAt->utc(),
        );

        $cache = $this->optionalCache();

        if ($cache !== null) {
            $cache->put(
                $this->cacheKey($tableName, $tenantScope, 'summary'),
                $summary->toArray(),
                $this->resolveCacheTtlSeconds(),
            );
        }

        return $summary;
    }

    private function storeMeta(
        string $tableName,
        ?string $tenantScope,
        int $scannedRows,
        bool $truncated,
        CarbonImmutable $scannedAt,
    ): void {
        $cache = $this->optionalCache();

        if ($cache === null) {
            return;
        }

        $cache->put(
            $this->cacheKey($tableName, $tenantScope, 'meta'),
            [
                'scanned_rows' => max(0, $scannedRows),
                'truncated' => $truncated,
                'last_scanned_at' => $scannedAt->utc()->toIso8601String(),
            ],
            $this->resolveCacheTtlSeconds(),
        );
    }

    /**
     * @return array{scanned_rows: int, truncated: bool, last_scanned_at: CarbonImmutable}|null
     */
    private function loadMeta(string $tableName, ?string $tenantScope): ?array
    {
        $cache = $this->optionalCache();

        if ($cache === null) {
            return null;
        }

        $raw = $cache->get($this->cacheKey($tableName, $tenantScope, 'meta'));

        if (! is_array($raw) || ! is_string($raw['last_scanned_at'] ?? null)) {
            return null;
        }

        return [
            'scanned_rows' => max(0, (int) ($raw['scanned_rows'] ?? 0)),
            'truncated' => (bool) ($raw['truncated'] ?? false),
            'last_scanned_at' => CarbonImmutable::parse($raw['last_scanned_at'], 'UTC'),
        ];
    }

    private function invalidateSummaryCache(string $tableName, ?string $tenantScope): void
    {
        $this->optionalCache()?->forget($this->cacheKey($tableName, $tenantScope, 'summary'));
    }

    private function hydrateIssue(object $row): HygieneIssueData
    {
        return new HygieneIssueData(
            tableName: (string) $row->table_name,
            tenantScope: is_string($row->tenant_scope ?? null) ? $row->tenant_scope : null,
            rowId: (string) $row->row_id,
            ruleKey: (string) $row->rule_key,
            severity: HygieneSeverity::tryFrom((string) ($row->severity ?? 'warning')) ?? HygieneSeverity::Warning,
            columnKey: is_string($row->column_key ?? null) && $row->column_key !== '' ? $row->column_key : null,
            message: (string) $row->message,
            scannedAt: CarbonImmutable::parse((string) $row->scanned_at, 'UTC'),
            id: is_string($row->id ?? null) ? $row->id : null,
        );
    }

    private function hydrateCluster(object $row): DuplicateClusterData
    {
        $rawRowIds = $this->decodeJsonList($row->row_ids ?? null);
        $rowIds = [];

        foreach ($rawRowIds as $id) {
            if (is_string($id) || is_int($id)) {
                $rowIds[] = (string) $id;
            }
        }

        $rawRules = $this->decodeJsonList($row->matched_rules ?? null);
        $matchedRules = [];

        foreach ($rawRules as $rule) {
            if (! is_array($rule)) {
                continue;
            }

            $matchedRules[] = [
                'key' => (string) ($rule['key'] ?? ''),
                'label' => (string) ($rule['label'] ?? ''),
                'score' => round((float) ($rule['score'] ?? 0.0), 4),
            ];
        }

        return new DuplicateClusterData(
            tableName: (string) $row->table_name,
            tenantScope: is_string($row->tenant_scope ?? null) ? $row->tenant_scope : null,
            clusterKey: (string) $row->cluster_key,
            score: round((float) $row->score, 4),
            rowIds: $rowIds,
            matchedRules: $matchedRules,
            status: (string) ($row->status ?? 'open') === 'dismissed' ? 'dismissed' : 'open',
            dismissedBy: is_string($row->dismissed_by ?? null) ? $row->dismissed_by : null,
            dismissReason: is_string($row->dismiss_reason ?? null) ? $row->dismiss_reason : null,
            dismissedAt: is_string($row->dismissed_at ?? null) && $row->dismissed_at !== ''
                ? CarbonImmutable::parse($row->dismissed_at, 'UTC')
                : null,
            scannedAt: is_string($row->scanned_at ?? null) && $row->scanned_at !== ''
                ? CarbonImmutable::parse($row->scanned_at, 'UTC')
                : null,
            id: is_string($row->id ?? null) ? $row->id : null,
        );
    }

    /**
     * @return list<mixed>
     */
    private function decodeJsonList(mixed $value): array
    {
        if (is_array($value)) {
            return array_values($value);
        }

        if (! is_string($value) || $value === '') {
            return [];
        }

        $decoded = json_decode($value, true);

        return is_array($decoded) ? array_values($decoded) : [];
    }

    private function optionalCache(): ?CacheRepository
    {
        $configuredStore = $this->cacheStore ?? ContainerConfig::nullableString('tabula.hygiene.cache_store');

        return ContainerConfig::optionalCacheStore($configuredStore, 'tabula.cache.store');
    }

    private function resolveCacheTtlSeconds(): int
    {
        return max(60, ContainerConfig::int('tabula.hygiene.cache_ttl_seconds', 300, 60));
    }

    private function cacheKey(string $tableName, ?string $tenantScope, string $suffix): string
    {
        $scopeToken = $tenantScope === null ? '__tabula_null__' : 't:'.$tenantScope;

        return "{$this->cachePrefix}:".hash('sha256', $tableName."\0".$scopeToken).":{$suffix}";
    }

    private function scanStatusKey(string $scanId): string
    {
        return "{$this->cachePrefix}:scan:".hash('sha256', $scanId);
    }
}
