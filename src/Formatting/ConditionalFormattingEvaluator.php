<?php

declare(strict_types=1);

namespace Tabula\Formatting;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Tabula\Enums\FormattingMergeStrategy;
use Tabula\Enums\FormattingPrecedence;
use Tabula\Support\ScalarNormalizer;
use Throwable;

/**
 * Stateless PHP rule evaluator maintaining exact operator, precedence, and merge parity with the TS client evaluator.
 */
final class ConditionalFormattingEvaluator
{
    /**
     * Evaluate conditional formatting rules for a single serialized non-sensitive row.
     *
     * @param  array<string, mixed>  $cells
     * @param  list<array<string, mixed>>  $rules
     * @param  array<string, array<string, mixed>>  $fieldsByKey
     * @param  array<string, array{tone?: string, tooltip?: string}>  $phpCellMeta
     * @return array{
     *     row: array<string, mixed>|null,
     *     cells: array<string, array<string, mixed>>,
     * }
     */
    public static function evaluateRow(
        array $cells,
        array $rules,
        array $fieldsByKey,
        FormattingPrecedence $precedence,
        FormattingMergeStrategy $mergeStrategy,
        CarbonImmutable $now,
        string $timezone,
        ?string $phpRowTone = null,
        array $phpCellMeta = [],
    ): array {
        $sortedEnabled = self::prepareEnabledRules($rules);

        if ($sortedEnabled === []) {
            return ['row' => null, 'cells' => []];
        }

        $rowRules = [];
        $cellRulesByTarget = [];

        foreach ($sortedEnabled as $rule) {
            if (($rule['scope'] ?? 'row') === 'row') {
                $rowRules[] = $rule;

                continue;
            }

            $target = $rule['target_column'] ?? null;

            if (is_string($target) && $target !== '' && isset($fieldsByKey[$target])) {
                $cellRulesByTarget[$target][] = $rule;
            }
        }

        $resolvedRow = self::resolveTargetRules(
            targetRules: $rowRules,
            cells: $cells,
            fieldsByKey: $fieldsByKey,
            precedence: $precedence,
            mergeStrategy: $mergeStrategy,
            now: $now,
            timezone: $timezone,
            phpTone: $phpRowTone,
            phpTooltip: null,
        );

        $resolvedCells = [];

        foreach ($cellRulesByTarget as $colKey => $colRules) {
            $meta = $phpCellMeta[$colKey] ?? [];
            $resolvedCell = self::resolveTargetRules(
                targetRules: $colRules,
                cells: $cells,
                fieldsByKey: $fieldsByKey,
                precedence: $precedence,
                mergeStrategy: $mergeStrategy,
                now: $now,
                timezone: $timezone,
                phpTone: is_string($meta['tone'] ?? null) ? $meta['tone'] : null,
                phpTooltip: is_string($meta['tooltip'] ?? null) ? $meta['tooltip'] : null,
            );

            if ($resolvedCell !== null) {
                $resolvedCells[$colKey] = $resolvedCell;
            }
        }

        return [
            'row' => $resolvedRow,
            'cells' => $resolvedCells,
        ];
    }

    /**
     * Evaluate whether a recursive condition group matches the given row cell map.
     *
     * @param  array<string, mixed>  $condition
     * @param  array<string, mixed>  $cells
     * @param  array<string, array<string, mixed>>  $fieldsByKey
     */
    public static function matchesCondition(
        array $condition,
        array $cells,
        array $fieldsByKey,
        CarbonImmutable $now,
        string $timezone,
    ): bool {
        $children = $condition['rules'] ?? null;

        if (! is_array($children) || $children === []) {
            return false;
        }

        $isOr = ($condition['combinator'] ?? 'and') === 'or';

        foreach ($children as $child) {
            if (! is_array($child)) {
                if (! $isOr) {
                    return false;
                }

                continue;
            }

            $matched = (array_key_exists('rules', $child) || array_key_exists('combinator', $child))
                ? self::matchesCondition($child, $cells, $fieldsByKey, $now, $timezone)
                : self::matchesLeaf($child, $cells, $fieldsByKey, $now, $timezone);

            if ($isOr && $matched) {
                return true;
            }

            if (! $isOr && ! $matched) {
                return false;
            }
        }

        return ! $isOr;
    }

