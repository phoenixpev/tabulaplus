<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable descriptor of an actor-authorized, allowlisted editable column passed to TableAiBatchEditDriver.
 */
final readonly class AiEditableColumnDescriptor
{
    /**
     * @param  array<string, mixed>  $constraints
     */
    public function __construct(
        public string $key,
        public string $label,
        public string $cellComponent,
        public string $interaction,
        public string $valueType,
        public bool $nullable,
        public array $constraints = [],
        public bool $requiresConfirm = false,
        public ?string $description = null,
        public ?string $unit = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'cell_component' => $this->cellComponent,
            'interaction' => $this->interaction,
            'value_type' => $this->valueType,
            'nullable' => $this->nullable,
            'constraints' => $this->constraints,
            'requires_confirm' => $this->requiresConfirm,
            'description' => $this->description,
            'unit' => $this->unit,
        ];
    }
}
