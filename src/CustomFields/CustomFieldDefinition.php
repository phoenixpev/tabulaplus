<?php

declare(strict_types=1);

namespace Tabula\CustomFields;

use Tabula\Enums\CustomFieldType;

/**
 * Immutable custom field schema descriptor resolved from a CustomFieldProvider.
 */
final readonly class CustomFieldDefinition
{
    /**
     * @param  array<string, string>|list<array{value: string, label: string, tone?: string}>  $options
     * @param  list<mixed>  $validationRules
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public string $key,
        public string $label,
        public CustomFieldType $type,
        public CustomFieldStorage $storage,
        public bool $sortable = false,
        public bool $searchable = false,
        public bool $filterable = true,
        public bool $editable = false,
        public bool $exportable = true,
        public bool $importable = false,
        public bool $hiddenByDefault = false,
        public bool $required = false,
        public mixed $defaultValue = null,
        public array $validationRules = [],
        public array $options = [],
        public ?string $currency = null,
        public bool $minorUnits = false,
        public int $decimals = 2,
        public ?string $dateFormat = null,
        public ?string $description = null,
        public ?string $unit = null,
        public int $position = 0,
        public bool $trustedRules = false,
        public array $meta = [],
    ) {}

    /**
     * Deterministic fingerprint fragment for cache and schema drift detection.
     */
    public function fingerprint(): string
    {
        $payload = [
            'key' => $this->key,
            'label' => $this->label,
            'type' => $this->type->value,
            'storage' => $this->storage->fingerprint(),
            'sortable' => $this->sortable,
            'searchable' => $this->searchable,
            'filterable' => $this->filterable,
            'editable' => $this->editable,
            'exportable' => $this->exportable,
            'importable' => $this->importable,
            'hidden_by_default' => $this->hiddenByDefault,
            'required' => $this->required,
            'default_value' => $this->defaultValue,
            'validation_rules' => array_map(
                static fn (mixed $rule): string => is_scalar($rule) ? (string) $rule : get_debug_type($rule),
                $this->validationRules,
            ),
            'options' => $this->options,
            'currency' => $this->currency,
            'minor_units' => $this->minorUnits,
            'decimals' => $this->decimals,
            'date_format' => $this->dateFormat,
            'description' => $this->description,
            'unit' => $this->unit,
            'position' => $this->position,
        ];

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    }
}
