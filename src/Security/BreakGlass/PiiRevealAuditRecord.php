<?php

declare(strict_types=1);

namespace Tabula\Security\BreakGlass;

/**
 * Immutable zero-plaintext break-glass PII reveal or copy audit event record.
 */
final readonly class PiiRevealAuditRecord
{
    public function __construct(
        public string $id,
        public string $eventType,
        public string $outcome,
        public string $tableClass,
        public string $tableName,
        public string $columnKey,
        public ?string $columnLabel,
        public string $rowKeyHash,
        public ?string $tenantId,
        public string $actorId,
        public ?string $actorType,
        public ?string $actorIdentifier,
        public ?string $reasonCode = null,
        public ?string $reasonNote = null,
        public int $ttlSeconds = 0,
        public ?string $ipAddress = null,
        public ?string $userAgentHash = null,
        public ?string $requestId = null,
        public ?string $parentAuditId = null,
        public ?string $grantedAt = null,
        public ?string $expiresAt = null,
        public string $createdAt = '',
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'event_type' => $this->eventType,
            'outcome' => $this->outcome,
            'table_class' => $this->tableClass,
            'table_name' => $this->tableName,
            'column_key' => $this->columnKey,
            'column_label' => $this->columnLabel,
            'row_key_hash' => $this->rowKeyHash,
            'tenant_id' => $this->tenantId,
            'actor_id' => $this->actorId,
            'actor_type' => $this->actorType,
            'actor_identifier' => $this->actorIdentifier,
            'reason_code' => $this->reasonCode,
            'reason_note' => $this->reasonNote,
            'ttl_seconds' => $this->ttlSeconds,
            'ip_address' => $this->ipAddress,
            'user_agent_hash' => $this->userAgentHash,
            'request_id' => $this->requestId,
            'parent_audit_id' => $this->parentAuditId,
            'granted_at' => $this->grantedAt,
            'expires_at' => $this->expiresAt,
            'created_at' => $this->createdAt,
        ];
    }
}
