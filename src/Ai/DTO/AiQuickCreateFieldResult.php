<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable per-field extraction, conversion, and dry-run validation metadata for an AI quick-create proposal.
 */
final readonly class AiQuickCreateFieldResult
{
    /**
     * @param  'filled'|'needs_review'|'missing_required'|'rejected'|'unchanged'  $status
     * @param  list<string>  $warnings
     * @param  list<string>  $validationErrors
     */
    public function __construct(
        public string $field,
        public string $label,
        public string $status,
        public mixed $value,
        public float $confidence,
        public ?string $sourceExcerpt = null,
        public ?string $normalizedNote = null,
        public array $warnings = [],
        public array $validationErrors = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'field' => $this->field,
            'label' => $this->label,
            'status' => $this->status,
            'value' => $this->value,
            'confidence' => $this->confidence,
            'source_excerpt' => $this->sourceExcerpt,
            'normalized_note' => $this->normalizedNote,
            'warnings' => $this->warnings,
            'validation_errors' => $this->validationErrors,
        ];
    }
}
