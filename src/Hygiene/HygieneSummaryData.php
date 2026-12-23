<?php

declare(strict_types=1);

namespace Tabula\Hygiene;

use Carbon\CarbonImmutable;

/**
 * Immutable summary counts returned for dynamic.hygiene and /hygiene responses.
 */
final readonly class HygieneSummaryData
{
    /**
     * @param  array<string, int>  $ruleCounts
     */
    public function __construct(
        public int $issuesCount,
        public int $errorsCount,
        public int $warningsCount,
        public int $infoCount,
        public int $duplicateClustersCount,
        public int $duplicateRowsCount,
        public int $scannedRows,
        public bool $truncated,
        public ?CarbonImmutable $lastScannedAt,
        public bool $stale = false,
        public array $ruleCounts = [],
    ) {}

    public static function empty(): self
    {
        return new self(
            issuesCount: 0,
            errorsCount: 0,
            warningsCount: 0,
            infoCount: 0,
            duplicateClustersCount: 0,
            duplicateRowsCount: 0,
            scannedRows: 0,
            truncated: false,
            lastScannedAt: null,
            stale: false,
            ruleCounts: [],
        );
    }

    /**
     * Exact wire shape matching TableHygieneSummaryPayload in resources/js/types/hygiene.ts.
     *
     * @return array{
     *     issues_count: int,
     *     errors_count: int,
     *     warnings_count: int,
     *     info_count: int,
     *     duplicate_clusters_count: int,
     *     duplicate_rows_count: int,
     *     scanned_rows: int,
     *     truncated: bool,
     *     last_scanned_at: string|null,
     *     stale: bool,
     * }
     */
    public function toPayload(): array
    {
        return [
            'issues_count' => $this->issuesCount,
            'errors_count' => $this->errorsCount,
            'warnings_count' => $this->warningsCount,
            'info_count' => $this->infoCount,
            'duplicate_clusters_count' => $this->duplicateClustersCount,
            'duplicate_rows_count' => $this->duplicateRowsCount,
            'scanned_rows' => $this->scannedRows,
            'truncated' => $this->truncated,
            'last_scanned_at' => $this->lastScannedAt?->utc()->toIso8601String(),
            'stale' => $this->stale,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            ...$this->toPayload(),
            'rule_counts' => $this->ruleCounts,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $rawRuleCounts = is_array($data['rule_counts'] ?? null) ? $data['rule_counts'] : [];
        $ruleCounts = [];

        foreach ($rawRuleCounts as $key => $count) {
            if (is_string($key) && is_numeric($count)) {
                $ruleCounts[$key] = max(0, (int) $count);
            }
        }

        $lastScanned = is_string($data['last_scanned_at'] ?? null) && $data['last_scanned_at'] !== ''
            ? CarbonImmutable::parse($data['last_scanned_at'], 'UTC')
            : null;

        return new self(
            issuesCount: max(0, (int) ($data['issues_count'] ?? 0)),
            errorsCount: max(0, (int) ($data['errors_count'] ?? 0)),
            warningsCount: max(0, (int) ($data['warnings_count'] ?? 0)),
            infoCount: max(0, (int) ($data['info_count'] ?? 0)),
            duplicateClustersCount: max(0, (int) ($data['duplicate_clusters_count'] ?? 0)),
            duplicateRowsCount: max(0, (int) ($data['duplicate_rows_count'] ?? 0)),
            scannedRows: max(0, (int) ($data['scanned_rows'] ?? 0)),
            truncated: (bool) ($data['truncated'] ?? false),
            lastScannedAt: $lastScanned,
            stale: (bool) ($data['stale'] ?? false),
            ruleCounts: $ruleCounts,
        );
    }
}
