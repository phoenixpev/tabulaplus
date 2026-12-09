<?php

declare(strict_types=1);

namespace Tabula\Exports\Governance;

use Tabula\AbstractTable;

/**
 * Immutable compliance audit metadata and deterministic export fingerprint attached to export events and audit ledgers.
 */
final readonly class ExportAuditContext
{
    /**
     * @param  class-string<AbstractTable>  $tableClass
     * @param  list<string>  $columns
     * @param  array<string, string>  $redactedColumns
     * @param  array<string, mixed>  $activeFilters
     */
    public function __construct(
        public string $exportId,
        public string $fingerprint,
        public string $tableClass,
        public string $tableName,
        public ?string $tenantScope,
        public string $actorId,
        public ?string $actorType,
        public ?string $actorIdentifier,
        public ?string $ip,
        public ?string $userAgentHash,
        public string $format,
        public string $scope,
        public string $mode,
        public int $rowCount,
        public array $columns,
        public ?string $redactionProfile = null,
        public array $redactedColumns = [],
        public array $activeFilters = [],
        public string $search = '',
        public ?string $tab = null,
        public ?string $reasonCode = null,
        public ?string $reasonNote = null,
        public string $approvalStatus = 'not_required',
        public ?string $approvedBy = null,
        public ?string $approvedAt = null,
        public ?string $rejectionReason = null,
        public ?string $auditStore = null,
    ) {}

    public function withApprovalDecision(
        string $approvalStatus,
        ?string $approvedBy = null,
        ?string $approvedAt = null,
        ?string $rejectionReason = null,
    ): self {
        return new self(
            exportId: $this->exportId,
            fingerprint: $this->fingerprint,
            tableClass: $this->tableClass,
            tableName: $this->tableName,
            tenantScope: $this->tenantScope,
            actorId: $this->actorId,
            actorType: $this->actorType,
            actorIdentifier: $this->actorIdentifier,
            ip: $this->ip,
            userAgentHash: $this->userAgentHash,
            format: $this->format,
            scope: $this->scope,
            mode: $this->mode,
            rowCount: $this->rowCount,
            columns: $this->columns,
            redactionProfile: $this->redactionProfile,
            redactedColumns: $this->redactedColumns,
            activeFilters: $this->activeFilters,
            search: $this->search,
            tab: $this->tab,
            reasonCode: $this->reasonCode,
            reasonNote: $this->reasonNote,
            approvalStatus: $approvalStatus,
            approvedBy: $approvedBy,
            approvedAt: $approvedAt,
            rejectionReason: $rejectionReason,
            auditStore: $this->auditStore,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'export_id' => $this->exportId,
            'fingerprint' => $this->fingerprint,
            'table_class' => $this->tableClass,
            'table_name' => $this->tableName,
            'tenant_scope' => $this->tenantScope,
            'actor_id' => $this->actorId,
            'actor_type' => $this->actorType,
            'actor_identifier' => $this->actorIdentifier,
            'ip_address' => $this->ip,
            'user_agent_hash' => $this->userAgentHash,
            'format' => $this->format,
            'scope' => $this->scope,
            'mode' => $this->mode,
            'row_count' => $this->rowCount,
            'columns' => $this->columns,
            'redaction_profile' => $this->redactionProfile,
            'redacted_columns' => $this->redactedColumns,
            'active_filters' => $this->activeFilters,
            'search' => $this->search,
            'tab' => $this->tab,
            'reason_code' => $this->reasonCode,
            'reason_note' => $this->reasonNote,
            'approval_status' => $this->approvalStatus,
            'approved_by' => $this->approvedBy,
            'approved_at' => $this->approvedAt,
            'rejection_reason' => $this->rejectionReason,
            'audit_store' => $this->auditStore,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        /** @var class-string<AbstractTable> $tableClass */
        $tableClass = (string) ($data['table_class'] ?? AbstractTable::class);

        return new self(
            exportId: (string) ($data['export_id'] ?? ''),
            fingerprint: (string) ($data['fingerprint'] ?? ''),
            tableClass: $tableClass,
            tableName: (string) ($data['table_name'] ?? ''),
            tenantScope: isset($data['tenant_scope']) && is_string($data['tenant_scope']) ? $data['tenant_scope'] : null,
            actorId: (string) ($data['actor_id'] ?? ''),
            actorType: isset($data['actor_type']) && is_string($data['actor_type']) ? $data['actor_type'] : null,
            actorIdentifier: isset($data['actor_identifier']) && is_string($data['actor_identifier']) ? $data['actor_identifier'] : null,
            ip: isset($data['ip_address']) && is_string($data['ip_address']) ? $data['ip_address'] : null,
            userAgentHash: isset($data['user_agent_hash']) && is_string($data['user_agent_hash']) ? $data['user_agent_hash'] : null,
            format: (string) ($data['format'] ?? 'csv'),
            scope: (string) ($data['scope'] ?? 'filtered'),
            mode: (string) ($data['mode'] ?? 'sync'),
            rowCount: (int) ($data['row_count'] ?? 0),
            columns: is_array($data['columns'] ?? null) ? array_values(array_map('strval', $data['columns'])) : [],
            redactionProfile: isset($data['redaction_profile']) && is_string($data['redaction_profile']) ? $data['redaction_profile'] : null,
            redactedColumns: is_array($data['redacted_columns'] ?? null) ? $data['redacted_columns'] : [],
            activeFilters: is_array($data['active_filters'] ?? null) ? $data['active_filters'] : [],
            search: (string) ($data['search'] ?? ''),
            tab: isset($data['tab']) && is_string($data['tab']) ? $data['tab'] : null,
            reasonCode: isset($data['reason_code']) && is_string($data['reason_code']) ? $data['reason_code'] : null,
            reasonNote: isset($data['reason_note']) && is_string($data['reason_note']) ? $data['reason_note'] : null,
            approvalStatus: (string) ($data['approval_status'] ?? 'not_required'),
            approvedBy: isset($data['approved_by']) && is_string($data['approved_by']) ? $data['approved_by'] : null,
            approvedAt: isset($data['approved_at']) && is_string($data['approved_at']) ? $data['approved_at'] : null,
            rejectionReason: isset($data['rejection_reason']) && is_string($data['rejection_reason']) ? $data['rejection_reason'] : null,
            auditStore: isset($data['audit_store']) && is_string($data['audit_store']) ? $data['audit_store'] : null,
        );
    }
}
