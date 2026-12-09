<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable live-resolved comparison preview item holding redacted summary metadata and a serialized TableRow.
 */
final readonly class AiCompareRowsPreviewItem
{
    /**
     * @param  list<array{key: string, label: string, value: string}>  $summaryCells
     * @param  array<string, mixed>  $row
     */
    public function __construct(
        public string $key,
        public string $primaryLabel,
        public array $summaryCells,
        public array $row,
        public ?string $matchedTerm = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $payload = [
            'key' => $this->key,
            'primary_label' => $this->primaryLabel,
            'summary_cells' => $this->summaryCells,
            'row' => $this->row,
        ];

        if ($this->matchedTerm !== null) {
            $payload['matched_term'] = $this->matchedTerm;
        }

        return $payload;
    }
}
