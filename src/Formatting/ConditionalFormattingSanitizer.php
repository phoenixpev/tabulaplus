<?php

declare(strict_types=1);

namespace Tabula\Formatting;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Tabula\Columns\Column;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Throwable;

/**
 * Dual-mode sanitizer enforcing strict 422 validation on writes and forgiving schema-drift pruning on reads.
 */
final class ConditionalFormattingSanitizer
{
    public const int MAX_STRING_VALUE_LENGTH = 255;

    public const int MAX_NAME_LENGTH = 80;

    public const int MAX_TOOLTIP_LENGTH = 160;

    public const int MAX_INDICATOR_LABEL_LENGTH = 32;

    /** @var list<string> */
    private const array ALLOWED_RULE_KEYS = [
        'id',
        'name',
        'enabled',
        'priority',
        'scope',
        'target_column',
        'condition',
        'style',
    ];

    /** @var list<string> */
    private const array ALLOWED_GROUP_KEYS = ['combinator', 'rules'];

    /** @var list<string> */
    private const array ALLOWED_LEAF_KEYS = [
        'field',
        'operator',
        'value_type',
        'value',
        'compare_column',
    ];

    /** @var list<string> */
    private const array UNARY_OPERATORS = [
        'is_null',
        'is_not_null',
        'is_empty',
        'is_not_empty',
        'is_true',
        'is_false',
        'is_today',
        'is_past',
        'is_future',
    ];

    /**
     * Strictly validate user/API-submitted rules, throwing ValidationException (422) on any violation.
     *
     * @param  list<Column<mixed>>  $visibleColumns
     * @return list<array<string, mixed>>
     *
     * @throws ValidationException
     */
    public static function validateOrFail(
        mixed $rawRules,
        TableConfig|ConditionalFormattingConfig $config,
        array $visibleColumns,
        ?TableBuilder $builder = null,
        string $errorPrefix = 'formatting_rules',
        ?Request $request = null,
    ): array {
        $cfConfig = $config instanceof TableConfig ? $config->getConditionalFormattingConfig() : $config;

        if (! $cfConfig->enabled) {
            self::fail($errorPrefix, self::msg('disabled', 'Conditional formatting is not enabled for this table.'));
        }

        if (! is_array($rawRules) || ! array_is_list($rawRules)) {
            self::fail($errorPrefix, self::msg('invalid_list', 'Formatting rules must be a sequential list.'));
        }

        if (self::hasPrototypePollutionKeys($rawRules)) {
            self::fail($errorPrefix, self::msg('prototype_key', 'Formatting rules contain disallowed prototype keys.'));
        }

        if (count($rawRules) > $cfConfig->maxRules) {
            self::fail(
                $errorPrefix,
                self::msg('max_rules', "Formatting rules cannot exceed {$cfConfig->maxRules} rules.", ['max' => $cfConfig->maxRules]),
            );
        }

        $fieldsByKey = ConditionalFormattingFieldResolver::indexByKey(
            visibleColumns: $visibleColumns,
            builder: $builder,
            request: $request,
            allowColumnComparison: $cfConfig->allowColumnComparison,
        );

        return self::processRules($rawRules, $cfConfig, $fieldsByKey, strict: true, errorPrefix: $errorPrefix);
    }

    /**
     * Forgiving read sanitizer pruning stale, unauthorized, hidden, or MaskedTextCell rules without throwing.
     *
     * @param  list<Column<mixed>>  $visibleColumns
     * @return list<array<string, mixed>>
     */
    public static function sanitizeForRead(
        mixed $rawRules,
        TableConfig|ConditionalFormattingConfig $config,
        array $visibleColumns,
        ?TableBuilder $builder = null,
        ?Request $request = null,
    ): array {
        $cfConfig = $config instanceof TableConfig ? $config->getConditionalFormattingConfig() : $config;

        if (! $cfConfig->enabled || ! is_array($rawRules)) {
            return [];
        }

        $fieldsByKey = ConditionalFormattingFieldResolver::indexByKey(
            visibleColumns: $visibleColumns,
            builder: $builder,
            request: $request,
            allowColumnComparison: $cfConfig->allowColumnComparison,
        );

        return self::processRules($rawRules, $cfConfig, $fieldsByKey, strict: false, errorPrefix: 'formatting_rules');
    }