    /**
     * @param  list<array<string, mixed>>  $rules
     * @return list<array<string, mixed>>
     */
    private static function prepareEnabledRules(array $rules): array
    {
        $enabled = [];

        foreach (array_values($rules) as $index => $rule) {
            if (! is_array($rule) || ($rule['enabled'] ?? true) !== true) {
                continue;
            }

            $enabled[] = [
                'priority' => is_int($rule['priority'] ?? null) ? $rule['priority'] : $index,
                'original_index' => $index,
                'rule' => $rule,
            ];
        }

        usort($enabled, static function (array $a, array $b): int {
            $cmp = $a['priority'] <=> $b['priority'];

            return $cmp !== 0 ? $cmp : ($a['original_index'] <=> $b['original_index']);
        });

        return array_map(static fn (array $entry): array => $entry['rule'], $enabled);
    }

    /**
     * @param  list<array<string, mixed>>  $targetRules
     * @param  array<string, mixed>  $cells
     * @param  array<string, array<string, mixed>>  $fieldsByKey
     * @return array<string, mixed>|null
     */
    private static function resolveTargetRules(
        array $targetRules,
        array $cells,
        array $fieldsByKey,
        FormattingPrecedence $precedence,
        FormattingMergeStrategy $mergeStrategy,
        CarbonImmutable $now,
        string $timezone,
        ?string $phpTone,
        ?string $phpTooltip,
    ): ?array {
        if ($targetRules === []) {
            return null;
        }

        $matched = [];

        foreach ($targetRules as $rule) {
            $condition = $rule['condition'] ?? null;

            if (is_array($condition) && self::matchesCondition($condition, $cells, $fieldsByKey, $now, $timezone)) {
                $matched[] = $rule;

                if ($mergeStrategy === FormattingMergeStrategy::FirstMatch) {
                    break;
                }
            }
        }

        if ($matched === []) {
            return null;
        }

        if ($mergeStrategy === FormattingMergeStrategy::FirstMatch) {
            if ($precedence === FormattingPrecedence::PhpWins && $phpTone !== null) {
                return null;
            }

            $winner = $matched[0];
            $style = is_array($winner['style'] ?? null) ? $winner['style'] : [];
            $userTone = is_string($style['tone'] ?? null) ? $style['tone'] : null;
            $userPalette = is_string($style['palette'] ?? null) ? $style['palette'] : null;
            $hasUserColor = $userTone !== null || $userPalette !== null;
            $textDecoration = is_string($style['text_decoration'] ?? null) ? $style['text_decoration'] : null;
            $userTooltip = is_string($style['tooltip'] ?? null) ? $style['tooltip'] : null;

            return [
                'tone' => $hasUserColor ? $userTone : $phpTone,
                'palette' => $hasUserColor ? $userPalette : null,
                'emphasis' => $hasUserColor && is_string($style['emphasis'] ?? null) ? $style['emphasis'] : 'subtle',
                'font_weight' => is_string($style['font_weight'] ?? null) ? $style['font_weight'] : null,
                'text_decoration' => $textDecoration === 'none' ? null : $textDecoration,
                'indicator' => is_array($style['indicator'] ?? null) ? $style['indicator'] : null,
                'tooltip' => $precedence === FormattingPrecedence::PhpWins
                    ? ($phpTooltip ?? $userTooltip)
                    : ($userTooltip ?? $phpTooltip),
                'matched_rule_ids' => [(string) ($winner['id'] ?? '')],
            ];
        }

        $tone = null;
        $palette = null;
        $emphasis = 'subtle';
        $hasColor = false;
        $fontWeight = null;
        $textDecoration = null;
        $indicator = null;
        $tooltip = null;
        $matchedIds = [];

        foreach ($matched as $rule) {
            $matchedIds[] = (string) ($rule['id'] ?? '');
            $style = is_array($rule['style'] ?? null) ? $rule['style'] : [];
            $ruleTone = is_string($style['tone'] ?? null) ? $style['tone'] : null;
            $rulePalette = is_string($style['palette'] ?? null) ? $style['palette'] : null;

            if (! $hasColor && ($ruleTone !== null || $rulePalette !== null)) {
                $tone = $ruleTone;
                $palette = $rulePalette;
                $emphasis = is_string($style['emphasis'] ?? null) ? $style['emphasis'] : 'subtle';
                $hasColor = true;
            }

            if ($fontWeight === null && is_string($style['font_weight'] ?? null)) {
                $fontWeight = $style['font_weight'];
            }

            $ruleDec = is_string($style['text_decoration'] ?? null) ? $style['text_decoration'] : null;

            if ($textDecoration === null && $ruleDec !== null && $ruleDec !== 'none') {
                $textDecoration = $ruleDec;
            }

            if ($indicator === null && is_array($style['indicator'] ?? null)) {
                $indicator = $style['indicator'];
            }

            if ($tooltip === null && is_string($style['tooltip'] ?? null)) {
                $tooltip = $style['tooltip'];
            }
        }

        if ($precedence === FormattingPrecedence::PhpWins && $phpTone !== null) {
            $tone = $phpTone;
            $palette = null;
            $emphasis = 'subtle';
            $tooltip = $phpTooltip ?? $tooltip;
        } else {
            if (! $hasColor) {
                $tone = $phpTone;
            }

            $tooltip ??= $phpTooltip;
        }

        return [
            'tone' => $tone,
            'palette' => $palette,
            'emphasis' => $emphasis,
            'font_weight' => $fontWeight,
            'text_decoration' => $textDecoration,
            'indicator' => $indicator,
            'tooltip' => $tooltip,
            'matched_rule_ids' => $matchedIds,
        ];
    }

