<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable quick-create pre-fill extraction request passed to SupportsAiQuickCreate::extractQuickCreateFields().
 */
final readonly class AiQuickCreateRequest
{
    /**
     * @param  array<string, mixed>  $existingValues
     * @param  'fill_empty'|'overwrite'  $mergeMode
     */
    public function __construct(
        public string $tableName,
        public string $snippet,
        public AiQuickCreateSchema $schema,
        public array $existingValues,
        public string $mergeMode,
        public int $maxOutputTokens,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'table_name' => $this->tableName,
            'snippet' => $this->snippet,
            'schema' => $this->schema->toArray(),
            'existing_values' => $this->existingValues,
            'merge_mode' => $this->mergeMode,
            'max_output_tokens' => $this->maxOutputTokens,
        ];
    }
}