    /**
     * @param  array<mixed>  $rawRules
     * @param  array<string, array<string, mixed>>  $fieldsByKey
     * @return list<array<string, mixed>>
     */
    private static function processRules(
        array $rawRules,
        ConditionalFormattingConfig $cfConfig,
        array $fieldsByKey,
        bool $strict,
        string $errorPrefix,
    ): array {
        $normalized = [];
        $index = 0;

        foreach ($rawRules as $rawKey => $rawRule) {
            if (! $strict && is_string($rawKey) && in_array($rawKey, ['__proto__', 'constructor', 'prototype'], true)) {
                continue;
            }

            $rulePath = "{$errorPrefix}.{$index}";
            $index++;

            if (! is_array($rawRule)) {
                if ($strict) {
                    self::fail($rulePath, self::msg('invalid_rule', 'Each formatting rule must be a valid object.'));
                }

                continue;
            }

            if (! $strict && self::hasPrototypePollutionKeys($rawRule)) {
                continue;
            }

            $rule = self::processSingleRule($rawRule, $index, $cfConfig, $fieldsByKey, $strict, $rulePath);

            if ($rule === null) {
                continue;
            }

            $normalized[] = [
                'original_index' => $index,
                'rule' => $rule,
            ];

            if (! $strict && count($normalized) >= $cfConfig->maxRules) {
                break;
            }
        }

        usort($normalized, static function (array $a, array $b): int {
            $cmp = $a['rule']['priority'] <=> $b['rule']['priority'];

            return $cmp !== 0 ? $cmp : ($a['original_index'] <=> $b['original_index']);
        });

        $result = [];

        foreach ($normalized as $priority => $entry) {
            $entry['rule']['priority'] = $priority;
            $result[] = $entry['rule'];
        }

        return $result;
    }

    /**
     * @param  array<mixed>  $rawRule
     * @param  array<string, array<string, mixed>>  $fieldsByKey
     * @return array<string, mixed>|null
     */
    private static function processSingleRule(
        array $rawRule,
        int $index,
        ConditionalFormattingConfig $cfConfig,
        array $fieldsByKey,
        bool $strict,
        string $rulePath,
    ): ?array {
        if ($strict) {
            foreach (array_keys($rawRule) as $key) {
                if (! is_string($key) || ! in_array($key, self::ALLOWED_RULE_KEYS, true)) {
                    self::fail(
                        $rulePath,
                        self::msg('disallowed_key', "Disallowed key [{$key}] in formatting rule.", ['key' => (string) $key]),
                    );
                }
            }
        }

        $id = $rawRule['id'] ?? null;

        if (! is_string($id) || preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $id) !== 1) {
            if ($strict) {
                self::fail("{$rulePath}.id", self::msg('invalid_id', 'Formatting rule ID must be 1 to 64 alphanumeric, dash, or underscore characters.'));
            }

            return null;
        }

        $rawName = $rawRule['name'] ?? null;

        if (! is_string($rawName)) {
            if ($strict) {
                self::fail("{$rulePath}.name", self::msg('invalid_name', 'Formatting rule name must be between 1 and 80 characters.'));
            }

            return null;
        }

        $name = self::stripControlChars($rawName);

        if ($name === '' || mb_strlen($name, 'UTF-8') > self::MAX_NAME_LENGTH) {
            if ($strict || $name === '') {
                if ($strict) {
                    self::fail("{$rulePath}.name", self::msg('invalid_name', 'Formatting rule name must be between 1 and 80 characters.'));
                }

                return null;
            }

            $name = mb_substr($name, 0, self::MAX_NAME_LENGTH, 'UTF-8');
        }

        $enabled = true;

        if (array_key_exists('enabled', $rawRule)) {
            if (! is_bool($rawRule['enabled'])) {
                if ($strict) {
                    self::fail("{$rulePath}.enabled", self::msg('invalid_enabled', 'Formatting rule enabled flag must be a boolean.'));
                }

                $enabled = (bool) $rawRule['enabled'];
            } else {
                $enabled = $rawRule['enabled'];
            }
        }

        $priority = $index;

        if (array_key_exists('priority', $rawRule)) {
            if (! is_int($rawRule['priority']) || $rawRule['priority'] < 0) {
                if ($strict) {
                    self::fail("{$rulePath}.priority", self::msg('invalid_priority', 'Formatting rule priority must be a non-negative integer.'));
                }

                $priority = is_numeric($rawRule['priority']) ? max(0, (int) $rawRule['priority']) : $index;
            } else {
                $priority = $rawRule['priority'];
            }
        }

        $scope = $rawRule['scope'] ?? null;

