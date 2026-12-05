<?php

declare(strict_types=1);

namespace Tabula\Support;

/**
 * Maps ISO-4217 currency codes to their minor-unit decimal exponents.
 */
final class Iso4217
{
    /** @var array<string, int> */
    private const array EXPONENTS = [
        // 0 minor-unit exponents
        'BIF' => 0,
        'CLP' => 0,
        'DJF' => 0,
        'GNF' => 0,
        'ISK' => 0,
        'JPY' => 0,
        'KMF' => 0,
        'KRW' => 0,
        'PYG' => 0,
        'RWF' => 0,
        'UGX' => 0,
        'UYI' => 0,
        'VND' => 0,
        'VUV' => 0,
        'XAF' => 0,
        'XOF' => 0,
        'XPF' => 0,

        // 3 minor-unit exponents
        'BHD' => 3,
        'IQD' => 3,
        'JOD' => 3,
        'KWD' => 3,
        'LYD' => 3,
        'OMR' => 3,
        'TND' => 3,

        // 4 minor-unit exponents
        'CLF' => 4,
        'UYW' => 4,
    ];

    public static function exponent(string $currency): int
    {
        $normalized = strtoupper(trim($currency));

        return self::EXPONENTS[$normalized] ?? 2;
    }
}
