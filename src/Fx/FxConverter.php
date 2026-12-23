<?php

declare(strict_types=1);

namespace Tabula\Fx;

use Tabula\Support\Iso4217;

/**
 * ISO-4217 minor-unit-aware exact decimal currency converter.
 */
final readonly class FxConverter
{
    public function __construct(
        private bool $forcePurePhp = false,
    ) {}

    public function exponentScaleDelta(string $fromCurrency, string $toCurrency, bool $inCents = true): int
    {
        if (! $inCents) {
            return 0;
        }

        return Iso4217::exponent($toCurrency) - Iso4217::exponent($fromCurrency);
    }

    /**
     * Compute the exact conversion multiplier R * 10^(e_to - e_from) for minor-unit amounts,
     * or R directly for major-unit decimal amounts.
     */
    public function sqlMultiplier(
        string|int|float $rate,
        string $fromCurrency,
        string $toCurrency,
        bool $inCents = true,
    ): string {
        $normFrom = FxRateKey::normalizeCurrency($fromCurrency);
        $normTo = FxRateKey::normalizeCurrency($toCurrency);

        if ($normFrom !== '' && $normFrom === $normTo) {
            return '1';
        }

        $delta = $this->exponentScaleDelta($normFrom, $normTo, $inCents);

        return FxDecimalMath::scalePow10($rate, $delta, $this->forcePurePhp);
    }

    public function convertDecimal(
        int|float|string|null $amount,
        string $fromCurrency,
        string $toCurrency,
        string|int|float $rate,
        bool $inCents = true,
        ?int $decimals = null,
    ): ?string {
        if ($amount === null) {
            return null;
        }

        $normFrom = FxRateKey::normalizeCurrency($fromCurrency);
        $normTo = FxRateKey::normalizeCurrency($toCurrency);

        $multiplier = $normFrom === $normTo
            ? '1'
            : $this->sqlMultiplier($rate, $normFrom, $normTo, $inCents);

        $product = FxDecimalMath::mul($amount, $multiplier, $this->forcePurePhp);
        $targetScale = $inCents ? 0 : max(0, $decimals ?? Iso4217::exponent($normTo));

        return FxDecimalMath::roundHalfUp($product, $targetScale, true, $this->forcePurePhp);
    }

    public function convertAmount(
        int|float|string|null $amount,
        string $fromCurrency,
        string $toCurrency,
        string|int|float $rate,
        bool $inCents = true,
        ?int $decimals = null,
    ): int|float|null {
        $converted = $this->convertDecimal($amount, $fromCurrency, $toCurrency, $rate, $inCents, $decimals);

        if ($converted === null) {
            return null;
        }

        return $inCents ? (int) $converted : (float) $converted;
    }

    public function convertWithQuote(
        int|float|string|null $amount,
        FxRateQuote $quote,
        bool $inCents = true,
        ?int $decimals = null,
    ): int|float|null {
        return $this->convertAmount($amount, $quote->from, $quote->to, $quote->rate, $inCents, $decimals);
    }

    /**
     * Build the CellFxMeta wire payload for a single cell value.
     *
     * Returns null when $nativeAmount is null (null amounts are not marked unconvertible).
     *
     * @return array{
     *     converted: int|float|null,
     *     currency: string,
     *     in_cents: bool,
     *     native_amount: int|float|string,
     *     native_currency: string,
     *     rate: string|null,
     *     source: string|null,
     *     as_of: string|null,
     *     stale: bool,
     *     unconvertible: bool,
     * }|null
     */
    public function buildCellMeta(
        int|float|string|null $nativeAmount,
        string $nativeCurrency,
        string $reportingCurrency,
        ?FxRateQuote $quote,
        bool $inCents = true,
        ?int $decimals = null,
    ): ?array {
        if ($nativeAmount === null) {
            return null;
        }

        $normFrom = FxRateKey::normalizeCurrency($nativeCurrency);
        $normTo = FxRateKey::normalizeCurrency($reportingCurrency);

        if ($normFrom !== '' && $normFrom === $normTo) {
            $identity = FxRateQuote::identity($normFrom, $quote?->asOf);
            $converted = $this->convertAmount($nativeAmount, $normFrom, $normTo, '1', $inCents, $decimals);

            return [
                'converted' => $converted,
                'currency' => $normTo,
                'in_cents' => $inCents,
                'native_amount' => $nativeAmount,
                'native_currency' => $normFrom,
                'rate' => $identity->rate,
                'source' => $identity->source,
                'as_of' => $identity->asOf->toIso8601String(),
                'stale' => false,
                'unconvertible' => false,
            ];
        }

        if ($normFrom === '' || $quote === null) {
            return [
                'converted' => null,
                'currency' => $normTo,
                'in_cents' => $inCents,
                'native_amount' => $nativeAmount,
                'native_currency' => $normFrom,
                'rate' => null,
                'source' => null,
                'as_of' => null,
                'stale' => false,
                'unconvertible' => true,
            ];
        }

        $converted = $this->convertAmount($nativeAmount, $normFrom, $normTo, $quote->rate, $inCents, $decimals);

        return [
            'converted' => $converted,
            'currency' => $normTo,
            'in_cents' => $inCents,
            'native_amount' => $nativeAmount,
            'native_currency' => $normFrom,
            'rate' => $quote->rate,
            'source' => $quote->source,
            'as_of' => $quote->asOf->utc()->toIso8601String(),
            'stale' => $quote->isStale,
            'unconvertible' => false,
        ];
    }
}
