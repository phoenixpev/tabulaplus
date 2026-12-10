<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable raw driver response returned by SupportsAiQuickCreate::extractQuickCreateFields() prior to PHP validation.
 */
final readonly class AiQuickCreateDriverResponse
{
    /**
     * @param  array<string, mixed>  $extractedValues
     * @param  array<string, array{confidence?: float, source_excerpt?: ?string, warning?: ?string}>  $fieldMeta
     * @param  list<string>  $warnings
     */
    public function __construct(
        public array $extractedValues,
        public array $fieldMeta = [],
        public string $explanation = '',
        public float $confidence = 1.0,
        public array $warnings = [],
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
            'extracted_values' => $this->extractedValues,
            'field_meta' => $this->fieldMeta,
            'explanation' => $this->explanation,
            'confidence' => $this->confidence,
            'warnings' => $this->warnings,
            'usage' => $this->usage?->toArray(),
            'model' => $this->model,
        ];
    }
}
