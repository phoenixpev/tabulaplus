<?php

declare(strict_types=1);

namespace Tabula\Exports\Governance;

use Carbon\CarbonImmutable;
use Tabula\AbstractTable;
use Tabula\Enums\ExportApprovalStatus;

/**
 * Immutable approval envelope DTO persisted while an export awaits secondary authorization.
 */
final readonly class ExportApprovalRecord
{
    /**
     * @param  class-string<AbstractTable>  $tableClass
     * @param  array<string, mixed>  $envelope
     */
    public function __construct(
        public string $exportId,
        public string $tableClass,
        public string $tableName,
        public ?string $tenantScope,
        public string $ownerId,
        public ExportApprovalStatus $status,
        public int $rowCount,
        public string $format,
        public ?string $reasonCode,
        public ?string $reasonNote,
        public CarbonImmutable $expiresAt,
        public array $envelope,
        public ?string $decidedBy = null,
        public ?string $decisionNote = null,
        public ?CarbonImmutable $decidedAt = null,
        public ?string $routeNamePrefix = null,
        public string $routeScope = '',
        public string $parentScope = '',
    ) {}

    public function isExpired(): bool
    {
        return $this->expiresAt->isPast();
    }

    public function withDecision(
        ExportApprovalStatus $status,
        string $decidedBy,
        ?string $decisionNote,
        CarbonImmutable $decidedAt,
    ): self {
        return new self(
            exportId: $this->exportId,
            tableClass: $this->tableClass,
            tableName: $this->tableName,
            tenantScope: $this->tenantScope,
            ownerId: $this->ownerId,
            status: $status,
            rowCount: $this->rowCount,
            format: $this->format,
            reasonCode: $this->reasonCode,
            reasonNote: $this->reasonNote,
            expiresAt: $this->expiresAt,
            envelope: $this->envelope,
            decidedBy: $decidedBy,
            decisionNote: $decisionNote,
            decidedAt: $decidedAt,
            routeNamePrefix: $this->routeNamePrefix,
            routeScope: $this->routeScope,
            parentScope: $this->parentScope,
        );
    }
}