    /**
     * @param  array<string, mixed>  $leaf
     * @param  array<string, mixed>  $cells
     * @param  array<string, array<string, mixed>>  $fieldsByKey
     */
    private static function matchesLeaf(
        array $leaf,
        array $cells,
        array $fieldsByKey,
        CarbonImmutable $now,
        string $timezone,
    ): bool {
        $fieldKey = $leaf['field'] ?? null;

        if (! is_string($fieldKey) || ! isset($fieldsByKey[$fieldKey])) {
            return false;
        }

        $field = $fieldsByKey[$fieldKey];
        $fieldType = (string) ($field['type'] ?? 'text');
        $operator = (string) ($leaf['operator'] ?? '');
        $valueType = (string) ($leaf['value_type'] ?? 'literal');
        $actual = $cells[$fieldKey] ?? null;

        switch ($operator) {
            case 'is_null':
                return $actual === null;

            case 'is_not_null':
                return $actual !== null;

            case 'is_empty':
                return $actual === null || $actual === '' || (is_array($actual) && $actual === []);

            case 'is_not_empty':
                return ! ($actual === null || $actual === '' || (is_array($actual) && $actual === []));

            case 'is_true':
                return self::toBoolOrNull($actual) === true;

            case 'is_false':
                return self::toBoolOrNull($actual) === false;
        }

        if ($valueType === 'column') {
            $compareCol = $leaf['compare_column'] ?? null;

            if (! is_string($compareCol) || ! isset($fieldsByKey[$compareCol])) {
                return false;
            }

            $compareField = $fieldsByKey[$compareCol];
            $compareVal = $cells[$compareCol] ?? null;

            return match ($fieldType) {
                'number' => self::evaluateNumberColumnCompare($actual, $compareVal, $operator, $field, $compareField),
                'date' => self::evaluateDateColumnCompare($actual, $compareVal, $operator, $timezone),
                'boolean' => self::evaluateBooleanColumnCompare($actual, $compareVal, $operator),
                default => self::evaluateTextColumnCompare($actual, $compareVal, $operator),
            };
        }

        return match ($fieldType) {
            'number' => self::evaluateNumberLiteral($actual, $operator, $leaf['value'] ?? null, $field),
            'date' => self::evaluateDateLiteral($actual, $operator, $leaf['value'] ?? null, $now, $timezone),
            default => self::evaluateTextLiteral($actual, $operator, $leaf['value'] ?? null),
        };
    }

