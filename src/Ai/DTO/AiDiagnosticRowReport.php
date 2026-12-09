<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable per-row eligibility report emitted in Mode 2 action diagnostics.
 */
final readonly class AiDiagnosticRowReport
{
    /**
     * @param  list<string>  $blockerIds
     * @param  list<string>  $reasons
     */
    public function __construct(
        public string $rowKey,
        public string $rowLabel,
        public bool $eligible,
        public array $blockerIds = [],
        public array $reasons = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'row_key' => $this->rowKey,
            'row_label' => $this->rowLabel,
            'eligible' => $this->eligible,
            'blocker_ids' => array_values($this->blockerIds),
            'reasons' => array_values($this->reasons),
        ];
    }
}
