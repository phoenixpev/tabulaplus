<?php

declare(strict_types=1);

namespace Tabula\Imports\Transforms;

use DateTimeZone;
use Tabula\Enums\ImportTransformType;
use Tabula\Exceptions\InvalidImportTransformException;
use Tabula\Support\ContainerConfig;

/**
 * Validates and normalizes import column transform chains against security and complexity limits.
 */
final class ImportTransformValidator
{
    private const array PROTOTYPE_KEYS = ['__proto__', 'constructor', 'prototype'];

    private const int HARD_MAX_PER_COLUMN = 16;

    private const int HARD_MAX_TOTAL = 100;

    private const int HARD_MAX_REGEX_LENGTH = 512;

    private const int HARD_MAX_VALUE_MAP_ENTRIES = 500;

    private const int HARD_MAX_SPLIT_ITEMS = 250;

    /**
     * Validate and normalize a column => transform-list map.
     *
     * @param  array<array-key, mixed>  $transformsByColumn
     * @param  list<string>|null  $validColumnKeys  When provided, unknown column keys are rejected.
     * @param  list<ImportTransformType>|null  $allowedTypes
     * @return array<string, list<array{type: string, params?: array<string, mixed>}>>
     */
    public function validate(
        array $transformsByColumn,
        ?array $validColumnKeys = null,
        ?array $allowedTypes = null,
        ?int $maxPerColumn = null,
        ?int $maxTotal = null,
    ): array {
        $resolvedMaxPerColumn = min(
            self::HARD_MAX_PER_COLUMN,
            max(1, $maxPerColumn ?? ContainerConfig::int('tabula.imports.transforms.max_transforms_per_column', 5)),
        );
        $resolvedMaxTotal = min(
            self::HARD_MAX_TOTAL,
            max(1, $maxTotal ?? ContainerConfig::int('tabula.imports.transforms.max_total_transforms_per_profile', 50)),
        );

        $allowedMap = [];

        foreach ($allowedTypes ?? ImportTransformType::cases() as $case) {
            $allowedMap[$case->value] = true;
        }

        $validKeySet = $validColumnKeys !== null ? array_flip($validColumnKeys) : null;
        $normalized = [];
        $totalCount = 0;

        foreach ($transformsByColumn as $colKey => $rules) {
            if (! is_string($colKey) || $colKey === '') {
                throw InvalidImportTransformException::invalidParameter('Transform column key must be a non-empty string.');
            }

            if ($this->isPrototypeKey($colKey) || str_contains($colKey, "\0")) {
                throw InvalidImportTransformException::invalidParameter(
                    sprintf('Invalid transform column key [%s].', $colKey),
                    $colKey,
                );
            }

            if ($validKeySet !== null && ! isset($validKeySet[$colKey])) {
                throw InvalidImportTransformException::invalidParameter(
                    sprintf('Column [%s] does not exist on this table import schema.', $colKey),
                    $colKey,
                );
            }

            if (! is_array($rules) || ! array_is_list($rules)) {
                throw InvalidImportTransformException::invalidParameter(
                    sprintf('Transforms for column [%s] must be a sequential list.', $colKey),
                    $colKey,
                );
            }

            if (count($rules) > $resolvedMaxPerColumn) {
                throw InvalidImportTransformException::invalidParameter(
                    sprintf('Column [%s] cannot exceed %d transforms.', $colKey, $resolvedMaxPerColumn),
                    $colKey,
                );
            }

            $totalCount += count($rules);

            if ($totalCount > $resolvedMaxTotal) {
                throw InvalidImportTransformException::invalidParameter(
                    sprintf('Total transforms across all columns cannot exceed %d.', $resolvedMaxTotal),
                    $colKey,
                );
            }

            $normalizedList = [];

            foreach ($rules as $rule) {
                $transform = match (true) {
                    $rule instanceof ImportTransform => $rule,
                    is_array($rule) => ImportTransform::fromArray($rule, $colKey),
                    default => throw InvalidImportTransformException::invalidParameter(
                        sprintf('Each transform on column [%s] must be an object/array.', $colKey),
                        $colKey,
                    ),
                };

                if (! isset($allowedMap[$transform->type->value])) {
                    throw InvalidImportTransformException::unknownType($transform->type->value, $colKey);
                }

                $cleanParams = $this->validateParams($transform->type, $transform->params, $colKey);
                $normalizedRule = new ImportTransform($transform->type, $cleanParams);
                $normalizedList[] = $normalizedRule->toArray();
            }

            if ($normalizedList !== []) {
                $normalized[$colKey] = $normalizedList;
            }
        }

        return $normalized;
    }

