<?php

declare(strict_types=1);

namespace Tabula\History\DTO;

use Carbon\CarbonImmutable;

/**
 * Immutable change history audit entry for a tracked table or Eloquent model subject.
 */
final readonly class ChangeHistoryEntry
{
    /**
     * @param  list<FieldChange>  $changes
     * @param  array<string, mixed>  $meta
     * @param  list<string>|null  $changedFields
     */
    public function __construct(
        public string $id,
        public string $tableName,
        public string $subjectType,
        public string $subjectId,
        public ?string $tenantScope,
        public string $event,
        public array $changes,
        public ChangeHistoryActor $actor,
        public CarbonImmutable $occurredAt,
        public ?string $ipAddress = null,
        public ?string $userAgent = null,
        public ?string $reason = null,
        public ?string $ticketId = null,
        public ?string $approvalRequestId = null,
        public ?string $approvalChainKey = null,
        public ?string $batchId = null,
        public ?string $revertedFromEntryId = null,
        public array $meta = [],
        public ?array $changedFields = null,
    ) {}

    /**
     * @return list<string>
     */
    public function changedFieldKeys(): array
    {
        if ($this->changedFields !== null) {
            return $this->changedFields;
        }

        $fields = [];

        foreach ($this->changes as $change) {
            if ($change->field !== '' && ! in_array($change->field, $fields, true)) {
                $fields[] = $change->field;
            }
        }

        return $fields;
    }

    /**
     * @param  list<FieldChange>  $changes
     */
    public function withChanges(array $changes): self
    {
        return new self(
            id: $this->id,
            tableName: $this->tableName,
            subjectType: $this->subjectType,
            subjectId: $this->subjectId,
            tenantScope: $this->tenantScope,
            event: $this->event,
            changes: $changes,
            actor: $this->actor,
            occurredAt: $this->occurredAt,
            ipAddress: $this->ipAddress,
            userAgent: $this->userAgent,
            reason: $this->reason,
            ticketId: $this->ticketId,
            approvalRequestId: $this->approvalRequestId,
            approvalChainKey: $this->approvalChainKey,
            batchId: $this->batchId,
            revertedFromEntryId: $this->revertedFromEntryId,
            meta: $this->meta,
            changedFields: $this->changedFields,
        );
    }
}
