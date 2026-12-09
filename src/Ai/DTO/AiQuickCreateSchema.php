<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

use stdClass;

/**
 * Immutable actor-authorized, sensitivity-stripped QuickCreateField schema descriptor
 * and Draft 2020-12 JSON Schema generator for FEAT-20.
 */
final readonly class AiQuickCreateSchema
{
    /**
     * @param  list<array<string, mixed>>  $fields
     */
    public function __construct(
        public string $tableName,
        public array $fields,
        public string $locale,
        public string $timezone,
        public string $currentDate,
        public ?string $systemContext,
        public string $schemaHash,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'table_name' => $this->tableName,
            'schema_hash' => $this->schemaHash,
            'locale' => $this->locale,
            'timezone' => $this->timezone,
            'current_date' => $this->currentDate,
            'fields' => $this->fields,
            'system_context' => $this->systemContext,
        ];
    }

    /**
     * Generate a strict Draft 2020-12 JSON Schema for structured LLM quick-create field extraction.
     *
     * @return array<string, mixed>
     */
    public function toOutputJsonSchema(): array
    {
        $extractedProperties = [];

        foreach ($this->fields as $field) {
            $name = is_string($field['name'] ?? null) ? $field['name'] : '';

            if ($name === '') {
                continue;
            }

            $kind = is_string($field['kind'] ?? null) ? $field['kind'] : 'text';

            if ($kind === 'money') {
                $extractedProperties[$name] = [
                    'type' => ['object', 'null'],
                    'additionalProperties' => false,
                    'required' => ['major_amount', 'confidence'],
                    'properties' => [
                        'major_amount' => ['type' => ['number', 'null']],
                        'currency' => ['type' => ['string', 'null'], 'pattern' => '^[A-Z]{3}$'],
                        'raw_text' => ['type' => ['string', 'null'], 'maxLength' => 64],
                        'confidence' => ['type' => 'number', 'minimum' => 0, 'maximum' => 1],
                        'source_excerpt' => ['type' => ['string', 'null'], 'maxLength' => 120],
                        'warning' => ['type' => ['string', 'null'], 'maxLength' => 240],
                    ],
                ];

                continue;
            }

            $extractedProperties[$name] = [
                'type' => ['object', 'null'],
                'additionalProperties' => false,
                'required' => ['value', 'confidence'],
                'properties' => [
                    'value' => $this->valueJsonSchema($field, $kind),
                    'confidence' => ['type' => 'number', 'minimum' => 0, 'maximum' => 1],
                    'source_excerpt' => ['type' => ['string', 'null'], 'maxLength' => 120],
                    'warning' => ['type' => ['string', 'null'], 'maxLength' => 240],
                ],
            ];
        }

        return [
            '$schema' => 'https://json-schema.org/draft/2020-12/schema',
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['extracted', 'explanation', 'confidence', 'warnings'],
            'properties' => [
                'extracted' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => $extractedProperties === [] ? new stdClass : $extractedProperties,
                ],
                'explanation' => [
                    'type' => 'string',
                    'maxLength' => 300,
                ],
                'confidence' => [
                    'type' => 'number',
                    'minimum' => 0,
                    'maximum' => 1,
                ],
                'warnings' => [
                    'type' => 'array',
                    'maxItems' => 10,
                    'items' => [
                        'type' => 'string',
                        'maxLength' => 240,
                    ],
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $field
     * @return array<string, mixed>
     */
    private function valueJsonSchema(array $field, string $kind): array
    {
        if ($kind === 'boolean') {
            return ['type' => ['boolean', 'null']];
        }

        if ($kind === 'number') {
            return ['type' => ['number', 'null']];
        }

        if ($kind === 'date') {
            return [
                'type' => ['string', 'null'],
                'pattern' => '^\d{4}-\d{2}-\d{2}$',
            ];
        }

        if ($kind === 'select') {
            $enumValues = [];
            $options = is_array($field['options'] ?? null) ? $field['options'] : [];

            foreach ($options as $option) {
                if (is_array($option) && array_key_exists('value', $option) && is_scalar($option['value'])) {
                    $enumValues[] = (string) $option['value'];
                }
            }

            if (is_array($field['options_map']['options'] ?? null)) {
                foreach ($field['options_map']['options'] as $mappedOptions) {
                    if (! is_array($mappedOptions)) {
                        continue;
                    }

                    foreach ($mappedOptions as $option) {
                        if (is_array($option) && array_key_exists('value', $option) && is_scalar($option['value'])) {
                            $enumValues[] = (string) $option['value'];
                        }
                    }
                }
            }

            $enumValues = array_values(array_unique($enumValues));
            $schema = ['type' => ['string', 'null']];

            if ($enumValues !== []) {
                $schema['enum'] = [...$enumValues, null];
            }

            return $schema;
        }

        $schema = ['type' => ['string', 'null']];
        $maxLength = $this->resolveStringMaxLength($field);

        if ($maxLength !== null) {
            $schema['maxLength'] = $maxLength;
        }

        return $schema;
    }

    /**
     * @param  array<string, mixed>  $field
     */
    private function resolveStringMaxLength(array $field): ?int
    {
        $max = $field['max'] ?? null;

        if (is_numeric($max) && (int) $max > 0) {
            return (int) $max;
        }

        $hints = is_array($field['rule_hints'] ?? null) ? $field['rule_hints'] : [];

        foreach ($hints as $hint) {
            if (! is_string($hint)) {
                continue;
            }

            if (preg_match('/^max:(\d+)$/i', $hint, $matches) === 1) {
                $val = (int) $matches[1];

                if ($val > 0) {
                    return $val;
                }
            }
        }

        return null;
    }
}
