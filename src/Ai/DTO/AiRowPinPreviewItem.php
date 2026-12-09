<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable live-resolved preview entry for an AI row-pinning/unpinning proposal.
 */
final readonly class AiRowPinPreviewItem
{
    /**
     * @param  list<array{key: string, label: string, value: string}>  $summaryCells
     * @param  'top'|'bottom'|null  $currentPin
     * @param  array<string, mixed>|null  $row
     */
    public function __construct(
        public string $key,
        public string $primaryLabel,
        public array $summaryCells,
        public ?string $currentPin,
        public ?array $row = null,
    ) {}

    /**
     * @return array{
     *     key: string,
     *     primary_label: string,
     *     summary_cells: list<array{key: string, label: string, value: string}>,
     *     current_pin: 'top'|'bottom'|null,
     *     row: array<string, mixed>|null,
     * }
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'primary_label' => $this->primaryLabel,
            'summary_cells' => $this->summaryCells,
            'current_pin' => $this->currentPin,
            'row' => $this->row,
        ];
    }
}
