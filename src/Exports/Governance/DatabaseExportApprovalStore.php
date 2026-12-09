<?php

declare(strict_types=1);

namespace Tabula\Exports\Governance;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tabula\AbstractTable;
use Tabula\Contracts\ExportApprovalStore;
use Tabula\Enums\ExportApprovalStatus;
use Tabula\Query\TableExecutionContext;

/**
 * Encrypted database-backed ExportApprovalStore with atomic conditional status transitions.
 */
final class DatabaseExportApprovalStore implements ExportApprovalStore
{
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
        private readonly ?string $connection = null,
        private readonly string $table = 'tabula_export_approvals',
    ) {}

    public function put(ExportApprovalRecord $record): void
    {
        $now = CarbonImmutable::now('UTC')->toDateTimeString();
        $payloadData = [
            'table_class' => $record->tableClass,
            'route_name_prefix' => $record->routeNamePrefix,
            'route_scope' => $record->routeScope,
            'parent_scope' => $record->parentScope,
            'envelope' => $record->envelope,
        ];
        $encryptedPayload = Crypt::encryptString(serialize($payloadData));

        $row = [
            'table_name' => $record->tableName,
            'tenant_scope' => $record->tenantScope,
            'owner_id' => $record->ownerId,
            'status' => $record->status->value,
            'row_count' => $record->rowCount,
            'format' => $record->format,
            'reason_code' => $record->reasonCode,
            'reason_note' => $record->reasonNote,
            'payload' => $encryptedPayload,
            'decided_by' => $record->decidedBy,
            'decision_note' => $record->decisionNote,
            'decided_at' => $record->decidedAt?->utc()->toDateTimeString(),
            'expires_at' => $record->expiresAt->utc()->toDateTimeString(),
            'updated_at' => $now,
        ];

        $exists = $this->db()->table($this->table)->where('id', $record->exportId)->exists();

        if ($exists) {
            $this->db()->table($this->table)->where('id', $record->exportId)->update($row);

            return;
        }

        $this->db()->table($this->table)->insert([
            'id' => $record->exportId,
            ...$row,
            'created_at' => $now,
        ]);
    }

    public function get(string $exportId): ?ExportApprovalRecord
    {
        $row = $this->db()->table($this->table)->where('id', $exportId)->first();

        if ($row === null) {
            return null;
        }

        $expiresAt = CarbonImmutable::parse((string) $row->expires_at, 'UTC');

        if ($expiresAt->addMinutes(self::GRACE_MINUTES)->isPast()) {
            return null;
        }

        return $this->hydrate($row, $expiresAt);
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

        return $this->db()->transaction(function () use ($exportId, $toStatus, $decidedByActorId, $decisionNote): ?ExportApprovalRecord {
            $now = CarbonImmutable::now('UTC');
            $nowStr = $now->toDateTimeString();

            $query = $this->db()->table($this->table)
                ->where('id', $exportId)
                ->where('status', ExportApprovalStatus::Pending->value);

            if ($toStatus === ExportApprovalStatus::Expired) {
                $query->where('expires_at', '<=', $nowStr);
            } else {
                $query->where('expires_at', '>', $nowStr);
            }

            $affected = $query->update([
                'status' => $toStatus->value,
                'decided_by' => $decidedByActorId,
                'decision_note' => $decisionNote,
                'decided_at' => $nowStr,
                'updated_at' => $nowStr,
            ]);

            if ($affected !== 1) {
                return null;
            }

            $row = $this->db()->table($this->table)->where('id', $exportId)->first();

            return $row !== null
                ? $this->hydrate($row, CarbonImmutable::parse((string) $row->expires_at, 'UTC'))
                : null;
        });
    }

    /**
     * @return list<string>
     */
    public function overduePendingIds(): array
    {
        if (! Schema::connection($this->connection)->hasTable($this->table)) {
            return [];
        }

        return $this->db()->table($this->table)
            ->where('status', ExportApprovalStatus::Pending->value)
            ->where('expires_at', '<=', CarbonImmutable::now('UTC')->toDateTimeString())
            ->pluck('id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all();
    }

    public function pruneExpired(): int
    {
        if (! Schema::connection($this->connection)->hasTable($this->table)) {
            return 0;
        }

        $cutoff = CarbonImmutable::now('UTC')->subMinutes(self::GRACE_MINUTES)->toDateTimeString();

        return $this->db()->table($this->table)
            ->where('expires_at', '<=', $cutoff)
            ->delete();
    }

    private function hydrate(object $row, CarbonImmutable $expiresAt): ?ExportApprovalRecord
    {
        $cipher = $row->payload ?? null;

        if (! is_string($cipher) || $cipher === '') {
            return null;
        }

        $decoded = unserialize(Crypt::decryptString($cipher), ['allowed_classes' => self::ALLOWED_CLASSES]);

        if (! is_array($decoded)) {
            return null;
        }

        $envelope = is_array($decoded['envelope'] ?? null) ? $decoded['envelope'] : [];
        /** @var class-string<AbstractTable> $tableClass */
        $tableClass = (string) ($decoded['table_class'] ?? AbstractTable::class);
        $routeNamePrefix = is_string($decoded['route_name_prefix'] ?? null) ? $decoded['route_name_prefix'] : null;
        $routeScope = is_string($decoded['route_scope'] ?? null) ? $decoded['route_scope'] : '';
        $parentScope = is_string($decoded['parent_scope'] ?? null) ? $decoded['parent_scope'] : '';

        $status = ExportApprovalStatus::tryFrom((string) $row->status) ?? ExportApprovalStatus::Pending;
        $decidedAt = $row->decided_at !== null
            ? CarbonImmutable::parse((string) $row->decided_at, 'UTC')
            : null;

        return new ExportApprovalRecord(
            exportId: (string) $row->id,
            tableClass: $tableClass,
            tableName: (string) $row->table_name,
            tenantScope: $row->tenant_scope !== null ? (string) $row->tenant_scope : null,
            ownerId: (string) $row->owner_id,
            status: $status,
            rowCount: (int) $row->row_count,
            format: (string) $row->format,
            reasonCode: $row->reason_code !== null ? (string) $row->reason_code : null,
            reasonNote: $row->reason_note !== null ? (string) $row->reason_note : null,
            expiresAt: $expiresAt,
            envelope: $envelope,
            decidedBy: $row->decided_by !== null ? (string) $row->decided_by : null,
            decisionNote: $row->decision_note !== null ? (string) $row->decision_note : null,
            decidedAt: $decidedAt,
            routeNamePrefix: $routeNamePrefix,
            routeScope: $routeScope,
            parentScope: $parentScope,
        );
    }

    private function db(): ConnectionInterface
    {
        return DB::connection($this->connection);
    }
}