        if (! is_string($scope) || ! in_array($scope, ['cell', 'row'], true)) {
            if ($strict) {
                $scopeLabel = is_scalar($scope) ? (string) $scope : 'invalid';
                self::fail("{$rulePath}.scope", self::msg('invalid_scope', "Invalid or disabled formatting rule scope [{$scopeLabel}].", ['scope' => $scopeLabel]));
            }

            return null;
        }

        if (($scope === 'row' && ! $cfConfig->allowRowScope) || ($scope === 'cell' && ! $cfConfig->allowCellScope)) {
            if ($strict) {
                self::fail("{$rulePath}.scope", self::msg('invalid_scope', "Invalid or disabled formatting rule scope [{$scope}].", ['scope' => $scope]));
            }

            return null;
        }

        $targetColumn = $rawRule['target_column'] ?? null;

        if ($scope === 'row') {
            if ($strict && $targetColumn !== null && $targetColumn !== '') {
                self::fail("{$rulePath}.target_column", self::msg('row_target_forbidden', 'Row-scoped formatting rules cannot specify a target column.'));
            }

            $targetColumn = null;
        } else {
            if (! is_string($targetColumn) || $targetColumn === '' || ! isset($fieldsByKey[$targetColumn])) {
                if ($strict) {
                    $colLabel = is_scalar($targetColumn) ? (string) $targetColumn : 'invalid';
                    self::fail(
                        "{$rulePath}.target_column",
                        self::msg('invalid_target_column', "Target column [{$colLabel}] is unknown, hidden, or not allowed for conditional formatting.", ['column' => $colLabel]),
                    );
                }

                return null;
            }
        }

        $rawCondition = $rawRule['condition'] ?? null;

        if (! is_array($rawCondition)) {
            if ($strict) {
                self::fail("{$rulePath}.condition", self::msg('empty_condition', 'Formatting rule condition must contain at least one predicate.'));
            }

            return null;
        }

        $predicateCount = 0;
        $condition = self::processConditionGroup(
            group: $rawCondition,
            depth: 0,
            predicateCount: $predicateCount,
            cfConfig: $cfConfig,
            fieldsByKey: $fieldsByKey,
            strict: $strict,
            path: "{$rulePath}.condition",
        );

        if ($condition === null || $predicateCount === 0) {
            if ($strict) {
                self::fail("{$rulePath}.condition", self::msg('empty_condition', 'Formatting rule condition must contain at least one predicate.'));
            }

            return null;
        }

        $rawStyle = $rawRule['style'] ?? null;

        if (! is_array($rawStyle)) {
            if ($strict) {
                self::fail("{$rulePath}.style", self::msg('invalid_style', 'Formatting rule style must be a valid object.'));
            }

            return null;
        }

        $style = self::processStyle($rawStyle, $cfConfig, $strict, "{$rulePath}.style");

        if ($style === null) {
            return null;
        }

