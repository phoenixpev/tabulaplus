<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable raw driver response returned by TableAiBatchEditDriver::proposeBatchEdits() prior to PHP staging.
 */
final readonly class AiBatchEditDriverResponse
{
    /**
     * @param  array<string, mixed>  $targetQuery
     * @param  list<array{column_key: string, interaction: string, value: mixed}>  $edits
     * @param  list<string>  $ambiguities
     */
    public function __construct(
        public string $targetScope,
        public array $targetQuery,
        public array $edits,
        public string $explanation,
        public float $confidence = 1.0,
        public array $ambiguities = [],
        public ?AiTokenUsage $usage = null,
        public ?string $model = null,
        public bool $schemaFallback = false,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'target_scope' => $this->targetScope,
            'target_query' => $this->targetQuery,
            'edits' => $this->edits,
            'explanation' => $this->explanation,
            'confidence' => $this->confidence,
            'ambiguities' => $this->ambiguities,
            'usage' => $this->usage?->toArray(),
            'model' => $this->model,
        ];
    }
}
