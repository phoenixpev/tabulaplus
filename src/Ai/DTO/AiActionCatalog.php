<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

use stdClass;

/**
 * Immutable actor-authorized catalog of AI-callable actions and Draft 2020-12 JSON Schema builder.
 */
final readonly class AiActionCatalog
{
    /**
     * @param  list<AiActionDescriptor>  $actions
     */
    public function __construct(
        public array $actions,
        public string $catalogHash,
    ) {}

    public function isEmpty(): bool
    {
        return $this->actions === [];
    }

    public function hasScope(string $scope): bool
    {
        foreach ($this->actions as $descriptor) {
            if ($descriptor->scope === $scope) {
                return true;
            }
        }

        return false;
    }

    public function find(string $key, string $scope): ?AiActionDescriptor
    {
        foreach ($this->actions as $descriptor) {
            if ($descriptor->key === $key && $descriptor->scope === $scope) {
                return $descriptor;
            }
        }

        return null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function toArray(): array
    {
        return array_map(
            static fn (AiActionDescriptor $descriptor): array => $descriptor->toArray(),
            $this->actions,
        );
    }

    /**
     * Build a strict Draft 2020-12 JSON Schema constraining structured action proposals to the actor catalog and table schema.
     *
     * @return array<string, mixed>
     */
    public function toOutputJsonSchema(AiTableSchema $schema): array
    {
        $actionKeys = [];
        $scopes = [];
        $inputFieldProperties = [];
        $fieldMetaByName = [];

        foreach ($this->actions as $descriptor) {
            $actionKeys[] = $descriptor->key;
            $scopes[] = $descriptor->scope;

            foreach ($descriptor->fields as $field) {
                $name = is_string($field['name'] ?? null) ? $field['name'] : '';

                if ($name === '') {
                    continue;
                }

                $fieldMetaByName[$name][] = $field;
            }
        }

        $uniqueKeys = array_values(array_unique($actionKeys));
        $uniqueScopes = array_values(array_unique($scopes));

        foreach ($fieldMetaByName as $name => $occurrences) {
            $inputFieldProperties[$name] = $this->buildFieldUnionSchema($occurrences);
        }

        $queryOutput = $schema->toOutputJsonSchema();
        $proposedState = is_array($queryOutput['properties']['proposed_state'] ?? null)
            ? $queryOutput['properties']['proposed_state']
            : ['type' => 'object', 'additionalProperties' => false, 'properties' => new stdClass];
        $rawTargetQueryProps = $proposedState['properties'] ?? [];
        $targetQueryProps = is_array($rawTargetQueryProps) ? $rawTargetQueryProps : [];
        unset($targetQueryProps['date_start'], $targetQueryProps['date_end'], $targetQueryProps['date_period']);

        $targetQuerySchema = [
            'type' => ['object', 'null'],
            'description' => 'Target table filters/search/tab matching target records when target_mode is "query".',
            'additionalProperties' => false,
            'properties' => $targetQueryProps === [] ? new stdClass : $targetQueryProps,
        ];

        $actionKeySchema = ['type' => 'string'];
        if ($uniqueKeys !== []) {
            $actionKeySchema['enum'] = $uniqueKeys;
        }

        $scopeSchema = ['type' => 'string', 'enum' => $uniqueScopes !== [] ? $uniqueScopes : ['row', 'bulk']];

        return [
            '$schema' => 'https://json-schema.org/draft/2020-12/schema',
            'type' => 'object',
            'additionalProperties' => false,
            'required' => [
                'action_key',
                'scope',
                'target_mode',
                'target_query',
                'input_values',
                'explanation',
                'confidence',
                'ambiguities',
            ],
            'properties' => [
                'action_key' => $actionKeySchema,
                'scope' => $scopeSchema,
                'target_mode' => [
                    'type' => 'string',
                    'enum' => ['query', 'current_selection', 'context_row'],
                ],
                'target_query' => $targetQuerySchema,
                'input_values' => [
                    'type' => 'object',
                    'description' => 'Only field values belonging to the selected action_key.',
                    'additionalProperties' => false,
                    'properties' => $inputFieldProperties === [] ? new stdClass : $inputFieldProperties,
                ],
                'explanation' => [
                    'type' => 'string',
                    'maxLength' => 400,
                ],
                'confidence' => [
                    'type' => 'number',
                    'minimum' => 0,
                    'maximum' => 1,
                ],
                'ambiguities' => [
                    'type' => 'array',
                    'maxItems' => 5,
                    'items' => [
                        'type' => 'string',
                        'maxLength' => 240,
                    ],
                ],
            ],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $occurrences
     * @return array<string, mixed>
     */
    private function buildFieldUnionSchema(array $occurrences): array
    {
        $types = [];
        $enumValues = [];
        $allStaticSelect = true;

        foreach ($occurrences as $field) {
            $type = is_string($field['type'] ?? null) ? $field['type'] : 'text';

            if ($type === 'checkbox' || $type === 'toggle') {
                $types[] = 'boolean';
                $allStaticSelect = false;
            } elseif ($type === 'number') {
                $types[] = 'number';
                $allStaticSelect = false;
            } elseif ($type === 'multiselect' || $type === 'multi_select') {
                $types[] = 'array';
                $allStaticSelect = false;
            } elseif ($type === 'select') {
                $types[] = 'string';
                $options = is_array($field['options'] ?? null) ? $field['options'] : [];
                $hasMap = is_array($field['options_map'] ?? null);

                if ($hasMap || $options === []) {
                    $allStaticSelect = false;
                } else {
                    foreach ($options as $opt) {
                        if (is_array($opt) && array_key_exists('value', $opt)) {
                            $enumValues[] = (string) $opt['value'];
                        }
                    }
                }
            } else {
                $types[] = 'string';
                $allStaticSelect = false;
            }
        }

        $uniqueTypes = array_values(array_unique($types));
        $uniqueTypes[] = 'null';

        $schema = ['type' => array_values(array_unique($uniqueTypes))];

        if ($allStaticSelect && $enumValues !== []) {
            $schema['enum'] = [...array_values(array_unique($enumValues)), null];
        }

        return $schema;
    }
}
