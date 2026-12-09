<?php

declare(strict_types=1);

namespace Tabula\Exports\Governance;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tabula\Contracts\ExportAuditStore;

/**
 * Database-backed ExportAuditStore persisting immutable compliance metadata into tabula_export_audits.
 */
final class DatabaseExportAuditStore implements ExportAuditStore
{
    public function __construct(
        private readonly ?string $connection = null,
        private readonly string $table = 'tabula_export_audits',
    ) {}

    public function record(ExportAuditContext $audit): void
    {
        $now = CarbonImmutable::now('UTC')->toDateTimeString();

        $this->db()->table($this->table)->insert([
            'id' => $audit->exportId,
            'fingerprint' => $audit->fingerprint,
            'table_class' => $audit->tableClass,
            'table_name' => $audit->tableName,
            'tenant_scope' => $audit->tenantScope,
            'actor_id' => $audit->actorId,
            'actor_type' => $audit->actorType,
            'actor_identifier' => $audit->actorIdentifier,
            'ip_address' => $audit->ip,
            'user_agent_hash' => $audit->userAgentHash,
            'format' => $audit->format,
            'scope' => $audit->scope,
            'mode' => $audit->mode,
            'status' => $audit->approvalStatus === 'pending_approval'
                ? 'pending_approval'
                : ($audit->mode === 'sync' ? 'completed' : 'pending'),
            'row_count' => max(0, $audit->rowCount),
            'columns' => json_encode($audit->columns, JSON_THROW_ON_ERROR),
            'redaction_profile' => $audit->redactionProfile,
            'redacted_columns' => $audit->redactedColumns !== []
                ? json_encode($audit->redactedColumns, JSON_THROW_ON_ERROR)
                : null,
            'filter_snapshot' => $audit->activeFilters !== []
                ? json_encode($audit->activeFilters, JSON_THROW_ON_ERROR)
                : null,
            'reason_code' => $audit->reasonCode,
            'reason_note' => $audit->reasonNote,
            'approval_status' => $audit->approvalStatus,
            'approved_by' => $audit->approvedBy,
            'approved_at' => $audit->approvedAt !== null ? CarbonImmutable::parse($audit->approvedAt, 'UTC')->toDateTimeString() : null,
            'rejection_reason' => $audit->rejectionReason,
            'download_count' => 0,
            'last_downloaded_at' => null,
            'completed_at' => $audit->mode === 'sync' && $audit->approvalStatus !== 'pending_approval' ? $now : null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function updateStatus(string $exportId, array $attributes): void
    {
        $allowed = [
            'status',
            'row_count',
            'approval_status',
            'approved_by',
            'approved_at',
            'rejection_reason',
            'completed_at',
        ];

        $payload = ['updated_at' => CarbonImmutable::now('UTC')->toDateTimeString()];

        foreach ($allowed as $key) {
            if (! array_key_exists($key, $attributes)) {
                continue;
            }

            if (in_array($key, ['approved_at', 'completed_at'], true) && is_string($attributes[$key]) && $attributes[$key] !== '') {
                $payload[$key] = CarbonImmutable::parse($attributes[$key], 'UTC')->toDateTimeString();
            } else {
                $payload[$key] = $attributes[$key];
            }
        }

        $this->db()->table($this->table)->where('id', $exportId)->update($payload);
    }

    public function recordDownload(string $exportId, string $actorId, ?string $ip): void
    {
        $now = CarbonImmutable::now('UTC')->toDateTimeString();

        $this->db()->table($this->table)
            ->where('id', $exportId)
            ->increment('download_count', 1, [
                'last_downloaded_at' => $now,
                'updated_at' => $now,
            ]);
    }

    public function pruneOlderThan(int $retentionDays): int
    {
        if ($retentionDays < 1 || ! Schema::connection($this->connection)->hasTable($this->table)) {
            return 0;
        }

        $cutoff = CarbonImmutable::now('UTC')->subDays($retentionDays)->toDateTimeString();
        $deleted = 0;

        do {
            $ids = $this->db()->table($this->table)
                ->where('created_at', '<', $cutoff)
                ->limit(500)
                ->pluck('id')
                ->all();

            if ($ids === []) {
                break;
            }

            $deleted += $this->db()->table($this->table)
                ->whereIn('id', $ids)
                ->delete();
        } while (count($ids) === 500);

        return $deleted;
    }

    private function db(): ConnectionInterface
    {
        return DB::connection($this->connection);
    }
}