    /**
     * @param  array<string, mixed>  $field
     */
    private static function evaluateNumberLiteral(mixed $actual, string $operator, mixed $rawTarget, array $field): bool
    {
        $a = self::toFiniteFloat($actual);

        if ($a === null) {
            return false;
        }

        $multiplier = (float) ($field['multiplier'] ?? 1);

        if ($operator === 'between') {
            if (! is_array($rawTarget)) {
                return false;
            }

            $rawMin = $rawTarget[0] ?? ($rawTarget['min'] ?? ($rawTarget['from'] ?? null));
            $rawMax = $rawTarget[1] ?? ($rawTarget['max'] ?? ($rawTarget['to'] ?? null));
            $min = self::toFiniteFloat($rawMin);
            $max = self::toFiniteFloat($rawMax);

            if ($min === null || $max === null) {
                return false;
            }

            $scaledMin = round($min * $multiplier, 6);
            $scaledMax = round($max * $multiplier, 6);

            return $a >= $scaledMin && $a <= $scaledMax;
        }

        $target = self::toFiniteFloat($rawTarget);

        if ($target === null) {
            return false;
        }

        $scaled = round($target * $multiplier, 6);

        return self::compareNumbers($a, $scaled, $operator);
    }

    /**
     * @param  array<string, mixed>  $fieldA
     * @param  array<string, mixed>  $fieldB
     */
    private static function evaluateNumberColumnCompare(
        mixed $actual,
        mixed $compareVal,
        string $operator,
        array $fieldA,
        array $fieldB,
    ): bool {
        $a = self::toFiniteFloat($actual);
        $b = self::toFiniteFloat($compareVal);

        if ($a === null || $b === null) {
            return false;
        }

        $multA = (float) ($fieldA['multiplier'] ?? 1);
        $multB = (float) ($fieldB['multiplier'] ?? 1);

        if ($multA !== $multB && $multA > 0 && $multB > 0) {
            $a = round($a / $multA, 6);
            $b = round($b / $multB, 6);
        }

        return self::compareNumbers($a, $b, $operator);
    }

    private static function compareNumbers(float $a, float $b, string $operator): bool
    {
        return match ($operator) {
            'equals' => $a === $b,
            'not_equals' => $a !== $b,
            'gt' => $a > $b,
            'gte' => $a >= $b,
            'lt' => $a < $b,
            'lte' => $a <= $b,
            default => false,
        };
    }

    private static function evaluateDateLiteral(
        mixed $actual,
        string $operator,
        mixed $rawTarget,
        CarbonImmutable $now,
        string $timezone,
    ): bool {
        $parsed = self::parseDate($actual, $timezone);

        if ($parsed === null) {
            return false;
        }

        $nowInTz = $now->setTimezone($timezone);
        $today = $nowInTz->format('Y-m-d');

        return match ($operator) {
            'is_today' => $parsed['day'] === $today,
            'is_past' => $parsed['instant']->lt($nowInTz),
            'is_future' => $parsed['instant']->gt($nowInTz),
            'within_days' => self::matchesWithinDays($parsed['instant'], $nowInTz, $rawTarget),
            'in_last_days' => self::matchesInLastDays($parsed['day'], $nowInTz, $today, $rawTarget),
            'in_next_days' => self::matchesInNextDays($parsed['day'], $nowInTz, $today, $rawTarget),
            'on' => self::compareDateDay($parsed['day'], $rawTarget, $timezone, 'on'),
            'before' => self::compareDateDay($parsed['day'], $rawTarget, $timezone, 'before'),
            'after' => self::compareDateDay($parsed['day'], $rawTarget, $timezone, 'after'),
            'between' => self::matchesDateBetween($parsed['day'], $rawTarget, $timezone),
            default => false,
        };
    }