        return [
            'id' => $id,
            'name' => $name,
            'enabled' => $enabled,
            'priority' => $priority,
            'scope' => $scope,
            'target_column' => $targetColumn,
            'condition' => $condition,
            'style' => $style,
        ];
    }

    /**
     * @param  array<mixed>  $group
     * @param  array<string, array<string, mixed>>  $fieldsByKey
     * @return array<string, mixed>|null
     */
    private static function processConditionGroup(
        array $group,
        int $depth,
        int &$predicateCount,
        ConditionalFormattingConfig $cfConfig,
        array $fieldsByKey,
        bool $strict,
        string $path,
    ): ?array {
        if ($depth > $cfConfig->maxConditionDepth) {
            if ($strict) {
                self::fail(
                    $path,
                    self::msg('max_depth', "Condition nesting depth exceeds the maximum allowed depth of {$cfConfig->maxConditionDepth}.", ['max' => $cfConfig->maxConditionDepth]),
                );
            }

            return null;
        }

        if ($strict) {
            foreach (array_keys($group) as $key) {
                if (! is_string($key) || ! in_array($key, self::ALLOWED_GROUP_KEYS, true)) {
                    self::fail(
                        $path,
                        self::msg('disallowed_key', "Disallowed key [{$key}] in formatting rule.", ['key' => (string) $key]),
                    );
                }
            }
        }

        $combinator = $group['combinator'] ?? null;

        if (! is_string($combinator) || ! in_array($combinator, ['and', 'or'], true)) {
            if ($strict) {
                self::fail("{$path}.combinator", self::msg('invalid_combinator', 'Condition combinator must be "and" or "or".'));
            }

            return null;
        }

        $rawRules = $group['rules'] ?? null;

        if (! is_array($rawRules) || ! array_is_list($rawRules) || $rawRules === []) {
            if ($strict) {
                self::fail("{$path}.rules", self::msg('empty_condition', 'Formatting rule condition must contain at least one predicate.'));
            }

            return null;
        }

        $cleanChildren = [];

        foreach ($rawRules as $idx => $child) {
            $childPath = "{$path}.rules.{$idx}";

            if (! is_array($child)) {
                if ($strict) {
                    self::fail($childPath, self::msg('invalid_rule', 'Each formatting rule must be a valid object.'));
                }

                return null;
            }

            if (array_key_exists('rules', $child) || array_key_exists('combinator', $child)) {
                $nested = self::processConditionGroup(
                    group: $child,
                    depth: $depth + 1,
                    predicateCount: $predicateCount,
                    cfConfig: $cfConfig,
                    fieldsByKey: $fieldsByKey,
                    strict: $strict,
                    path: $childPath,
                );

                if ($nested === null) {
                    return null;
                }

                $cleanChildren[] = $nested;

                continue;
            }

            $predicateCount++;

            if ($predicateCount > $cfConfig->maxPredicatesPerRule) {
                if ($strict) {
                    self::fail(
                        $childPath,
                        self::msg('max_predicates', "Condition predicates exceed the maximum allowed count of {$cfConfig->maxPredicatesPerRule} per rule.", ['max' => $cfConfig->maxPredicatesPerRule]),
                    );
                }

                return null;
            }

            $leaf = self::processConditionLeaf($child, $cfConfig, $fieldsByKey, $strict, $childPath);

            if ($leaf === null) {
                return null;
            }

            $cleanChildren[] = $leaf;
        }

        if ($cleanChildren === []) {
            return null;
        }

        return [
            'combinator' => $combinator,
            'rules' => $cleanChildren,
        ];
    }

    /**
     * @param  array<mixed>  $leaf
     * @param  array<string, array<string, mixed>>  $fieldsByKey
     * @return array<string, mixed>|null
     */
    private static function processConditionLeaf(
        array $leaf,
        ConditionalFormattingConfig $cfConfig,
        array $fieldsByKey,
        bool $strict,
        string $path,
    ): ?array {
        if ($strict) {
            foreach (array_keys($leaf) as $key) {
                if (! is_string($key) || ! in_array($key, self::ALLOWED_LEAF_KEYS, true)) {
                    self::fail(
                        $path,
                        self::msg('disallowed_key', "Disallowed key [{$key}] in formatting rule.", ['key' => (string) $key]),
                    );
                }
            }
        }

        $fieldKey = $leaf['field'] ?? null;

        if (! is_string($fieldKey) || $fieldKey === '' || ! isset($fieldsByKey[$fieldKey])) {
            if ($strict) {
                $fieldLabel = is_scalar($fieldKey) ? (string) $fieldKey : 'invalid';
                self::fail(
                    "{$path}.field",
                    self::msg('invalid_field', "Condition field [{$fieldLabel}] is unknown, hidden, or not allowed for conditional formatting.", ['field' => $fieldLabel]),
                );
            }

            return null;
        }

        $fieldSchema = $fieldsByKey[$fieldKey];
        $fieldType = (string) $fieldSchema['type'];
        $valueType = $leaf['value_type'] ?? 'literal';

        if (! is_string($valueType) || ! in_array($valueType, ['literal', 'column'], true)) {
            if ($strict) {
                self::fail("{$path}.value_type", self::msg('invalid_value_type', 'Condition value_type must be "literal" or "column".'));
            }

            return null;
        }

        $operator = $leaf['operator'] ?? null;

        if ($valueType === 'column') {
            if (! $cfConfig->allowColumnComparison) {
                if ($strict) {
                    self::fail("{$path}.value_type", self::msg('column_compare_disabled', 'Column-to-column comparisons are not enabled for this table.'));
                }

                return null;
            }

            /** @var list<string> $allowedCompareOps */
            $allowedCompareOps = is_array($fieldSchema['column_compare_operators'] ?? null)
                ? $fieldSchema['column_compare_operators']
                : [];

            if (! is_string($operator) || ! in_array($operator, $allowedCompareOps, true)) {
                if ($strict) {
                    $opLabel = is_scalar($operator) ? (string) $operator : 'invalid';
                    self::fail(
                        "{$path}.operator",
                        self::msg('invalid_operator', "Operator [{$opLabel}] is not supported for field [{$fieldKey}].", ['operator' => $opLabel, 'field' => $fieldKey]),
                    );
                }

                return null;
            }

            $compareColumn = $leaf['compare_column'] ?? null;

            if (! is_string($compareColumn) || $compareColumn === '' || ! isset($fieldsByKey[$compareColumn])) {
                if ($strict) {
                    $colLabel = is_scalar($compareColumn) ? (string) $compareColumn : 'invalid';
                    self::fail(
                        "{$path}.compare_column",
                        self::msg('invalid_compare_column', "Comparison column [{$colLabel}] is unknown, hidden, or not allowed for conditional formatting.", ['column' => $colLabel]),
                    );
                }

                return null;
            }

            return [
                'field' => $fieldKey,
                'operator' => $operator,
                'value_type' => 'column',
                'value' => null,
                'compare_column' => $compareColumn,
            ];
        }

        // Literal comparison: reject any sneaked sensitive/invalid compare_column in strict mode.
        if ($strict && isset($leaf['compare_column']) && $leaf['compare_column'] !== null && $leaf['compare_column'] !== '') {
            $sneakedCol = is_scalar($leaf['compare_column']) ? (string) $leaf['compare_column'] : 'invalid';

            if (! isset($fieldsByKey[$sneakedCol])) {
                self::fail(
                    "{$path}.compare_column",
                    self::msg('invalid_compare_column', "Comparison column [{$sneakedCol}] is unknown, hidden, or not allowed for conditional formatting.", ['column' => $sneakedCol]),
                );
            }
        }

        /** @var list<string> $allowedOps */
        $allowedOps = is_array($fieldSchema['operators'] ?? null) ? $fieldSchema['operators'] : [];

        if (! is_string($operator) || ! in_array($operator, $allowedOps, true)) {
            if ($strict) {
                $opLabel = is_scalar($operator) ? (string) $operator : 'invalid';
                self::fail(
                    "{$path}.operator",
                    self::msg('invalid_operator', "Operator [{$opLabel}] is not supported for field [{$fieldKey}].", ['operator' => $opLabel, 'field' => $fieldKey]),
                );
            }

            return null;
        }

        if (in_array($operator, self::UNARY_OPERATORS, true)) {
            return [
                'field' => $fieldKey,
                'operator' => $operator,
                'value_type' => 'literal',
                'value' => null,
                'compare_column' => null,
            ];
        }

        if (! array_key_exists('value', $leaf)) {
            if ($strict) {
                self::fail(
                    "{$path}.value",
                    self::msg('invalid_value', "Invalid condition value for operator [{$operator}] on field [{$fieldKey}].", ['operator' => $operator, 'field' => $fieldKey]),
                );
            }

            return null;
        }

        $normalizedValue = self::normalizeLiteralValue(
            raw: $leaf['value'],
            operator: $operator,
            fieldKey: $fieldKey,
            fieldType: $fieldType,
            cfConfig: $cfConfig,
            strict: $strict,
            path: "{$path}.value",
        );

        if ($normalizedValue === self::invalidSentinel()) {
            return null;
        }

        return [
            'field' => $fieldKey,
            'operator' => $operator,
            'value_type' => 'literal',
            'value' => $normalizedValue,
            'compare_column' => null,
        ];
    }

    private static function invalidSentinel(): object
    {
        static $sentinel = null;
        $sentinel ??= new \stdClass;

        return $sentinel;
    }

    private static function normalizeLiteralValue(
        mixed $raw,
        string $operator,
        string $fieldKey,
        string $fieldType,
        ConditionalFormattingConfig $cfConfig,
        bool $strict,
        string $path,
    ): mixed {
        $failValue = static function () use ($strict, $path, $operator, $fieldKey): object {
            if ($strict) {
                self::fail(
                    $path,
                    self::msg('invalid_value', "Invalid condition value for operator [{$operator}] on field [{$fieldKey}].", ['operator' => $operator, 'field' => $fieldKey]),
                );
            }

            return self::invalidSentinel();
        };

        if ($operator === 'between') {
            $bounds = self::extractBetweenBounds($raw);

            if ($bounds === null) {
                return $failValue();
            }

            if ($fieldType === 'number') {
                $min = self::parseFiniteNumber($bounds[0]);
                $max = self::parseFiniteNumber($bounds[1]);

                if ($min === null || $max === null || $max < $min) {
                    return $failValue();
                }

                return [$min, $max];
            }

            if ($fieldType === 'date') {
                $a = self::normalizeScalarString($bounds[0], $strict, $path);
                $b = self::normalizeScalarString($bounds[1], $strict, $path);

                if ($a === null || $b === null) {
                    return $failValue();
                }

                try {
                    $da = CarbonImmutable::parse($a);
                    $db = CarbonImmutable::parse($b);

                    if ($db->lt($da)) {
                        return $failValue();
                    }
                } catch (Throwable) {
                    return $failValue();
                }

                return [$a, $b];
            }

            return $failValue();
        }

        if ($operator === 'in' || $operator === 'not_in') {
            if (! is_array($raw) || ! array_is_list($raw) || $raw === []) {
                return $failValue();
            }

            if (count($raw) > $cfConfig->maxInValues) {
                if ($strict) {
                    self::fail(
                        $path,
                        self::msg('max_in_values', "Operator [{$operator}] cannot contain more than {$cfConfig->maxInValues} values.", ['operator' => $operator, 'max' => $cfConfig->maxInValues]),
                    );
                }

                $raw = array_slice($raw, 0, $cfConfig->maxInValues);
            }

            $list = [];

            foreach ($raw as $item) {
                $str = self::normalizeScalarString($item, $strict, $path);

                if ($str === null) {
                    return $failValue();
                }

                $list[] = $str;
            }

            return $list;
        }

        if ($fieldType === 'number') {
            $num = self::parseFiniteNumber($raw);

            return $num ?? $failValue();
        }

        if ($fieldType === 'date') {
            if ($operator === 'within_days' || $operator === 'in_last_days' || $operator === 'in_next_days') {
                if (is_int($raw)) {
                    $days = $raw;
                } elseif (is_string($raw) && preg_match('/^-?\d+$/', trim($raw)) === 1) {
                    $days = (int) trim($raw);
                } else {
                    return $failValue();
                }

                if ($operator !== 'within_days' && $days < 0) {
                    return $failValue();
                }

                return $days;
            }

            $str = self::normalizeScalarString($raw, $strict, $path);

            if ($str === null) {
                return $failValue();
            }

            try {
                CarbonImmutable::parse($str);
            } catch (Throwable) {
                return $failValue();
            }

            return $str;
        }

        $str = self::normalizeScalarString($raw, $strict, $path);

        return $str ?? $failValue();
    }

    /**
     * @param  array<mixed>  $rawStyle
     * @return array<string, mixed>|null
     */
    private static function processStyle(
        array $rawStyle,
        ConditionalFormattingConfig $cfConfig,
        bool $strict,
        string $path,
    ): ?array {
        if ($strict) {
            foreach (array_keys($rawStyle) as $key) {
                if (! is_string($key) || ! in_array($key, ConditionalFormattingStyle::ALLOWED_STYLE_KEYS, true)) {
                    self::fail(
                        $path,
                        self::msg('disallowed_key', "Disallowed key [{$key}] in formatting rule.", ['key' => (string) $key]),
                    );
                }
            }
        }

        $tone = $rawStyle['tone'] ?? null;

        if ($tone !== null) {
            if (! is_string($tone) || ! in_array($tone, ConditionalFormattingStyle::TONES, true)) {
                if ($strict) {
                    $toneLabel = is_scalar($tone) ? (string) $tone : 'invalid';
                    self::fail("{$path}.tone", self::msg('invalid_tone', "Invalid semantic tone [{$toneLabel}].", ['tone' => $toneLabel]));
                }

                $tone = null;
            }
        }

        $palette = $rawStyle['palette'] ?? null;

        if ($palette !== null) {
            if (! $cfConfig->allowCuratedPalette || ! is_string($palette) || ! in_array($palette, ConditionalFormattingStyle::PALETTES, true)) {
                if ($strict) {
                    $palLabel = is_scalar($palette) ? (string) $palette : 'invalid';
                    self::fail("{$path}.palette", self::msg('invalid_palette', "Invalid or disabled curated palette [{$palLabel}].", ['palette' => $palLabel]));
                }

                $palette = null;
            }
        }

        if ($tone !== null && $palette !== null) {
            if ($strict) {
                self::fail($path, self::msg('tone_palette_conflict', 'Formatting style cannot specify both a semantic tone and a curated palette.'));
            }

            $palette = null;
        }

        $emphasis = $rawStyle['emphasis'] ?? 'subtle';

        if (! is_string($emphasis) || ! in_array($emphasis, ConditionalFormattingStyle::EMPHASES, true)) {
            if ($strict) {
                $empLabel = is_scalar($emphasis) ? (string) $emphasis : 'invalid';
                self::fail("{$path}.emphasis", self::msg('invalid_emphasis', "Invalid formatting emphasis [{$empLabel}].", ['emphasis' => $empLabel]));
            }

            $emphasis = 'subtle';
        }

        $fontWeight = $rawStyle['font_weight'] ?? null;

        if ($fontWeight !== null) {
            if (! is_string($fontWeight) || ! in_array($fontWeight, ConditionalFormattingStyle::FONT_WEIGHTS, true)) {
                if ($strict) {
                    $fwLabel = is_scalar($fontWeight) ? (string) $fontWeight : 'invalid';
                    self::fail("{$path}.font_weight", self::msg('invalid_font_weight', "Invalid font weight [{$fwLabel}].", ['weight' => $fwLabel]));
                }

                $fontWeight = null;
            }
        }

        $textDecoration = $rawStyle['text_decoration'] ?? null;

        if ($textDecoration !== null) {
            if (! is_string($textDecoration) || ! in_array($textDecoration, ConditionalFormattingStyle::TEXT_DECORATIONS, true)) {
                if ($strict) {
                    $tdLabel = is_scalar($textDecoration) ? (string) $textDecoration : 'invalid';
                    self::fail("{$path}.text_decoration", self::msg('invalid_text_decoration', "Invalid text decoration [{$tdLabel}].", ['decoration' => $tdLabel]));
                }

                $textDecoration = null;
            }
        }

        $indicator = null;
        $rawIndicator = $rawStyle['indicator'] ?? null;

        if ($rawIndicator !== null) {
            if (! is_array($rawIndicator)) {
                if ($strict) {
                    self::fail("{$path}.indicator", self::msg('invalid_indicator', 'Invalid formatting indicator configuration.'));
                }
            } else {
                if ($strict) {
                    foreach (array_keys($rawIndicator) as $indKey) {
                        if (! is_string($indKey) || ! in_array($indKey, ConditionalFormattingStyle::ALLOWED_INDICATOR_KEYS, true)) {
                            self::fail(
                                "{$path}.indicator",
                                self::msg('disallowed_key', "Disallowed key [{$indKey}] in formatting rule.", ['key' => (string) $indKey]),
                            );
                        }
                    }
                }

                $indType = $rawIndicator['type'] ?? null;

                if (! is_string($indType) || ! in_array($indType, ConditionalFormattingStyle::INDICATOR_TYPES, true)) {
                    if ($strict) {
                        self::fail("{$path}.indicator.type", self::msg('invalid_indicator', 'Invalid formatting indicator configuration.'));
                    }
                } else {
                    $indIcon = $rawIndicator['icon'] ?? null;

                    if ($indIcon !== null && (! is_string($indIcon) || ! in_array($indIcon, ConditionalFormattingStyle::INDICATOR_ICONS, true))) {
                        if ($strict) {
                            self::fail("{$path}.indicator.icon", self::msg('invalid_indicator', 'Invalid formatting indicator configuration.'));
                        }

                        $indIcon = null;
                    }

                    if ($indType === 'icon' && $indIcon === null) {
                        if ($strict) {
                            self::fail("{$path}.indicator.icon", self::msg('invalid_indicator', 'Invalid formatting indicator configuration.'));
                        }

                        $indType = null;
                    }

                    $indLabel = null;
                    $rawLabel = $rawIndicator['label'] ?? null;

                    if ($rawLabel !== null) {
                        if (! is_string($rawLabel)) {
                            if ($strict) {
                                self::fail("{$path}.indicator.label", self::msg('invalid_indicator', 'Invalid formatting indicator configuration.'));
                            }
                        } else {
                            $cleanLabel = self::stripControlChars($rawLabel);

                            if (mb_strlen($cleanLabel, 'UTF-8') > self::MAX_INDICATOR_LABEL_LENGTH) {
                                if ($strict) {
                                    self::fail("{$path}.indicator.label", self::msg('invalid_indicator_label', 'Indicator label cannot exceed 32 characters.'));
                                }

                                $cleanLabel = mb_substr($cleanLabel, 0, self::MAX_INDICATOR_LABEL_LENGTH, 'UTF-8');
                            }

                            $indLabel = $cleanLabel !== '' ? $cleanLabel : null;
                        }
                    }

                    if ($indType !== null) {
                        $indicator = [
                            'type' => $indType,
                            'icon' => $indIcon,
                            'label' => $indLabel,
                        ];
                    }
                }
            }
        }

        $tooltip = null;
        $rawTooltip = $rawStyle['tooltip'] ?? null;

        if ($rawTooltip !== null) {
            if (! is_string($rawTooltip)) {
                if ($strict) {
                    self::fail("{$path}.tooltip", self::msg('invalid_tooltip', 'Tooltip text cannot exceed 160 characters.'));
                }
            } else {
                $cleanTooltip = self::stripControlChars($rawTooltip);

                if (mb_strlen($cleanTooltip, 'UTF-8') > self::MAX_TOOLTIP_LENGTH) {
                    if ($strict) {
                        self::fail("{$path}.tooltip", self::msg('invalid_tooltip', 'Tooltip text cannot exceed 160 characters.'));
                    }

                    $cleanTooltip = mb_substr($cleanTooltip, 0, self::MAX_TOOLTIP_LENGTH, 'UTF-8');
                }

                $tooltip = $cleanTooltip !== '' ? $cleanTooltip : null;
            }
        }

        $dto = new ConditionalFormattingStyle(
            tone: $tone,
            palette: $palette,
            emphasis: $emphasis,
            fontWeight: $fontWeight,
            textDecoration: $textDecoration,
            indicator: $indicator,
            tooltip: $tooltip,
        );

        if (! $dto->hasVisualEffect()) {
            if ($strict) {
                self::fail($path, self::msg('missing_visual_effect', 'Formatting rule style must define at least one visual effect.'));
            }

            return null;
        }

        return $dto->toArray();
    }

    /**
     * @return array{0: mixed, 1: mixed}|null
     */
    private static function extractBetweenBounds(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        if (array_is_list($value) && count($value) === 2) {
            return [$value[0], $value[1]];
        }

        if (array_key_exists('min', $value) && array_key_exists('max', $value)) {
            return [$value['min'], $value['max']];
        }

        if (array_key_exists('from', $value) && array_key_exists('to', $value)) {
            return [$value['from'], $value['to']];
        }

        return null;
    }

    private static function parseFiniteNumber(mixed $val): int|float|null
    {
        if (is_bool($val) || $val === null || $val === '' || is_array($val) || is_object($val)) {
            return null;
        }

        if (is_int($val)) {
            return $val;
        }

        if (is_float($val)) {
            return is_finite($val) ? $val : null;
        }

        if (is_string($val)) {
            $trimmed = trim($val);

            if ($trimmed === '' || ! is_numeric($trimmed)) {
                return null;
            }

            $float = (float) $trimmed;

            if (! is_finite($float)) {
                return null;
            }

            if (! str_contains($trimmed, '.') && stripos($trimmed, 'e') === false && filter_var($trimmed, FILTER_VALIDATE_INT) !== false) {
                return (int) $trimmed;
            }

            return $float;
        }

        return null;
    }

    private static function normalizeScalarString(mixed $val, bool $strict, string $path): ?string
    {
        if ($val === null || is_bool($val) || is_array($val) || is_object($val)) {
            return null;
        }

        if (! is_scalar($val)) {
            return null;
        }

        $str = (string) $val;

        if ($str === '') {
            return null;
        }

        if (mb_strlen($str, 'UTF-8') > self::MAX_STRING_VALUE_LENGTH) {
            if ($strict) {
                self::fail(
                    $path,
                    self::msg('max_string_length', 'Condition string value cannot exceed 255 characters.', ['max' => self::MAX_STRING_VALUE_LENGTH]),
                );
            }

            return mb_substr($str, 0, self::MAX_STRING_VALUE_LENGTH, 'UTF-8');
        }

        return $str;
    }

    private static function stripControlChars(string $value): string
    {
        $stripped = preg_replace('/[\x00-\x1F\x7F]/u', '', $value);

        return trim($stripped ?? '');
    }

    /**
     * @param  array<mixed>  $data
     */
    private static function hasPrototypePollutionKeys(array $data): bool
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
     * @param  array<string, scalar>  $replace
     */
    private static function msg(string $key, string $fallback, array $replace = []): string
    {
        $fullKey = "tabula::tabula.formatting.errors.{$key}";

        if (function_exists('trans') && app()->bound('translator')) {
            $translated = trans($fullKey, $replace);

            if (is_string($translated) && $translated !== $fullKey) {
                return $translated;
            }
        }

        $result = $fallback;

        foreach ($replace as $k => $v) {
            $result = str_replace(":{$k}", (string) $v, $result);
        }

        return $result;
    }

    private static function fail(string $path, string $message): never
    {
        throw ValidationException::withMessages([
            $path => [$message],
        ]);
    }
}
