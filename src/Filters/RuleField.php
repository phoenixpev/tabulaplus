<?php

declare(strict_types=1);

namespace Tabula\Filters;

use BackedEnum;
use Illuminate\Support\Str;
use Illuminate\Support\Traits\Macroable;
use Tabula\Support\JsonPathSql;
use UnitEnum;

/**
 * Strongly typed field definition for QueryBuilderFilter with allowlisted operators per data type.
 */
class RuleField
{
    use Macroable;

    /** @var array<string, list<string>> */
    public const array DEFAULT_OPERATORS = [
        'text' => ['equals', 'not_equals', 'contains', 'not_contains', 'starts_with', 'ends_with', 'is_empty', 'is_not_empty'],
        'number' => ['equals', 'not_equals', 'gt', 'gte', 'lt', 'lte', 'between', 'is_empty', 'is_not_empty'],
        'enum' => ['equals', 'not_equals', 'in', 'not_in', 'is_empty', 'is_not_empty'],
        'date' => ['on', 'before', 'after', 'between', 'in_last_days', 'in_next_days', 'is_empty', 'is_not_empty'],
        'boolean' => ['is_true', 'is_false'],
    ];

    protected string $key;

    protected string $label;

    protected string $type;

    protected string $column;

    protected ?string $jsonPath = null;

    protected int|float $multiplier = 1;

    /** @var list<array{value: string, label: string}> */
    protected array $options = [];

    /** @var list<string> */
    protected array $operators;

    final protected function __construct(string $key, string $type, ?string $label = null)
    {
        $this->key = $key;
        $this->type = $type;
        $this->label = $label ?? Str::headline($key);
        $this->column = $key;
        $this->operators = self::DEFAULT_OPERATORS[$type] ?? self::DEFAULT_OPERATORS['text'];
    }

    public static function text(string $key, ?string $label = null): static
    {
        return new static($key, 'text', $label);
    }

    public static function number(string $key, ?string $label = null): static
    {
        return new static($key, 'number', $label);
    }

    /**
     * @param  class-string<UnitEnum>|array<int|string, string>|null  $optionsOrEnum
     */
    public static function enum(string $key, ?string $label = null, array|string|null $optionsOrEnum = null): static
    {
        $instance = new static($key, 'enum', $label);

        if ($optionsOrEnum !== null) {
            $instance->options($optionsOrEnum);
        }

        return $instance;
    }

    public static function date(string $key, ?string $label = null): static
    {
        return new static($key, 'date', $label);
    }

    public static function boolean(string $key, ?string $label = null): static
    {
        return new static($key, 'boolean', $label);
    }

    public function column(string $column): static
    {
        $this->column = $column;

        return $this;
    }

    public function jsonPath(string $path): static
    {
        $normalized = JsonPathSql::toEloquentAttribute($path);
        $this->jsonPath = $normalized;
        $this->column = $normalized;

        return $this;
    }

    public function multiplier(int|float $factor = 1): static
    {
        $this->multiplier = $factor;

        return $this;
    }

    /**
     * @param  class-string<UnitEnum>|array<int|string, string>  $optionsOrEnum
     */
    public function options(array|string $optionsOrEnum): static
    {
        $normalized = [];

        if (is_string($optionsOrEnum) && enum_exists($optionsOrEnum)) {
            foreach ($optionsOrEnum::cases() as $case) {
                $val = $case instanceof BackedEnum ? (string) $case->value : $case->name;
                $label = method_exists($case, 'label')
                    ? (string) $case->label()
                    : Str::headline($case->name);
                $normalized[] = ['value' => $val, 'label' => $label];
            }
        } elseif (is_array($optionsOrEnum)) {
            foreach ($optionsOrEnum as $k => $v) {
                if (is_array($v) && isset($v['value'])) {
                    $normalized[] = [
                        'value' => (string) $v['value'],
                        'label' => (string) ($v['label'] ?? $v['value']),
                    ];

                    continue;
                }

                $val = is_int($k) ? (string) $v : (string) $k;
                $normalized[] = [
                    'value' => $val,
                    'label' => (string) $v,
                ];
            }
        }

        $this->options = $normalized;

        return $this;
    }

    /**
     * @param  list<string>  $operators
     */
    public function operators(array $operators): static
    {
        $allowed = self::DEFAULT_OPERATORS[$this->type] ?? [];
        $this->operators = array_values(array_intersect($operators, $allowed));

        return $this;
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getColumn(): string
    {
        return $this->column;
    }

    public function getJsonPath(): ?string
    {
        return $this->jsonPath;
    }

    public function hasJsonPath(): bool
    {
        return $this->jsonPath !== null;
    }

    public function getMultiplier(): int|float
    {
        return $this->multiplier;
    }

    /**
     * @return list<string>
     */
    public function getOperators(): array
    {
        return $this->operators;
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public function getOptions(): array
    {
        return $this->options;
    }

    /**
     * @return list<string>|null
     */
    public function allowedOptionValues(): ?array
    {
        if ($this->options === []) {
            return null;
        }

        return array_values(array_map(
            static fn (array $opt): string => $opt['value'],
            $this->options,
        ));
    }

    public function scaleNumber(float $raw): int|float
    {
        $scaled = round($raw * $this->multiplier, 6);

        return fmod($scaled, 1.0) === 0.0 ? (int) $scaled : $scaled;
    }

    /**
     * @return array<string, mixed>
     */
    public function toSchema(): array
    {
        $schema = [
            'key' => $this->key,
            'label' => $this->label,
            'type' => $this->type,
            'operators' => $this->operators,
        ];

        if ($this->options !== []) {
            $schema['options'] = $this->options;
        }

        if ($this->multiplier != 1) {
            $schema['multiplier'] = $this->multiplier;
        }

        return $schema;
    }
}