    /**
     * @param  array<mixed>  $params
     * @return array<string, mixed>
     */
    private function validateParams(ImportTransformType $type, array $params, string $colKey): array
    {
        $this->assertNoPrototypeKeysOrObjects($params, $colKey, $type->value);

        return match ($type) {
            ImportTransformType::Trim => $this->validateTrimParams($params, $colKey),
            ImportTransformType::Lowercase,
            ImportTransformType::Uppercase,
            ImportTransformType::Titlecase => [],
            ImportTransformType::RegexReplace => $this->validateRegexReplaceParams($params, $colKey),
            ImportTransformType::DefaultIfEmpty => $this->validateDefaultIfEmptyParams($params, $colKey),
            ImportTransformType::ParseNumber => $this->validateParseNumberParams($params, $colKey),
            ImportTransformType::ParseBoolean => $this->validateParseBooleanParams($params, $colKey),
            ImportTransformType::FormatDate => $this->validateFormatDateParams($params, $colKey),
            ImportTransformType::MapValues => $this->validateMapValuesParams($params, $colKey),
            ImportTransformType::SplitDelimiter => $this->validateSplitDelimiterParams($params, $colKey),
        };
    }

    /**
     * @param  array<mixed>  $params
     * @return array<string, mixed>
     */
    private function validateTrimParams(array $params, string $colKey): array
    {
        $chars = $params['chars'] ?? null;

        if ($chars === null || $chars === '') {
            return [];
        }

        if (! is_string($chars) || strlen($chars) > 32 || $this->hasDisallowedControlBytes($chars)) {
            throw InvalidImportTransformException::invalidParameter(
                'trim chars must be a valid string of at most 32 bytes.',
                $colKey,
                ImportTransformType::Trim->value,
            );
        }

        return ['chars' => $chars];
    }

    /**
     * @param  array<mixed>  $params
     * @return array<string, mixed>
     */
    private function validateRegexReplaceParams(array $params, string $colKey): array
    {
        $maxPatternLength = min(
            self::HARD_MAX_REGEX_LENGTH,
            max(8, ContainerConfig::int('tabula.imports.transforms.max_regex_pattern_length', 512)),
        );

        $pattern = $params['pattern'] ?? null;

        if (! is_string($pattern) || $pattern === '') {
            throw InvalidImportTransformException::invalidParameter(
                'regex_replace requires a non-empty pattern string.',
                $colKey,
                ImportTransformType::RegexReplace->value,
            );
        }

        if (strlen($pattern) > $maxPatternLength || str_contains($pattern, "\0")) {
            throw InvalidImportTransformException::invalidParameter(
                sprintf('regex_replace pattern must not exceed %d bytes or contain null bytes.', $maxPatternLength),
                $colKey,
                ImportTransformType::RegexReplace->value,
            );
        }

        if (@preg_match($pattern, '') === false) {
            throw InvalidImportTransformException::invalidParameter(
                'regex_replace pattern is not a valid PCRE regular expression.',
                $colKey,
                ImportTransformType::RegexReplace->value,
            );
        }

        $this->assertSafeRegexPattern($pattern, $colKey);

        $replacement = $params['replacement'] ?? '';

        if (! is_scalar($replacement) || is_bool($replacement)) {
            throw InvalidImportTransformException::invalidParameter(
                'regex_replace replacement must be a string.',
                $colKey,
                ImportTransformType::RegexReplace->value,
            );
        }

        $replacementString = (string) $replacement;

        if (strlen($replacementString) > $maxPatternLength || str_contains($replacementString, "\0")) {
            throw InvalidImportTransformException::invalidParameter(
                sprintf('regex_replace replacement must not exceed %d bytes.', $maxPatternLength),
                $colKey,
                ImportTransformType::RegexReplace->value,
            );
        }

        return [
            'pattern' => $pattern,
            'replacement' => $replacementString,
        ];
    }

