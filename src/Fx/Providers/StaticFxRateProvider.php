<?php

declare(strict_types=1);

namespace Tabula\Fx\Providers;

use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Tabula\Contracts\FxRateProvider;
use Tabula\Fx\FxDecimalMath;
use Tabula\Fx\FxRateKey;
use Tabula\Fx\FxRateQuote;

/**
 * In-memory FX provider supporting direct rates, inverse rates, optional triangulation, and dated lookups.
 *
 * Accepted rate shapes:
 * - Flat spot pairs: ['EUR:USD' => '1.085', 'GBP/USD' => '1.27', 'CHF->USD' => '1.12']
 * - Flat dated pairs: ['EUR:USD@2026-01-15' => '1.08', 'EUR:USD:2026-01-15' => '1.08']
 * - Nested spot pairs: ['EUR' => ['USD' => '1.085']]
 * - Nested dated buckets: ['2026-01-15' => ['EUR' => ['USD' => '1.08'], 'GBP:USD' => '1.25']]
 */
final class StaticFxRateProvider implements FxRateProvider
{
    /** @var array<string, array<string, string>> Spot map: [FROM][TO] => normalized positive rate */
    private array $spotRates = [];

    /** @var array<string, array<string, array<string, string>>> Dated map: [YYYY-MM-DD][FROM][TO] => rate */
    private array $datedRates = [];

    private readonly ?string $baseCurrency;

    private readonly CarbonImmutable $defaultAsOf;

    /**
     * @param  array<string, mixed>  $rates
     */
    public function __construct(
        array $rates = [],
        ?string $baseCurrency = null,
        private readonly bool $allowInverse = true,
        private readonly string $source = 'static',
        CarbonImmutable|string|null $asOf = null,
        private readonly int $derivedScale = 12,
        private readonly bool $forcePurePhp = false,
    ) {
        $trimmedBase = $baseCurrency !== null ? FxRateKey::normalizeCurrency($baseCurrency) : '';
        $this->baseCurrency = $trimmedBase !== '' ? FxRateKey::assertValidCurrency($trimmedBase) : null;

        if ($asOf instanceof CarbonImmutable) {
            $this->defaultAsOf = $asOf->utc();
        } elseif (is_string($asOf) && trim($asOf) !== '') {
            $this->defaultAsOf = CarbonImmutable::parse($asOf)->utc();
        } else {
            $this->defaultAsOf = CarbonImmutable::now('UTC')->startOfDay();
        }

        $this->ingestRates($rates, null);
    }

    public function rate(string $from, string $to, ?CarbonImmutable $asOf = null): ?FxRateQuote
    {
        $normFrom = FxRateKey::normalizeCurrency($from);
        $normTo = FxRateKey::normalizeCurrency($to);

        if ($normFrom === '' || $normTo === '') {
            return null;
        }

        $dateKey = FxRateKey::normalizeDate($asOf);
        $effectiveAsOf = $asOf?->utc() ?? $this->defaultAsOf;

        if ($normFrom === $normTo) {
            return FxRateQuote::identity($normFrom, $effectiveAsOf);
        }

        // 1. Direct or inverse in dated bucket, then spot bucket.
        if ($dateKey !== null && isset($this->datedRates[$dateKey])) {
            $dated = $this->resolveDirectOrInverseFromMap($this->datedRates[$dateKey], $normFrom, $normTo);

            if ($dated !== null) {
                $quoteAsOf = CarbonImmutable::createFromFormat('!Y-m-d', $dateKey, 'UTC') ?: $effectiveAsOf;

                return new FxRateQuote($normFrom, $normTo, $dated, $this->source, $quoteAsOf, false);
            }
        }

        $spot = $this->resolveDirectOrInverseFromMap($this->spotRates, $normFrom, $normTo);

        if ($spot !== null) {
            return new FxRateQuote($normFrom, $normTo, $spot, $this->source, $this->defaultAsOf, false);
        }

        // 2. Exact rational triangulation via baseCurrency (avoids rounding drift from intermediate inversions).
        if ($this->baseCurrency !== null && $this->baseCurrency !== $normFrom && $this->baseCurrency !== $normTo) {
            $triangulated = $this->resolveTriangulated($normFrom, $normTo, $dateKey);

            if ($triangulated !== null) {
                return new FxRateQuote($normFrom, $normTo, $triangulated['rate'], $this->source, $triangulated['as_of'], false);
            }
        }

        return null;
    }

    /**
     * @param  array<int|string, array{from: string, to: string, as_of?: CarbonImmutable|null}>  $requests
     * @return array<string, FxRateQuote|null>
     */
    public function rates(array $requests): array
    {
        $results = [];

        foreach ($requests as $request) {
            $from = $request['from'];
            $to = $request['to'];
            $asOf = $request['as_of'] ?? null;
            $key = FxRateKey::make($from, $to, $asOf);

            if (! array_key_exists($key, $results)) {
                $results[$key] = $this->rate($from, $to, $asOf);
            }
        }

        return $results;
    }