    private static function evaluateDateColumnCompare(
        mixed $actual,
        mixed $compareVal,
        string $operator,
        string $timezone,
    ): bool {
        $a = self::parseDate($actual, $timezone);
        $b = self::parseDate($compareVal, $timezone);

        if ($a === null || $b === null) {
            return false;
        }

        return match ($operator) {
            'equals' => $a['instant']->equalTo($b['instant']),
            'not_equals' => $a['instant']->notEqualTo($b['instant']),
            'gt' => $a['instant']->gt($b['instant']),
            'gte' => $a['instant']->gte($b['instant']),
            'lt' => $a['instant']->lt($b['instant']),
            'lte' => $a['instant']->lte($b['instant']),
            default => false,
        };
    }

    private static function matchesWithinDays(CarbonImmutable $instant, CarbonImmutable $nowInTz, mixed $rawTarget): bool
    {
        $days = self::toFiniteInt($rawTarget);

        if ($days === null) {
            return false;
        }

        if ($days >= 0) {
            return $instant->gte($nowInTz) && $instant->lte($nowInTz->addDays($days));
        }

        return $instant->lte($nowInTz) && $instant->gte($nowInTz->addDays($days));
    }

    private static function matchesInLastDays(string $day, CarbonImmutable $nowInTz, string $today, mixed $rawTarget): bool
    {
        $days = self::toFiniteInt($rawTarget);

        if ($days === null) {
            return false;
        }

        $startDay = $nowInTz->subDays(max(0, $days - 1))->format('Y-m-d');

        return $day >= $startDay && $day <= $today;
    }

    private static function matchesInNextDays(string $day, CarbonImmutable $nowInTz, string $today, mixed $rawTarget): bool
    {
        $days = self::toFiniteInt($rawTarget);

        if ($days === null) {
            return false;
        }

        $endDay = $nowInTz->addDays(max(0, $days))->format('Y-m-d');

        return $day >= $today && $day <= $endDay;
    }

    private static function compareDateDay(string $day, mixed $rawTarget, string $timezone, string $operator): bool
    {
        $target = self::parseDate($rawTarget, $timezone);

        if ($target === null) {
            return false;
        }

        return match ($operator) {
            'on' => $day === $target['day'],
            'before' => $day < $target['day'],
            'after' => $day > $target['day'],
            default => false,
        };
    }

    private static function matchesDateBetween(string $day, mixed $rawTarget, string $timezone): bool
    {
        if (! is_array($rawTarget)) {
            return false;
        }

        $startRaw = $rawTarget[0] ?? ($rawTarget['from'] ?? ($rawTarget['min'] ?? null));
        $endRaw = $rawTarget[1] ?? ($rawTarget['to'] ?? ($rawTarget['max'] ?? null));
        $start = self::parseDate($startRaw, $timezone);
        $end = self::parseDate($endRaw, $timezone);

        if ($start === null || $end === null) {
            return false;
        }

        return $day >= $start['day'] && $day <= $end['day'];
    }

    private static function evaluateBooleanColumnCompare(mixed $actual, mixed $compareVal, string $operator): bool
    {
        $a = self::toBoolOrNull($actual);
        $b = self::toBoolOrNull($compareVal);

        if ($a === null || $b === null) {
            return $operator === 'not_equals' && (($a === null) !== ($b === null));
        }

        return match ($operator) {
            'equals' => $a === $b,
            'not_equals' => $a !== $b,
            default => false,
        };
    }

