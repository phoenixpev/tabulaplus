<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable row-free natural-language formula authoring request passed to TableAiFormulaDriver::authorFormula().
 */
final readonly class AiFormulaRequest
{
    /**
     * @param  array{
     *     label?: string|null,
     *     expression?: string|null,
     *     format?: string|null,
     *     decimals?: int|null,
     *     currency_code?: string|null,
     *     prefix?: string|null,
     *     suffix?: string|null,
     *     sql_sortable?: bool,
     * }|null  $existingFormula
     */
    public function __construct(
        public string $tableName,
        public string $prompt,
        public AiTableSchema $schema,
        public ?array $existingFormula = null,
        public int $maxOutputTokens = 1024,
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
            'existing_formula' => $this->existingFormula,
            'max_output_tokens' => $this->maxOutputTokens,
        ];
    }
}
