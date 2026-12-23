<?php

declare(strict_types=1);

namespace Tabula\Hygiene\Stores;

use Carbon\CarbonImmutable;
use Tabula\Contracts\HygieneStore;
use Tabula\Enums\HygieneSeverity;
use Tabula\Hygiene\DuplicateClusterData;
use Tabula\Hygiene\HygieneSummaryData;

/**
 * No-op HygieneStore driver returning empty results when persistence is disabled.
 */
final class NullHygieneStore implements HygieneStore
{
    public function isServerBacked(): bool
    {
        return false;
    }

    public function getSummary(string $tableName, ?string $tenantScope): ?HygieneSummaryData
    {
        return null;
    }

    public function replaceIssues(
        string $tableName,
        ?string $tenantScope,
        array $issues,
        int $scannedRows,
        bool $truncated,
        CarbonImmutable $scannedAt,
    ): HygieneSummaryData {
        return HygieneSummaryData::empty();
    }

    public function replaceClusters(
        string $tableName,
        ?string $tenantScope,
        array $clusters,
        int $scannedRows,
        bool $truncated,
        CarbonImmutable $scannedAt,
    ): HygieneSummaryData {
        return HygieneSummaryData::empty();
    }

    public function listIssues(
        string $tableName,
        ?string $tenantScope,
        ?HygieneSeverity $severity = null,
        ?string $ruleKey = null,
        int $page = 1,
        int $perPage = 20,
    ): array {
        return [
            'data' => [],
            'total' => 0,
            'current_page' => max(1, $page),
            'per_page' => max(1, min(50, $perPage)),
            'has_more' => false,
        ];
    }

    public function listClusters(
        string $tableName,
        ?string $tenantScope,
        bool $includeDismissed = false,
        int $limit = 50,
    ): array {
        return [];
    }

    public function findCluster(string $tableName, ?string $tenantScope, string $clusterKey): ?DuplicateClusterData
    {
        return null;
    }

    public function dismissCluster(
        string $tableName,
        ?string $tenantScope,
        string $clusterKey,
        string $actorId,
        ?string $reason,
        CarbonImmutable $dismissedAt,
    ): ?DuplicateClusterData {
        return null;
    }

    public function restoreCluster(
        string $tableName,
        ?string $tenantScope,
        string $clusterKey,
    ): ?DuplicateClusterData {
        return null;
    }

    public function listIssueRowIds(string $tableName, ?string $tenantScope): array
    {
        return [];
    }

    public function listDuplicateRowIds(string $tableName, ?string $tenantScope): array
    {
        return [];
    }

    public function putScanStatus(string $scanId, array $status, int $ttlMinutes = 60): void {}

    public function getScanStatus(string $scanId): ?array
    {
        return null;
    }

    public function prune(CarbonImmutable $olderThan): int
    {
        return 0;
    }
}
