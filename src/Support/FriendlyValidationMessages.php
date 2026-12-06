<?php

declare(strict_types=1);

namespace Tabula\Support;

use Illuminate\Container\Container;
use Illuminate\Validation\Rules\Enum;

/**
 * Plain-English default validation messages and rule-key normalization for Tabula validators.
 */
final class FriendlyValidationMessages
{
    /** @var list<string> */
    private const array SIZE_RULES = ['size', 'between', 'min', 'max', 'gt', 'gte', 'lt', 'lte'];

    /** @var list<string> */
    private const array SIZE_TYPES = ['numeric', 'string', 'array', 'file'];

    /** @var list<string> */
    private const array NON_RULE_KEYS = [
        'required_value',
        'bulk_fields_required',
        'relation_not_editable',
        'relation_collection_not_editable',
        'related_record_missing',
        'related_record_not_found',
        'invalid_morph_target',
        'invalid_nested_relation_token',
    ];

    /**
     * Load default plain-English validation messages from translations with file fallback.
     *
     * @return array<string, string|array<string, string>>
     */
    public static function defaults(): array
    {
        $raw = self::loadValidationLines();

        foreach (self::NON_RULE_KEYS as $helperKey) {
            unset($raw[$helperKey]);
        }

        /** @var array<string, string|array<string, string>> $raw */
        return $raw;
    }

