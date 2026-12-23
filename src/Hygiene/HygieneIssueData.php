<?php

declare(strict_types=1);

namespace Tabula\Hygiene;

use Carbon\CarbonImmutable;
use Tabula\Enums\HygieneSeverity;

/**
 * Immutable DTO representing a single detected data-hygiene rule violation on a table row.
 */
final readonly class HygieneIssueData
{
    public string $message;

    public function __construct(
        public string $tableName,
        public ?string $tenantScope,
        public string $rowId,
        public string $ruleKey,
        public HygieneSeverity $severity,
        public ?string $columnKey,
        string $message,
        public CarbonImmutable $scannedAt,
        public ?string $id = null,
    ) {
        $this->message = mb_substr($message, 0, 500);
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
            'row_id' => $this->rowId,
            'rule_key' => $this->ruleKey,
            'severity' => $this->severity->value,
            'column_key' => $this->columnKey,
            'message' => $this->message,
            'scanned_at' => $this->scannedAt->utc()->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $severity = HygieneSeverity::tryFrom((string) ($data['severity'] ?? 'warning')) ?? HygieneSeverity::Warning;
        $scannedAt = is_string($data['scanned_at'] ?? null) && $data['scanned_at'] !== ''
            ? CarbonImmutable::parse($data['scanned_at'], 'UTC')
            : CarbonImmutable::now('UTC');

        return new self(
            tableName: (string) ($data['table_name'] ?? ''),
            tenantScope: is_string($data['tenant_scope'] ?? null) ? $data['tenant_scope'] : null,
            rowId: (string) ($data['row_id'] ?? ''),
            ruleKey: (string) ($data['rule_key'] ?? ''),
            severity: $severity,
            columnKey: is_string($data['column_key'] ?? null) && $data['column_key'] !== '' ? $data['column_key'] : null,
            message: (string) ($data['message'] ?? ''),
            scannedAt: $scannedAt,
            id: is_string($data['id'] ?? null) ? $data['id'] : null,
        );
    }
}
