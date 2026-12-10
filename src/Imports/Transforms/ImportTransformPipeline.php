<?php

declare(strict_types=1);

namespace Tabula\Imports\Transforms;

use Carbon\CarbonImmutable;
use Tabula\Enums\ImportTransformType;
use Tabula\Exceptions\InvalidImportTransformException;
use Throwable;

/**
 * Executes a validated chain of safe deterministic column transforms with zero eval() or dynamic callables.
 */
final class ImportTransformPipeline
{
    private const string DEFAULT_TRIM_CHARS = " \t\n\r\0\x0B\u{00A0}\u{FEFF}";

    private const int REGEX_BACKTRACK_LIMIT = 5000;

    private const int REGEX_RECURSION_LIMIT = 1000;

    /**
     * Apply a sequence of transform rules to a single cell value (scalar, null, or slot list).
     *
     * @param  list<ImportTransform|array<string, mixed>>  $rules
     * @param  array<string, true>|null  $disabledRegexPatterns
     */
    public function apply(
        mixed $value,
        array $rules,
        ?string $columnKey = null,
        ?string $timezone = null,
        ?array &$disabledRegexPatterns = null,
    ): mixed {
        if ($rules === []) {
            return $value;
        }

        $current = $value;

        foreach ($rules as $rule) {
            $transform = $rule instanceof ImportTransform
                ? $rule
                : ImportTransform::fromArray($rule, $columnKey);

            $current = $this->applyStep($current, $transform, $columnKey, $timezone, $disabledRegexPatterns);
        }

        return $current;
    }

    /**
     * Apply transforms across all columns of a mapped row, capturing per-column error messages safely.
     *
     * @param  array<string, mixed>  $mappedValues
     * @param  array<string, list<ImportTransform|array<string, mixed>>>  $transformsByColumn
     * @param  array<string, true>|null  $disabledRegexPatterns
     * @return array{values: array<string, mixed>, errors: array<string, list<string>>}
     */
    public function applyRow(
        array $mappedValues,
        array $transformsByColumn,
        ?string $timezone = null,
        ?array &$disabledRegexPatterns = null,
    ): array {
        $values = $mappedValues;
        $errors = [];

        foreach ($transformsByColumn as $colKey => $rules) {
            if ($rules === []) {
                continue;
            }

            $hadKey = array_key_exists($colKey, $values);
            $rawCell = $hadKey ? $values[$colKey] : null;

            try {
                $transformed = $this->apply($rawCell, $rules, $colKey, $timezone, $disabledRegexPatterns);

                if ($hadKey || $transformed !== null) {
                    $values[$colKey] = $transformed;
                }
            } catch (InvalidImportTransformException $e) {
                $errors[$colKey][] = $e->getMessage();
            }
        }

        return [
            'values' => $values,
            'errors' => $errors,
        ];
    }

    /**
     * @param  array<string, true>|null  $disabledRegexPatterns
     */
    private function applyStep(
        mixed $value,
        ImportTransform $transform,
        ?string $columnKey,
        ?string $timezone,
        ?array &$disabledRegexPatterns = null,
    ): mixed {
        $params = $transform->params;

        return match ($transform->type) {
            ImportTransformType::Trim => $this->mapScalarOrList(
                $value,
                fn (mixed $item): mixed => $this->applyTrim($item, is_string($params['chars'] ?? null) ? $params['chars'] : null),
            ),
            ImportTransformType::Lowercase => $this->mapScalarOrList(
                $value,
                static fn (mixed $item): mixed => is_string($item) ? mb_strtolower($item, 'UTF-8') : $item,
            ),
            ImportTransformType::Uppercase => $this->mapScalarOrList(
                $value,
                static fn (mixed $item): mixed => is_string($item) ? mb_strtoupper($item, 'UTF-8') : $item,
            ),
            ImportTransformType::Titlecase => $this->mapScalarOrList(
                $value,
                static fn (mixed $item): mixed => is_string($item) ? mb_convert_case($item, MB_CASE_TITLE, 'UTF-8') : $item,
            ),
            ImportTransformType::RegexReplace => $this->mapScalarOrList(
                $value,
                function (mixed $item) use ($params, $columnKey, &$disabledRegexPatterns): mixed {
                    return $this->applyRegexReplace($item, $params, $columnKey, $disabledRegexPatterns);
                },
            ),
            ImportTransformType::DefaultIfEmpty => $this->applyDefaultIfEmpty($value, $params['value'] ?? null),
            ImportTransformType::ParseNumber => $this->applyParseNumber($value, $params, $columnKey),
            ImportTransformType::ParseBoolean => $this->applyParseBoolean($value, $params, $columnKey),
            ImportTransformType::FormatDate => $this->applyFormatDate($value, $params, $columnKey, $timezone),
            ImportTransformType::MapValues => $this->mapScalarOrList(
                $value,
                fn (mixed $item): mixed => $this->applyMapValue($item, $params, $columnKey),
            ),
            ImportTransformType::SplitDelimiter => $this->applySplitDelimiter($value, $params, $columnKey),
        };
    }

