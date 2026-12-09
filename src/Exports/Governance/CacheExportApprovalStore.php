<?php

declare(strict_types=1);

namespace Tabula\Exports\Governance;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Crypt;
use Tabula\AbstractTable;
use Tabula\Contracts\ExportApprovalStore;
use Tabula\Enums\ExportApprovalStatus;
use Tabula\Query\TableExecutionContext;
use Tabula\Support\ContainerConfig;
use Tabula\Support\IndexedCacheStore;

/**
 * Lock-protected IndexedCacheStore-backed ExportApprovalStore requiring zero database migrations.
 */
final class CacheExportApprovalStore implements ExportApprovalStore
{
    private const string INDEX_KEY = 'tabula:export:approvals:index';

    private const string ENTRY_PREFIX = 'tabula:export:approval:';

    private const int GRACE_MINUTES = 60;

    /** @var list<class-string> */
    private const array ALLOWED_CLASSES = [
        TableExecutionContext::class,
        ExportRedactionPlan::class,
        ExportAuditContext::class,
        CarbonImmutable::class,
        ExportApprovalStatus::class,
    ];

    public function __construct(
        private readonly ?string $cacheStore = null,
    ) {}

    public function put(ExportApprovalRecord $record): void
    {
        $graceExpiresAt = $record->expiresAt->addMinutes(self::GRACE_MINUTES);

        $this->indexStore()->put($record->exportId, [
            'export_id' => $record->exportId,
            'table_class' => $record->tableClass,
            'table_name' => $record->tableName,
            'tenant_scope' => $record->tenantScope,
            'owner_id' => $record->ownerId,
            'status' => $record->status->value,
            'row_count' => $record->rowCount,
            'format' => $record->format,
            'reason_code' => $record->reasonCode,
            'reason_note' => $record->reasonNote,
            'approval_expires_at' => $record->expiresAt->toIso8601ZuluString(),
            'payload' => Crypt::encryptString(serialize($record->envelope)),
            'decided_by' => $record->decidedBy,
            'decision_note' => $record->decisionNote,
            'decided_at' => $record->decidedAt?->toIso8601ZuluString(),
            'route_name_prefix' => $record->routeNamePrefix,
            'route_scope' => $record->routeScope,
            'parent_scope' => $record->parentScope,
        ], $graceExpiresAt);
    }

    public function get(string $exportId): ?ExportApprovalRecord
    {
        $raw = $this->indexStore()->get($exportId, evictExpired: false);

        return is_array($raw) ? $this->hydrate($raw) : null;
    }

    public function transition(
        string $exportId,
        ExportApprovalStatus $toStatus,
        string $decidedByActorId,
        ?string $decisionNote = null,
    ): ?ExportApprovalRecord {
        if (! in_array($toStatus, [ExportApprovalStatus::Approved, ExportApprovalStatus::Rejected, ExportApprovalStatus::Expired], true)) {
            return null;
        }

        $cache = ContainerConfig::cacheStore($this->cacheStore, 'tabula.exports.governance.approval_cache_store');
        $store = $cache->getStore();

        $execute = function () use ($exportId, $toStatus, $decidedByActorId, $decisionNote): ?ExportApprovalRecord {
            $raw = $this->indexStore()->get($exportId, evictExpired: false);

            if (! is_array($raw)) {
                return null;
            }

            $record = $this->hydrate($raw);

            if ($record === null || $record->status !== ExportApprovalStatus::Pending) {
                return null;
            }

            $isOverdue = $record->isExpired();

            if ($toStatus === ExportApprovalStatus::Expired && ! $isOverdue) {
                return null;
            }

            if ($toStatus !== ExportApprovalStatus::Expired && $isOverdue) {
                return null;
            }

            $decidedAt = CarbonImmutable::now('UTC');
            $updated = $record->withDecision($toStatus, $decidedByActorId, $decisionNote, $decidedAt);
            $this->put($updated);

            return $updated;
        };

        if ($store instanceof LockProvider) {
            return $store->lock("tabula:export:approval:lock:{$exportId}", 10)->block(5, $execute);
        }

        return $execute();
    }

