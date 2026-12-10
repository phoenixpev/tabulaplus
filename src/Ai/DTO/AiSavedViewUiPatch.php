<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable validated column/UI layout patch extracted from an AI Saved View proposal.
 */
final readonly class AiSavedViewUiPatch
{
    /**
     * @param  list<string>|null  $visibleColumns
     * @param  list<string>|null  $columnOrder
     * @param  list<string>|null  $pinnedLeft
     * @param  list<string>|null  $pinnedRight
     * @param  array<string, int|float>|null  $columnWidths
     * @param  'merge'|'only'|string  $columnsMode
     * @param  list<array<string, mixed>>|null  $formattingRules
     */
    public function __construct(
        public ?array $visibleColumns = null,
        public ?array $columnOrder = null,
        public ?array $pinnedLeft = null,
        public ?array $pinnedRight = null,
        public ?array $columnWidths = null,
        public string $columnsMode = 'merge',
        public ?array $formattingRules = null,
    ) {}

    public function isEmpty(): bool
    {
        return $this->visibleColumns === null
            && $this->columnOrder === null
            && $this->pinnedLeft === null
            && $this->pinnedRight === null
            && ($this->columnWidths === null || $this->columnWidths === [])
            && $this->formattingRules === null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $columns = [];

        if ($this->visibleColumns !== null) {
            $columns['visible'] = $this->visibleColumns;
        }

        if ($this->columnOrder !== null) {
            $columns['order'] = $this->columnOrder;
        }

        if ($this->pinnedLeft !== null || $this->pinnedRight !== null) {
            $columns['pinned'] = [
                'left' => $this->pinnedLeft ?? [],
                'right' => $this->pinnedRight ?? [],
            ];
        }

        if ($this->columnWidths !== null && $this->columnWidths !== []) {
            $columns['widths'] = $this->columnWidths;
        }

        $payload = $columns === [] ? [] : ['columns' => $columns];

        if ($this->formattingRules !== null) {
            $payload['formatting_rules'] = $this->formattingRules;
        }

        return $payload;
    }
}
