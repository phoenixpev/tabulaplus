<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Internal column profiling specification for zero-PII distribution analysis.
 */
final readonly class AiColumnProfileSpec
{
    /**
     * @param  'numeric'|'money'|'date'|'enum'|'boolean'|'string'  $kind
     * @param  list<string>  $allowedEnumValues
     */
    public function __construct(
        public string $key,
        public string $label,
        public string $attribute,
        public ?string $jsonPath,
        public string $kind,
        public ?string $filterKey = null,
        public ?string $filterType = null,
        public int|float $filterMultiplier = 1,
        public bool $inCents = false,
        public ?string $currency = null,
        public array $allowedEnumValues = [],
        public bool $supportsNullFilter = false,
        public ?string $selectRaw = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'attribute' => $this->attribute,
            'json_path' => $this->jsonPath,
            'kind' => $this->kind,
            'filter_key' => $this->filterKey,
            'filter_type' => $this->filterType,
            'filter_multiplier' => $this->filterMultiplier,
            'in_cents' => $this->inCents,
            'currency' => $this->currency,
            'allowed_enum_values' => $this->allowedEnumValues,
            'supports_null_filter' => $this->supportsNullFilter,
        ];
    }

    /**
     * @return array{
     *     filter_key: string,
     *     filter_type: string,
     *     filter_multiplier: int|float,
     *     in_cents: bool,
     *     currency: string|null,
     *     supports_null_filter: bool,
     * }|null
     */
    public function toFilterMeta(): ?array
    {
        if ($this->filterKey === null || $this->filterType === null) {
            return null;
        }

        return [
            'filter_key' => $this->filterKey,
            'filter_type' => $this->filterType,
            'filter_multiplier' => $this->filterMultiplier,
            'in_cents' => $this->inCents,
            'currency' => $this->currency,
            'supports_null_filter' => $this->supportsNullFilter,
        ];
    }
}
