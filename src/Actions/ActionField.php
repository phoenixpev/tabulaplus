<?php

declare(strict_types=1);

namespace Tabula\Actions;

use BackedEnum;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Tabula\Support\FriendlyValidationMessages;

/**
 * Schema-driven and reactive modal/quick-create input field definition.
 */
class ActionField
{
    protected string $label;

    protected ?string $placeholder = null;

    protected mixed $default = null;

    protected bool $hasDefault = false;

    /** @var array<int|string, mixed>|Closure|string */
    protected array|Closure|string $options = [];

    protected ?string $optionsMapField = null;

    /** @var array<string, array<int|string, mixed>> */
    protected array $optionsMap = [];

    protected bool $required = false;

    protected bool $nullable = false;

    protected int|float|null $min = null;

    protected int|float|null $max = null;

    /** @var list<mixed> */
    protected array $rules = [];

    /** @var array<int|string, mixed> */
    protected array $messages = [];

    /** @var array{field: string, operator: string, value: mixed}|null */
    protected ?array $visibleWhen = null;

    /** @var array{field: string, operator: string, value: mixed}|null */
    protected ?array $requiredWhen = null;

    protected ?string $aiHint = null;

    protected function __construct(
        protected readonly string $name,
        protected readonly string $type,
        ?string $label = null,
    ) {
        $this->label = $label ?? Str::headline($name);
    }

    public static function text(string $name, ?string $label = null): static
    {
        return new static($name, 'text', $label);
    }

    public static function textarea(string $name, ?string $label = null): static
    {
        return new static($name, 'textarea', $label);
    }

    public static function number(string $name, ?string $label = null): static
    {
        return new static($name, 'number', $label);
    }

    /**
     * @param  array<int|string, mixed>|Closure|class-string<BackedEnum>  $options
     */
    public static function select(string $name, ?string $label = null, array|Closure|string $options = []): static
    {
        return (new static($name, 'select', $label))->options($options);
    }

    public static function checkbox(string $name, ?string $label = null): static
    {
        return new static($name, 'checkbox', $label);
    }

