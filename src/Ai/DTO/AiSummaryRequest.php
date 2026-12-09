<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable filtered-view executive summary request passed to TableAiDriver::summarizeAggregates().
 */
final readonly class AiSummaryRequest
{
    /**
     * @param  array<string, mixed>  $activeState
     * @param  list<array<string, mixed>>  $sampleRows
     */
    public function __construct(
        public string $tableName,
        public ?string $prompt,
        public AiTableSchema $schema,
        public array $activeState,
        public AiAggregateSnapshot $aggregates,
        public array $sampleRows,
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
            'active_state' => $this->activeState,
            'aggregates' => $this->aggregates->toArray(),
            'sample_rows' => $this->sampleRows,
            'max_output_tokens' => $this->maxOutputTokens,
        ];
    }
}
