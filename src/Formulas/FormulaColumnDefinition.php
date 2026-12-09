<?php

declare(strict_types=1);

namespace Tabula\Formulas;

/**
 * Immutable formula column definition persisted by a FormulaColumnProvider.
 */
final readonly class FormulaColumnDefinition
{
    public function __construct(
        public ?string $id,
        public string $key,
        public string $label,
        public string $expression,
        public string $format = 'number',
        public ?int $decimals = null,
        public ?string $currency = null,
        public ?string $suffix = null,
        public ?string $dateFormat = null,
        public bool $sqlSortable = false,
        public ?string $ownerType = null,
        public ?string $ownerId = null,
        public bool $isShared = true,
        public int $position = 0,
        public ?string $updatedAt = null,
        public bool $inCents = false,
    ) {}

    /**
     * Deterministic SHA-256 fingerprint for schema drift detection and tenant cache isolation.
     */
    public function fingerprint(): string
    {
        return hash('sha256', json_encode([
            'id' => $this->id,
            'key' => $this->key,
            'label' => $this->label,
            'expression' => $this->expression,
            'format' => $this->format,
            'decimals' => $this->decimals,
            'currency' => $this->currency,
            'suffix' => $this->suffix,
            'date_format' => $this->dateFormat,
            'sql_sortable' => $this->sqlSortable,
            'is_shared' => $this->isShared,
            'position' => $this->position,
            'updated_at' => $this->updatedAt,
            'in_cents' => $this->inCents,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Serialize to the frozen FormulaColumnMetaSchema wire structure.
     *
     * @return array<string, mixed>
     */
    public function toSchemaArray(bool $canEdit, bool $canDelete): array
    {
        $schema = [
            'id' => (string) ($this->id ?? ''),
            'key' => $this->key,
            'label' => $this->label,
            'expression' => $this->expression,
            'format' => $this->format,
            'currency' => $this->currency,
            'suffix' => $this->suffix,
            'sql_sortable' => $this->sqlSortable,
            'can_edit' => $canEdit,
            'can_delete' => $canDelete,
        ];

        if ($this->decimals !== null) {
            $schema['decimals'] = $this->decimals;
        }

        return $schema;
    }
}