    private function mapScalarOrList(mixed $value, callable $fn): mixed
    {
        if (is_array($value)) {
            return array_values(array_map($fn, $value));
        }

        return $fn($value);
    }

    private function applyTrim(mixed $value, ?string $customChars): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        if ($customChars !== null && $customChars !== '') {
            return trim($value, $customChars);
        }

        $trimmed = trim($value, self::DEFAULT_TRIM_CHARS);
        $stripped = preg_replace('/^[\p{Z}\p{C}]+|[\p{Z}\p{C}]+$/u', '', $trimmed);

        return is_string($stripped) ? $stripped : $trimmed;
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, true>|null  $disabledRegexPatterns
     */
    private function applyRegexReplace(
        mixed $value,
        array $params,
        ?string $columnKey,
        ?array &$disabledRegexPatterns = null,
    ): mixed {
        if ($value === null || is_bool($value) || (! is_string($value) && ! is_int($value) && ! is_float($value))) {
            return $value;
        }

        $pattern = (string) ($params['pattern'] ?? '');
        $replacement = (string) ($params['replacement'] ?? '');

        if ($pattern === '') {
            throw InvalidImportTransformException::executionFailed(
                'regex_replace requires a non-empty pattern.',
                $columnKey,
                ImportTransformType::RegexReplace->value,
            );
        }

        if ($disabledRegexPatterns !== null && isset($disabledRegexPatterns[$pattern])) {
            throw InvalidImportTransformException::executionFailed(
                'regex_replace rule was disabled after exceeding PCRE complexity limits.',
                $columnKey,
                ImportTransformType::RegexReplace->value,
                abortedRule: true,
            );
        }

        $previousBacktrackLimit = ini_get('pcre.backtrack_limit');
        $previousRecursionLimit = ini_get('pcre.recursion_limit');
        @ini_set('pcre.backtrack_limit', (string) self::REGEX_BACKTRACK_LIMIT);
        @ini_set('pcre.recursion_limit', (string) self::REGEX_RECURSION_LIMIT);

        try {
            $result = @preg_replace($pattern, $replacement, (string) $value);
            $lastError = preg_last_error();
        } finally {
            if ($previousBacktrackLimit !== false) {
                @ini_set('pcre.backtrack_limit', $previousBacktrackLimit);
            }

            if ($previousRecursionLimit !== false) {
                @ini_set('pcre.recursion_limit', $previousRecursionLimit);
            }
        }

        if ($lastError === PREG_BACKTRACK_LIMIT_ERROR || $lastError === PREG_RECURSION_LIMIT_ERROR) {
            if ($disabledRegexPatterns !== null) {
                $disabledRegexPatterns[$pattern] = true;
            }

            throw InvalidImportTransformException::executionFailed(
                'regex_replace exceeded PCRE backtracking or recursion limits.',
                $columnKey,
                ImportTransformType::RegexReplace->value,
                abortedRule: true,
            );
        }

        if ($result === null || $lastError !== PREG_NO_ERROR) {
            throw InvalidImportTransformException::executionFailed(
                'regex_replace execution failed on cell value.',
                $columnKey,
                ImportTransformType::RegexReplace->value,
            );
        }

        return $result;
    }