    /**
     * Resolve a single friendly validation line from translations with fallback.
     */
    public static function line(string $key, string $fallback = ''): string
    {
        $lines = self::loadValidationLines();
        $value = $lines[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : $fallback;
    }

    /**
     * Merge friendly defaults with custom validation messages, normalizing shorthand and dotted keys.
     *
     * @param  array<string, mixed>  $rules
     * @param  array<int|string, mixed>  $customMessages
     * @param  array<string, string>  $attributes
     * @return array<string, mixed>
     */
    public static function forRules(array $rules, array $customMessages = [], array $attributes = []): array
    {
        $defaults = self::defaults();
        $merged = $defaults;
        $hasValueRule = array_key_exists('value', $rules);

        if ($hasValueRule && trim((string) ($attributes['value'] ?? '')) === '') {
            $merged['value.required'] = self::line('required_value', 'Please enter a value.');
        }

        // Laravel's FormatsMessages checks "{$attribute}.enum" (not "enum") for Rule::enum().
        if (is_string($merged['enum'] ?? null)) {
            foreach ($rules as $attr => $attrRules) {
                if (self::containsEnumRule($attrRules)) {
                    $merged["{$attr}.enum"] = $merged['enum'];
                }
            }
        }

        $plainMessages = [];
        $sizeTypeMessages = [];
        $dottedMessages = [];

        foreach ($customMessages as $rawKey => $value) {
            if (! is_string($rawKey) || $rawKey === '') {
                continue;
            }

            if (! str_contains($rawKey, '.')) {
                if (! in_array($rawKey, self::SIZE_RULES, true) && is_array($value)) {
                    foreach ($value as $subKey => $subVal) {
                        if (is_string($subKey) && $subKey !== '') {
                            $dottedMessages["{$rawKey}.{$subKey}"] = $subVal;
                        }
                    }

                    continue;
                }

                $plainMessages[$rawKey] = $value;

                continue;
            }

            $parts = explode('.', $rawKey);

            if (count($parts) === 2 && in_array($parts[0], self::SIZE_RULES, true) && in_array($parts[1], self::SIZE_TYPES, true)) {
                $sizeTypeMessages[$rawKey] = $value;

                continue;
            }

            $dottedMessages[$rawKey] = $value;
        }

        foreach ($plainMessages as $key => $value) {
            if (in_array($key, self::SIZE_RULES, true) && is_array($value)) {
                $base = is_array($merged[$key] ?? null) ? $merged[$key] : [];
                $merged[$key] = array_merge($base, $value);

                if ($hasValueRule) {
                    $valueBase = is_array($merged["value.{$key}"] ?? null) ? $merged["value.{$key}"] : $base;
                    $merged["value.{$key}"] = array_merge($valueBase, $value);
                }

                continue;
            }

            $merged[$key] = $value;

            if ($hasValueRule) {
                $merged["value.{$key}"] = $value;
            }

            if ($key === 'enum' && is_string($value)) {
                foreach ($rules as $attr => $attrRules) {
                    if (self::containsEnumRule($attrRules)) {
                        $merged["{$attr}.enum"] = $value;
                    }
                }
            }
        }

        foreach ($sizeTypeMessages as $key => $value) {
            [$rule, $type] = explode('.', $key, 2);
            $merged[$rule] = self::setSizeRuleEntry($merged[$rule] ?? ($defaults[$rule] ?? []), $type, (string) $value);

            if ($hasValueRule && array_key_exists("value.{$rule}", $merged)) {
                $merged["value.{$rule}"] = self::setSizeRuleEntry($merged["value.{$rule}"], $type, (string) $value);
            }
        }

        foreach ($dottedMessages as $key => $value) {
            if (preg_match('/^(.+)\.(size|between|min|max|gt|gte|lt|lte)\.(numeric|string|array|file)$/', $key, $matches) === 1) {
                $attr = $matches[1];
                $rule = $matches[2];
                $type = $matches[3];
                $prefix = "{$attr}.{$rule}";

                if (str_contains($attr, '*')) {
                    $merged[$prefix] = (string) $value;
                } else {
                    $seed = $merged[$prefix] ?? ($merged[$rule] ?? ($defaults[$rule] ?? []));
                    $merged[$prefix] = self::setSizeRuleEntry($seed, $type, (string) $value);
                }

                continue;
            }

            if (preg_match('/^(.+)\.(size|between|min|max|gt|gte|lt|lte)$/', $key, $matches) === 1 && is_array($value)) {
                $rule = $matches[2];
                $seed = $merged[$key] ?? ($merged[$rule] ?? ($defaults[$rule] ?? []));
                $base = is_array($seed) ? $seed : self::expandStringToSizeMap((string) $seed);
                $merged[$key] = array_merge($base, $value);

                continue;
            }

            $merged[$key] = $value;
        }

        return $merged;
    }

    /**
     * @return array<string, mixed>
     */
    private static function loadValidationLines(): array
    {
        $fileLines = [];
        $file = dirname(__DIR__, 2).'/lang/en/tabula.php';

        if (is_file($file)) {
            $data = require $file;

            if (is_array($data) && is_array($data['validation'] ?? null)) {
                $fileLines = $data['validation'];
            }
        }

        $container = Container::getInstance();

        if ($container->bound('translator')) {
            $translated = $container->make('translator')->get('tabula::tabula.validation');

            if (is_array($translated)) {
                /** @var array<string, mixed> $merged */
                $merged = array_replace_recursive($fileLines, $translated);

                return $merged;
            }
        }

        return $fileLines;
    }

    /**
     * @return array<string, string>
     */
    private static function setSizeRuleEntry(mixed $existing, string $type, string $value): array
    {
        if (is_array($existing)) {
            $existing[$type] = $value;

            return $existing;
        }

        if (is_string($existing) && $existing !== '') {
            $map = self::expandStringToSizeMap($existing);
            $map[$type] = $value;

            return $map;
        }

        return [$type => $value];
    }

    /**
     * @return array<string, string>
     */
    private static function expandStringToSizeMap(string $message): array
    {
        $map = [];

        foreach (self::SIZE_TYPES as $sizeType) {
            $map[$sizeType] = $message;
        }

        return $map;
    }

    private static function containsEnumRule(mixed $rules): bool
    {
        if (! is_array($rules)) {
            return false;
        }

        foreach ($rules as $rule) {
            if ($rule instanceof Enum) {
                return true;
            }
        }

        return false;
    }
}
