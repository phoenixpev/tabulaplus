<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Carbon\CarbonImmutable;
use Tabula\Enums\HygieneSeverity;
use Tabula\Hygiene\DuplicateClusterData;
use Tabula\Hygiene\HygieneIssueData;
use Tabula\Hygiene\HygieneSummaryData;

/**
 * Pluggable persistence contract for data-hygiene issues, duplicate candidate clusters, and scan status.
 */
interface HygieneStore
{
    public function isServerBacked(): bool;

    public function getSummary(string $tableName, ?string $tenantScope): ?HygieneSummaryData;

    /**
     * @param  list<HygieneIssueData>  $issues
     */
    public function replaceIssues(
        string $tableName,
        ?string $tenantScope,
        array $issues,
        int $scannedRows,
        bool $truncated,
        CarbonImmutable $scannedAt,
    ): HygieneSummaryData;

    /**
     * Replace open duplicate clusters for (tableName, tenantScope) while preserving dismissals for matching keys.
     *
     * @param  list<DuplicateClusterData>  $clusters
     */
    public function replaceClusters(
        string $tableName,
        ?string $tenantScope,
        array $clusters,
        int $scannedRows,
        bool $truncated,
        CarbonImmutable $scannedAt,
    ): HygieneSummaryData;

    /**
     * @return array{data: list<HygieneIssueData>, total: int, current_page: int, per_page: int, has_more: bool}
     */
    public function listIssues(
        string $tableName,
        ?string $tenantScope,
        ?HygieneSeverity $severity = null,
        ?string $ruleKey = null,
        int $page = 1,
        int $perPage = 20,
    ): array;

    /**
     * @return list<DuplicateClusterData>
     */
    public function listClusters(
        string $tableName,
        ?string $tenantScope,
        bool $includeDismissed = false,
        int $limit = 50,
    ): array;

    public function findCluster(string $tableName, ?string $tenantScope, string $clusterKey): ?DuplicateClusterData;

    public function dismissCluster(
        string $tableName,
        ?string $tenantScope,
        string $clusterKey,
        string $actorId,
        ?string $reason,
        CarbonImmutable $dismissedAt,
    ): ?DuplicateClusterData;

    public function restoreCluster(
        string $tableName,
        ?string $tenantScope,
        string $clusterKey,
    ): ?DuplicateClusterData;

    /**
     * @return list<string>
     */
    public function listIssueRowIds(string $tableName, ?string $tenantScope): array;

    /**
     * @return list<string>
     */
    public function listDuplicateRowIds(string $tableName, ?string $tenantScope): array;

    /**
     * @param  array<string, mixed>  $status
     */
    public function putScanStatus(string $scanId, array $status, int $ttlMinutes = 60): void;

    /**
     * @return array<string, mixed>|null
     */
    public function getScanStatus(string $scanId): ?array;

    public function prune(CarbonImmutable $olderThan): int;
}
