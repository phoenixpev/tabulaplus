<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable natural-language conditional formatting authoring request passed to ConditionalFormattingAiDriver.
 */
final readonly class AiFormattingRequest
{
    /**
     * @param  list<array<string, mixed>>  $existingRules
     */
    public function __construct(
        public string $tableName,
        public string $prompt,
        public AiFormattingSchema $schema,
        public array $existingRules,
        public string $mergeMode,
        public int $maxProposedRules,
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
            'existing_rules' => $this->existingRules,
            'merge_mode' => $this->mergeMode,
            'max_proposed_rules' => $this->maxProposedRules,
            'max_output_tokens' => $this->maxOutputTokens,
        ];
    }
}