    public static function date(string $name, ?string $label = null): static
    {
        return new static($name, 'date', $label);
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function label(string $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function placeholder(?string $placeholder): static
    {
        $this->placeholder = $placeholder;

        return $this;
    }

    public function default(mixed $value): static
    {
        $this->default = $value;
        $this->hasDefault = true;

        return $this;
    }

    public function hasDefault(): bool
    {
        return $this->hasDefault;
    }

    public function getDefault(): mixed
    {
        return $this->default;
    }

    public function isRequired(): bool
    {
        return $this->required;
    }

    public function hasRequiredCondition(): bool
    {
        return $this->requiredWhen !== null;
    }

    public function hasRequiredRule(): bool
    {
        foreach ($this->rules as $rule) {
            if ($rule === 'required') {
                return true;
            }

            if (is_string($rule) && in_array('required', explode('|', $rule), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int|string, mixed>|Closure|class-string<BackedEnum>  $options
     */
    public function options(array|Closure|string $options): static
    {
        $this->options = $options;

        return $this;
    }

    /**
     * @param  array<string, array<int|string, mixed>>  $map
     */
    public function optionsMap(string $dependsOnField, array $map): static
    {
        $this->optionsMapField = $dependsOnField;
        $this->optionsMap = $map;

        return $this;
    }

    public function required(bool $required = true): static
    {
        $this->required = $required;

        return $this;
    }

    public function nullable(bool $nullable = true): static
    {
        $this->nullable = $nullable;

        return $this;
    }

    public function min(int|float $min): static
    {
        $this->min = $min;

        return $this;
    }

    public function max(int|float $max): static
    {
        $this->max = $max;

        return $this;
    }

    /**
     * @param  list<mixed>  $rules
     */
    public function rules(array $rules): static
    {
        $this->rules = array_values($rules);

        return $this;
    }

    /**
     * @param  array<int|string, mixed>  $messages
     */
    public function messages(array $messages): static
    {
        $this->messages = $messages;

        return $this;
    }

    /**
     * @param  array<int|string, mixed>  $messages
     */
    public function validationMessages(array $messages): static
    {
        return $this->messages($messages);
    }

    /**
     * @return array<int|string, mixed>
     */
    public function getMessages(): array
    {
        return $this->messages;
    }

    public function visibleWhen(string $field, mixed $operatorOrValue, mixed $value = null): static
    {
        $this->visibleWhen = $this->normalizeCondition($field, $operatorOrValue, $value, func_num_args());

        return $this;
    }

    public function requiredWhen(string $field, mixed $operatorOrValue, mixed $value = null): static
    {
        $this->requiredWhen = $this->normalizeCondition($field, $operatorOrValue, $value, func_num_args());

        return $this;
    }

    public function aiHint(?string $hint): static
    {
        if ($hint === null) {
            $this->aiHint = null;

            return $this;
        }

        $cleaned = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $hint);

        if ($cleaned === null) {
            $cleaned = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $hint);
        }

        $trimmed = trim((string) $cleaned);
        $this->aiHint = $trimmed !== '' ? mb_substr($trimmed, 0, 200) : null;

        return $this;
    }

    public function getAiHint(): ?string
    {
        return $this->aiHint;
    }

    public function getPlaceholder(): ?string
    {
        return $this->placeholder;
    }

    public function isNullable(): bool
    {
        return $this->nullable;
    }

    public function getMin(): int|float|null
    {
        return $this->min;
    }

    public function getMax(): int|float|null
    {
        return $this->max;
    }

    /**
     * @return list<mixed>
     */
    public function getRules(): array
    {
        return $this->rules;
    }

    /**
     * @return array{field: string, operator: string, value: mixed}|null
     */
    public function getVisibleWhen(): ?array
    {
        return $this->visibleWhen;
    }

    /**
     * @return array{field: string, operator: string, value: mixed}|null
     */
    public function getRequiredWhen(): ?array
    {
        return $this->requiredWhen;
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public function resolveOptions(Request $request): array
    {
        $source = $this->options instanceof Closure ? ($this->options)($request) : $this->options;

        return $this->normalizeOptionsList($source);
    }

    public function getOptionsMapField(): ?string
    {
        return $this->optionsMapField;
    }

    /**
     * @return array<string, list<array{value: string, label: string}>>
     */
    public function resolveOptionsMap(): array
    {
        if ($this->optionsMapField === null || $this->optionsMap === []) {
            return [];
        }

        $normalizedMap = [];

        foreach ($this->optionsMap as $parentValue => $opts) {
            $normalizedMap[(string) $parentValue] = $this->normalizeOptionsList($opts);
        }

        return $normalizedMap;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function isVisible(array $values): bool
    {
        if ($this->visibleWhen === null) {
            return true;
        }

        return $this->evaluateCondition($this->visibleWhen, $values);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function isRequiredFor(array $values): bool
    {
        if ($this->required) {
            return true;
        }

        if ($this->requiredWhen !== null) {
            return $this->evaluateCondition($this->requiredWhen, $values);
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return list<mixed>
     */
    public function buildRules(array $values, Request $request): array
    {
        $isRequired = $this->isRequiredFor($values);
        $rules = $this->rules;

        $hasPresenceRule = false;

        foreach ($rules as $rule) {
            if ($rule === 'required' || $rule === 'nullable') {
                $hasPresenceRule = true;

                break;
            }
        }

        if ($isRequired) {
            $rules = array_values(array_filter($rules, static fn (mixed $r): bool => $r !== 'nullable'));

            if (! in_array('required', $rules, true)) {
                array_unshift($rules, 'required');
            }
        } elseif (! $hasPresenceRule) {
            array_unshift($rules, 'nullable');
        }

        $hasTypeRule = false;

        foreach ($rules as $rule) {
            if (in_array($rule, ['string', 'integer', 'numeric', 'boolean', 'date', 'array'], true)) {
                $hasTypeRule = true;

                break;
            }
        }

        if (! $hasTypeRule) {
            if ($this->type === 'number') {
                $rules[] = 'numeric';
            } elseif ($this->type === 'checkbox') {
                $rules[] = 'boolean';
            } elseif ($this->type === 'date') {
                $rules[] = 'date';
            } elseif (in_array($this->type, ['text', 'textarea'], true)) {
                $rules[] = 'string';
            }
        }

        if ($this->min !== null) {
            $rules[] = "min:{$this->min}";
        }

        if ($this->max !== null) {
            $rules[] = "max:{$this->max}";
        }

        if ($this->type === 'select') {
            $allowed = $this->resolveOptionValuesForInput($values, $request);

            if ($allowed !== []) {
                $rules[] = Rule::in($allowed);
            }
        }

        return $rules;
    }

    /**
     * Validate input against a list of ActionFields, stripping hidden fields before validation.
     *
     * @param  list<ActionField>  $fields
     * @param  array<string, mixed>  $rawInput
     * @param  list<string>|null  $validateOnly
     * @return array<string, mixed>
     */
    public static function validateFields(
        array $fields,
        array $rawInput,
        Request $request,
        string $errorPrefix = '',
        ?array $validateOnly = null,
    ): array {
        $visibleInput = [];
        $rules = [];
        $attributes = [];
        $customMessages = [];

        foreach ($fields as $field) {
            $name = $field->getName();

            if (! $field->isVisible($rawInput)) {
                continue;
            }

            if (array_key_exists($name, $rawInput)) {
                $visibleInput[$name] = $rawInput[$name];
            }

            $rules[$name] = $field->buildRules($rawInput, $request);
            $attributes[$name] = $field->getLabel();

            foreach ($field->getMessages() as $ruleKey => $message) {
                $ruleKeyStr = (string) $ruleKey;

                if ($ruleKeyStr === '') {
                    continue;
                }

                $customMessages[str_starts_with($ruleKeyStr, "{$name}.") ? $ruleKeyStr : "{$name}.{$ruleKeyStr}"] = $message;
            }
        }

        if ($rules === []) {
            return [];
        }

        $friendlyMessages = FriendlyValidationMessages::forRules($rules, $customMessages, $attributes);
        $validator = Validator::make($visibleInput, $rules, $friendlyMessages, $attributes);

        if ($validator->fails()) {
            $messages = $validator->errors()->messages();

            if ($validateOnly !== null && $validateOnly !== []) {
                $filtered = [];

                foreach ($messages as $fieldKey => $errs) {
                    $prefixed = $errorPrefix !== '' ? "{$errorPrefix}.{$fieldKey}" : $fieldKey;

                    if (in_array($fieldKey, $validateOnly, true) || in_array($prefixed, $validateOnly, true)) {
                        $filtered[$prefixed] = $errs;
                    }
                }

                if ($filtered === []) {
                    return $visibleInput;
                }

                throw ValidationException::withMessages($filtered);
            }

            if ($errorPrefix !== '') {
                $prefixedMessages = [];

                foreach ($messages as $fieldKey => $errs) {
                    $prefixedMessages["{$errorPrefix}.{$fieldKey}"] = $errs;
                }

                throw ValidationException::withMessages($prefixedMessages);
            }

            throw new ValidationException($validator);
        }

        /** @var array<string, mixed> $validated */
        $validated = $validator->validated();

        return $validated;
    }

    /**
     * @return array<string, mixed>
     */
    public function toSchema(Request $request): array
    {
        $schema = [
            'name' => $this->name,
            'label' => $this->label,
            'type' => $this->type,
            'placeholder' => $this->placeholder,
            'required' => $this->required,
        ];

        if ($this->hasDefault) {
            $schema['default'] = $this->default;
        }

        if ($this->type === 'select') {
            $schema['options'] = $this->resolveOptions($request);
        }

        if ($this->optionsMapField !== null && $this->optionsMap !== []) {
            $schema['options_map'] = [
                'field' => $this->optionsMapField,
                'options' => $this->resolveOptionsMap(),
            ];
        }

        $stringRules = array_values(array_filter(
            $this->rules,
            static fn (mixed $rule): bool => is_string($rule),
        ));

        if ($stringRules !== []) {
            $schema['rules'] = $stringRules;
        }

        if ($this->visibleWhen !== null) {
            $schema['visible_when'] = $this->visibleWhen;
        }

        if ($this->requiredWhen !== null) {
            $schema['required_when'] = $this->requiredWhen;
        }

        return $schema;
    }

    /**
     * @return array{field: string, operator: string, value: mixed}
     */
    private function normalizeCondition(string $field, mixed $operatorOrValue, mixed $value, int $argCount): array
    {
        $operators = ['=', '!=', 'in', 'not_in', 'truthy', 'falsy'];

        if ($argCount === 2) {
            if ($operatorOrValue === 'truthy' || $operatorOrValue === 'falsy') {
                return ['field' => $field, 'operator' => $operatorOrValue, 'value' => null];
            }

            return ['field' => $field, 'operator' => '=', 'value' => $operatorOrValue];
        }

        $operator = is_string($operatorOrValue) && in_array($operatorOrValue, $operators, true)
            ? $operatorOrValue
            : '=';

        return ['field' => $field, 'operator' => $operator, 'value' => $value];
    }

    /**
     * @param  array{field: string, operator: string, value: mixed}  $condition
     * @param  array<string, mixed>  $values
     */
    private function evaluateCondition(array $condition, array $values): bool
    {
        $actual = $values[$condition['field']] ?? null;
        $expected = $condition['value'];

        return match ($condition['operator']) {
            '=' => $actual == $expected,
            '!=' => $actual != $expected,
            'in' => is_array($expected) && in_array($actual, $expected, false),
            'not_in' => is_array($expected) && ! in_array($actual, $expected, false),
            'truthy' => (bool) $actual,
            'falsy' => ! (bool) $actual,
            default => false,
        };
    }

    /**
     * @param  array<string, mixed>  $values
     * @return list<string>
     */
    private function resolveOptionValuesForInput(array $values, Request $request): array
    {
        if ($this->optionsMapField !== null && $this->optionsMap !== []) {
            $parentVal = $values[$this->optionsMapField] ?? null;
            $parentKey = is_scalar($parentVal) ? (string) $parentVal : '';
            $mapped = $this->optionsMap[$parentKey] ?? [];

            return array_map(
                static fn (array $opt): string => $opt['value'],
                $this->normalizeOptionsList($mapped),
            );
        }

        $source = $this->options instanceof Closure ? ($this->options)($request) : $this->options;

        return array_map(
            static fn (array $opt): string => $opt['value'],
            $this->normalizeOptionsList($source),
        );
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function normalizeOptionsList(mixed $source): array
    {
        if (is_string($source) && enum_exists($source) && is_subclass_of($source, BackedEnum::class)) {
            $items = [];

            foreach ($source::cases() as $case) {
                $items[] = [
                    'value' => (string) $case->value,
                    'label' => method_exists($case, 'label')
                        ? (string) $case->label()
                        : Str::headline($case->name),
                ];
            }

            return $items;
        }

        if (! is_array($source)) {
            return [];
        }

        $items = [];

        foreach ($source as $key => $val) {
            if (is_array($val) && array_key_exists('value', $val) && array_key_exists('label', $val)) {
                $items[] = [
                    'value' => (string) $val['value'],
                    'label' => (string) $val['label'],
                ];

                continue;
            }

            if (is_scalar($val)) {
                $items[] = [
                    'value' => (string) $key,
                    'label' => (string) $val,
                ];
            }
        }

        return $items;
    }
}
