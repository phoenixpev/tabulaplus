<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable natural-language Saved View proposal request passed to SupportsAiSavedViews::proposeSavedView().
 */
final readonly class AiSavedViewRequest
{
    /**
     * @param  array<string, mixed>  $currentState
     * @param  array<string, mixed>  $currentUiState
     */
    public function __construct(
        public string $tableName,
        public string $prompt,
        public AiTableSchema $schema,
        public array $currentState,
        public array $currentUiState,
        public AiSavedViewContext $viewContext,
        public int $maxOutputTokens,
        public ?AiFormattingSchema $formattingSchema = null,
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
            'current_ui_state' => $this->currentUiState,
            'view_context' => $this->viewContext->toArray(),
            'max_output_tokens' => $this->maxOutputTokens,
        ];

        if ($this->formattingSchema !== null) {
            $payload['formatting_schema'] = $this->formattingSchema->toArray();
        }

        return $payload;
    }
}