    /**
     * @param  array<mixed>  $params
     * @return array<string, mixed>
     */
    private function validateDefaultIfEmptyParams(array $params, string $colKey): array
    {
        $maxLength = max(1, ContainerConfig::int('tabula.imports.transforms.max_default_value_length', 255));
        $value = $params['value'] ?? null;

        if ($value !== null && ! is_scalar($value)) {
            throw InvalidImportTransformException::invalidParameter(
                'default_if_empty value must be a scalar or null.',
                $colKey,
                ImportTransformType::DefaultIfEmpty->value,
            );
        }

        if (is_string($value) && (mb_strlen($value, 'UTF-8') > $maxLength || $this->hasDisallowedControlBytes($value))) {
            throw InvalidImportTransformException::invalidParameter(
                sprintf('default_if_empty value cannot exceed %d characters.', $maxLength),
                $colKey,
                ImportTransformType::DefaultIfEmpty->value,
            );
        }

        return ['value' => $value];
    }

    /**
     * @param  array<mixed>  $params
     * @return array<string, mixed>
     */
    private function validateParseNumberParams(array $params, string $colKey): array
    {
        $decimalSep = $params['decimal_separator'] ?? '.';
        $thousandsSep = $params['thousands_separator'] ?? ($decimalSep === ',' ? '.' : ',');
        $negativeParens = $params['negative_parentheses'] ?? true;

        if (! is_string($decimalSep) || ! in_array($decimalSep, ['.', ','], true)) {
            throw InvalidImportTransformException::invalidParameter(
                'parse_number decimal_separator must be "." or ",".',
                $colKey,
                ImportTransformType::ParseNumber->value,
            );
        }

        if (! is_string($thousandsSep) || ! in_array($thousandsSep, ['', ',', '.', ' ', "'"], true)) {
            throw InvalidImportTransformException::invalidParameter(
                'parse_number thousands_separator is invalid.',
                $colKey,
                ImportTransformType::ParseNumber->value,
            );
        }

        if ($thousandsSep !== '' && $thousandsSep === $decimalSep) {
            throw InvalidImportTransformException::invalidParameter(
                'parse_number thousands_separator cannot equal decimal_separator.',
                $colKey,
                ImportTransformType::ParseNumber->value,
            );
        }

        return [
            'decimal_separator' => $decimalSep,
            'thousands_separator' => $thousandsSep,
            'negative_parentheses' => filter_var($negativeParens, FILTER_VALIDATE_BOOL),
        ];
    }

    /**
     * @param  array<mixed>  $params
     * @return array<string, mixed>
     */
    private function validateParseBooleanParams(array $params, string $colKey): array
    {
        $trueValues = $this->normalizeBooleanTokenList($params['true_values'] ?? ['true', '1', 'yes', 'y', 'on'], $colKey, 'true_values');
        $falseValues = $this->normalizeBooleanTokenList($params['false_values'] ?? ['false', '0', 'no', 'n', 'off'], $colKey, 'false_values');

        if ($trueValues === [] || $falseValues === []) {
            throw InvalidImportTransformException::invalidParameter(
                'parse_boolean requires at least one truthy and falsy token.',
                $colKey,
                ImportTransformType::ParseBoolean->value,
            );
        }

        if (array_intersect($trueValues, $falseValues) !== []) {
            throw InvalidImportTransformException::invalidParameter(
                'parse_boolean true_values and false_values cannot overlap.',
                $colKey,
                ImportTransformType::ParseBoolean->value,
            );
        }

        return [
            'true_values' => $trueValues,
            'false_values' => $falseValues,
        ];
    }

