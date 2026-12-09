<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable sanitized metadata describing a single AI-callable row or bulk action.
 */
final readonly class AiActionDescriptor
{
    /**
     * @param  'row'|'bulk'  $scope
     * @param  list<string>  $examples
     * @param  list<array<string, mixed>>  $fields
     */
    public function __construct(
        public string $key,
        public string $scope,
        public string $label,
        public ?string $description = null,
        public array $examples = [],
        public string $variant = 'default',
        public bool $isBulkEdit = false,
        public array $fields = [],
        public int $maxRecords = 5000,
        public bool $hasCohortConstraint = false,
        public bool $requiresDangerAck = false,
        public ?string $dangerConfirmPhrase = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $sanitizedFields = array_map(
            static function (array $field): array {
                $copy = $field;
                unset($copy['url'], $copy['async_endpoint'], $copy['endpoint']);

                return $copy;
            },
            $this->fields,
        );

        return [
            'key' => $this->key,
            'scope' => $this->scope,
            'label' => $this->label,
            'description' => $this->description,
            'examples' => $this->examples,
            'variant' => $this->variant,
            'is_bulk_edit' => $this->isBulkEdit,
            'fields' => $sanitizedFields,
            'max_records' => $this->maxRecords,
            'has_cohort_constraint' => $this->hasCohortConstraint,
            'requires_danger_ack' => $this->requiresDangerAck,
        ];
    }
}
