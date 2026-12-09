<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable metadata descriptor for an actor-authorized numeric or currency column eligible for What-If simulation.
 */
final readonly class AiSimulatableColumn
{
    /**
     * @param  'money'|'number'  $kind
     * @param  'sql'|'chunked_php'  $executionStrategy
     */
    public function __construct(
        public string $key,
        public string $label,
        public string $kind,
        public bool $inCents,
        public ?string $currency,
        public ?string $currencyColumn,
        public int $decimals,
        public ?string $prefix,
        public ?string $suffix,
        public ?string $unit,
        public bool $allowNegative,
        public bool $editable,
        public string $executionStrategy,
        public ?string $locale = null,
    ) {}

    /**
     * @return array{
     *     in_cents: bool,
     *     decimals: int,
     *     prefix: string|null,
     *     suffix: string|null,
     *     unit: string|null,
     *     locale: string|null,
     * }
     */
    public function toTargetFormatArray(): array
    {
        return [
            'in_cents' => $this->inCents,
            'decimals' => $this->decimals,
            'prefix' => $this->prefix,
            'suffix' => $this->suffix,
            'unit' => $this->unit,
            'locale' => $this->locale,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'kind' => $this->kind,
            'in_cents' => $this->inCents,
            'currency' => $this->currency,
            'currency_column' => $this->currencyColumn,
            'decimals' => $this->decimals,
            'prefix' => $this->prefix,
            'suffix' => $this->suffix,
            'unit' => $this->unit,
            'locale' => $this->locale,
            'allow_negative' => $this->allowNegative,
            'editable' => $this->editable,
            'execution_strategy' => $this->executionStrategy,
        ];
    }
}
