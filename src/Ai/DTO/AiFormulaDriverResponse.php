<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable raw driver response returned by TableAiFormulaDriver::authorFormula() prior to PHP AST validation.
 */
final readonly class AiFormulaDriverResponse
{
    /**
     * @param  list<string>  $ambiguities
     */
    public function __construct(
        public string $label,
        public string $expression,
        public string $format,
        public ?int $decimals = null,
        public ?string $currencyCode = null,
        public ?string $prefix = null,
        public ?string $suffix = null,
        public bool $sqlSortable = false,
        public string $explanation = '',
        public float $confidence = 1.0,
        public array $ambiguities = [],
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
            'label' => $this->label,
            'expression' => $this->expression,
            'format' => $this->format,
            'decimals' => $this->decimals,
            'currency_code' => $this->currencyCode,
            'prefix' => $this->prefix,
            'suffix' => $this->suffix,
            'sql_sortable' => $this->sqlSortable,
            'explanation' => $this->explanation,
            'confidence' => $this->confidence,
            'ambiguities' => $this->ambiguities,
            'usage' => $this->usage?->toArray(),
            'model' => $this->model,
        ];
    }
}
