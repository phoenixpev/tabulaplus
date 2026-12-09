<?php

declare(strict_types=1);

namespace Tabula\Formulas;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Container\Container;
use Tabula\Exceptions\FormulaSecurityException;
use Tabula\Formulas\Ast\BinaryOpNode;
use Tabula\Formulas\Ast\ColumnRefNode;
use Tabula\Formulas\Ast\FormulaNode;
use Tabula\Formulas\Ast\FunctionCallNode;
use Tabula\Formulas\Ast\LiteralNode;
use Tabula\Formulas\Ast\NullCoalesceNode;
use Tabula\Formulas\Ast\UnaryOpNode;
use Tabula\Support\ScalarNormalizer;
use Throwable;

/**
 * Stateless, zero-eval PHP AST formula evaluator enforcing divide-by-zero safety and output bounds.
 */
final class FormulaEvaluator
{
    public function __construct(
        private readonly ?int $maxStringLength = null,
    ) {}

    public function evaluate(
        FormulaAst $ast,
        mixed $row,
        FormulaReferenceContext $context,
        string $timezone = 'UTC',
    ): mixed {
        /** @var array<string, mixed> $rowCache */
        $rowCache = [];

        return $this->evaluateNode($ast->root, $row, $context, $timezone, $rowCache);
    }

