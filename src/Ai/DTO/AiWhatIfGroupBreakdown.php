<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Per-dimension breakdown entry within a single currency bucket (including reconciled Other overflow bucket).
 */
final readonly class AiWhatIfGroupBreakdown
{
    public function __construct(
        public string $key,
        public string $label,
        public bool $isOther,
        public int $totalRows,
        public int $affectedRows,
        public int $unaffectedRows,
        public AiWhatIfMetricPair $overall,
        public AiWhatIfMetricPair $affectedSubset,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'is_other' => $this->isOther,
            'total_rows' => $this->totalRows,
            'affected_rows' => $this->affectedRows,
            'unaffected_rows' => $this->unaffectedRows,
            'overall' => $this->overall->toArray(),
            'affected_subset' => $this->affectedSubset->toArray(),
        ];
    }
}