    /**
     * @return list<string>
     */
    private function normalizeBooleanTokenList(mixed $raw, string $colKey, string $paramName): array
    {
        $items = match (true) {
            is_string($raw) => explode(',', $raw),
            is_array($raw) => $raw,
            default => throw InvalidImportTransformException::invalidParameter(
                sprintf('parse_boolean %s must be a list or comma-separated string.', $paramName),
                $colKey,
                ImportTransformType::ParseBoolean->value,
            ),
        };

        $normalized = [];

        foreach ($items as $item) {
            if (! is_scalar($item)) {
                throw InvalidImportTransformException::invalidParameter(
                    sprintf('parse_boolean %s entries must be scalar.', $paramName),
                    $colKey,
                    ImportTransformType::ParseBoolean->value,
                );
            }

            $token = mb_strtolower(trim((string) $item), 'UTF-8');

            if ($token !== '' && ! in_array($token, $normalized, true)) {
                $normalized[] = $token;
            }
        }

        if (count($normalized) > 50) {
            throw InvalidImportTransformException::invalidParameter(
                sprintf('parse_boolean %s cannot exceed 50 entries.', $paramName),
                $colKey,
                ImportTransformType::ParseBoolean->value,
            );
        }

        return $normalized;
    }

    /**
     * @param  array<mixed>  $params
     * @return array<string, mixed>
     */
    private function validateFormatDateParams(array $params, string $colKey): array
    {
        $fromFormat = $params['from_format'] ?? null;
        $toFormat = $params['to_format'] ?? 'Y-m-d';
        $timezone = $params['timezone'] ?? null;

        if ($fromFormat !== null && $fromFormat !== '') {
            if (! is_string($fromFormat) || strlen($fromFormat) > 64 || ! preg_match('/^[A-Za-z0-9\-\/\.\:\,\sTZ\+]+$/', $fromFormat)) {
                throw InvalidImportTransformException::invalidParameter(
                    'format_date from_format contains disallowed characters or exceeds 64 chars.',
                    $colKey,
                    ImportTransformType::FormatDate->value,
                );
            }
        } else {
            $fromFormat = null;
        }

        if (! is_string($toFormat) || trim($toFormat) === '' || strlen($toFormat) > 64 || ! preg_match('/^[A-Za-z0-9\-\/\.\:\,\sTZ\+]+$/', $toFormat)) {
            throw InvalidImportTransformException::invalidParameter(
                'format_date to_format contains disallowed characters or exceeds 64 chars.',
                $colKey,
                ImportTransformType::FormatDate->value,
            );
        }

        $clean = [
            'to_format' => $toFormat,
        ];

        if ($fromFormat !== null) {
            $clean['from_format'] = $fromFormat;
        }

        if ($timezone !== null && $timezone !== '') {
            if (! is_string($timezone) || (! in_array($timezone, DateTimeZone::listIdentifiers(), true) && $timezone !== 'UTC')) {
                throw InvalidImportTransformException::invalidParameter(
                    sprintf('format_date timezone [%s] is invalid.', is_string($timezone) ? $timezone : ''),
                    $colKey,
                    ImportTransformType::FormatDate->value,
                );
            }

            $clean['timezone'] = $timezone;
        }

        return $clean;
    }

