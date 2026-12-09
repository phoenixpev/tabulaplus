<?php

declare(strict_types=1);

namespace Tabula\CustomFields;

use Illuminate\Container\Container;

/**
 * Strict allowlist sanitizer for database-supplied or untrusted Laravel validation rules on custom fields.
 */
final class CustomFieldRuleSanitizer
{
    /** @var list<string> */
    private const array SIMPLE_RULES = [
        'nullable',
        'required',
        'string',
        'numeric',
        'integer',
        'boolean',
        'array',
        'date',
        'email',
        'url',
        'uuid',
        'alpha',
        'alpha_num',
        'alpha_dash',
    ];

    /**
     * Filter validation rules through the strict formatting/range allowlist unless marked trusted.
     *
     * @param  list<mixed>  $rules
     * @return list<mixed>
     */
    public static function sanitize(array $rules, bool $trusted = false, ?string $fieldKey = null): array
    {
        if ($trusted) {
            return array_values($rules);
        }

        $sanitized = [];

        foreach ($rules as $rule) {
            if (! is_string($rule)) {
                self::warnRejected($fieldKey, get_debug_type($rule));

                continue;
            }

            $tokens = str_contains($rule, '|')
                ? explode('|', $rule)
                : [$rule];

            foreach ($tokens as $token) {
                $candidate = trim($token);

                if ($candidate === '') {
                    continue;
                }

                $normalized = self::normalizeAllowedToken($candidate);

                if ($normalized !== null) {
                    $sanitized[] = $normalized;
                } else {
                    self::warnRejected($fieldKey, $candidate);
                }
            }
        }

        return array_values(array_unique($sanitized, SORT_REGULAR));
    }

    private static function normalizeAllowedToken(string $token): ?string
    {
        $lower = strtolower($token);

        if (in_array($lower, self::SIMPLE_RULES, true)) {
            return $lower;
        }

        $colonPos = strpos($token, ':');

        if ($colonPos === false) {
            return null;
        }

        $name = strtolower(substr($token, 0, $colonPos));
        $arg = substr($token, $colonPos + 1);

        if ($arg === '' || str_contains($arg, "\0") || str_contains($arg, "\n") || str_contains($arg, "\r")) {
            return null;
        }

        return match ($name) {
            'min', 'max' => preg_match('/^-?\d+(?:\.\d+)?$/', $arg) === 1 ? "{$name}:{$arg}" : null,
            'between' => preg_match('/^-?\d+(?:\.\d+)?,-?\d+(?:\.\d+)?$/', $arg) === 1 ? "between:{$arg}" : null,
            'digits' => preg_match('/^\d{1,3}$/', $arg) === 1 ? "digits:{$arg}" : null,
            'digits_between' => preg_match('/^\d{1,3},\d{1,3}$/', $arg) === 1 ? "digits_between:{$arg}" : null,
            'in' => preg_match('/^[^;\n\r\0]{1,512}$/', $arg) === 1 ? "in:{$arg}" : null,
            'date_format' => preg_match('/^[A-Za-z0-9\-:\/., _T]{1,64}$/', $arg) === 1 ? "date_format:{$arg}" : null,
            'after', 'after_or_equal', 'before', 'before_or_equal' => preg_match('/^[A-Za-z0-9\-+: ]{1,40}$/', $arg) === 1
                ? "{$name}:{$arg}"
                : null,
            default => null,
        };
    }

    private static function warnRejected(?string $fieldKey, string $rule): void
    {
        $container = Container::getInstance();

        if ($container->bound('log')) {
            $container->make('log')->warning('Tabula custom field validation rule stripped by CustomFieldRuleSanitizer.', [
                'field' => $fieldKey,
                'rule' => $rule,
            ]);
        }
    }
}
