<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable actor-authorized, sensitivity-stripped conditional formatting schema descriptor and Draft 2020-12 JSON Schema generator.
 */
final readonly class AiFormattingSchema
{
    /** @var list<string> */
    public const array DEFAULT_TONES = ['success', 'info', 'warning', 'danger', 'neutral', 'muted'];

    /** @var list<string> */
    public const array DEFAULT_PALETTES = ['emerald', 'sky', 'amber', 'rose', 'indigo', 'violet', 'teal', 'slate'];

    /** @var list<string> */
    public const array DEFAULT_EMPHASES = ['subtle', 'tinted', 'border_start'];

    /** @var list<string> */
    public const array DEFAULT_FONT_WEIGHTS = ['normal', 'medium', 'semibold', 'bold'];

    /** @var list<string> */
    public const array DEFAULT_TEXT_DECORATIONS = ['none', 'line_through', 'underline'];

    /** @var list<string> */
    public const array DEFAULT_INDICATOR_TYPES = ['dot', 'icon', 'badge'];

    /** @var list<string> */
    public const array DEFAULT_INDICATOR_ICONS = [
        'alertCircle',
        'check',
        'info',
        'clock',
        'sparkles',
        'lock',
        'pin',
        'arrowUp',
        'arrowDown',
    ];

    /**
     * @param  list<array<string, mixed>>  $fields
     * @param  list<string>  $allowedTones
     * @param  list<string>  $allowedPalettes
     * @param  list<string>  $allowedEmphases
     * @param  list<string>  $allowedFontWeights
     * @param  list<string>  $allowedTextDecorations
     * @param  list<string>  $allowedIndicatorTypes
     * @param  list<string>  $allowedIndicatorIcons
     */
    public function __construct(
        public string $tableName,
        public string $locale,
        public string $timezone,
        public string $currentDate,
        public array $fields,
        public array $allowedTones = self::DEFAULT_TONES,
        public array $allowedPalettes = self::DEFAULT_PALETTES,
        public array $allowedEmphases = self::DEFAULT_EMPHASES,
        public array $allowedFontWeights = self::DEFAULT_FONT_WEIGHTS,
        public array $allowedTextDecorations = self::DEFAULT_TEXT_DECORATIONS,
        public array $allowedIndicatorTypes = self::DEFAULT_INDICATOR_TYPES,
        public array $allowedIndicatorIcons = self::DEFAULT_INDICATOR_ICONS,
        public bool $allowRowScope = true,
        public bool $allowCellScope = true,
        public bool $allowColumnComparison = true,
        public bool $allowCuratedPalette = true,
        public int $maxRules = 20,
        public int $maxConditionDepth = 2,
        public int $maxPredicatesPerRule = 10,
        public ?string $systemContext = null,
        public string $schemaHash = '',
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
            'allowed_tones' => $this->allowedTones,
            'allowed_palettes' => $this->allowedPalettes,
            'allowed_emphases' => $this->allowedEmphases,
            'allowed_font_weights' => $this->allowedFontWeights,
            'allowed_text_decorations' => $this->allowedTextDecorations,
            'allowed_indicator_types' => $this->allowedIndicatorTypes,
            'allowed_indicator_icons' => $this->allowedIndicatorIcons,
            'allow_row_scope' => $this->allowRowScope,
            'allow_cell_scope' => $this->allowCellScope,
            'allow_column_comparison' => $this->allowColumnComparison,
            'allow_curated_palette' => $this->allowCuratedPalette,
            'max_rules' => $this->maxRules,
            'max_condition_depth' => $this->maxConditionDepth,
            'max_predicates_per_rule' => $this->maxPredicatesPerRule,
            'system_context' => $this->systemContext,
        ];
    }

    /**
     * Generate a strict Draft 2020-12 JSON Schema with unrolled condition depth bounds and zero $ref cycles.
     *
     * @return array<string, mixed>
     */
    public function toOutputJsonSchema(int $maxProposedRules): array
    {
        $fieldKeys = $this->extractFieldKeys();
        $operators = $this->extractOperators();
        $allowedScopes = [];

        if ($this->allowCellScope) {
            $allowedScopes[] = 'cell';
        }

        if ($this->allowRowScope) {
            $allowedScopes[] = 'row';
        }

        $targetColumnSchema = $this->allowCellScope && $fieldKeys !== []
            ? ['type' => ['string', 'null'], 'enum' => [...$fieldKeys, null]]
            : ['type' => 'null', 'enum' => [null]];

        $paletteSchema = $this->allowCuratedPalette && $this->allowedPalettes !== []
            ? ['type' => ['string', 'null'], 'enum' => [...$this->allowedPalettes, null]]
            : ['type' => 'null', 'enum' => [null]];

        $compareColumnSchema = $this->allowColumnComparison && $fieldKeys !== []
            ? ['type' => ['string', 'null'], 'enum' => [...$fieldKeys, null]]
            : ['type' => 'null', 'enum' => [null]];

        $leafSchema = [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['field', 'operator', 'value_type'],
            'properties' => [
                'field' => $fieldKeys !== []
                    ? ['type' => 'string', 'enum' => $fieldKeys]
                    : ['type' => 'string'],
                'operator' => $operators !== []
                    ? ['type' => 'string', 'enum' => $operators]
                    : ['type' => 'string'],
                'value_type' => [
                    'type' => 'string',
                    'enum' => $this->allowColumnComparison ? ['literal', 'column'] : ['literal'],
                ],
                'value' => [
                    'type' => ['string', 'number', 'boolean', 'array', 'null'],
                ],
                'compare_column' => $compareColumnSchema,
            ],
        ];

        $maxDepth = max(1, min(3, $this->maxConditionDepth));
        $maxPredicates = max(1, min(25, $this->maxPredicatesPerRule));
        $conditionSchema = $this->buildConditionGroupSchema(1, $maxDepth, $maxPredicates, $leafSchema);

        $styleSchema = [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['tone', 'palette', 'emphasis', 'font_weight', 'text_decoration', 'indicator', 'tooltip'],
            'properties' => [
                'tone' => $this->nullableStringEnumSchema($this->allowedTones),
                'palette' => $paletteSchema,
                'emphasis' => [
                    'type' => 'string',
                    'enum' => $this->allowedEmphases !== [] ? $this->allowedEmphases : self::DEFAULT_EMPHASES,
                ],
                'font_weight' => $this->nullableStringEnumSchema($this->allowedFontWeights),
                'text_decoration' => $this->nullableStringEnumSchema($this->allowedTextDecorations),
                'indicator' => [
                    'type' => ['object', 'null'],
                    'additionalProperties' => false,
                    'required' => ['type', 'icon', 'label'],
                    'properties' => [
                        'type' => [
                            'type' => 'string',
                            'enum' => $this->allowedIndicatorTypes !== [] ? $this->allowedIndicatorTypes : self::DEFAULT_INDICATOR_TYPES,
                        ],
                        'icon' => $this->nullableStringEnumSchema($this->allowedIndicatorIcons),
                        'label' => [
                            'type' => ['string', 'null'],
                            'maxLength' => 32,
                        ],
                    ],
                ],
                'tooltip' => [
                    'type' => ['string', 'null'],
                    'maxLength' => 160,
                ],
            ],
        ];

        $ruleSchema = [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['name', 'enabled', 'scope', 'target_column', 'condition', 'style'],
            'properties' => [
                'name' => [
                    'type' => 'string',
                    'minLength' => 1,
                    'maxLength' => 80,
                ],
                'enabled' => [
                    'type' => 'boolean',
                ],
                'scope' => $allowedScopes !== []
                    ? ['type' => 'string', 'enum' => $allowedScopes]
                    : ['type' => 'string'],
                'target_column' => $targetColumnSchema,
                'condition' => $conditionSchema,
                'style' => $styleSchema,
            ],
        ];

        return [
            '$schema' => 'https://json-schema.org/draft/2020-12/schema',
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['explanation', 'proposed_rules', 'confidence', 'ambiguities'],
            'properties' => [
                'explanation' => [
                    'type' => 'string',
                    'maxLength' => 300,
                ],
                'proposed_rules' => [
                    'type' => 'array',
                    'maxItems' => max(1, min(20, $maxProposedRules)),
                    'items' => $ruleSchema,
                ],
                'confidence' => [
                    'type' => 'number',
                    'minimum' => 0,
                    'maximum' => 1,
                ],
                'ambiguities' => [
                    'type' => 'array',
                    'maxItems' => 6,
                    'items' => [
                        'type' => 'string',
                        'maxLength' => 200,
                    ],
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $leafSchema
     * @return array<string, mixed>
     */
    private function buildConditionGroupSchema(int $depth, int $maxDepth, int $maxPredicates, array $leafSchema): array
    {
        $items = $depth >= $maxDepth
            ? $leafSchema
            : [
                'anyOf' => [
                    $leafSchema,
                    $this->buildConditionGroupSchema($depth + 1, $maxDepth, $maxPredicates, $leafSchema),
                ],
            ];

        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['combinator', 'rules'],
            'properties' => [
                'combinator' => [
                    'type' => 'string',
                    'enum' => ['and', 'or'],
                ],
                'rules' => [
                    'type' => 'array',
                    'minItems' => 1,
                    'maxItems' => $maxPredicates,
                    'items' => $items,
                ],
            ],
        ];
    }

    /**
     * @return list<string>
     */
    private function extractFieldKeys(): array
    {
        $keys = [];

        foreach ($this->fields as $field) {
            $key = $field['key'] ?? null;

            if (is_string($key) && $key !== '' && ! in_array($key, $keys, true)) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * @return list<string>
     */
    private function extractOperators(): array
    {
        $operators = [];

        foreach ($this->fields as $field) {
            foreach (is_array($field['operators'] ?? null) ? $field['operators'] : [] as $op) {
                if (is_string($op) && $op !== '' && ! in_array($op, $operators, true)) {
                    $operators[] = $op;
                }
            }

            if ($this->allowColumnComparison) {
                foreach (is_array($field['column_compare_operators'] ?? null) ? $field['column_compare_operators'] : [] as $op) {
                    if (is_string($op) && $op !== '' && ! in_array($op, $operators, true)) {
                        $operators[] = $op;
                    }
                }
            }
        }

        return $operators;
    }

    /**
     * @param  list<string>  $allowed
     * @return array<string, mixed>
     */
    private function nullableStringEnumSchema(array $allowed): array
    {
        if ($allowed === []) {
            return ['type' => 'null', 'enum' => [null]];
        }

        return [
            'type' => ['string', 'null'],
            'enum' => [...$allowed, null],
        ];
    }
}