    /**
     * Find IDs of pending approvals whose approval TTL has elapsed (even if still inside the 60-minute grace window).
     *
     * @return list<string>
     */
    public function overduePendingIds(): array
    {
        $cache = ContainerConfig::cacheStore($this->cacheStore, 'tabula.exports.governance.approval_cache_store');
        $index = $cache->get(self::INDEX_KEY);

        if (! is_array($index) || $index === []) {
            return [];
        }

        $overdue = [];
        $now = CarbonImmutable::now('UTC');

        foreach (array_keys($index) as $id) {
            $raw = $this->indexStore()->get((string) $id, evictExpired: false);

            if (! is_array($raw)) {
                continue;
            }

            if (($raw['status'] ?? null) !== ExportApprovalStatus::Pending->value) {
                continue;
            }

            $approvalExpiresRaw = $raw['approval_expires_at'] ?? null;

            if (is_string($approvalExpiresRaw) && $approvalExpiresRaw !== '' && CarbonImmutable::parse($approvalExpiresRaw, 'UTC')->lte($now)) {
                $overdue[] = (string) $id;
            }
        }

        return $overdue;
    }

    public function pruneExpired(): int
    {
        return $this->indexStore()->pruneExpired();
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function hydrate(array $raw): ?ExportApprovalRecord
    {
        $payloadCipher = $raw['payload'] ?? null;

        if (! is_string($payloadCipher) || $payloadCipher === '') {
            return null;
        }

        $serialized = Crypt::decryptString($payloadCipher);
        $envelope = unserialize($serialized, ['allowed_classes' => self::ALLOWED_CLASSES]);

        if (! is_array($envelope)) {
            return null;
        }

        $status = ExportApprovalStatus::tryFrom((string) ($raw['status'] ?? '')) ?? ExportApprovalStatus::Pending;
        $expiresAtStr = (string) ($raw['approval_expires_at'] ?? $raw['expires_at'] ?? '');
        $expiresAt = $expiresAtStr !== '' ? CarbonImmutable::parse($expiresAtStr, 'UTC') : CarbonImmutable::now('UTC');
        $decidedAt = is_string($raw['decided_at'] ?? null) && $raw['decided_at'] !== ''
            ? CarbonImmutable::parse($raw['decided_at'], 'UTC')
            : null;

        /** @var class-string<AbstractTable> $tableClass */
        $tableClass = (string) ($raw['table_class'] ?? AbstractTable::class);

        return new ExportApprovalRecord(
            exportId: (string) ($raw['export_id'] ?? ''),
            tableClass: $tableClass,
            tableName: (string) ($raw['table_name'] ?? ''),
            tenantScope: is_string($raw['tenant_scope'] ?? null) ? $raw['tenant_scope'] : null,
            ownerId: (string) ($raw['owner_id'] ?? ''),
            status: $status,
            rowCount: (int) ($raw['row_count'] ?? 0),
            format: (string) ($raw['format'] ?? 'csv'),
            reasonCode: is_string($raw['reason_code'] ?? null) ? $raw['reason_code'] : null,
            reasonNote: is_string($raw['reason_note'] ?? null) ? $raw['reason_note'] : null,
            expiresAt: $expiresAt,
            envelope: $envelope,
            decidedBy: is_string($raw['decided_by'] ?? null) ? $raw['decided_by'] : null,
            decisionNote: is_string($raw['decision_note'] ?? null) ? $raw['decision_note'] : null,
            decidedAt: $decidedAt,
            routeNamePrefix: is_string($raw['route_name_prefix'] ?? null) ? $raw['route_name_prefix'] : null,
            routeScope: is_string($raw['route_scope'] ?? null) ? $raw['route_scope'] : '',
            parentScope: is_string($raw['parent_scope'] ?? null) ? $raw['parent_scope'] : '',
        );
    }

    private function indexStore(): IndexedCacheStore
    {
        return new IndexedCacheStore(
            indexKey: self::INDEX_KEY,
            entryPrefix: self::ENTRY_PREFIX,
            cacheStore: $this->cacheStore ?? ContainerConfig::nullableString('tabula.exports.governance.approval_cache_store'),
            indexMetaResolver: static fn (array $record, CarbonImmutable $graceExpiresAt): array => [
                'expires_at' => $graceExpiresAt->toIso8601ZuluString(),
                'status' => $record['status'] ?? ExportApprovalStatus::Pending->value,
                'approval_expires_at' => $record['approval_expires_at'] ?? null,
            ],
        );
    }
}
