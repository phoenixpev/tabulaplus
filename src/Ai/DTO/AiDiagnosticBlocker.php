<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable structured blocker explanation shared by missing-record and action-eligibility diagnostics.
 */
final readonly class AiDiagnosticBlocker
{
    /**
     * @param  list<string>  $affectedRowKeys
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public string $id,
        public string $category,
        public string $severity,
        public string $title,
        public string $reason,
        public ?string $remediationHint = null,
        public ?string $targetKey = null,
        public ?string $expectedValue = null,
        public ?string $actualValue = null,
        public bool $redacted = false,
        public array $affectedRowKeys = [],
        public array $meta = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'category' => $this->category,
            'severity' => $this->severity,
            'title' => $this->title,
            'reason' => $this->reason,
            'remediation_hint' => $this->remediationHint,
            'target_key' => $this->targetKey,
            'expected_value' => $this->expectedValue,
            'actual_value' => $this->actualValue,
            'redacted' => $this->redacted,
            'affected_row_keys' => array_values($this->affectedRowKeys),
            'meta' => $this->meta,
        ];
    }
}
