<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

use stdClass;
use Tabula\Ai\Enums\AiWhatIfOperation;
use Tabula\Query\DateWindowResolver;

/**
 * Per-actor catalog of simulatable numeric/currency columns and breakdown dimensions,
 * plus Draft 2020-12 structured JSON Schema generation for LLM simulation translation.
 */
final readonly class AiWhatIfCatalog
{
    /**
     * @param  list<AiSimulatableColumn>  $columns
     * @param  list<AiSimulationDimension>  $dimensions
     */
    public function __construct(
        public string $catalogHash,
        public array $columns,
        public array $dimensions,
    ) {}

    public function isEmpty(): bool
    {
        return $this->columns === [];
    }

    public function findColumn(string $key): ?AiSimulatableColumn
    {
        foreach ($this->columns as $column) {
            if ($column->key === $key) {
                return $column;
            }
        }

        return null;
    }

    public function findDimension(string $key): ?AiSimulationDimension
    {
        foreach ($this->dimensions as $dimension) {
            if ($dimension->key === $key) {
                return $dimension;
            }
        }

        return null;
    }

    /**
     * @return list<array{key: string, label: string}>
     */
    public function dimensionSummaries(): array
    {
        return array_values(array_map(
            static fn (AiSimulationDimension $dimension): array => [
                'key' => $dimension->key,
                'label' => $dimension->label,
            ],
            $this->dimensions,
        ));
    }

    /**
     * @return array{
     *     catalog_hash: string,
     *     columns: list<array<string, mixed>>,
     *     dimensions: list<array<string, mixed>>,
     * }
     */
    public function toArray(): array
    {
        return [
            'catalog_hash' => $this->catalogHash,
            'columns' => array_map(
                static fn (AiSimulatableColumn $column): array => $column->toArray(),
                $this->columns,
            ),
            'dimensions' => array_map(
                static fn (AiSimulationDimension $dimension): array => $dimension->toArray(),
                $this->dimensions,
            ),
        ];
    }

    /**
     * Generate a strict Draft 2020-12 JSON Schema constraining LLM simulation proposals to authorized columns,
     * closed-world operations, filters, and dimensions.
     *
     * @return array<string, mixed>
     */
    public function toOutputJsonSchema(AiTableSchema $schema): array
    {
        $columnKeys = array_values(array_map(
            static fn (AiSimulatableColumn $col): string => $col->key,
            $this->columns,
        ));

        $targetColumnSchema = [
            'type' => 'string',
            'description' => 'Allowed numeric or currency column key from catalog.columns.',
        ];
        if ($columnKeys !== []) {
            $targetColumnSchema['enum'] = $columnKeys;
        }

        $scopePatchProps = [];

        if ($schema->searchEnabled) {
            $scopePatchProps['search'] = [
                'type' => ['string', 'null'],
                'maxLength' => max(1, $schema->searchMaxLength),
            ];
        }

        $filterProperties = [];

        foreach ($schema->filters as $filter) {
            $key = is_string($filter['key'] ?? null) ? $filter['key'] : '';

            if ($key === '') {
                continue;
            }

            $filterProperties[$key] = $schema->filterJsonSchemaFor($filter);
        }

        $scopePatchProps['filters'] = [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => $filterProperties === [] ? new stdClass : $filterProperties,
        ];

        if ($schema->tabs !== []) {
            $tabKeys = array_values(array_map(
                static fn (array $tab): string => $tab['key'],
                $schema->tabs,
            ));
            $scopePatchProps['tab'] = [
                'type' => ['string', 'null'],
                'enum' => [...$tabKeys, null],
            ];
        }

        if ($schema->filterPresets !== []) {
            $presetKeys = array_values(array_map(
                static fn (array $preset): string => $preset['key'],
                $schema->filterPresets,
            ));
            $scopePatchProps['filter_presets'] = [
                'type' => 'array',
                'items' => [
                    'type' => 'string',
                    'enum' => $presetKeys,
                ],
            ];
        }

        $scopePatchProps['date_start'] = [
            'type' => ['string', 'null'],
            'format' => 'date',
        ];
        $scopePatchProps['date_end'] = [
            'type' => ['string', 'null'],
            'format' => 'date',
        ];
        $scopePatchProps['date_period'] = [
            'type' => ['string', 'null'],
            'enum' => [...DateWindowResolver::PERIODS, null],
        ];

        $properties = [
            'target_column' => $targetColumnSchema,
            'operation' => [
                'type' => 'string',
                'description' => "Closed-world mathematical transformation. Use discount_percent for '10% off' (value=10), markup_percent for '+8%' (value=8), multiply_percent for '90% of current' (value=90), add_constant for '+\$5' or '-\$2' in display units, set_constant for fixed display value, cap_max for upper cap, floor_min for minimum floor.",
                'enum' => AiWhatIfOperation::values(),
            ],
            'value' => [
                'type' => 'number',
                'description' => 'Numeric operand in percentage points (for percent ops) or display units (e.g., dollars for money columns, never raw SQL or expressions).',
                'minimum' => -1000000000,
                'maximum' => 1000000000,
            ],
            'clamp_min' => [
                'type' => ['number', 'null'],
                'description' => 'Optional lower bound in display units applied after transformation.',
                'minimum' => -1000000000,
                'maximum' => 1000000000,
            ],
            'clamp_max' => [
                'type' => ['number', 'null'],
                'description' => 'Optional upper bound in display units applied after transformation.',
                'minimum' => -1000000000,
                'maximum' => 1000000000,
            ],
            'scope_application' => [
                'type' => 'string',
                'description' => "Use 'active_view' (default) to simulate within the currently filtered view; use 'full_table' ONLY when the user explicitly asks to ignore current active filters.",
                'enum' => ['active_view', 'full_table'],
            ],
            'scope_patch' => [
                'type' => 'object',
                'description' => 'Optional filter/search/tab/filter_presets/date_window subset describing WHICH rows receive the transformation. Leave {} to transform all rows in scope.',
                'additionalProperties' => false,
                'properties' => $scopePatchProps === [] ? new stdClass : $scopePatchProps,
            ],
        ];

        if ($this->dimensions !== []) {
            $dimensionKeys = array_values(array_map(
                static fn (AiSimulationDimension $dimension): string => $dimension->key,
                $this->dimensions,
            ));
            $properties['group_by'] = [
                'type' => ['string', 'null'],
                'description' => 'Optional breakdown dimension key from catalog.dimensions, or null.',
                'enum' => [...$dimensionKeys, null],
            ];
        }

        $properties['scenario_label'] = [
            'type' => 'string',
            'maxLength' => 120,
        ];
        $properties['explanation'] = [
            'type' => 'string',
            'maxLength' => 500,
        ];
        $properties['confidence'] = [
            'type' => 'number',
            'minimum' => 0,
            'maximum' => 1,
        ];
        $properties['ambiguities'] = [
            'type' => 'array',
            'maxItems' => 10,
            'items' => [
                'type' => 'string',
                'maxLength' => 240,
            ],
        ];

        return [
            '$schema' => 'https://json-schema.org/draft/2020-12/schema',
            'type' => 'object',
            'additionalProperties' => false,
            'required' => [
                'target_column',
                'operation',
                'value',
                'scope_application',
                'scope_patch',
                'scenario_label',
                'explanation',
                'confidence',
                'ambiguities',
            ],
            'properties' => $properties,
        ];
    }
}