    /**
     * @param  array<mixed>  $params
     * @return array<string, mixed>
     */
    private function validateMapValuesParams(array $params, string $colKey): array
    {
        $maxEntries = min(
            self::HARD_MAX_VALUE_MAP_ENTRIES,
            max(1, ContainerConfig::int('tabula.imports.transforms.max_value_map_entries', 200)),
        );

        $rawMap = $params['map'] ?? null;

        if (is_string($rawMap)) {
            $parsedMap = [];

            foreach (preg_split('/\r?\n/', $rawMap) ?: [] as $line) {
                $trimmed = trim($line);

                if ($trimmed === '' || ! str_contains($trimmed, '=')) {
                    continue;
                }

                [$k, $v] = explode('=', $trimmed, 2);
                $parsedMap[trim($k)] = trim($v);
            }

            $rawMap = $parsedMap;
        }

        if (! is_array($rawMap)) {
            throw InvalidImportTransformException::invalidParameter(
                'map_values requires a map array.',
                $colKey,
                ImportTransformType::MapValues->value,
            );
        }

        if (count($rawMap) > $maxEntries) {
            throw InvalidImportTransformException::invalidParameter(
                sprintf('map_values cannot contain more than %d entries.', $maxEntries),
                $colKey,
                ImportTransformType::MapValues->value,
            );
        }

        $cleanMap = [];

        foreach ($rawMap as $key => $val) {
            $strKey = (string) $key;

            if ($this->isPrototypeKey($strKey) || mb_strlen($strKey, 'UTF-8') > 128 || $this->hasDisallowedControlBytes($strKey)) {
                throw InvalidImportTransformException::invalidParameter(
                    'map_values keys must not exceed 128 characters or contain disallowed content.',
                    $colKey,
                    ImportTransformType::MapValues->value,
                );
            }

            if ($val !== null && (! is_scalar($val) || (is_string($val) && (mb_strlen($val, 'UTF-8') > 255 || $this->hasDisallowedControlBytes($val))))) {
                throw InvalidImportTransformException::invalidParameter(
                    'map_values values must be scalar or null (max 255 chars).',
                    $colKey,
                    ImportTransformType::MapValues->value,
                );
            }

            $cleanMap[$strKey] = $val;
        }

        $fallback = $params['fallback'] ?? 'keep';

        if (! is_string($fallback) || ! in_array($fallback, ['keep', 'null', 'error', 'default'], true)) {
            throw InvalidImportTransformException::invalidParameter(
                'map_values fallback must be one of keep, null, error, default.',
                $colKey,
                ImportTransformType::MapValues->value,
            );
        }

        $caseInsensitive = filter_var($params['case_insensitive'] ?? true, FILTER_VALIDATE_BOOL);

        $clean = [
            'map' => $cleanMap,
            'fallback' => $fallback,
            'case_insensitive' => $caseInsensitive,
        ];

        if ($fallback === 'default') {
            $defaultVal = $params['default_value'] ?? null;

            if ($defaultVal !== null && ! is_scalar($defaultVal)) {
                throw InvalidImportTransformException::invalidParameter(
                    'map_values default_value must be scalar or null.',
                    $colKey,
                    ImportTransformType::MapValues->value,
                );
            }

            $clean['default_value'] = $defaultVal;
        }

        return $clean;
    }

    /**
     * @param  array<mixed>  $params
     * @return array<string, mixed>
     */
    private function validateSplitDelimiterParams(array $params, string $colKey): array
    {
        $maxSplitCap = min(
            self::HARD_MAX_SPLIT_ITEMS,
            max(1, ContainerConfig::int('tabula.imports.transforms.max_split_items', 250)),
        );

        $delimiter = $params['delimiter'] ?? ',';

        if (! is_string($delimiter) || $delimiter === '' || strlen($delimiter) > 16 || str_contains($delimiter, "\0")) {
            throw InvalidImportTransformException::invalidParameter(
                'split_delimiter delimiter must be a non-empty string (1..16 bytes).',
                $colKey,
                ImportTransformType::SplitDelimiter->value,
            );
        }

        $rawLimit = $params['limit'] ?? ($params['max_items'] ?? 100);

        if (! is_numeric($rawLimit)) {
            throw InvalidImportTransformException::invalidParameter(
                'split_delimiter limit must be a positive integer.',
                $colKey,
                ImportTransformType::SplitDelimiter->value,
            );
        }

        $limit = max(1, min($maxSplitCap, (int) $rawLimit));

        return [
            'delimiter' => $delimiter,
            'limit' => $limit,
            'trim_items' => filter_var($params['trim_items'] ?? true, FILTER_VALIDATE_BOOL),
            'drop_empty' => filter_var($params['drop_empty'] ?? true, FILTER_VALIDATE_BOOL),
            'unique' => filter_var($params['unique'] ?? false, FILTER_VALIDATE_BOOL),
        ];
    }

