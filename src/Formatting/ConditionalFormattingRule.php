<?php

declare(strict_types=1);

namespace Tabula\Formatting;

/**
 * Immutable conditional formatting rule DTO with fluent PHP builders for PresetView::formattingRules().
 */
final readonly class ConditionalFormattingRule
{
    /** @var array<string, string> */
    private const array OPERATOR_ALIASES = [
        '=' => 'equals',
        '==' => 'equals',
        '!=' => 'not_equals',
        '<>' => 'not_equals',
        '>' => 'gt',
        '>=' => 'gte',
        '<' => 'lt',
        '<=' => 'lte',
    ];

    /**
     * @param  array<string, mixed>  $condition
     */
    public function __construct(
        public string $id,
        public string $name,
        public bool $enabled = true,
        public int $priority = 0,
        public string $scope = 'row',
        public ?string $targetColumn = null,
        public array $condition = ['combinator' => 'and', 'rules' => []],
        public ConditionalFormattingStyle $style = new ConditionalFormattingStyle,
    ) {}

    public static function cell(string $id, string $name, string $targetColumn): self
    {
        return new self(
            id: $id,
            name: $name,
            scope: 'cell',
            targetColumn: $targetColumn,
        );
    }

    public static function row(string $id, string $name): self
    {
        return new self(
            id: $id,
            name: $name,
            scope: 'row',
            targetColumn: null,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $scope = is_string($data['scope'] ?? null) ? $data['scope'] : 'row';
        $styleRaw = $data['style'] ?? [];
        $style = $styleRaw instanceof ConditionalFormattingStyle
            ? $styleRaw
            : ConditionalFormattingStyle::fromArray(is_array($styleRaw) ? $styleRaw : []);

        return new self(
            id: is_string($data['id'] ?? null) ? $data['id'] : '',
            name: is_string($data['name'] ?? null) ? $data['name'] : '',
            enabled: is_bool($data['enabled'] ?? null) ? $data['enabled'] : true,
            priority: is_int($data['priority'] ?? null) ? max(0, $data['priority']) : 0,
            scope: $scope,
            targetColumn: $scope === 'row'
                ? null
                : (is_string($data['target_column'] ?? null) ? $data['target_column'] : null),
            condition: is_array($data['condition'] ?? null)
                ? $data['condition']
                : ['combinator' => 'and', 'rules' => []],
            style: $style,
        );
    }

    public static function normalizeOperator(string $operator): string
    {
        $trimmed = trim($operator);

        return self::OPERATOR_ALIASES[$trimmed] ?? $trimmed;
    }

    public function when(string $field, string $operator, mixed $value = null): self
    {
        $leaf = self::buildLiteralLeaf($field, $operator, $value);

        return $this->withCondition([
            'combinator' => 'and',
            'rules' => [$leaf],
        ]);
    }

    public function andWhen(string $field, string $operator, mixed $value = null): self
    {
        return $this->appendLeaf('and', self::buildLiteralLeaf($field, $operator, $value));
    }

    public function orWhen(string $field, string $operator, mixed $value = null): self
    {
        return $this->appendLeaf('or', self::buildLiteralLeaf($field, $operator, $value));
    }

    public function whenColumn(string $field, string $operator, string $compareColumn): self
    {
        $leaf = self::buildColumnLeaf($field, $operator, $compareColumn);

        return $this->withCondition([
            'combinator' => 'and',
            'rules' => [$leaf],
        ]);
    }

    public function andWhenColumn(string $field, string $operator, string $compareColumn): self
    {
        return $this->appendLeaf('and', self::buildColumnLeaf($field, $operator, $compareColumn));
    }

    public function orWhenColumn(string $field, string $operator, string $compareColumn): self
    {
        return $this->appendLeaf('or', self::buildColumnLeaf($field, $operator, $compareColumn));
    }

    /**
     * @param  array<string, mixed>  $condition
     */
    public function condition(array $condition): self
    {
        return $this->withCondition($condition);
    }

    public function enabled(bool $enabled = true): self
    {
        return new self(
            id: $this->id,
            name: $this->name,
            enabled: $enabled,
            priority: $this->priority,
            scope: $this->scope,
            targetColumn: $this->targetColumn,
            condition: $this->condition,
            style: $this->style,
        );
    }

    public function priority(int $priority): self
    {
        return new self(
            id: $this->id,
            name: $this->name,
            enabled: $this->enabled,
            priority: max(0, $priority),
            scope: $this->scope,
            targetColumn: $this->targetColumn,
            condition: $this->condition,
            style: $this->style,
        );
    }

    public function tone(?string $tone): self
    {
        return $this->style($this->style->withTone($tone));
    }

    public function palette(?string $palette): self
    {
        return $this->style($this->style->withPalette($palette));
    }

    public function emphasis(string $emphasis): self
    {
        return $this->style($this->style->withEmphasis($emphasis));
    }

    public function fontWeight(?string $weight): self
    {
        return $this->style($this->style->withFontWeight($weight));
    }

    public function textDecoration(?string $decoration): self
    {
        return $this->style($this->style->withTextDecoration($decoration));
    }

    public function indicator(string $type, ?string $icon = null, ?string $label = null): self
    {
        return $this->style($this->style->withIndicator([
            'type' => $type,
            'icon' => $icon,
            'label' => $label,
        ]));
    }

    public function tooltip(?string $tooltip): self
    {
        return $this->style($this->style->withTooltip($tooltip));
    }

    public function style(ConditionalFormattingStyle $style): self
    {
        return new self(
            id: $this->id,
            name: $this->name,
            enabled: $this->enabled,
            priority: $this->priority,
            scope: $this->scope,
            targetColumn: $this->targetColumn,
            condition: $this->condition,
            style: $style,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'enabled' => $this->enabled,
            'priority' => $this->priority,
            'scope' => $this->scope,
            'target_column' => $this->scope === 'row' ? null : $this->targetColumn,
            'condition' => $this->condition,
            'style' => $this->style->toArray(),
        ];
    }

    /**
     * @param  array<string, mixed>  $condition
     */
    private function withCondition(array $condition): self
    {
        return new self(
            id: $this->id,
            name: $this->name,
            enabled: $this->enabled,
            priority: $this->priority,
            scope: $this->scope,
            targetColumn: $this->targetColumn,
            condition: $condition,
            style: $this->style,
        );
    }

    /**
     * @param  array<string, mixed>  $leaf
     */
    private function appendLeaf(string $combinator, array $leaf): self
    {
        $existingRules = is_array($this->condition['rules'] ?? null) ? $this->condition['rules'] : [];
        $existingCombinator = ($this->condition['combinator'] ?? 'and') === 'or' ? 'or' : 'and';

        if ($existingRules === []) {
            return $this->withCondition([
                'combinator' => $combinator,
                'rules' => [$leaf],
            ]);
        }

        if ($existingCombinator === $combinator) {
            $existingRules[] = $leaf;

            return $this->withCondition([
                'combinator' => $combinator,
                'rules' => $existingRules,
            ]);
        }

        if (count($existingRules) === 1) {
            $existingRules[] = $leaf;

            return $this->withCondition([
                'combinator' => $combinator,
                'rules' => $existingRules,
            ]);
        }

        return $this->withCondition([
            'combinator' => $combinator,
            'rules' => [
                [
                    'combinator' => $existingCombinator,
                    'rules' => $existingRules,
                ],
                $leaf,
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function buildLiteralLeaf(string $field, string $operator, mixed $value): array
    {
        return [
            'field' => $field,
            'operator' => self::normalizeOperator($operator),
            'value_type' => 'literal',
            'value' => $value,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function buildColumnLeaf(string $field, string $operator, string $compareColumn): array
    {
        return [
            'field' => $field,
            'operator' => self::normalizeOperator($operator),
            'value_type' => 'column',
            'compare_column' => $compareColumn,
        ];
    }
}
