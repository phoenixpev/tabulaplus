<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable metadata descriptor for an actor-authorized grouping dimension eligible for What-If simulation breakdowns.
 */
final readonly class AiSimulationDimension
{
    /**
     * @param  'row_group'|'column'  $source
     * @param  array<string, string>  $optionLabels
     */
    public function __construct(
        public string $key,
        public string $label,
        public string $source,
        public string $attribute,
        public ?string $jsonPath = null,
        public array $optionLabels = [],
        public bool $sqlGroupable = true,
    ) {}

    public function isSqlGroupable(): bool
    {
        return $this->sqlGroupable;
    }

    /**
     * @return array{key: string, label: string, source: string, option_labels: array<string, string>}
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'source' => $this->source,
            'option_labels' => $this->optionLabels,
        ];
    }
}