    private function applyDefaultIfEmpty(mixed $value, mixed $fallback): mixed
    {
        if ($value === null || $value === []) {
            return $fallback;
        }

        if (is_string($value)) {
            $trimmed = $this->applyTrim($value, null);

            if ($trimmed === '') {
                return $fallback;
            }
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function applyParseNumber(mixed $value, array $params, ?string $columnKey): int|float|null
    {
        if ($value === null) {
            return null;
        }

        if (is_int($value) || is_float($value)) {
            return $value;
        }

        if (is_bool($value) || ! is_scalar($value)) {
            throw InvalidImportTransformException::executionFailed(
                'Value cannot be parsed as a number.',
                $columnKey,
                ImportTransformType::ParseNumber->value,
            );
        }

        $raw = (string) $this->applyTrim((string) $value, null);

        if ($raw === '') {
            return null;
        }

        $negativeParens = filter_var($params['negative_parentheses'] ?? true, FILTER_VALIDATE_BOOL);
        $isNegative = false;

        if ($negativeParens && preg_match('/^\((.+)\)$/u', $raw, $m) === 1) {
            $isNegative = true;
            $raw = (string) $this->applyTrim($m[1], null);
        }

        if (str_starts_with($raw, '-')) {
            $isNegative = ! $isNegative;
            $raw = ltrim(substr($raw, 1));
        } elseif (str_starts_with($raw, '+')) {
            $raw = ltrim(substr($raw, 1));
        }

        // Strip Unicode currency symbols and leading/trailing ISO-4217 currency tokens cleanly.
        $cleaned = preg_replace('/\p{Sc}/u', '', $raw) ?? $raw;
        $cleaned = preg_replace('/^(?:[A-Z]{3})\s+|\s+(?:[A-Z]{3})$/', '', trim($cleaned)) ?? $cleaned;
        $cleaned = trim($cleaned);

        if (str_starts_with($cleaned, '-')) {
            $isNegative = ! $isNegative;
            $cleaned = ltrim(substr($cleaned, 1));
        }

        if ($cleaned === '') {
            throw InvalidImportTransformException::executionFailed(
                'Value cannot be parsed as a number.',
                $columnKey,
                ImportTransformType::ParseNumber->value,
            );
        }

        $decimalSep = is_string($params['decimal_separator'] ?? null) ? $params['decimal_separator'] : '.';
        $thousandsSep = is_string($params['thousands_separator'] ?? null)
            ? $params['thousands_separator']
            : ($decimalSep === ',' ? '.' : ',');

        if ($thousandsSep !== '') {
            $cleaned = $thousandsSep === ' '
                ? (preg_replace('/[\s\x{00A0}]+/u', '', $cleaned) ?? $cleaned)
                : str_replace($thousandsSep, '', $cleaned);
        }

        if ($decimalSep !== '.') {
            if (str_contains($cleaned, '.')) {
                throw InvalidImportTransformException::executionFailed(
                    sprintf('Value [%s] contains invalid decimal separator.', (string) $value),
                    $columnKey,
                    ImportTransformType::ParseNumber->value,
                );
            }

            $cleaned = str_replace($decimalSep, '.', $cleaned);
        }

        if (preg_match('/^\d+(?:\.\d+)?$/', $cleaned) !== 1) {
            throw InvalidImportTransformException::executionFailed(
                sprintf('Value [%s] cannot be parsed as a valid number.', (string) $value),
                $columnKey,
                ImportTransformType::ParseNumber->value,
            );
        }

        $signed = ($isNegative ? '-' : '').$cleaned;

        if (str_contains($cleaned, '.')) {
            return (float) $signed;
        }

        $intVal = (int) $signed;

        if ((string) $intVal === $signed || ($signed === '-0' && $intVal === 0)) {
            return $intVal;
        }

        return (float) $signed;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function applyParseBoolean(mixed $value, array $params, ?string $columnKey): ?bool
    {
        if ($value === null) {
            return null;
        }

        if (is_bool($value)) {
            return $value;
        }

        if (! is_scalar($value)) {
            throw InvalidImportTransformException::executionFailed(
                'Value cannot be parsed as a boolean.',
                $columnKey,
                ImportTransformType::ParseBoolean->value,
            );
        }

        $normalized = mb_strtolower((string) $this->applyTrim((string) $value, null), 'UTF-8');

        if ($normalized === '') {
            return null;
        }

        $trueValues = $this->normalizeBoolParamList($params['true_values'] ?? ['true', '1', 'yes', 'y', 'on']);
        $falseValues = $this->normalizeBoolParamList($params['false_values'] ?? ['false', '0', 'no', 'n', 'off']);

        if (in_array($normalized, $trueValues, true)) {
            return true;
        }

        if (in_array($normalized, $falseValues, true)) {
            return false;
        }

        throw InvalidImportTransformException::executionFailed(
            sprintf('Value [%s] cannot be parsed as a boolean.', (string) $value),
            $columnKey,
            ImportTransformType::ParseBoolean->value,
        );
    }

    /**
     * @return list<string>
     */
    private function normalizeBoolParamList(mixed $raw): array
    {
        $items = is_string($raw) ? explode(',', $raw) : (is_array($raw) ? $raw : []);
        $normalized = [];

        foreach ($items as $item) {
            if (is_scalar($item)) {
                $token = mb_strtolower(trim((string) $item), 'UTF-8');

                if ($token !== '') {
                    $normalized[] = $token;
                }
            }
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function applyFormatDate(mixed $value, array $params, ?string $columnKey, ?string $defaultTimezone): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_scalar($value) || is_bool($value)) {
            throw InvalidImportTransformException::executionFailed(
                'Value cannot be parsed as a date.',
                $columnKey,
                ImportTransformType::FormatDate->value,
            );
        }

        $trimmed = (string) $this->applyTrim((string) $value, null);

        if ($trimmed === '') {
            return null;
        }

        $fromFormat = is_string($params['from_format'] ?? null) && $params['from_format'] !== ''
            ? $params['from_format']
            : null;
        $toFormat = is_string($params['to_format'] ?? null) && $params['to_format'] !== ''
            ? $params['to_format']
            : 'Y-m-d';
        $tz = is_string($params['timezone'] ?? null) && $params['timezone'] !== ''
            ? $params['timezone']
            : $defaultTimezone;

        try {
            if ($fromFormat !== null) {
                $parsed = CarbonImmutable::createFromFormat('!'.$fromFormat, $trimmed, $tz);
                $lastErrors = CarbonImmutable::getLastErrors();
                $hasRollover = is_array($lastErrors)
                    && (($lastErrors['warning_count'] ?? 0) > 0 || ($lastErrors['error_count'] ?? 0) > 0);

                if (! $parsed instanceof CarbonImmutable || $hasRollover) {
                    throw InvalidImportTransformException::executionFailed(
                        sprintf('Value does not match expected date format [%s].', $fromFormat),
                        $columnKey,
                        ImportTransformType::FormatDate->value,
                    );
                }

                return $parsed->format($toFormat);
            }

            return CarbonImmutable::parse($trimmed, $tz)->format($toFormat);
        } catch (InvalidImportTransformException $e) {
            throw $e;
        } catch (Throwable) {
            $msg = $fromFormat !== null
                ? sprintf('Value does not match expected date format [%s].', $fromFormat)
                : 'Value cannot be parsed as a valid date.';

            throw InvalidImportTransformException::executionFailed(
                $msg,
                $columnKey,
                ImportTransformType::FormatDate->value,
            );
        }
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function applyMapValue(mixed $value, array $params, ?string $columnKey): mixed
    {
        if ($value === null) {
            return null;
        }

        $map = is_array($params['map'] ?? null) ? $params['map'] : [];
        $fallback = is_string($params['fallback'] ?? null) ? $params['fallback'] : 'keep';
        $caseInsensitive = filter_var($params['case_insensitive'] ?? true, FILTER_VALIDATE_BOOL);

        $lookupKey = is_bool($value)
            ? ($value ? 'true' : 'false')
            : (is_scalar($value) ? (string) $value : null);

        if ($lookupKey === null) {
            return $value;
        }

        if (array_key_exists($lookupKey, $map)) {
            return $map[$lookupKey];
        }

        if ($lookupKey === '') {
            return '';
        }

        if ($caseInsensitive) {
            $lowerTarget = mb_strtolower(trim($lookupKey), 'UTF-8');

            foreach ($map as $k => $v) {
                if (mb_strtolower(trim((string) $k), 'UTF-8') === $lowerTarget) {
                    return $v;
                }
            }
        }

        return match ($fallback) {
            'null' => null,
            'default' => $params['default_value'] ?? null,
            'error' => throw InvalidImportTransformException::executionFailed(
                sprintf('Unmapped value [%s].', $lookupKey),
                $columnKey,
                ImportTransformType::MapValues->value,
            ),
            default => $value,
        };
    }

    /**
     * @param  array<string, mixed>  $params
     * @return list<string>|null
     */
    private function applySplitDelimiter(mixed $value, array $params, ?string $columnKey): ?array
    {
        if ($value === null) {
            return null;
        }

        $trimItems = filter_var($params['trim_items'] ?? true, FILTER_VALIDATE_BOOL);
        $dropEmpty = filter_var($params['drop_empty'] ?? true, FILTER_VALIDATE_BOOL);
        $unique = filter_var($params['unique'] ?? false, FILTER_VALIDATE_BOOL);
        $delimiter = is_string($params['delimiter'] ?? null) && $params['delimiter'] !== ''
            ? $params['delimiter']
            : ',';
        $limit = max(1, min(250, (int) ($params['limit'] ?? ($params['max_items'] ?? 100))));

        $rawItems = is_array($value)
            ? $value
            : explode($delimiter, (string) $value);

        $items = [];

        foreach ($rawItems as $rawItem) {
            if ($rawItem === null) {
                continue;
            }

            $item = (string) $rawItem;

            if ($trimItems) {
                $item = (string) $this->applyTrim($item, null);
            }

            if ($dropEmpty && $item === '') {
                continue;
            }

            $items[] = $item;
        }

        if ($unique) {
            $items = array_values(array_unique($items));
        }

        if (count($items) > $limit) {
            throw InvalidImportTransformException::executionFailed(
                sprintf('Split value produces %d items, exceeding limit of %d.', count($items), $limit),
                $columnKey,
                ImportTransformType::SplitDelimiter->value,
            );
        }

        if ($items === [] && ! is_array($value)) {
            return null;
        }

        return $items;
    }
}