    private static function evaluateTextLiteral(mixed $actual, string $operator, mixed $rawTarget): bool
    {
        $a = self::toStringOrNull($actual);

        if ($a === null) {
            return in_array($operator, ['not_equals', 'not_in', 'not_contains'], true);
        }

        if ($operator === 'in' || $operator === 'not_in') {
            if (! is_array($rawTarget)) {
                return $operator === 'not_in';
            }

            $list = array_map(
                static fn (mixed $v): string => (string) ScalarNormalizer::enumValue($v),
                $rawTarget,
            );
            $found = in_array($a, $list, true);

            return $operator === 'in' ? $found : ! $found;
        }

        $target = self::toStringOrNull($rawTarget);

        if ($target === null) {
            return $operator === 'not_equals';
        }

        if ($operator === 'equals') {
            return $a === $target;
        }

        if ($operator === 'not_equals') {
            return $a !== $target;
        }

        $haystack = mb_strtolower($a, 'UTF-8');
        $needle = mb_strtolower($target, 'UTF-8');

        return match ($operator) {
            'contains' => str_contains($haystack, $needle),
            'not_contains' => ! str_contains($haystack, $needle),
            'starts_with' => str_starts_with($haystack, $needle),
            'ends_with' => str_ends_with($haystack, $needle),
            default => false,
        };
    }

    private static function evaluateTextColumnCompare(mixed $actual, mixed $compareVal, string $operator): bool
    {
        $a = self::toStringOrNull($actual);
        $b = self::toStringOrNull($compareVal);

        if ($a === null || $b === null) {
            return $operator === 'not_equals' && (($a === null) !== ($b === null));
        }

        return match ($operator) {
            'equals' => $a === $b,
            'not_equals' => $a !== $b,
            default => false,
        };
    }

    private static function toFiniteFloat(mixed $value): ?float
    {
        if (is_bool($value) || $value === null || $value === '' || is_array($value) || is_object($value)) {
            return null;
        }

        if (is_int($value) || is_float($value)) {
            $f = (float) $value;

            return is_finite($f) ? $f : null;
        }

        if (is_string($value)) {
            $trimmed = trim($value);

            if ($trimmed === '' || ! is_numeric($trimmed)) {
                return null;
            }

            $f = (float) $trimmed;

            return is_finite($f) ? $f : null;
        }

        return null;
    }

    private static function toFiniteInt(mixed $value): ?int
    {
        $f = self::toFiniteFloat($value);

        return $f !== null ? (int) $f : null;
    }

    private static function toBoolOrNull(mixed $value): ?bool
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_bool($value)) {
            return $value;
        }

        if ($value === 1 || $value === '1' || $value === 'true') {
            return true;
        }

        if ($value === 0 || $value === '0' || $value === 'false') {
            return false;
        }

        return null;
    }

    private static function toStringOrNull(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $normalized = ScalarNormalizer::enumValue($value);

        if (is_string($normalized)) {
            return $normalized;
        }

        if (is_int($normalized) || is_float($normalized)) {
            return (string) $normalized;
        }

        if (is_bool($normalized)) {
            return $normalized ? 'true' : 'false';
        }

        return null;
    }

    /**
     * @return array{instant: CarbonImmutable, day: string}|null
     */
    private static function parseDate(mixed $value, string $timezone): ?array
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            $dt = CarbonImmutable::instance($value)->setTimezone($timezone);

            return [
                'instant' => $dt,
                'day' => $dt->format('Y-m-d'),
            ];
        }

        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        if ($trimmed === '') {
            return null;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed) === 1) {
            try {
                $dt = CarbonImmutable::createFromFormat('!Y-m-d', $trimmed, $timezone);

                if ($dt === false || $dt->format('Y-m-d') !== $trimmed) {
                    return null;
                }

                return [
                    'instant' => $dt,
                    'day' => $trimmed,
                ];
            } catch (Throwable) {
                return null;
            }
        }

        try {
            $dt = CarbonImmutable::parse($trimmed, $timezone)->setTimezone($timezone);

            return [
                'instant' => $dt,
                'day' => $dt->format('Y-m-d'),
            ];
        } catch (Throwable) {
            return null;
        }
    }
}
