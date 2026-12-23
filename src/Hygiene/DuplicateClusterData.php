<?php

declare(strict_types=1);

namespace Tabula\Hygiene;

use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Tabula\Actions\MergeRecordsAction;

/**
 * Immutable DTO representing a persisted or freshly detected duplicate candidate cluster (2..6 rows).
 */
final readonly class DuplicateClusterData
{
    /** @var list<string> */
    public array $rowIds;

    /** @var list<array{key: string, label: string, score: float}> */
    public array $matchedRules;

    /**
     * @param  list<string|int>  $rowIds
     * @param  list<array{key: string, label: string, score: float}>  $matchedRules
     */
    public function __construct(
        public string $tableName,
        public ?string $tenantScope,
        public string $clusterKey,
        public float $score,
        array $rowIds,
        array $matchedRules,
        public string $status = 'open',
        public ?string $dismissedBy = null,
        public ?string $dismissReason = null,
        public ?CarbonImmutable $dismissedAt = null,
        public ?CarbonImmutable $scannedAt = null,
        public ?string $id = null,
    ) {
        $sortedIds = array_values(array_unique(array_map('strval', $rowIds)));
        sort($sortedIds, SORT_STRING);

        if (count($sortedIds) < MergeRecordsAction::MIN_ALLOWED_ROWS || count($sortedIds) > MergeRecordsAction::MAX_ALLOWED_ROWS) {
            throw new InvalidArgumentException(sprintf(
                'Duplicate cluster [%s] must contain between %d and %d unique rows, got %d.',
                $clusterKey,
                MergeRecordsAction::MIN_ALLOWED_ROWS,
                MergeRecordsAction::MAX_ALLOWED_ROWS,
                count($sortedIds),
            ));
        }

        $this->rowIds = $sortedIds;
        $this->matchedRules = array_values($matchedRules);
    }

    /**
     * @param  list<string|int>  $rowIds
     */
    public static function computeClusterKey(string $tableName, ?string $tenantScope, array $rowIds): string
    {
        $sorted = array_values(array_unique(array_map('strval', $rowIds)));
        sort($sorted, SORT_STRING);

        $canonical = json_encode([$tableName, $tenantScope ?? '', $sorted], JSON_THROW_ON_ERROR);

        return hash('sha256', $canonical);
    }

    public function isDismissed(): bool
    {
        return $this->status === 'dismissed';
    }

    public function withDismissal(string $actorId, ?string $reason, CarbonImmutable $dismissedAt): self
    {
        return new self(
            tableName: $this->tableName,
            tenantScope: $this->tenantScope,
            clusterKey: $this->clusterKey,
            score: $this->score,
            rowIds: $this->rowIds,
            matchedRules: $this->matchedRules,
            status: 'dismissed',
            dismissedBy: $actorId,
            dismissReason: $reason !== null ? mb_substr(trim($reason), 0, 255) : null,
            dismissedAt: $dismissedAt->utc(),
            scannedAt: $this->scannedAt,
            id: $this->id,
        );
    }

    public function restored(): self
    {
        return new self(
            tableName: $this->tableName,
            tenantScope: $this->tenantScope,
            clusterKey: $this->clusterKey,
            score: $this->score,
            rowIds: $this->rowIds,
            matchedRules: $this->matchedRules,
            status: 'open',
            dismissedBy: null,
            dismissReason: null,
            dismissedAt: null,
            scannedAt: $this->scannedAt,
            id: $this->id,
        );
    }

    public function withScannedAt(CarbonImmutable $scannedAt): self
    {
        return new self(
            tableName: $this->tableName,
            tenantScope: $this->tenantScope,
            clusterKey: $this->clusterKey,
            score: $this->score,
            rowIds: $this->rowIds,
            matchedRules: $this->matchedRules,
            status: $this->status,
            dismissedBy: $this->dismissedBy,
            dismissReason: $this->dismissReason,
            dismissedAt: $this->dismissedAt,
            scannedAt: $scannedAt->utc(),
            id: $this->id,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'table_name' => $this->tableName,
            'tenant_scope' => $this->tenantScope,
            'cluster_key' => $this->clusterKey,
            'score' => round($this->score, 4),
            'row_ids' => $this->rowIds,
            'matched_rules' => $this->matchedRules,
            'status' => $this->status,
            'dismissed_by' => $this->dismissedBy,
            'dismiss_reason' => $this->dismissReason,
            'dismissed_at' => $this->dismissedAt?->utc()->toIso8601String(),
            'scanned_at' => $this->scannedAt?->utc()->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $rawRowIds = is_array($data['row_ids'] ?? null) ? $data['row_ids'] : [];
        $rowIds = [];

        foreach ($rawRowIds as $rowId) {
            if (is_string($rowId) || is_int($rowId)) {
                $rowIds[] = (string) $rowId;
            }
        }

        $rawRules = is_array($data['matched_rules'] ?? null) ? $data['matched_rules'] : [];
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

        $dismissedAt = is_string($data['dismissed_at'] ?? null) && $data['dismissed_at'] !== ''
            ? CarbonImmutable::parse($data['dismissed_at'], 'UTC')
            : null;
        $scannedAt = is_string($data['scanned_at'] ?? null) && $data['scanned_at'] !== ''
            ? CarbonImmutable::parse($data['scanned_at'], 'UTC')
            : null;

        return new self(
            tableName: (string) ($data['table_name'] ?? ''),
            tenantScope: is_string($data['tenant_scope'] ?? null) ? $data['tenant_scope'] : null,
            clusterKey: (string) ($data['cluster_key'] ?? ''),
            score: round((float) ($data['score'] ?? 0.0), 4),
            rowIds: $rowIds,
            matchedRules: $matchedRules,
            status: (string) ($data['status'] ?? 'open') === 'dismissed' ? 'dismissed' : 'open',
            dismissedBy: is_string($data['dismissed_by'] ?? null) ? $data['dismissed_by'] : null,
            dismissReason: is_string($data['dismiss_reason'] ?? null) ? $data['dismiss_reason'] : null,
            dismissedAt: $dismissedAt,
            scannedAt: $scannedAt,
            id: is_string($data['id'] ?? null) ? $data['id'] : null,
        );
    }
}
