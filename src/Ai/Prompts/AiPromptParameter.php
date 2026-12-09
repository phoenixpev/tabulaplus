<?php

declare(strict_types=1);

namespace Tabula\Ai\Prompts;

use BackedEnum;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tabula\Support\ScalarNormalizer;

/**
 * Fluent builder for typed {param_key} placeholders inside code-defined AiPromptTemplate entries.
 */
final class AiPromptParameter
{
    public const array ALLOWED_TYPES = ['string', 'number', 'date', 'enum'];

    public const int MAX_STRING_LENGTH = 200;

    private string $label;

    private ?string $description = null;

    private ?string $placeholder = null;

    private bool $required = true;

    private string|int|float|null $default = null;

    private ?int $minLength = null;

    private ?int $maxLength = null;

    private int|float|string|null $min = null;

    private int|float|string|null $max = null;

    private int|float|null $step = null;

    /** @var list<array{value: string, label: string}> */
    private array $options = [];

    /** @var array{type: 'filter', filter_key: string}|null */
    private ?array $optionsSource = null;

    private function __construct(
        private readonly string $key,
        private readonly string $type,
        ?string $label = null,
    ) {
        if (preg_match('/^[a-z][a-z0-9_]{0,39}$/', $key) !== 1) {
            throw new InvalidArgumentException("Invalid AI prompt parameter key [{$key}]. Keys must match /^[a-z][a-z0-9_]{0,39}$/.");
        }

        if (! in_array($type, self::ALLOWED_TYPES, true)) {
            throw new InvalidArgumentException("Invalid AI prompt parameter type [{$type}].");
        }

        $cleanLabel = $label !== null ? AiPromptInterpolator::sanitizePlainText($label) : '';
        $this->label = $cleanLabel !== '' ? $cleanLabel : Str::headline($key);
    }

    public static function string(string $key, ?string $label = null): self
    {
        return new self($key, 'string', $label);
    }

    public static function number(string $key, ?string $label = null): self
    {
        return new self($key, 'number', $label);
    }

    public static function date(string $key, ?string $label = null): self
    {
        return new self($key, 'date', $label);
    }

    /**
     * @param  array<int|string, mixed>|class-string<BackedEnum>  $options
     */
    public static function enum(string $key, ?string $label = null, array|string $options = []): self
    {
        $param = new self($key, 'enum', $label);

        if ($options !== [] && $options !== '') {
            $param->options($options);
        }

        return $param;
    }

    /**
     * Alias for enum().
     *
     * @param  array<int|string, mixed>|class-string<BackedEnum>  $options
     */
    public static function select(string $key, ?string $label = null, array|string $options = []): self
    {
        return self::enum($key, $label, $options);
    }

    /**
     * Enum whose allowlisted options are dynamically hydrated from a visible SelectFilter on the table.
     */
    public static function fromFilter(string $filterKey, ?string $label = null, ?string $paramKey = null): self
    {
        $resolvedKey = $paramKey ?? $filterKey;
        $resolvedLabel = $label ?? Str::headline($filterKey);

        return (new self($resolvedKey, 'enum', $resolvedLabel))->optionsFromFilter($filterKey);
    }

    public function label(string $label): self
    {
        $clean = AiPromptInterpolator::sanitizePlainText($label);

        if ($clean !== '') {
            $this->label = $clean;
        }

        return $this;
    }

    public function description(?string $description): self
    {
        if ($description === null) {
            $this->description = null;

            return $this;
        }

        $clean = AiPromptInterpolator::sanitizePlainText($description);
        $this->description = $clean !== '' ? mb_substr($clean, 0, 200) : null;

        return $this;
    }

    public function placeholder(?string $placeholder): self
    {
        if ($placeholder === null) {
            $this->placeholder = null;

            return $this;
        }

        $clean = AiPromptInterpolator::sanitizePlainText($placeholder);
        $this->placeholder = $clean !== '' ? mb_substr($clean, 0, 120) : null;

        return $this;
    }

    public function required(bool $required = true): self
    {
        $this->required = $required;

        return $this;
    }

    public function optional(): self
    {
        return $this->required(false);
    }

    public function default(string|int|float|null $value): self
    {
        $this->default = is_string($value)
            ? AiPromptInterpolator::sanitizePlainText($value)
            : $value;

        return $this;
    }

    public function minLength(int $chars): self
    {
        $this->minLength = max(0, min(self::MAX_STRING_LENGTH, $chars));

        return $this;
    }

    public function maxLength(int $chars): self
    {
        $this->maxLength = max(1, min(self::MAX_STRING_LENGTH, $chars));

        return $this;
    }

