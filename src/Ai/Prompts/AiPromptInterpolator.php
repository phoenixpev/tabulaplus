<?php

declare(strict_types=1);

namespace Tabula\Ai\Prompts;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tabula\Support\ScalarNormalizer;

/**
 * Authoritative parser, definition validator, typed parameter validator, and single-pass safe interpolator.
 */
final class AiPromptInterpolator
{
    public const string PLACEHOLDER_REGEX = '/\{([a-z][a-z0-9_]{0,39})\}/';

    public const int MAX_PARAMETERS = 10;

    public const int MAX_PARAM_STRING_LENGTH = 200;

    /**
     * Extract unique placeholder keys in order of first appearance.
     *
     * @return list<string>
     */
    public function extractPlaceholders(string $template): array
    {
        preg_match_all(self::PLACEHOLDER_REGEX, $template, $matches);

        return array_values(array_unique($matches[1]));
    }

    /**
     * Validate a template string and parameter definitions before saving.
     *
     * @param  list<mixed>  $rawParameters
     * @return list<array<string, mixed>>
     *
     * @throws ValidationException
     */
    public function validateDefinition(string $template, array $rawParameters, int $maxTemplateLength): array
    {
        if (self::hasPrototypePollutionKeys($rawParameters)) {
            throw ValidationException::withMessages([
                'parameters' => ['Invalid prototype key in parameter definitions.'],
            ]);
        }

        $cleanTemplate = self::sanitizePlainText($template);

        if ($cleanTemplate === '') {
            throw ValidationException::withMessages([
                'template' => ['The template field is required.'],
            ]);
        }

        if (mb_strlen($cleanTemplate) > $maxTemplateLength) {
            throw ValidationException::withMessages([
                'template' => ["The template must not exceed {$maxTemplateLength} characters."],
            ]);
        }

        $remainder = (string) preg_replace(self::PLACEHOLDER_REGEX, '', $cleanTemplate);

        if (str_contains($remainder, '{') || str_contains($remainder, '}')) {
            throw ValidationException::withMessages([
                'template' => ['The template contains invalid or unbalanced placeholders. Use lowercase snake_case {param_name} tokens.'],
            ]);
        }

        $placeholders = $this->extractPlaceholders($cleanTemplate);

        if (count($placeholders) > self::MAX_PARAMETERS || count($rawParameters) > self::MAX_PARAMETERS) {
            throw ValidationException::withMessages([
                'parameters' => ['A prompt template may define at most '.self::MAX_PARAMETERS.' parameters.'],
            ]);
        }

        if (! array_is_list($rawParameters)) {
            throw ValidationException::withMessages([
                'parameters' => ['The parameters field must be a list of parameter definitions.'],
            ]);
        }

        $errors = [];
        $normalized = [];
        $seenKeys = [];

        foreach ($rawParameters as $idx => $rawParam) {
            if (! is_array($rawParam)) {
                $errors["parameters.{$idx}"][] = 'Each parameter definition must be an object.';

                continue;
            }

            $key = $rawParam['key'] ?? null;

            if (! is_string($key) || preg_match('/^[a-z][a-z0-9_]{0,39}$/', $key) !== 1) {
                $errors["parameters.{$idx}.key"][] = 'Parameter keys must start with a lowercase letter and contain only lowercase letters, digits, or underscores.';

                continue;
            }

            if (isset($seenKeys[$key])) {
                $errors["parameters.{$idx}.key"][] = "Duplicate parameter key [{$key}].";

                continue;
            }

            $seenKeys[$key] = true;

            $type = $rawParam['type'] ?? null;

            if (! is_string($type) || ! in_array($type, AiPromptParameter::ALLOWED_TYPES, true)) {
                $errors["parameters.{$idx}.type"][] = 'Parameter type must be one of: string, number, date, enum.';

                continue;
            }

            $rawLabel = $rawParam['label'] ?? null;
            $label = is_string($rawLabel) ? self::sanitizePlainText($rawLabel) : '';
            $label = $label !== '' ? mb_substr($label, 0, 80) : Str::headline($key);

            $required = array_key_exists('required', $rawParam) ? (bool) $rawParam['required'] : true;

            $rawDesc = $rawParam['description'] ?? null;
            $description = is_string($rawDesc) ? self::sanitizePlainText($rawDesc) : '';
            $description = $description !== '' ? mb_substr($description, 0, 200) : null;

            $rawPlaceholder = $rawParam['placeholder'] ?? null;
            $placeholder = is_string($rawPlaceholder) ? self::sanitizePlainText($rawPlaceholder) : '';
            $placeholder = $placeholder !== '' ? mb_substr($placeholder, 0, 120) : null;

            $entry = $this->validateTypedDefinitionFields(
                $idx,
                $key,
                $type,
                $label,
                $required,
                $description,
                $placeholder,
                $rawParam,
                $errors,
            );

            if ($entry !== null) {
                $normalized[] = $entry;
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        foreach ($placeholders as $placeholderKey) {
            if (! isset($seenKeys[$placeholderKey])) {
                $errors['parameters'][] = "Every template placeholder {{$placeholderKey}} must have a matching parameter definition.";
            }
        }

        foreach (array_keys($seenKeys) as $definedKey) {
            if (! in_array($definedKey, $placeholders, true)) {
                $errors['parameters'][] = "Parameter [{$definedKey}] is not referenced in the template.";
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $normalized;
    }

    /**
     * Validate user-supplied parameter values against hydrated parameter schemas and render the final prompt in a single pass.
     *
     * @param  list<array<string, mixed>>  $hydratedParameters
     * @param  array<mixed>  $rawValues
     *
     * @throws ValidationException
     */
    public function interpolate(
        string $template,
        array $hydratedParameters,
        array $rawValues,
        int $maxPromptLength,
    ): string {
        if (self::hasPrototypePollutionKeys($rawValues)) {
            throw ValidationException::withMessages([
                'template_params' => ['Invalid prototype key in template parameters.'],
            ]);
        }

        $cleanTemplate = self::sanitizePlainText($template);
        $resolvedStrings = [];
        $errors = [];

        foreach ($hydratedParameters as $param) {
            $key = (string) ($param['key'] ?? '');

            if ($key === '') {
                continue;
            }

            $type = (string) ($param['type'] ?? 'string');
            $required = (bool) ($param['required'] ?? true);
            $label = (string) ($param['label'] ?? $key);

            if (array_key_exists($key, $rawValues) && $rawValues[$key] !== null) {
                $provided = $rawValues[$key];

                if (! is_scalar($provided) || is_bool($provided)) {
                    $errors["template_params.{$key}"][] = "The {$label} parameter must be a scalar value.";

                    continue;
                }

                $candidate = is_string($provided) ? self::sanitizePlainText($provided) : $provided;
                $hasProvided = $candidate !== '';
            } else {
                $candidate = null;
                $hasProvided = false;
            }

            if (! $hasProvided) {
                $default = $param['default'] ?? null;

                if ($default !== null && $default !== '') {
                    $candidate = is_string($default) ? self::sanitizePlainText($default) : $default;
                    $hasProvided = $candidate !== '';
                }
            }

            if (! $hasProvided) {
                if ($required) {
                    $errors["template_params.{$key}"][] = "The {$label} parameter is required.";
                } else {
                    $resolvedStrings[$key] = '';
                }

                continue;
            }

            $resolved = $this->validateAndFormatParamValue($key, $type, $label, $required, $param, $candidate, $errors);

            if ($resolved !== null) {
                $resolvedStrings[$key] = $resolved;
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $rendered = (string) preg_replace_callback(
            self::PLACEHOLDER_REGEX,
            static fn (array $m): string => $resolvedStrings[$m[1]] ?? '',
            $cleanTemplate,
        );
        $rendered = trim((string) preg_replace('/[ \t]{2,}/u', ' ', $rendered));

        if ($rendered === '') {
            throw ValidationException::withMessages([
                'prompt' => ['The prompt field is required.'],
            ]);
        }

        if (mb_strlen($rendered) > $maxPromptLength) {
            throw ValidationException::withMessages([
                'prompt' => ["The rendered prompt must not exceed {$maxPromptLength} characters."],
            ]);
        }

        return $rendered;
    }

    /**
     * Strip ASCII control bytes while collapsing CR/LF/tabs to single spaces.
     */
    public static function sanitizePlainText(string $value): string
    {
        $collapsed = preg_replace('/[\r\n\t]+/u', ' ', $value);

        if ($collapsed === null) {
            $collapsed = preg_replace('/[\r\n\t]+/', ' ', $value);
        }

        $stripped = preg_replace('/[\x00-\x1F\x7F]/u', '', (string) $collapsed);

        if ($stripped === null) {
            $stripped = preg_replace('/[\x00-\x1F\x7F]/', '', (string) $collapsed);
        }

        $normalizedSpaces = preg_replace('/[ ]{2,}/u', ' ', (string) $stripped);

        return trim((string) ($normalizedSpaces ?? $stripped));
    }

    /**
     * Recursively reject prototype-pollution property keys in user-supplied arrays.
     *
     * @param  array<mixed>  $data
     */
    public static function hasPrototypePollutionKeys(array $data): bool
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && in_array($key, ['__proto__', 'constructor', 'prototype'], true)) {
                return true;
            }

            if (is_array($value) && self::hasPrototypePollutionKeys($value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $rawParam
     * @param  array<string, list<string>>  $errors
     * @return array<string, mixed>|null
     */
    private function validateTypedDefinitionFields(
        int $idx,
        string $key,
        string $type,
        string $label,
        bool $required,
        ?string $description,
        ?string $placeholder,
        array $rawParam,
        array &$errors,
    ): ?array {
        $minLength = null;
        $maxLength = null;
        $min = null;
        $max = null;
        $step = null;
        $options = [];
        $optionsSource = null;
        $default = null;

        $rawDefault = $rawParam['default'] ?? null;

        if ($rawDefault !== null && ! is_scalar($rawDefault)) {
            $errors["parameters.{$idx}.default"][] = 'Default value must be a scalar value.';
        } elseif (is_bool($rawDefault)) {
            $errors["parameters.{$idx}.default"][] = 'Default value must not be a boolean.';
        }

        if ($type === 'string') {
            if (array_key_exists('min_length', $rawParam) && $rawParam['min_length'] !== null) {
                if (! is_int($rawParam['min_length']) && ! (is_numeric($rawParam['min_length']) && (string) (int) $rawParam['min_length'] === (string) $rawParam['min_length'])) {
                    $errors["parameters.{$idx}.min_length"][] = 'Minimum length must be an integer.';
                } else {
                    $val = (int) $rawParam['min_length'];

                    if ($val < 0 || $val > self::MAX_PARAM_STRING_LENGTH) {
                        $errors["parameters.{$idx}.min_length"][] = 'Minimum length must be between 0 and '.self::MAX_PARAM_STRING_LENGTH.'.';
                    } else {
                        $minLength = $val;
                    }
                }
            }

            if (array_key_exists('max_length', $rawParam) && $rawParam['max_length'] !== null) {
                if (! is_int($rawParam['max_length']) && ! (is_numeric($rawParam['max_length']) && (string) (int) $rawParam['max_length'] === (string) $rawParam['max_length'])) {
                    $errors["parameters.{$idx}.max_length"][] = 'Maximum length must be an integer.';
                } else {
                    $val = (int) $rawParam['max_length'];

                    if ($val < 1 || $val > self::MAX_PARAM_STRING_LENGTH) {
                        $errors["parameters.{$idx}.max_length"][] = 'Maximum length must be between 1 and '.self::MAX_PARAM_STRING_LENGTH.'.';
                    } else {
                        $maxLength = $val;
                    }
                }
            }

            if ($minLength !== null && $maxLength !== null && $minLength > $maxLength) {
                $errors["parameters.{$idx}.max_length"][] = 'Maximum length must be greater than or equal to minimum length.';
            }

            if (is_scalar($rawDefault) && ! is_bool($rawDefault)) {
                $cleanDefault = self::sanitizePlainText((string) $rawDefault);

                if ($cleanDefault !== '') {
                    $effectiveMin = $minLength ?? 0;
                    $effectiveMax = $maxLength ?? self::MAX_PARAM_STRING_LENGTH;

                    if (mb_strlen($cleanDefault) < $effectiveMin || mb_strlen($cleanDefault) > $effectiveMax) {
                        $errors["parameters.{$idx}.default"][] = "Default value length must be between {$effectiveMin} and {$effectiveMax} characters.";
                    } else {
                        $default = $cleanDefault;
                    }
                }
            }
        } elseif ($type === 'number') {
            if (array_key_exists('min', $rawParam) && $rawParam['min'] !== null && $rawParam['min'] !== '') {
                $parsedMin = $this->parseFiniteNumber($rawParam['min']);

                if ($parsedMin === null) {
                    $errors["parameters.{$idx}.min"][] = 'Minimum must be a finite number.';
                } else {
                    $min = $this->normalizeNumberLiteral($parsedMin);
                }
            }

            if (array_key_exists('max', $rawParam) && $rawParam['max'] !== null && $rawParam['max'] !== '') {
                $parsedMax = $this->parseFiniteNumber($rawParam['max']);

                if ($parsedMax === null) {
                    $errors["parameters.{$idx}.max"][] = 'Maximum must be a finite number.';
                } else {
                    $max = $this->normalizeNumberLiteral($parsedMax);
                }
            }

            if ($min !== null && $max !== null && (float) $min > (float) $max) {
                $errors["parameters.{$idx}.max"][] = 'Maximum must be greater than or equal to minimum.';
            }

            if (array_key_exists('step', $rawParam) && $rawParam['step'] !== null && $rawParam['step'] !== '') {
                $parsedStep = $this->parseFiniteNumber($rawParam['step']);

                if ($parsedStep === null || $parsedStep <= 0) {
                    $errors["parameters.{$idx}.step"][] = 'Step must be a positive finite number.';
                } else {
                    $step = $this->normalizeNumberLiteral($parsedStep);
                }
            }

            if (is_scalar($rawDefault) && ! is_bool($rawDefault) && (string) $rawDefault !== '') {
                $parsedDefault = $this->parseFiniteNumber($rawDefault);

                if ($parsedDefault === null) {
                    $errors["parameters.{$idx}.default"][] = 'Default value must be a finite number.';
                } elseif (($min !== null && $parsedDefault < (float) $min) || ($max !== null && $parsedDefault > (float) $max)) {
                    $errors["parameters.{$idx}.default"][] = 'Default value must be within the configured numeric range.';
                } else {
                    $default = $this->normalizeNumberLiteral($parsedDefault);
                }
            }
        } elseif ($type === 'date') {
            if (array_key_exists('min', $rawParam) && $rawParam['min'] !== null && $rawParam['min'] !== '') {
                $parsedMin = $this->parseIsoDate($rawParam['min']);

                if ($parsedMin === null) {
                    $errors["parameters.{$idx}.min"][] = 'Minimum date must be a valid YYYY-MM-DD date.';
                } else {
                    $min = $parsedMin;
                }
            }

            if (array_key_exists('max', $rawParam) && $rawParam['max'] !== null && $rawParam['max'] !== '') {
                $parsedMax = $this->parseIsoDate($rawParam['max']);

                if ($parsedMax === null) {
                    $errors["parameters.{$idx}.max"][] = 'Maximum date must be a valid YYYY-MM-DD date.';
                } else {
                    $max = $parsedMax;
                }
            }

            if (is_string($min) && is_string($max) && $min > $max) {
                $errors["parameters.{$idx}.max"][] = 'Maximum date must be on or after minimum date.';
            }

            if (is_scalar($rawDefault) && ! is_bool($rawDefault) && (string) $rawDefault !== '') {
                $parsedDefault = $this->parseIsoDate($rawDefault);

                if ($parsedDefault === null) {
                    $errors["parameters.{$idx}.default"][] = 'Default value must be a valid YYYY-MM-DD date.';
                } elseif ((is_string($min) && $parsedDefault < $min) || (is_string($max) && $parsedDefault > $max)) {
                    $errors["parameters.{$idx}.default"][] = 'Default date must be within the configured date range.';
                } else {
                    $default = $parsedDefault;
                }
            }
        } elseif ($type === 'enum') {
            $rawSource = $rawParam['options_source'] ?? null;

            if ($rawSource !== null) {
                if (! is_array($rawSource)
                    || ($rawSource['type'] ?? null) !== 'filter'
                    || ! is_string($rawSource['filter_key'] ?? null)
                    || self::sanitizePlainText($rawSource['filter_key']) === '') {
                    $errors["parameters.{$idx}.options_source"][] = 'Options source must reference a valid filter key.';
                } else {
                    $optionsSource = [
                        'type' => 'filter',
                        'filter_key' => self::sanitizePlainText($rawSource['filter_key']),
                    ];
                }
            }

            $rawOptions = $rawParam['options'] ?? [];

            if (! is_array($rawOptions)) {
                $errors["parameters.{$idx}.options"][] = 'Options must be an array.';
            } else {
                $seenOptValues = [];

                foreach ($rawOptions as $opt) {
                    if (is_array($opt) && array_key_exists('value', $opt)) {
                        $valStr = ScalarNormalizer::toNullableString($opt['value']);
                        $lblStr = ScalarNormalizer::toNullableString($opt['label'] ?? $opt['value']) ?? $valStr;
                    } else {
                        $valStr = ScalarNormalizer::toNullableString($opt);
                        $lblStr = $valStr;
                    }

                    if ($valStr === null) {
                        continue;
                    }

                    $cleanVal = self::sanitizePlainText($valStr);
                    $cleanLbl = self::sanitizePlainText($lblStr ?? $cleanVal);

                    if ($cleanVal === '' || isset($seenOptValues[$cleanVal])) {
                        continue;
                    }

                    $seenOptValues[$cleanVal] = true;
                    $options[] = [
                        'value' => mb_substr($cleanVal, 0, 120),
                        'label' => mb_substr($cleanLbl !== '' ? $cleanLbl : $cleanVal, 0, 120),
                    ];

                    if (count($options) >= 200) {
                        break;
                    }
                }
            }

            if ($optionsSource === null && $options === []) {
                $errors["parameters.{$idx}.options"][] = 'Enum parameters require at least one option or a filter source.';
            }

            if ($optionsSource !== null) {
                // Filter-backed parameters hydrate options dynamically per actor on every request.
                $options = [];
            }

            if (is_scalar($rawDefault) && ! is_bool($rawDefault)) {
                $cleanDefault = self::sanitizePlainText((string) $rawDefault);

                if ($cleanDefault !== '') {
                    if ($optionsSource === null && $options !== []) {
                        $allowedValues = array_column($options, 'value');

                        if (! in_array($cleanDefault, $allowedValues, true)) {
                            $errors["parameters.{$idx}.default"][] = 'Default value must match one of the configured options.';
                        } else {
                            $default = $cleanDefault;
                        }
                    } else {
                        $default = $cleanDefault;
                    }
                }
            }
        }

        if ($errors !== []) {
            return null;
        }

        return [
            'key' => $key,
            'label' => $label,
            'type' => $type,
            'required' => $required,
            'description' => $description,
            'placeholder' => $placeholder,
            'default' => $default,
            'min_length' => $minLength,
            'max_length' => $maxLength,
            'min' => $min,
            'max' => $max,
            'step' => $step,
            'options' => $options,
            'options_source' => $optionsSource,
        ];
    }

    /**
     * @param  array<string, mixed>  $param
     * @param  array<string, list<string>>  $errors
     */
    private function validateAndFormatParamValue(
        string $key,
        string $type,
        string $label,
        bool $required,
        array $param,
        string|int|float $candidate,
        array &$errors,
    ): ?string {
        if ($type === 'string') {
            $clean = self::sanitizePlainText((string) $candidate);
            $minLen = isset($param['min_length']) && is_int($param['min_length'])
                ? $param['min_length']
                : ($required ? 1 : 0);
            $maxLen = isset($param['max_length']) && is_int($param['max_length'])
                ? min(self::MAX_PARAM_STRING_LENGTH, $param['max_length'])
                : self::MAX_PARAM_STRING_LENGTH;
            $len = mb_strlen($clean);

            if ($len < $minLen) {
                $errors["template_params.{$key}"][] = "The {$label} must be at least {$minLen} characters.";

                return null;
            }

            if ($len > $maxLen) {
                $errors["template_params.{$key}"][] = "The {$label} must not exceed {$maxLen} characters.";

                return null;
            }

            return $clean;
        }

        if ($type === 'number') {
            $num = $this->parseFiniteNumber($candidate);

            if ($num === null) {
                $errors["template_params.{$key}"][] = "The {$label} must be a valid number.";

                return null;
            }

            if (isset($param['min']) && is_numeric($param['min']) && $num < (float) $param['min']) {
                $errors["template_params.{$key}"][] = "The {$label} must be at least {$param['min']}.";

                return null;
            }

            if (isset($param['max']) && is_numeric($param['max']) && $num > (float) $param['max']) {
                $errors["template_params.{$key}"][] = "The {$label} must not exceed {$param['max']}.";

                return null;
            }

            return $this->formatNumberForPrompt($num);
        }

        if ($type === 'date') {
            $date = $this->parseIsoDate($candidate);

            if ($date === null) {
                $errors["template_params.{$key}"][] = "The {$label} must be a valid YYYY-MM-DD date.";

                return null;
            }

            if (is_string($param['min'] ?? null) && $param['min'] !== '' && $date < $param['min']) {
                $errors["template_params.{$key}"][] = "The {$label} must be on or after {$param['min']}.";

                return null;
            }

            if (is_string($param['max'] ?? null) && $param['max'] !== '' && $date > $param['max']) {
                $errors["template_params.{$key}"][] = "The {$label} must be on or before {$param['max']}.";

                return null;
            }

            return $date;
        }

        if ($type === 'enum') {
            $valStr = self::sanitizePlainText((string) $candidate);
            $options = is_array($param['options'] ?? null) ? $param['options'] : [];

            foreach ($options as $opt) {
                if (! is_array($opt) || ! array_key_exists('value', $opt)) {
                    continue;
                }

                if ((string) $opt['value'] === $valStr) {
                    $labelText = self::sanitizePlainText((string) ($opt['label'] ?? $valStr));

                    return $labelText !== '' ? $labelText : $valStr;
                }
            }

            $errors["template_params.{$key}"][] = "The selected {$key} is invalid.";

            return null;
        }

        $errors["template_params.{$key}"][] = "Unsupported parameter type [{$type}].";

        return null;
    }

    private function parseFiniteNumber(mixed $value): ?float
    {
        if (is_bool($value) || ! is_scalar($value)) {
            return null;
        }

        $str = is_string($value) ? self::sanitizePlainText($value) : (string) $value;

        if ($str === '' || ! is_numeric($str)) {
            return null;
        }

        $num = (float) $str;

        return is_finite($num) ? $num : null;
    }

    private function normalizeNumberLiteral(float $num): int|float
    {
        if ($num == 0.0) {
            return 0;
        }

        if (floor($num) === $num && abs($num) <= (float) PHP_INT_MAX) {
            return (int) $num;
        }

        return $num;
    }

    private function formatNumberForPrompt(float $num): string
    {
        if ($num == 0.0) {
            return '0';
        }

        if (floor($num) === $num && abs($num) < 1e15) {
            return (string) (int) $num;
        }

        if (abs($num) < 1e15) {
            $formatted = rtrim(rtrim(number_format($num, 10, '.', ''), '0'), '.');

            return $formatted === '-0' ? '0' : $formatted;
        }

        return (string) $num;
    }

    private function parseIsoDate(mixed $value): ?string
    {
        if (is_bool($value) || ! is_scalar($value)) {
            return null;
        }

        $str = self::sanitizePlainText((string) $value);

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $str) !== 1) {
            return null;
        }

        $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $str);

        if ($parsed === false || $parsed->format('Y-m-d') !== $str) {
            return null;
        }

        return $str;
    }
}