    /**
     * @param  array<string, mixed>  $rowCache
     */
    private function evaluateNode(
        FormulaNode $node,
        mixed $row,
        FormulaReferenceContext $context,
        string $timezone,
        array &$rowCache,
    ): mixed {
        if ($node instanceof LiteralNode) {
            return $node->value;
        }

        if ($node instanceof ColumnRefNode) {
            if (! $context->allowsColumn($node->columnKey)) {
                throw FormulaSecurityException::disallowedColumn($node->columnKey, $node->offset, $node->length);
            }

            if (! array_key_exists($node->columnKey, $rowCache)) {
                $column = $context->column($node->columnKey);
                $extracted = $column !== null ? $column->extractValue($row) : null;
                $rowCache[$node->columnKey] = ScalarNormalizer::enumValue($extracted);
            }

            return $rowCache[$node->columnKey];
        }

        if ($node instanceof UnaryOpNode) {
            $value = $this->evaluateNode($node->operand, $row, $context, $timezone, $rowCache);

            if ($node->operator === 'NOT') {
                return ! $this->isTruthy($value);
            }

            $num = $this->toNumber($value);

            return $num === null ? null : $this->normalizeFinite(-$num);
        }

        if ($node instanceof NullCoalesceNode) {
            $left = $this->evaluateNode($node->left, $row, $context, $timezone, $rowCache);

            return $left !== null
                ? $left
                : $this->evaluateNode($node->right, $row, $context, $timezone, $rowCache);
        }

        if ($node instanceof BinaryOpNode) {
            return $this->evaluateBinary($node, $row, $context, $timezone, $rowCache);
        }

        if ($node instanceof FunctionCallNode) {
            return $this->evaluateFunction($node, $row, $context, $timezone, $rowCache);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $rowCache
     */
    private function evaluateBinary(
        BinaryOpNode $node,
        mixed $row,
        FormulaReferenceContext $context,
        string $timezone,
        array &$rowCache,
    ): mixed {
        if ($node->operator === 'AND') {
            if (! $this->isTruthy($this->evaluateNode($node->left, $row, $context, $timezone, $rowCache))) {
                return false;
            }

            return $this->isTruthy($this->evaluateNode($node->right, $row, $context, $timezone, $rowCache));
        }

        if ($node->operator === 'OR') {
            if ($this->isTruthy($this->evaluateNode($node->left, $row, $context, $timezone, $rowCache))) {
                return true;
            }

            return $this->isTruthy($this->evaluateNode($node->right, $row, $context, $timezone, $rowCache));
        }

        $left = $this->evaluateNode($node->left, $row, $context, $timezone, $rowCache);
        $right = $this->evaluateNode($node->right, $row, $context, $timezone, $rowCache);

        if (in_array($node->operator, ['+', '-', '*', '/', '%'], true)) {
            return $this->evaluateArithmetic($node->operator, $left, $right);
        }

        return $this->evaluateComparison($node->operator, $left, $right);
    }

    private function evaluateArithmetic(string $operator, mixed $left, mixed $right): int|float|null
    {
        $a = $this->toNumber($left);
        $b = $this->toNumber($right);

        if ($a === null || $b === null) {
            return null;
        }

        if ($operator === '/') {
            if ((float) $b === 0.0) {
                return null;
            }

            return $this->normalizeFinite($a / $b);
        }

        if ($operator === '%') {
            if ((int) $b === 0 && (float) $b === 0.0) {
                return null;
            }

            if (is_int($a) && is_int($b)) {
                return $a % $b;
            }

            if ((float) $b === 0.0) {
                return null;
            }

            return $this->normalizeFinite(fmod((float) $a, (float) $b));
        }

        $result = match ($operator) {
            '+' => $a + $b,
            '-' => $a - $b,
            '*' => $a * $b,
        };

        return $this->normalizeFinite($result);
    }

    private function evaluateComparison(string $operator, mixed $left, mixed $right): bool
    {
        $left = ScalarNormalizer::enumValue($left);
        $right = ScalarNormalizer::enumValue($right);

        if ($operator === '=') {
            return $this->areEqual($left, $right);
        }

        if ($operator === '!=') {
            return ! $this->areEqual($left, $right);
        }

        if ($left === null || $right === null || is_bool($left) || is_bool($right)) {
            return false;
        }

        $numLeft = $this->toNumber($left);
        $numRight = $this->toNumber($right);

        if ($numLeft !== null && $numRight !== null) {
            $cmp = (float) $numLeft <=> (float) $numRight;

            return match ($operator) {
                '<' => $cmp < 0,
                '<=' => $cmp <= 0,
                '>' => $cmp > 0,
                '>=' => $cmp >= 0,
                default => false,
            };
        }

        $strLeft = $this->stringifyScalar($left);
        $strRight = $this->stringifyScalar($right);

        if ($strLeft === null || $strRight === null) {
            return false;
        }

        $cmp = strcmp($strLeft, $strRight);

        return match ($operator) {
            '<' => $cmp < 0,
            '<=' => $cmp <= 0,
            '>' => $cmp > 0,
            '>=' => $cmp >= 0,
            default => false,
        };
    }

    private function areEqual(mixed $left, mixed $right): bool
    {
        if ($left === null && $right === null) {
            return true;
        }

        if ($left === null || $right === null) {
            return false;
        }

        if (is_bool($left) || is_bool($right)) {
            return is_bool($left) && is_bool($right) && $left === $right;
        }

        $numLeft = $this->toNumber($left);
        $numRight = $this->toNumber($right);

        if ($numLeft !== null && $numRight !== null) {
            return (float) $numLeft === (float) $numRight;
        }

        $strLeft = $this->stringifyScalar($left);
        $strRight = $this->stringifyScalar($right);

        return $strLeft !== null && $strRight !== null && $strLeft === $strRight;
    }

    /**
     * @param  array<string, mixed>  $rowCache
     */
    private function evaluateFunction(
        FunctionCallNode $node,
        mixed $row,
        FormulaReferenceContext $context,
        string $timezone,
        array &$rowCache,
    ): mixed {
        if ($node->name === 'IF') {
            $cond = $this->evaluateNode($node->arguments[0], $row, $context, $timezone, $rowCache);

            return $this->isTruthy($cond)
                ? $this->evaluateNode($node->arguments[1], $row, $context, $timezone, $rowCache)
                : $this->evaluateNode($node->arguments[2], $row, $context, $timezone, $rowCache);
        }

        if ($node->name === 'COALESCE') {
            foreach ($node->arguments as $arg) {
                $val = $this->evaluateNode($arg, $row, $context, $timezone, $rowCache);

                if ($val !== null) {
                    return $val;
                }
            }

            return null;
        }

        $args = [];

        foreach ($node->arguments as $arg) {
            $args[] = $this->evaluateNode($arg, $row, $context, $timezone, $rowCache);
        }

        return match ($node->name) {
            'ROUND' => $this->evalRound($args[0], $args[1] ?? 0),
            'ABS' => $this->evalAbs($args[0]),
            'MIN' => $this->evalMinMax($args, isMin: true),
            'MAX' => $this->evalMinMax($args, isMin: false),
            'DAYS_BETWEEN' => $this->evalDaysBetween($args[0], $args[1], $timezone),
            'CONCAT' => $this->evalConcat($args),
            'LOWER' => $args[0] === null ? null : $this->clampString(mb_strtolower($this->stringifyForConcat($args[0]), 'UTF-8')),
            'UPPER' => $args[0] === null ? null : $this->clampString(mb_strtoupper($this->stringifyForConcat($args[0]), 'UTF-8')),
            default => null,
        };
    }

    private function evalRound(mixed $number, mixed $decimals): ?float
    {
        $n = $this->toNumber($number);

        if ($n === null) {
            return null;
        }

        $d = $this->toNumber($decimals);
        $precision = $d === null ? 0 : max(0, min(6, (int) $d));

        return $this->normalizeFloatFinite(round((float) $n, $precision));
    }

    private function evalAbs(mixed $value): int|float|null
    {
        $n = $this->toNumber($value);

        if ($n === null) {
            return null;
        }

        return is_int($n) ? $this->normalizeFinite(abs($n)) : $this->normalizeFinite(abs((float) $n));
    }

    /**
     * @param  list<mixed>  $values
     */
    private function evalMinMax(array $values, bool $isMin): mixed
    {
        $nonNull = array_values(array_filter($values, static fn (mixed $v): bool => $v !== null));

        if ($nonNull === []) {
            return null;
        }

        $numericValues = [];
        $allNumeric = true;

        foreach ($nonNull as $item) {
            $num = $this->toNumber($item);

            if ($num === null) {
                $allNumeric = false;

                break;
            }

            $numericValues[] = $num;
        }

        if ($allNumeric) {
            return $isMin ? min($numericValues) : max($numericValues);
        }

        $best = $nonNull[0];
        $bestStr = $this->stringifyForConcat($best);

        foreach (array_slice($nonNull, 1) as $candidate) {
            $candStr = $this->stringifyForConcat($candidate);
            $cmp = strcmp($candStr, $bestStr);

            if (($isMin && $cmp < 0) || (! $isMin && $cmp > 0)) {
                $best = $candidate;
                $bestStr = $candStr;
            }
        }

        return $best;
    }

    private function evalDaysBetween(mixed $start, mixed $end, string $timezone): int|float|null
    {
        $startDate = $this->parseDate($start, $timezone);
        $endDate = $this->parseDate($end, $timezone);

        if ($startDate === null || $endDate === null) {
            return null;
        }

        $diffSeconds = $endDate->getTimestamp() - $startDate->getTimestamp();

        if ($diffSeconds % 86400 === 0) {
            return intdiv($diffSeconds, 86400);
        }

        return $this->normalizeFinite($diffSeconds / 86400.0);
    }

    /**
     * @param  list<mixed>  $args
     */
    private function evalConcat(array $args): string
    {
        $buffer = '';
        $remaining = $this->resolvedMaxStringLength();

        foreach ($args as $arg) {
            if ($remaining <= 0) {
                break;
            }

            if ($arg === null) {
                continue;
            }

            $piece = $this->stringifyForConcat($arg);

            if ($piece === '') {
                continue;
            }

            if (strlen($piece) > $remaining) {
                $piece = mb_strcut($piece, 0, $remaining, 'UTF-8');
                $buffer .= $piece;

                break;
            }

            $buffer .= $piece;
            $remaining -= strlen($piece);
        }

        return $buffer;
    }

    private function clampString(string $value): string
    {
        $limit = $this->resolvedMaxStringLength();

        return strlen($value) > $limit
            ? mb_strcut($value, 0, $limit, 'UTF-8')
            : $value;
    }

    private function resolvedMaxStringLength(): int
    {
        return max(1, $this->maxStringLength ?? self::configInt('tabula.formulas.max_string_length', 4096));
    }

    private function parseDate(mixed $value, string $timezone): ?CarbonImmutable
    {
        $value = ScalarNormalizer::enumValue($value);

        if ($value instanceof CarbonImmutable) {
            return $value->setTimezone($timezone);
        }

        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->setTimezone($timezone);
        }

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value, $timezone);
        } catch (Throwable) {
            return null;
        }
    }

    private function isTruthy(mixed $value): bool
    {
        $value = ScalarNormalizer::enumValue($value);

        if ($value === null || $value === false || $value === 0 || $value === 0.0 || $value === '') {
            return false;
        }

        if (is_string($value)) {
            $lower = strtolower(trim($value));

            return $lower !== '' && $lower !== '0' && $lower !== 'false';
        }

        return true;
    }

    private function toNumber(mixed $value): int|float|null
    {
        $value = ScalarNormalizer::enumValue($value);

        if (is_int($value)) {
            return $value;
        }

        if (is_float($value)) {
            return (is_infinite($value) || is_nan($value)) ? null : $value;
        }

        if (is_string($value)) {
            $trimmed = trim($value);

            if ($trimmed === '' || ! is_numeric($trimmed)) {
                return null;
            }

            $num = str_contains($trimmed, '.') || str_contains($trimmed, 'e') || str_contains($trimmed, 'E')
                ? (float) $trimmed
                : ($trimmed + 0);

            if (is_float($num) && (is_infinite($num) || is_nan($num))) {
                return null;
            }

            return $num;
        }

        return null;
    }

    private function normalizeFinite(int|float $value): int|float|null
    {
        if (is_float($value) && (is_infinite($value) || is_nan($value))) {
            return null;
        }

        return $value;
    }

    private function normalizeFloatFinite(float $value): ?float
    {
        if (is_infinite($value) || is_nan($value)) {
            return null;
        }

        return $value;
    }

    private function stringifyScalar(mixed $value): ?string
    {
        $value = ScalarNormalizer::enumValue($value);

        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        return ScalarNormalizer::toNullableString($value);
    }

    private function stringifyForConcat(mixed $value): string
    {
        $value = ScalarNormalizer::enumValue($value);

        if ($value === true) {
            return 'true';
        }

        if ($value === false) {
            return 'false';
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        if (is_array($value)) {
            return implode(', ', array_map(fn (mixed $item): string => $this->stringifyForConcat($item), $value));
        }

        return ScalarNormalizer::toString($value);
    }

    private static function configInt(string $key, int $default): int
    {
        $container = Container::getInstance();

        if (! $container->bound('config')) {
            return $default;
        }

        $val = $container->make('config')->get($key);

        return is_numeric($val) ? (int) $val : $default;
    }
}