    public function min(int|float|string|null $value): self
    {
        $this->min = is_string($value) ? AiPromptInterpolator::sanitizePlainText($value) : $value;

        return $this;
    }

    public function max(int|float|string|null $value): self
    {
        $this->max = is_string($value) ? AiPromptInterpolator::sanitizePlainText($value) : $value;

        return $this;
    }

    public function step(int|float|null $step): self
    {
        $this->step = $step !== null && $step > 0 ? $step : null;

        return $this;
    }

    /**
     * @param  array<int|string, mixed>|class-string<BackedEnum>  $options
     */
    public function options(array|string $options): self
    {
        if ($this->type !== 'enum') {
            throw new InvalidArgumentException("Options can only be configured on enum prompt parameters [{$this->key}].");
        }

        $this->optionsSource = null;
        $this->options = self::normalizeStaticOptions($options, $this->key);

        return $this;
    }

    public function optionsFromFilter(string $filterKey): self
    {
        if ($this->type !== 'enum') {
            throw new InvalidArgumentException("Filter-backed options can only be configured on enum prompt parameters [{$this->key}].");
        }

        $cleanKey = AiPromptInterpolator::sanitizePlainText($filterKey);

        if ($cleanKey === '') {
            throw new InvalidArgumentException("Filter key for prompt parameter [{$this->key}] cannot be empty.");
        }

        $this->options = [];
        $this->optionsSource = [
            'type' => 'filter',
            'filter_key' => $cleanKey,
        ];

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toDefinitionArray(): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'type' => $this->type,
            'required' => $this->required,
            'description' => $this->description,
            'placeholder' => $this->placeholder,
            'default' => $this->default,
            'min_length' => $this->type === 'string' ? $this->minLength : null,
            'max_length' => $this->type === 'string' ? $this->maxLength : null,
            'min' => in_array($this->type, ['number', 'date'], true) ? $this->min : null,
            'max' => in_array($this->type, ['number', 'date'], true) ? $this->max : null,
            'step' => $this->type === 'number' ? $this->step : null,
            'options' => $this->type === 'enum' ? $this->options : [],
            'options_source' => $this->type === 'enum' ? $this->optionsSource : null,
        ];
    }

    /**
     * @param  array<int|string, mixed>|class-string<BackedEnum>  $options
     * @return list<array{value: string, label: string}>
     */
    private static function normalizeStaticOptions(array|string $options, string $paramKey): array
    {
        if (is_string($options)) {
            if (! enum_exists($options) || ! is_subclass_of($options, BackedEnum::class)) {
                throw new InvalidArgumentException("Invalid BackedEnum class [{$options}] for prompt parameter [{$paramKey}].");
            }

            $items = [];

            foreach ($options::cases() as $case) {
                $val = AiPromptInterpolator::sanitizePlainText((string) $case->value);
                $lbl = AiPromptInterpolator::sanitizePlainText(
                    method_exists($case, 'label')
                        ? (string) $case->label()
                        : Str::headline($case->name),
                );

                if ($val !== '') {
                    $items[] = [
                        'value' => $val,
                        'label' => $lbl !== '' ? $lbl : $val,
                    ];
                }
            }

            return $items;
        }

        $isList = array_is_list($options);
        $items = [];
        $seen = [];

        foreach ($options as $key => $entry) {
            if (is_array($entry) && array_key_exists('value', $entry)) {
                $val = ScalarNormalizer::toNullableString($entry['value']);
                $lbl = ScalarNormalizer::toNullableString($entry['label'] ?? $entry['value']) ?? $val;
            } elseif ($entry instanceof BackedEnum) {
                $val = (string) $entry->value;
                $lbl = method_exists($entry, 'label')
                    ? (string) $entry->label()
                    : Str::headline($entry->name);
            } elseif ($isList) {
                $val = ScalarNormalizer::toNullableString($entry);
                $lbl = $val;
            } else {
                $val = (string) $key;
                $lbl = ScalarNormalizer::toNullableString($entry) ?? $val;
            }

            if ($val === null) {
                continue;
            }

            $cleanVal = AiPromptInterpolator::sanitizePlainText($val);
            $cleanLbl = AiPromptInterpolator::sanitizePlainText($lbl ?? $cleanVal);

            if ($cleanVal === '' || isset($seen[$cleanVal])) {
                continue;
            }

            $seen[$cleanVal] = true;
            $items[] = [
                'value' => $cleanVal,
                'label' => $cleanLbl !== '' ? $cleanLbl : $cleanVal,
            ];
        }

        return $items;
    }
}
