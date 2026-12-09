<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable pre-authorized, pre-validated staged cell draft returned to the batch edit UI for human review.
 */
final readonly class AiStagedCellDraft
{
    public function __construct(
        public string $rowKey,
        public string $rowLabel,
        public string $column,
        public string $columnLabel,
        public string $interaction,
        public mixed $currentValue,
        public mixed $proposedValue,
        public string $currentDisplay,
        public string $proposedDisplay,
        public ?string $version,
        public bool $requiresConfirm = false,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'row_key' => $this->rowKey,
            'row_label' => $this->rowLabel,
            'column' => $this->column,
            'column_label' => $this->columnLabel,
            'interaction' => $this->interaction,
            'current_value' => $this->currentValue,
            'proposed_value' => $this->proposedValue,
            'current_display' => $this->currentDisplay,
            'proposed_display' => $this->proposedDisplay,
            '_version' => $this->version,
            'requires_confirm' => $this->requiresConfirm,
        ];
    }
}
