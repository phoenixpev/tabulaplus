<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable schema-only batch edit staging request passed to TableAiBatchEditDriver::proposeBatchEdits().
 *
 * Contains zero raw database row values, row keys, or MaskedTextCell fields.
 */
final readonly class AiBatchEditRequest
{
    /**
     * @param  list<AiEditableColumnDescriptor>  $editableColumns
     * @param  array<string, mixed>  $currentState
     */
    public function __construct(
        public string $tableName,
        public string $prompt,
        public AiTableSchema $schema,
        public array $editableColumns,
        public array $currentState,
        public int $selectedRowCount,
        public int $maxChanges,
        public int $maxOutputTokens,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'table_name' => $this->tableName,
            'prompt' => $this->prompt,
            'schema' => $this->schema->toArray(),
            'editable_columns' => array_map(
                static fn (AiEditableColumnDescriptor $column): array => $column->toArray(),
                $this->editableColumns,
            ),
            'current_state' => $this->currentState,
            'selected_row_count' => $this->selectedRowCount,
            'max_changes' => $this->maxChanges,
            'max_output_tokens' => $this->maxOutputTokens,
        ];
    }
}
