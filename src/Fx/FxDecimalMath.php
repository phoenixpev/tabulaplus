<?php

declare(strict_types=1);

namespace Tabula\Fx;

use InvalidArgumentException;

/**
 * Exact arbitrary-precision decimal arithmetic for FX conversions.
 *
 * Uses ext-bcmath when available and falls back to an exact pure-PHP decimal engine
 * producing identical results with half-up (away-from-zero) rounding.
 */
final class FxDecimalMath
{
    private const int MAX_EXPONENT = 1000;

    private const int MAX_SCALE = 100;

    public static function usesBcMath(bool $forcePurePhp = false): bool
    {
        return ! $forcePurePhp && extension_loaded('bcmath');
    }

    /**
     * Normalize an integer, float, or decimal/scientific string into canonical plain decimal form.
     */
    public static function normalize(string|int|float $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value)) {
            if (is_nan($value) || is_infinite($value)) {
                throw new InvalidArgumentException('FX decimal value must be finite.');
            }

            $raw = (string) $value;
        } else {
            $raw = trim($value);
        }

        if ($raw === '') {
            throw new InvalidArgumentException('FX decimal value must not be empty.');
        }

        if (preg_match('/^([+-]?)(?:(\d+)(?:\.(\d*))?|\.(\d+))(?:[eE]([+-]?\d+))?$/', $raw, $matches) !== 1) {
            throw new InvalidArgumentException("Invalid FX decimal value [{$raw}].");
        }

        $sign = $matches[1] === '-' ? '-' : '';
        $intPart = $matches[2] !== '' ? $matches[2] : '0';
        $fracPart = ($matches[3] ?? '') !== '' ? $matches[3] : ($matches[4] ?? '');
        $exponent = isset($matches[5]) && $matches[5] !== '' ? (int) $matches[5] : 0;

        if (abs($exponent) > self::MAX_EXPONENT) {
            throw new InvalidArgumentException("FX decimal exponent [{$exponent}] exceeds allowed bounds.");
        }

        $digits = $intPart.$fracPart;
        $scale = strlen($fracPart);

        if ($exponent !== 0) {
            $scale -= $exponent;
        }

        return self::formatFromDigitsAndScale($sign, $digits, $scale, true);
    }

    public static function isZero(string|int|float $value): bool
    {
        return self::normalize($value) === '0';
    }

    public static function isPositive(string|int|float $value, bool $forcePurePhp = false): bool
    {
        return self::compare($value, '0', $forcePurePhp) > 0;
    }

    public static function compare(string|int|float $left, string|int|float $right, bool $forcePurePhp = false): int
    {
        $a = self::normalize($left);
        $b = self::normalize($right);

        if (self::usesBcMath($forcePurePhp)) {
            $scale = max(self::fractionLength($a), self::fractionLength($b));

            return bccomp($a, $b, $scale);
        }

        return self::pureCompare($a, $b);
    }

    public static function add(string|int|float $left, string|int|float $right, bool $forcePurePhp = false): string
    {
        $a = self::normalize($left);
        $b = self::normalize($right);

        if (self::usesBcMath($forcePurePhp)) {
            $scale = max(self::fractionLength($a), self::fractionLength($b));

            return self::normalize(bcadd($a, $b, $scale));
        }

        return self::pureAdd($a, $b);
    }

    public static function sub(string|int|float $left, string|int|float $right, bool $forcePurePhp = false): string
    {
        $a = self::normalize($left);
        $b = self::normalize($right);

        if (self::usesBcMath($forcePurePhp)) {
            $scale = max(self::fractionLength($a), self::fractionLength($b));

            return self::normalize(bcsub($a, $b, $scale));
        }

        return self::pureAdd($a, self::negate($b));
    }

    public static function mul(string|int|float $left, string|int|float $right, bool $forcePurePhp = false): string
    {
        $a = self::normalize($left);
        $b = self::normalize($right);

        if (self::usesBcMath($forcePurePhp)) {
            $scale = self::fractionLength($a) + self::fractionLength($b);

            return self::normalize(bcmul($a, $b, $scale));
        }

        return self::pureMul($a, $b);
    }

    public static function div(
        string|int|float $left,
        string|int|float $right,
        int $scale = 12,
        bool $forcePurePhp = false,
    ): string {
        self::assertValidScale($scale);

        $a = self::normalize($left);
        $b = self::normalize($right);

        if ($b === '0') {
            throw new InvalidArgumentException('FX decimal division by zero.');
        }

        if ($a === '0') {
            return '0';
        }

        $truncScale = $scale + 1;

        if (self::usesBcMath($forcePurePhp)) {
            $quotient = bcdiv($a, $b, $truncScale);
        } else {
            $quotient = self::pureDivTrunc($a, $b, $truncScale);
        }

        return self::roundHalfUp($quotient, $scale, true, $forcePurePhp);
    }

    /**
     * Multiply an exact decimal value by 10^exponent without rounding.
     */
    public static function scalePow10(string|int|float $value, int $exponent, bool $forcePurePhp = false): string
    {
        if (abs($exponent) > self::MAX_SCALE) {
            throw new InvalidArgumentException("FX decimal power-of-10 shift [{$exponent}] exceeds allowed bounds.");
        }

        $normalized = self::normalize($value);

        if ($normalized === '0' || $exponent === 0) {
            return $normalized;
        }

        [$sign, $intPart, $fracPart] = self::split($normalized);

        if (self::usesBcMath($forcePurePhp)) {
            if ($exponent > 0) {
                $factor = '1'.str_repeat('0', $exponent);

                return self::normalize(bcmul($normalized, $factor, strlen($fracPart)));
            }

            $shift = abs($exponent);
            $factor = '1'.str_repeat('0', $shift);

            return self::normalize(bcdiv($normalized, $factor, strlen($fracPart) + $shift));
        }

        return self::formatFromDigitsAndScale($sign, $intPart.$fracPart, strlen($fracPart) - $exponent, true);
    }

    /**
     * Round half away from zero to the specified fractional scale.
     */
    public static function roundHalfUp(
        string|int|float $value,
        int $scale = 0,
        bool $trimTrailingZeros = true,
        bool $forcePurePhp = false,
    ): string {
        self::assertValidScale($scale);

        $normalized = self::normalize($value);
        [$sign, $intPart, $fracPart] = self::split($normalized);

        if (strlen($fracPart) <= $scale) {
            return self::applyFormatting($sign, $intPart, $fracPart, $scale, $trimTrailingZeros);
        }

        $roundDigit = $fracPart[$scale];
        $keptFrac = substr($fracPart, 0, $scale);

        if ($roundDigit >= '5') {
            if (self::usesBcMath($forcePurePhp)) {
                $truncated = $scale > 0 ? "{$intPart}.{$keptFrac}" : $intPart;
                $step = $scale > 0 ? '0.'.str_repeat('0', $scale - 1).'1' : '1';
                $roundedAbs = bcadd($truncated, $step, $scale);
                [$unusedSign, $roundedInt, $roundedFrac] = self::split(self::normalize($roundedAbs));
            } else {
                $incremented = self::bigAdd($intPart.$keptFrac, '1');
                [$unusedSign, $roundedInt, $roundedFrac] = self::split(
                    self::formatFromDigitsAndScale('', $incremented, $scale, true),
                );
            }

            $intPart = $roundedInt;
            $keptFrac = $roundedFrac;
        }

        return self::applyFormatting($sign, $intPart, $keptFrac, $scale, $trimTrailingZeros);
    }

    private static function assertValidScale(int $scale): void
    {
        if ($scale < 0 || $scale > self::MAX_SCALE) {
            throw new InvalidArgumentException("FX decimal scale [{$scale}] must be between 0 and ".self::MAX_SCALE.'.');
        }
    }

    private static function fractionLength(string $normalized): int
    {
        $dot = strpos($normalized, '.');

        return $dot === false ? 0 : strlen($normalized) - $dot - 1;
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private static function split(string $normalized): array
    {
        $sign = '';
        $body = $normalized;

        if (str_starts_with($body, '-')) {
            $sign = '-';
            $body = substr($body, 1);
        }

        $dot = strpos($body, '.');

        if ($dot === false) {
            return [$sign, $body, ''];
        }

        return [$sign, substr($body, 0, $dot), substr($body, $dot + 1)];
    }

    private static function negate(string $normalized): string
    {
        if ($normalized === '0') {
            return '0';
        }

        return str_starts_with($normalized, '-') ? substr($normalized, 1) : "-{$normalized}";
    }

    private static function formatFromDigitsAndScale(string $sign, string $digits, int $scale, bool $trimTrailingZeros): string
    {
        $cleanDigits = ltrim($digits, '0');

        if ($cleanDigits === '') {
            return '0';
        }

        if ($scale < 0) {
            $cleanDigits .= str_repeat('0', -$scale);
            $scale = 0;
        }

        if ($scale === 0) {
            return $sign.$cleanDigits;
        }

        $length = strlen($cleanDigits);

        if ($length <= $scale) {
            $intPart = '0';
            $fracPart = str_repeat('0', $scale - $length).$cleanDigits;
        } else {
            $intPart = substr($cleanDigits, 0, $length - $scale);
            $fracPart = substr($cleanDigits, $length - $scale);
        }

        return self::applyFormatting($sign, $intPart, $fracPart, $scale, $trimTrailingZeros);
    }

    private static function applyFormatting(string $sign, string $intPart, string $fracPart, int $scale, bool $trimTrailingZeros): string
    {
        $normInt = ltrim($intPart, '0');
        $normInt = $normInt === '' ? '0' : $normInt;

        if ($trimTrailingZeros) {
            $normFrac = rtrim($fracPart, '0');
        } else {
            $normFrac = strlen($fracPart) < $scale
                ? str_pad($fracPart, $scale, '0')
                : substr($fracPart, 0, $scale);
        }

        $isZero = $normInt === '0' && ($normFrac === '' || trim($normFrac, '0') === '');
        $effectiveSign = $isZero ? '' : $sign;

        return $normFrac === '' ? "{$effectiveSign}{$normInt}" : "{$effectiveSign}{$normInt}.{$normFrac}";
    }

    private static function pureCompare(string $a, string $b): int
    {
        [$signA, $intA, $fracA] = self::split($a);
        [$signB, $intB, $fracB] = self::split($b);

        if ($signA !== $signB) {
            return $signA === '-' ? -1 : 1;
        }

        $scale = max(strlen($fracA), strlen($fracB));
        $digitsA = $intA.str_pad($fracA, $scale, '0');
        $digitsB = $intB.str_pad($fracB, $scale, '0');
        $magCmp = self::bigCmp($digitsA, $digitsB);

        return $signA === '-' ? -$magCmp : $magCmp;
    }

    private static function pureAdd(string $a, string $b): string
    {
        [$signA, $intA, $fracA] = self::split($a);
        [$signB, $intB, $fracB] = self::split($b);

        $scale = max(strlen($fracA), strlen($fracB));
        $magA = $intA.str_pad($fracA, $scale, '0');
        $magB = $intB.str_pad($fracB, $scale, '0');

        if ($signA === $signB) {
            return self::formatFromDigitsAndScale($signA, self::bigAdd($magA, $magB), $scale, true);
        }

        $cmp = self::bigCmp($magA, $magB);

        if ($cmp === 0) {
            return '0';
        }

        if ($cmp > 0) {
            return self::formatFromDigitsAndScale($signA, self::bigSub($magA, $magB), $scale, true);
        }

        return self::formatFromDigitsAndScale($signB, self::bigSub($magB, $magA), $scale, true);
    }

    private static function pureMul(string $a, string $b): string
    {
        if ($a === '0' || $b === '0') {
            return '0';
        }

        [$signA, $intA, $fracA] = self::split($a);
        [$signB, $intB, $fracB] = self::split($b);

        $sign = $signA === $signB ? '' : '-';
        $scale = strlen($fracA) + strlen($fracB);
        $product = self::bigMul($intA.$fracA, $intB.$fracB);

        return self::formatFromDigitsAndScale($sign, $product, $scale, true);
    }

    private static function pureDivTrunc(string $a, string $b, int $truncScale): string
    {
        [$signA, $intA, $fracA] = self::split($a);
        [$signB, $intB, $fracB] = self::split($b);

        $sign = $signA === $signB ? '' : '-';
        $commonScale = max(strlen($fracA), strlen($fracB));
        $dividend = ltrim($intA.str_pad($fracA, $commonScale, '0'), '0');
        $divisor = ltrim($intB.str_pad($fracB, $commonScale, '0'), '0');

        if ($dividend === '') {
            return '0';
        }

        $scaledDividend = $dividend.str_repeat('0', $truncScale);
        $quotient = self::bigDiv($scaledDividend, $divisor);

        return self::formatFromDigitsAndScale($sign, $quotient, $truncScale, true);
    }

    private static function bigCmp(string $a, string $b): int
    {
        $a = ltrim($a, '0');
        $b = ltrim($b, '0');

        if ($a === '') {
            $a = '0';
        }

        if ($b === '') {
            $b = '0';
        }

        $lenCmp = strlen($a) <=> strlen($b);

        return $lenCmp !== 0 ? $lenCmp : strcmp($a, $b);
    }

    private static function bigAdd(string $a, string $b): string
    {
        $i = strlen($a) - 1;
        $j = strlen($b) - 1;
        $carry = 0;
        $out = '';

        while ($i >= 0 || $j >= 0 || $carry > 0) {
            $da = $i >= 0 ? (int) $a[$i] : 0;
            $db = $j >= 0 ? (int) $b[$j] : 0;
            $sum = $da + $db + $carry;
            $out .= (string) ($sum % 10);
            $carry = intdiv($sum, 10);
            $i--;
            $j--;
        }

        $result = ltrim(strrev($out), '0');

        return $result === '' ? '0' : $result;
    }

    /**
     * Subtract non-negative integer strings where $a >= $b.
     */
    private static function bigSub(string $a, string $b): string
    {
        $i = strlen($a) - 1;
        $j = strlen($b) - 1;
        $borrow = 0;
        $out = '';

        while ($i >= 0) {
            $da = (int) $a[$i] - $borrow;
            $db = $j >= 0 ? (int) $b[$j] : 0;

            if ($da < $db) {
                $da += 10;
                $borrow = 1;
            } else {
                $borrow = 0;
            }

            $out .= (string) ($da - $db);
            $i--;
            $j--;
        }

        $result = ltrim(strrev($out), '0');

        return $result === '' ? '0' : $result;
    }

    private static function bigMul(string $a, string $b): string
    {
        $a = ltrim($a, '0');
        $b = ltrim($b, '0');

        if ($a === '' || $b === '') {
            return '0';
        }

        $lenA = strlen($a);
        $lenB = strlen($b);
        $slots = array_fill(0, $lenA + $lenB, 0);

        for ($i = $lenA - 1; $i >= 0; $i--) {
            $da = (int) $a[$i];

            if ($da === 0) {
                continue;
            }

            for ($j = $lenB - 1; $j >= 0; $j--) {
                $slots[$i + $j + 1] += $da * (int) $b[$j];
            }
        }

        for ($k = $lenA + $lenB - 1; $k > 0; $k--) {
            if ($slots[$k] >= 10) {
                $slots[$k - 1] += intdiv($slots[$k], 10);
                $slots[$k] %= 10;
            }
        }

        $result = ltrim(implode('', $slots), '0');

        return $result === '' ? '0' : $result;
    }

    /**
     * Integer long division returning floor($dividend / $divisor) for positive $divisor.
     */
    private static function bigDiv(string $dividend, string $divisor): string
    {
        $dividend = ltrim($dividend, '0');
        $divisor = ltrim($divisor, '0');

        if ($dividend === '') {
            return '0';
        }

        if (self::bigCmp($dividend, $divisor) < 0) {
            return '0';
        }

        $length = strlen($dividend);
        $remainder = '0';
        $quotient = '';

        for ($i = 0; $i < $length; $i++) {
            $remainder = $remainder === '0' ? $dividend[$i] : $remainder.$dividend[$i];
            $remainder = ltrim($remainder, '0');
            $remainder = $remainder === '' ? '0' : $remainder;

            $digit = 0;

            while (self::bigCmp($remainder, $divisor) >= 0) {
                $remainder = self::bigSub($remainder, $divisor);
                $digit++;
            }

            $quotient .= (string) $digit;
        }

        $result = ltrim($quotient, '0');

        return $result === '' ? '0' : $result;
    }
}
