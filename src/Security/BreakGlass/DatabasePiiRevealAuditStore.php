<?php

declare(strict_types=1);

namespace Tabula\Security\BreakGlass;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tabula\Contracts\PiiRevealAuditStore;
use Tabula\Exceptions\PiiRevealAuditException;
use Throwable;

/**
 * Append-only, fail-closed database PiiRevealAuditStore persisting zero-plaintext audit rows.
 */
final class DatabasePiiRevealAuditStore implements PiiRevealAuditStore
{
    public function __construct(
        private readonly ?string $connection = null,
        private readonly string $table = 'tabula_pii_reveal_audits',
    ) {}

    public function tableExists(): bool
    {
        try {
            return Schema::connection($this->connection)->hasTable($this->table);
        } catch (Throwable) {
            return false;
        }
    }

    public function record(PiiRevealAuditRecord $record): void
    {
        try {
            $this->db()->table($this->table)->insert([
                'id' => $record->id,
                'event_type' => $record->eventType,
                'outcome' => $record->outcome,
                'table_class' => $record->tableClass,
                'table_name' => $record->tableName,
                'column_key' => $record->columnKey,
                'column_label' => $record->columnLabel,
                'row_key_hash' => $record->rowKeyHash,
                'tenant_id' => $record->tenantId,
                'actor_id' => $record->actorId,
                'actor_type' => $record->actorType,
                'actor_identifier' => $record->actorIdentifier,
                'reason_code' => $record->reasonCode,
                'reason_note' => $record->reasonNote,
                'ttl_seconds' => max(0, $record->ttlSeconds),
                'ip_address' => $record->ipAddress,
                'user_agent_hash' => $record->userAgentHash,
                'request_id' => $record->requestId,
                'parent_audit_id' => $record->parentAuditId,
                'granted_at' => $record->grantedAt !== null
                    ? CarbonImmutable::parse($record->grantedAt, 'UTC')->toDateTimeString()
                    : null,
                'expires_at' => $record->expiresAt !== null
                    ? CarbonImmutable::parse($record->expiresAt, 'UTC')->toDateTimeString()
                    : null,
                'created_at' => $record->createdAt !== ''
                    ? CarbonImmutable::parse($record->createdAt, 'UTC')->toDateTimeString()
                    : CarbonImmutable::now('UTC')->toDateTimeString(),
            ]);
        } catch (Throwable $e) {
            if (! $this->tableExists()) {
                throw PiiRevealAuditException::tableMissing($this->table);
            }

            throw PiiRevealAuditException::writeFailed($this->table, $e);
        }
    }

    public function pruneOlderThan(int $retentionDays): int
    {
        if ($retentionDays < 1 || ! $this->tableExists()) {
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
