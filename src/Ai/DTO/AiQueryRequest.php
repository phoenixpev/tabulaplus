<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable natural-language query translation request passed to TableAiDriver::translateQuery().
 */
final readonly class AiQueryRequest
{
    /**
     * @param  array<string, mixed>  $currentState
     * @param  array<string, mixed>  $currentUiState  Supports column_visibility and layout keys (column_order, column_pinning, density, wrap, column_wrap)
     */
    public function __construct(
        public string $tableName,
        public string $prompt,
        public AiTableSchema $schema,
        public array $currentState,
        public string $mergeMode,
        public int $maxOutputTokens,
        public array $currentUiState = [],
        public int $pinnedTopCount = 0,
        public int $pinnedBottomCount = 0,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $payload = [
            'table_name' => $this->tableName,
            'prompt' => $this->prompt,
            'schema' => $this->schema->toArray(),
            'current_state' => $this->currentState,
            'merge_mode' => $this->mergeMode,
            'max_output_tokens' => $this->maxOutputTokens,
        ];

        if ($this->currentUiState !== []) {
            $payload['current_ui_state'] = $this->currentUiState;
        }

        if ($this->pinnedTopCount > 0 || $this->pinnedBottomCount > 0) {
            $payload['pinned_top_count'] = $this->pinnedTopCount;
            $payload['pinned_bottom_count'] = $this->pinnedBottomCount;
        }

        return $payload;
    }
}
