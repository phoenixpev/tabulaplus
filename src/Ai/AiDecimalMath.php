<?php

declare(strict_types=1);

namespace Tabula\Ai;

use InvalidArgumentException;
use Tabula\Ai\Enums\AiWhatIfOperation;

/**
 * Exact arbitrary-precision base-10 arithmetic (BCMath-accelerated with verified pure-PHP fallback)
 * and ISO-4217 minor-unit rounding for server-side What-If financial math.
 */
final class AiDecimalMath
{
    public static function normalizeDecimal(int|float|string $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value)) {
            if (! is_finite($value)) {
                throw new InvalidArgumentException('Numeric value must be finite.');
            }

            if ($value === 0.0) {
                return '0';
            }

            $raw = sprintf('%.15G', $value);
        } else {
            $raw = trim($value);
        }

        if ($raw === '') {
            throw new InvalidArgumentException('Numeric string cannot be empty.');
        }

        if (preg_match('/^[+-]?(?:\d+\.?\d*|\.\d+)(?:[eE][+-]?\d+)?$/', $raw) !== 1) {
            throw new InvalidArgumentException("Invalid decimal value [{$raw}].");
        }

        $expanded = self::expandScientificNotation($raw);
        [$sign, $digits, $scale] = self::parseComponents($expanded);

        return self::formatComponents($sign, $digits, $scale);
    }

    public static function compare(string $left, string $right, bool $forcePurePhp = false): int
    {
        $a = self::normalizeDecimal($left);
        $b = self::normalizeDecimal($right);

        if (! $forcePurePhp && extension_loaded('bcmath')) {
            $scale = max(self::fractionalLength($a), self::fractionalLength($b));

            return bccomp($a, $b, $scale);
        }

        [$signA, $digitsA, $scaleA] = self::parseComponents($a);
        [$signB, $digitsB, $scaleB] = self::parseComponents($b);

        if ($digitsA === '0' && $digitsB === '0') {
            return 0;
        }

        if ($signA !== $signB) {
            return $signA <=> $signB;
        }

        $maxScale = max($scaleA, $scaleB);
        $scaledA = $digitsA.str_repeat('0', $maxScale - $scaleA);
        $scaledB = $digitsB.str_repeat('0', $maxScale - $scaleB);
        $cmp = self::compareUnsigned($scaledA, $scaledB);

        return $signA < 0 ? -$cmp : $cmp;
    }

    public static function add(string $left, string $right, bool $forcePurePhp = false): string
    {
        $a = self::normalizeDecimal($left);
        $b = self::normalizeDecimal($right);

        if (! $forcePurePhp && extension_loaded('bcmath')) {
            $scale = max(self::fractionalLength($a), self::fractionalLength($b));

            return self::normalizeDecimal(bcadd($a, $b, $scale));
        }

        [$signA, $digitsA, $scaleA] = self::parseComponents($a);
        [$signB, $digitsB, $scaleB] = self::parseComponents($b);
        $maxScale = max($scaleA, $scaleB);
        $scaledA = $digitsA.str_repeat('0', $maxScale - $scaleA);
        $scaledB = $digitsB.str_repeat('0', $maxScale - $scaleB);

        if ($signA === $signB) {
            return self::formatComponents($signA, self::addUnsigned($scaledA, $scaledB), $maxScale);
        }

        $cmp = self::compareUnsigned($scaledA, $scaledB);

        if ($cmp === 0) {
            return '0';
        }

        if ($cmp > 0) {
            return self::formatComponents($signA, self::subUnsigned($scaledA, $scaledB), $maxScale);
        }

        return self::formatComponents($signB, self::subUnsigned($scaledB, $scaledA), $maxScale);
    }

    public static function sub(string $left, string $right, bool $forcePurePhp = false): string
    {
        $b = self::normalizeDecimal($right);

        if ($b === '0') {
            return self::normalizeDecimal($left);
        }

        $negatedRight = str_starts_with($b, '-') ? substr($b, 1) : '-'.$b;

        return self::add($left, $negatedRight, $forcePurePhp);
    }

    public static function mul(string $left, string $right, bool $forcePurePhp = false): string
    {
        $a = self::normalizeDecimal($left);
        $b = self::normalizeDecimal($right);

        if (! $forcePurePhp && extension_loaded('bcmath')) {
            $scale = self::fractionalLength($a) + self::fractionalLength($b);

            return self::normalizeDecimal(bcmul($a, $b, $scale));
        }

        [$signA, $digitsA, $scaleA] = self::parseComponents($a);
        [$signB, $digitsB, $scaleB] = self::parseComponents($b);

        if ($digitsA === '0' || $digitsB === '0') {
            return '0';
        }

        $product = self::mulUnsigned($digitsA, $digitsB);

        return self::formatComponents($signA * $signB, $product, $scaleA + $scaleB);
    }

    public static function shiftDecimal(string $decimal, int $powerOfTen): string
    {
        $normalized = self::normalizeDecimal($decimal);

        if ($normalized === '0' || $powerOfTen === 0) {
            return $normalized;
        }

        [$sign, $digits, $scale] = self::parseComponents($normalized);
        $newScale = $scale - $powerOfTen;

        if ($newScale >= 0) {
            return self::formatComponents($sign, $digits, $newScale);
        }

        return self::formatComponents($sign, $digits.str_repeat('0', -$newScale), 0);
    }

    public static function roundHalfUpInteger(string $decimal): string
    {
        $normalized = self::normalizeDecimal($decimal);
        [$sign, $digits, $scale] = self::parseComponents($normalized);

        if ($scale === 0 || $digits === '0') {
            return $digits === '0' ? '0' : ($sign < 0 ? '-'.$digits : $digits);
        }

        $len = strlen($digits);

        if ($len <= $scale) {
            $intDigits = '0';
            $fracFirstDigit = $len === $scale ? (int) $digits[0] : 0;
        } else {
            $splitAt = $len - $scale;
            $intDigits = substr($digits, 0, $splitAt);
            $fracFirstDigit = (int) $digits[$splitAt];
        }

        if ($fracFirstDigit >= 5) {
            $intDigits = self::addUnsigned($intDigits, '1');
        }

        if ($intDigits === '0') {
            return '0';
        }

        return ($sign < 0 ? '-' : '').$intDigits;
    }

    public static function roundHalfUpScale(string $decimal, int $precision): string
    {
        $p = max(0, $precision);

        if ($p === 0) {
            return self::roundHalfUpInteger($decimal);
        }

        $shifted = self::shiftDecimal($decimal, $p);
        $roundedInt = self::roundHalfUpInteger($shifted);

        return self::shiftDecimal($roundedInt, -$p);
    }

    public static function toMinorUnits(int|float|string $displayDecimal, int $exponent, bool $forcePurePhp = false): string
    {
        $normalized = self::normalizeDecimal($displayDecimal);
        $shifted = self::shiftDecimal($normalized, $exponent);

        return self::roundHalfUpInteger($shifted);
    }

    public static function fromMinorUnits(int|float|string $minorUnits, int $exponent): string
    {
        $intStr = self::roundHalfUpInteger(self::normalizeDecimal($minorUnits));
        $exp = max(0, $exponent);

        if ($exp === 0) {
            return $intStr;
        }

        $negative = str_starts_with($intStr, '-');
        $absDigits = $negative ? substr($intStr, 1) : $intStr;

        if ($absDigits === '0') {
            return '0.'.str_repeat('0', $exp);
        }

        if (strlen($absDigits) <= $exp) {
            $padded = str_repeat('0', $exp - strlen($absDigits) + 1).$absDigits;
        } else {
            $padded = $absDigits;
        }

        $splitAt = strlen($padded) - $exp;
        $formatted = substr($padded, 0, $splitAt).'.'.substr($padded, $splitAt);

        return $negative ? '-'.$formatted : $formatted;
    }

    public static function formatDisplayDecimal(int|float|string $decimal, int $decimals): string
    {
        $normalized = self::normalizeDecimal($decimal);
        $minDecimals = max(0, $decimals);

        if ($minDecimals === 0) {
            return $normalized;
        }

        if (! str_contains($normalized, '.')) {
            return $normalized.'.'.str_repeat('0', $minDecimals);
        }

        [$intPart, $fracPart] = explode('.', $normalized, 2);

        if (strlen($fracPart) < $minDecimals) {
            return $intPart.'.'.$fracPart.str_repeat('0', $minDecimals - strlen($fracPart));
        }

        return $normalized;
    }

    public static function applyOperation(
        int|float|string $currentValue,
        AiWhatIfOperation $operation,
        int|float|string $operand,
        int|float|string|null $clampMin = null,
        int|float|string|null $clampMax = null,
        bool $roundToInteger = false,
        bool $forcePurePhp = false,
    ): string {
        $x = self::normalizeDecimal($currentValue);
        $v = self::normalizeDecimal($operand);

        $result = match ($operation) {
            AiWhatIfOperation::DiscountPercent => self::shiftDecimal(
                self::mul($x, self::sub('100', $v, $forcePurePhp), $forcePurePhp),
                -2,
            ),
            AiWhatIfOperation::MarkupPercent => self::shiftDecimal(
                self::mul($x, self::add('100', $v, $forcePurePhp), $forcePurePhp),
                -2,
            ),
            AiWhatIfOperation::MultiplyPercent => self::shiftDecimal(
                self::mul($x, $v, $forcePurePhp),
                -2,
            ),
            AiWhatIfOperation::AddConstant => self::add($x, $v, $forcePurePhp),
            AiWhatIfOperation::SetConstant => $v,
            AiWhatIfOperation::CapMax => self::compare($x, $v, $forcePurePhp) > 0 ? $v : $x,
            AiWhatIfOperation::FloorMin => self::compare($x, $v, $forcePurePhp) < 0 ? $v : $x,
        };

        if ($roundToInteger) {
            $result = self::roundHalfUpInteger($result);
        }

        if ($clampMin !== null) {
            $minStr = self::normalizeDecimal($clampMin);

            if (self::compare($result, $minStr, $forcePurePhp) < 0) {
                $result = $minStr;
            }
        }

        if ($clampMax !== null) {
            $maxStr = self::normalizeDecimal($clampMax);

            if (self::compare($result, $maxStr, $forcePurePhp) > 0) {
                $result = $maxStr;
            }
        }

        return $roundToInteger ? self::roundHalfUpInteger($result) : $result;
    }

    /**
     * Express a percentage operation's multiplier as an exact reduced fraction (num / den) for float-free SQLite scaling.
     *
     * @return array{num: string, den: string}
     */
    public static function toRationalFraction(AiWhatIfOperation $operation, string $valueDecimal): array
    {
        $v = self::normalizeDecimal($valueDecimal);

        $numeratorDecimal = match ($operation) {
            AiWhatIfOperation::DiscountPercent => self::sub('100', $v),
            AiWhatIfOperation::MarkupPercent => self::add('100', $v),
            AiWhatIfOperation::MultiplyPercent => $v,
            default => throw new InvalidArgumentException("Rational fraction is only supported for percentage operations [{$operation->value}]."),
        };

        if (self::compare($numeratorDecimal, '0') === 0) {
            return ['num' => '0', 'den' => '1'];
        }

        [$sign, $digits, $scale] = self::parseComponents($numeratorDecimal);
        $den = '1'.str_repeat('0', $scale + 2);
        $gcd = self::gcdUnsigned($digits, $den);

        $reducedNum = self::divExactUnsigned($digits, $gcd);
        $reducedDen = self::divExactUnsigned($den, $gcd);

        return [
            'num' => ($sign < 0 ? '-' : '').$reducedNum,
            'den' => $reducedDen,
        ];
    }

    public static function deltaPercent(
        int|float|string $before,
        int|float|string $delta,
        bool $forcePurePhp = false,
    ): ?float {
        $beforeNorm = self::normalizeDecimal($before);

        if (self::compare($beforeNorm, '0', $forcePurePhp) === 0) {
            return null;
        }

        $deltaNorm = self::normalizeDecimal($delta);

        if (self::compare($deltaNorm, '0', $forcePurePhp) === 0) {
            return 0.0;
        }

        $scaledDelta = self::shiftDecimal($deltaNorm, 2);

        if (! $forcePurePhp && extension_loaded('bcmath')) {
            $quotient = bcdiv($scaledDelta, $beforeNorm, 6);
            $rounded = self::roundHalfUpScale($quotient, 2);
            $floatVal = (float) $rounded;

            return $floatVal === 0.0 ? 0.0 : $floatVal;
        }

        [$signN, $digitsN, $scaleN] = self::parseComponents($scaledDelta);
        [$signD, $digitsD, $scaleD] = self::parseComponents($beforeNorm);
        $maxScale = max($scaleN, $scaleD);
        $intN = self::stripLeadingZeros($digitsN.str_repeat('0', $maxScale - $scaleN));
        $intD = self::stripLeadingZeros($digitsD.str_repeat('0', $maxScale - $scaleD));

        $quotientDigits = self::divUnsignedWithScale($intN, $intD, 6);
        $quotient = self::formatComponents($signN * $signD, $quotientDigits, 6);
        $rounded = self::roundHalfUpScale($quotient, 2);
        $floatVal = (float) $rounded;

        return $floatVal === 0.0 ? 0.0 : $floatVal;
    }

    public static function toJsonNumber(string $normalizedDecimal): int|float
    {
        $norm = self::normalizeDecimal($normalizedDecimal);

        if (! str_contains($norm, '.')) {
            $intVal = (int) $norm;

            if ((string) $intVal === $norm) {
                return $intVal;
            }
        }

        $floatVal = (float) $norm;

        return $floatVal === 0.0 ? 0.0 : $floatVal;
    }

    private static function expandScientificNotation(string $raw): string
    {
        if (stripos($raw, 'e') === false) {
            return $raw;
        }

        [$mantissa, $expPart] = preg_split('/[eE]/', $raw, 2) ?: [$raw, '0'];
        $exp = (int) $expPart;
        $negative = str_starts_with($mantissa, '-');
        $mantissa = ltrim($mantissa, '+-');

        if (str_contains($mantissa, '.')) {
            [$int, $frac] = explode('.', $mantissa, 2);
        } else {
            $int = $mantissa;
            $frac = '';
        }

        $digits = $int.$frac;
        $newScale = strlen($frac) - $exp;

        if ($newScale <= 0) {
            $expanded = $digits.str_repeat('0', -$newScale);
        } elseif ($newScale >= strlen($digits)) {
            $expanded = '0.'.str_repeat('0', $newScale - strlen($digits)).$digits;
        } else {
            $splitAt = strlen($digits) - $newScale;
            $expanded = substr($digits, 0, $splitAt).'.'.substr($digits, $splitAt);
        }

        return $negative ? '-'.$expanded : $expanded;
    }

    /**
     * @return array{0: int, 1: string, 2: int}
     */
    private static function parseComponents(string $decimal): array
    {
        $sign = str_starts_with($decimal, '-') ? -1 : 1;
        $unsigned = ltrim($decimal, '+-');

        if (str_contains($unsigned, '.')) {
            [$intPart, $fracPart] = explode('.', $unsigned, 2);
            $scale = strlen($fracPart);
            $digits = self::stripLeadingZeros($intPart.$fracPart);
        } else {
            $scale = 0;
            $digits = self::stripLeadingZeros($unsigned);
        }

        if ($digits === '0') {
            return [1, '0', 0];
        }

        return [$sign, $digits, $scale];
    }

    private static function formatComponents(int $sign, string $digits, int $scale): string
    {
        $cleanDigits = self::stripLeadingZeros($digits);

        if ($cleanDigits === '0') {
            return '0';
        }

        if ($scale <= 0) {
            return ($sign < 0 ? '-' : '').$cleanDigits;
        }

        if (strlen($cleanDigits) <= $scale) {
            $padded = str_repeat('0', $scale - strlen($cleanDigits) + 1).$cleanDigits;
        } else {
            $padded = $cleanDigits;
        }

        $splitAt = strlen($padded) - $scale;
        $intPart = substr($padded, 0, $splitAt);
        $fracPart = rtrim(substr($padded, $splitAt), '0');

        if ($fracPart === '') {
            return ($sign < 0 ? '-' : '').$intPart;
        }

        return ($sign < 0 ? '-' : '').$intPart.'.'.$fracPart;
    }

    private static function fractionalLength(string $normalized): int
    {
        $pos = strpos($normalized, '.');

        return $pos === false ? 0 : strlen($normalized) - $pos - 1;
    }

    private static function stripLeadingZeros(string $digits): string
    {
        $trimmed = ltrim($digits, '0');

        return $trimmed === '' ? '0' : $trimmed;
    }

    private static function compareUnsigned(string $a, string $b): int
    {
        $aClean = self::stripLeadingZeros($a);
        $bClean = self::stripLeadingZeros($b);
        $lenCmp = strlen($aClean) <=> strlen($bClean);

        if ($lenCmp !== 0) {
            return $lenCmp;
        }

        return strcmp($aClean, $bClean);
    }

    private static function addUnsigned(string $a, string $b): string
    {
        $a = self::stripLeadingZeros($a);
        $b = self::stripLeadingZeros($b);
        $i = strlen($a) - 1;
        $j = strlen($b) - 1;
        $carry = 0;
        $result = '';

        while ($i >= 0 || $j >= 0 || $carry > 0) {
            $sum = $carry;

            if ($i >= 0) {
                $sum += (int) $a[$i];
                $i--;
            }

            if ($j >= 0) {
                $sum += (int) $b[$j];
                $j--;
            }

            $result = ($sum % 10).$result;
            $carry = intdiv($sum, 10);
        }

        return self::stripLeadingZeros($result);
    }

    private static function subUnsigned(string $a, string $b): string
    {
        $a = self::stripLeadingZeros($a);
        $b = self::stripLeadingZeros($b);
        $i = strlen($a) - 1;
        $j = strlen($b) - 1;
        $borrow = 0;
        $result = '';

        while ($i >= 0) {
            $diff = (int) $a[$i] - $borrow;
            $i--;

            if ($j >= 0) {
                $diff -= (int) $b[$j];
                $j--;
            }

            if ($diff < 0) {
                $diff += 10;
                $borrow = 1;
            } else {
                $borrow = 0;
            }

            $result = $diff.$result;
        }

        return self::stripLeadingZeros($result);
    }

    private static function mulUnsigned(string $a, string $b): string
    {
        $a = self::stripLeadingZeros($a);
        $b = self::stripLeadingZeros($b);

        if ($a === '0' || $b === '0') {
            return '0';
        }

        $lenA = strlen($a);
        $lenB = strlen($b);
        $slots = array_fill(0, $lenA + $lenB, 0);

        for ($i = $lenA - 1; $i >= 0; $i--) {
            $da = (int) $a[$i];

            for ($j = $lenB - 1; $j >= 0; $j--) {
                $prod = $da * (int) $b[$j] + $slots[$i + $j + 1];
                $slots[$i + $j + 1] = $prod % 10;
                $slots[$i + $j] += intdiv($prod, 10);
            }
        }

        return self::stripLeadingZeros(implode('', $slots));
    }

    private static function divUnsignedWithScale(string $num, string $den, int $scale): string
    {
        $dividend = self::stripLeadingZeros($num).str_repeat('0', max(0, $scale));
        $divisor = self::stripLeadingZeros($den);

        $quotient = '';
        $remainder = '0';
        $len = strlen($dividend);

        for ($i = 0; $i < $len; $i++) {
            $remainder = self::stripLeadingZeros($remainder.$dividend[$i]);
            $digit = 0;

            while (self::compareUnsigned($remainder, $divisor) >= 0) {
                $remainder = self::subUnsigned($remainder, $divisor);
                $digit++;
            }

            $quotient .= $digit;
        }

        return self::stripLeadingZeros($quotient);
    }

    private static function modUnsigned(string $a, string $b): string
    {
        $dividend = self::stripLeadingZeros($a);
        $divisor = self::stripLeadingZeros($b);

        if (self::compareUnsigned($dividend, $divisor) < 0) {
            return $dividend;
        }

        $remainder = '0';
        $len = strlen($dividend);

        for ($i = 0; $i < $len; $i++) {
            $remainder = self::stripLeadingZeros($remainder.$dividend[$i]);

            while (self::compareUnsigned($remainder, $divisor) >= 0) {
                $remainder = self::subUnsigned($remainder, $divisor);
            }
        }

        return $remainder;
    }

    private static function gcdUnsigned(string $a, string $b): string
    {
        $x = self::stripLeadingZeros($a);
        $y = self::stripLeadingZeros($b);

        while ($y !== '0') {
            $r = self::modUnsigned($x, $y);
            $x = $y;
            $y = $r;
        }

        return $x === '0' ? '1' : $x;
    }

    private static function divExactUnsigned(string $num, string $den): string
    {
        return self::divUnsignedWithScale($num, $den, 0);
    }
}
