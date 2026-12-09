<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable metadata-only What-If simulation translation request passed to TableAiSimulationDriver (zero raw rows).
 */
final readonly class AiWhatIfSimulationRequest
{
    /**
     * @param  array<string, mixed>  $currentState
     */
    public function __construct(
        public string $tableName,
        public string $prompt,
        public AiTableSchema $schema,
        public AiWhatIfCatalog $catalog,
        public array $currentState,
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
            'catalog' => $this->catalog->toArray(),
            'current_state' => $this->currentState,
            'max_output_tokens' => $this->maxOutputTokens,
        ];
    }
}