    /**
     * @param  array<string, mixed>  $rates
     */
    private function ingestRates(array $rates, ?string $dateScope): void
    {
        foreach ($rates as $key => $value) {
            if (! is_string($key)) {
                throw new InvalidArgumentException('Static FX rate keys must be strings.');
            }

            $trimmedKey = trim($key);

            if (is_array($value)) {
                if ($dateScope === null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmedKey) === 1) {
                    $this->ingestRates($value, $trimmedKey);

                    continue;
                }

                $from = FxRateKey::assertValidCurrency($trimmedKey);

                foreach ($value as $toKey => $nestedRate) {
                    if (! is_string($toKey)) {
                        throw new InvalidArgumentException('Static FX nested currency keys must be strings.');
                    }

                    $to = FxRateKey::assertValidCurrency($toKey);
                    $this->storeRate($from, $to, $this->normalizePositiveRate($nestedRate, "{$from}:{$to}"), $dateScope);
                }

                continue;
            }

            [$from, $to, $entryDate] = $this->parseFlatPairKey($trimmedKey, $dateScope);
            $this->storeRate($from, $to, $this->normalizePositiveRate($value, $trimmedKey), $entryDate);
        }
    }

    /**
     * @return array{0: string, 1: string, 2: string|null}
     */
    private function parseFlatPairKey(string $key, ?string $dateScope): array
    {
        $entryDate = $dateScope;
        $pairPart = $key;

        if (str_contains($key, '@')) {
            [$pairPart, $datePart] = explode('@', $key, 2);
            $trimmedDate = trim($datePart);

            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmedDate) !== 1) {
                throw new InvalidArgumentException("Invalid date suffix in FX rate key [{$key}].");
            }

            $entryDate = $trimmedDate;
        } elseif (preg_match('/^([A-Za-z]{3}):([A-Za-z]{3}):(\d{4}-\d{2}-\d{2})$/', $key, $matches) === 1) {
            return [
                FxRateKey::assertValidCurrency($matches[1]),
                FxRateKey::assertValidCurrency($matches[2]),
                $matches[3],
            ];
        }

        if (preg_match('/^([A-Za-z]{3})\s*(?::|\/|->)\s*([A-Za-z]{3})$/', trim($pairPart), $matches) !== 1) {
            throw new InvalidArgumentException("Invalid static FX rate key [{$key}]. Expected e.g. 'EUR:USD'.");
        }

        return [
            FxRateKey::assertValidCurrency($matches[1]),
            FxRateKey::assertValidCurrency($matches[2]),
            $entryDate,
        ];
    }

    private function normalizePositiveRate(mixed $rate, string $contextKey): string
    {
        if (! is_string($rate) && ! is_int($rate) && ! is_float($rate)) {
            throw new InvalidArgumentException("Static FX rate for [{$contextKey}] must be numeric.");
        }

        $normalized = FxDecimalMath::normalize($rate);

        if (! FxDecimalMath::isPositive($normalized, $this->forcePurePhp)) {
            throw new InvalidArgumentException("Static FX rate for [{$contextKey}] must be strictly positive; got [{$normalized}].");
        }

        return $normalized;
    }

    private function storeRate(string $from, string $to, string $rate, ?string $dateScope): void
    {
        if ($dateScope !== null) {
            $this->datedRates[$dateScope][$from][$to] = $rate;

            return;
        }

        $this->spotRates[$from][$to] = $rate;
    }

    /**
     * @param  array<string, array<string, string>>  $map
     */
    private function resolveDirectOrInverseFromMap(array $map, string $from, string $to): ?string
    {
        if (isset($map[$from][$to])) {
            return $map[$from][$to];
        }

        if ($this->allowInverse && isset($map[$to][$from])) {
            return FxDecimalMath::div('1', $map[$to][$from], $this->derivedScale, $this->forcePurePhp);
        }

        return null;
    }

    /**
     * @return array{rate: string, as_of: CarbonImmutable}|null
     */
    private function resolveTriangulated(string $from, string $to, ?string $dateKey): ?array
    {
        $base = (string) $this->baseCurrency;
        $leg1 = $this->resolveRationalLeg($from, $base, $dateKey);

        if ($leg1 === null) {
            return null;
        }

        $leg2 = $this->resolveRationalLeg($base, $to, $dateKey);

        if ($leg2 === null) {
            return null;
        }

        $numerator = FxDecimalMath::mul($leg1['num'], $leg2['num'], $this->forcePurePhp);
        $denominator = FxDecimalMath::mul($leg1['den'], $leg2['den'], $this->forcePurePhp);
        $rate = FxDecimalMath::div($numerator, $denominator, $this->derivedScale, $this->forcePurePhp);

        // Prefer dated asOf when either leg came from the requested date bucket.
        $asOf = $leg1['dated'] || $leg2['dated']
            ? ($leg1['dated'] ? $leg1['as_of'] : $leg2['as_of'])
            : $this->defaultAsOf;

        return ['rate' => $rate, 'as_of' => $asOf];
    }

    /**
     * @return array{num: string, den: string, as_of: CarbonImmutable, dated: bool}|null
     */
    private function resolveRationalLeg(string $from, string $to, ?string $dateKey): ?array
    {
        if ($dateKey !== null && isset($this->datedRates[$dateKey])) {
            $datedAsOf = CarbonImmutable::createFromFormat('!Y-m-d', $dateKey, 'UTC') ?: $this->defaultAsOf;

            if (isset($this->datedRates[$dateKey][$from][$to])) {
                return ['num' => $this->datedRates[$dateKey][$from][$to], 'den' => '1', 'as_of' => $datedAsOf, 'dated' => true];
            }

            if ($this->allowInverse && isset($this->datedRates[$dateKey][$to][$from])) {
                return ['num' => '1', 'den' => $this->datedRates[$dateKey][$to][$from], 'as_of' => $datedAsOf, 'dated' => true];
            }
        }

        if (isset($this->spotRates[$from][$to])) {
            return ['num' => $this->spotRates[$from][$to], 'den' => '1', 'as_of' => $this->defaultAsOf, 'dated' => false];
        }

        if ($this->allowInverse && isset($this->spotRates[$to][$from])) {
            return ['num' => '1', 'den' => $this->spotRates[$to][$from], 'as_of' => $this->defaultAsOf, 'dated' => false];
        }

        return null;
    }
}
