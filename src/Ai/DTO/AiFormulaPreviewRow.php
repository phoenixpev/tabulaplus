<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable server-evaluated sample row preview entry containing strictly AST-referenced column inputs.
 */
final readonly class AiFormulaPreviewRow
{
    /**
     * @param  array<string, string|int|float|bool|null>  $inputs  Strictly limited to AST referenced_columns
     */
    public function __construct(
        public string $rowKey,
        public array $inputs,
        public mixed $value,
        public ?string $formatted,
    ) {}

    /**
     * @return array{
     *     row_key: string,
     *     inputs: array<string, string|int|float|bool|null>,
     *     value: mixed,
     *     formatted: string|null,
     * }
     */
    public function toArray(): array
    {
        return [
            'row_key' => $this->rowKey,
            'inputs' => $this->inputs,
            'value' => $this->value,
            'formatted' => $this->formatted,
        ];
    }
}