    /**
     * @param  array<mixed>  $data
     */
    private function assertNoPrototypeKeysOrObjects(array $data, string $colKey, string $transformType): void
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && ($this->isPrototypeKey($key) || str_contains($key, "\0"))) {
                throw InvalidImportTransformException::invalidParameter(
                    sprintf('Disallowed parameter key [%s].', $key),
                    $colKey,
                    $transformType,
                );
            }

            if (is_object($value)) {
                throw InvalidImportTransformException::invalidParameter(
                    sprintf('Parameter [%s] cannot be an object.', (string) $key),
                    $colKey,
                    $transformType,
                );
            }

            if (is_array($value)) {
                $this->assertNoPrototypeKeysOrObjects($value, $colKey, $transformType);
            }
        }
    }

    private function isPrototypeKey(string $key): bool
    {
        return in_array($key, self::PROTOTYPE_KEYS, true);
    }

    private function hasDisallowedControlBytes(string $value): bool
    {
        return preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1;
    }

    /**
     * Reject PCRE features known to trigger catastrophic backtracking or recursion (backreferences, subroutines, nested quantifiers).
     */
    private function assertSafeRegexPattern(string $pattern, string $colKey): void
    {
        [$body, $modifiers] = $this->extractPcreBodyAndModifiers($pattern);

        if ($modifiers !== '' && preg_match('/^[imsxADSUXJun]+$/', $modifiers) !== 1) {
            throw InvalidImportTransformException::invalidParameter(
                'regex_replace pattern uses unsupported PCRE modifiers.',
                $colKey,
                ImportTransformType::RegexReplace->value,
            );
        }

        $len = strlen($body);
        $inCharClass = false;
        $charClassMinCloseIdx = 0;
        $inQuoteLiteral = false;
        /** @var list<array{hasQuantifier: bool}> $groupStack */
        $groupStack = [['hasQuantifier' => false]];
        $i = 0;

        while ($i < $len) {
            $ch = $body[$i];

            if ($inQuoteLiteral) {
                if ($ch === '\\' && ($body[$i + 1] ?? '') === 'E') {
                    $inQuoteLiteral = false;
                    $i += 2;

                    continue;
                }

                $i++;

                continue;
            }

            if ($ch === '\\') {
                $next = $body[$i + 1] ?? '';

                if (! $inCharClass) {
                    if ($next === 'Q') {
                        $inQuoteLiteral = true;
                        $i += 2;

                        continue;
                    }

                    if (($next >= '1' && $next <= '9') || $next === 'g' || $next === 'k') {
                        throw InvalidImportTransformException::invalidParameter(
                            'regex_replace pattern cannot contain backreferences.',
                            $colKey,
                            ImportTransformType::RegexReplace->value,
                        );
                    }
                }

                $i += 2;

                continue;
            }

            if ($inCharClass) {
                if ($ch === ']' && $i > $charClassMinCloseIdx) {
                    $inCharClass = false;
                }

                $i++;

                continue;
            }

            if ($ch === '[') {
                $inCharClass = true;
                $charClassMinCloseIdx = ($body[$i + 1] ?? '') === '^' ? $i + 2 : $i + 1;
                $i++;

                continue;
            }

            if ($ch === '(') {
                $next = $body[$i + 1] ?? '';

                if ($next === '*') {
                    throw InvalidImportTransformException::invalidParameter(
                        'regex_replace pattern cannot contain PCRE control verbs.',
                        $colKey,
                        ImportTransformType::RegexReplace->value,
                    );
                }

                if ($next === '?') {
                    $afterQ = $body[$i + 2] ?? '';

                    if ($afterQ === '#') {
                        // Skip inline (?#comment) without treating comment text as quantifiers.
                        $commentClose = $i + 3;

                        while ($commentClose < $len) {
                            if ($body[$commentClose] === '\\') {
                                $commentClose += 2;

                                continue;
                            }

                            if ($body[$commentClose] === ')') {
                                break;
                            }

                            $commentClose++;
                        }

                        $i = $commentClose + 1;

                        continue;
                    }

                    $peek = substr($body, $i + 2, 4);

                    if ($afterQ === 'R'
                        || $afterQ === '0'
                        || ($afterQ >= '1' && $afterQ <= '9')
                        || $afterQ === '&'
                        || $afterQ === 'C'
                        || $afterQ === '('
                        || (($afterQ === '+' || $afterQ === '-') && (($body[$i + 3] ?? '') >= '0' && ($body[$i + 3] ?? '') <= '9'))
                        || str_starts_with($peek, 'P>')
                        || str_starts_with($peek, 'P=')) {
                        throw InvalidImportTransformException::invalidParameter(
                            'regex_replace pattern cannot contain PCRE recursion, subroutines, conditionals, callouts, or named backreferences.',
                            $colKey,
                            ImportTransformType::RegexReplace->value,
                        );
                    }
                }

                $groupStack[] = ['hasQuantifier' => false];
                $i++;

                continue;
            }

            if ($ch === ')') {
                $closedFrame = count($groupStack) > 1
                    ? array_pop($groupStack)
                    : ['hasQuantifier' => false];

                $quant = $this->parseRegexQuantifierAt($body, $i + 1);

                if ($quant !== null) {
                    if ($closedFrame['hasQuantifier'] && $quant['isRepeating']) {
                        throw InvalidImportTransformException::invalidParameter(
                            'regex_replace pattern cannot contain nested quantifiers.',
                            $colKey,
                            ImportTransformType::RegexReplace->value,
                        );
                    }

                    $groupStack[count($groupStack) - 1]['hasQuantifier'] = true;
                    $i = $quant['endPos'];

                    continue;
                }

                if ($closedFrame['hasQuantifier']) {
                    $groupStack[count($groupStack) - 1]['hasQuantifier'] = true;
                }

                $i++;

                continue;
            }

            $quant = $this->parseRegexQuantifierAt($body, $i);

            if ($quant !== null) {
                $groupStack[count($groupStack) - 1]['hasQuantifier'] = true;
                $i = $quant['endPos'];

                continue;
            }

            $i++;
        }
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function extractPcreBodyAndModifiers(string $pattern): array
    {
        $delim = $pattern[0];
        $closeDelim = match ($delim) {
            '(' => ')',
            '[' => ']',
            '{' => '}',
            '<' => '>',
            default => $delim,
        };
        $isPaired = $delim !== $closeDelim;
        $depth = 1;
        $len = strlen($pattern);
        $endIdx = $len - 1;

        for ($i = 1; $i < $len; $i++) {
            $ch = $pattern[$i];

            if ($ch === '\\') {
                $i++;

                continue;
            }

            if ($isPaired) {
                if ($ch === $delim) {
                    $depth++;
                } elseif ($ch === $closeDelim) {
                    $depth--;

                    if ($depth === 0) {
                        $endIdx = $i;

                        break;
                    }
                }
            } elseif ($ch === $closeDelim) {
                $endIdx = $i;

                break;
            }
        }

        return [
            substr($pattern, 1, max(0, $endIdx - 1)),
            substr($pattern, $endIdx + 1),
        ];
    }

    /**
     * @return array{endPos: int, isRepeating: bool}|null
     */
    private function parseRegexQuantifierAt(string $body, int $pos): ?array
    {
        $ch = $body[$pos] ?? '';

        if ($ch === '') {
            return null;
        }

        if ($ch === '*' || $ch === '+' || $ch === '?') {
            $end = $pos + 1;
            $mod = $body[$end] ?? '';

            if ($mod === '?' || $mod === '+') {
                $end++;
            }

            return [
                'endPos' => $end,
                'isRepeating' => $ch !== '?',
            ];
        }

        if ($ch === '{' && preg_match('/^\{(\d+)(?:,(\d*))?\}[?+]?/', substr($body, $pos), $m) === 1) {
            $min = (int) $m[1];
            $max = ! isset($m[2]) ? $min : ($m[2] === '' ? PHP_INT_MAX : (int) $m[2]);

            return [
                'endPos' => $pos + strlen($m[0]),
                'isRepeating' => $max > 1,
            ];
        }

        return null;
    }
}
