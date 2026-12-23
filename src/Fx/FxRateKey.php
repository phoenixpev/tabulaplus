<?php

declare(strict_types=1);

namespace Tabula\Fx;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Canonical FX currency-code, pair, and quote-key formatting helpers.
 */
final class FxRateKey
{
    public static function normalizeCurrency(string $currency): string
    {
        return strtoupper(trim($currency));
    }

    public static function isValidCurrency(string $currency): bool
    {
        return preg_match('/^[A-Z]{3}$/', self::normalizeCurrency($currency)) === 1;
    }

    public static function assertValidCurrency(string $currency): string
    {
        $normalized = self::normalizeCurrency($currency);

        if (preg_match('/^[A-Z]{3}$/', $normalized) !== 1) {
            throw new InvalidArgumentException("Invalid ISO-4217 currency code [{$currency}]. Expected 3 ASCII letters.");
        }

        return $normalized;
    }

    public static function normalizeDate(?CarbonImmutable $asOf): ?string
    {
        return $asOf?->utc()->format('Y-m-d');
    }

    public static function pair(string $from, string $to): string
    {
        return self::normalizeCurrency($from).'->'.self::normalizeCurrency($to);
    }

    public static function make(string $from, string $to, ?CarbonImmutable $asOf = null): string
    {
        return self::makeFromDateString($from, $to, self::normalizeDate($asOf));
    }

    public static function makeFromDateString(string $from, string $to, ?string $date = null): string
    {
        $normFrom = self::normalizeCurrency($from);
        $normTo = self::normalizeCurrency($to);
        $trimmedDate = $date !== null ? trim($date) : '';

        if ($trimmedDate === '') {
            return "{$normFrom}:{$normTo}:spot";
        }

        return "{$normFrom}:{$normTo}:{$trimmedDate}";
    }
}
