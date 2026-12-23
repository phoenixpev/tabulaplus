<?php

declare(strict_types=1);

namespace Tabula\Fx;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Immutable foreign-exchange rate quote DTO.
 */
final readonly class FxRateQuote
{
    public string $from;

    public string $to;

    public string $rate;

    public string $source;

    public CarbonImmutable $asOf;

    public bool $isStale;

    public function __construct(
        string $from,
        string $to,
        string $rate,
        string $source,
        CarbonImmutable $asOf,
        bool $isStale = false,
    ) {
        $normFrom = FxRateKey::normalizeCurrency($from);
        $normTo = FxRateKey::normalizeCurrency($to);

        if ($normFrom === '' || $normTo === '') {
            throw new InvalidArgumentException('FX rate quote currencies must not be empty.');
        }

        $normalizedRate = FxDecimalMath::normalize($rate);

        if (! FxDecimalMath::isPositive($normalizedRate)) {
            throw new InvalidArgumentException("FX rate quote must be strictly positive; got [{$rate}].");
        }

        $trimmedSource = trim($source);

        if ($trimmedSource === '') {
            throw new InvalidArgumentException('FX rate quote source must not be empty.');
        }

        $this->from = $normFrom;
        $this->to = $normTo;
        $this->rate = $normalizedRate;
        $this->source = $trimmedSource;
        $this->asOf = $asOf->utc();
        $this->isStale = $isStale;
    }

    public static function identity(string $currency, ?CarbonImmutable $asOf = null): self
    {
        return new self(
            from: $currency,
            to: $currency,
            rate: '1',
            source: 'identity',
            asOf: ($asOf ?? CarbonImmutable::now('UTC'))->utc(),
            isStale: false,
        );
    }

    public function withStale(bool $stale = true): self
    {
        if ($this->isStale === $stale) {
            return $this;
        }

        return new self(
            from: $this->from,
            to: $this->to,
            rate: $this->rate,
            source: $this->source,
            asOf: $this->asOf,
            isStale: $stale,
        );
    }

    public function rateAsFloat(): float
    {
        return (float) $this->rate;
    }

    /**
     * @return array{
     *     from: string,
     *     to: string,
     *     rate: string,
     *     source: string,
     *     as_of: string,
     *     stale: bool,
     * }
     */
    public function toMetaArray(): array
    {
        return [
            'from' => $this->from,
            'to' => $this->to,
            'rate' => $this->rate,
            'source' => $this->source,
            'as_of' => $this->asOf->utc()->toIso8601String(),
            'stale' => $this->isStale,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromMetaArray(array $data): ?self
    {
        $from = $data['from'] ?? null;
        $to = $data['to'] ?? null;
        $rate = $data['rate'] ?? null;
        $source = $data['source'] ?? null;
        $asOf = $data['as_of'] ?? null;

        if (! is_string($from) || ! is_string($to) || (! is_string($rate) && ! is_int($rate) && ! is_float($rate)) || ! is_string($source) || ! is_string($asOf)) {
            return null;
        }

        try {
            $parsedAsOf = CarbonImmutable::parse($asOf)->utc();

            return new self(
                from: $from,
                to: $to,
                rate: (string) $rate,
                source: $source,
                asOf: $parsedAsOf,
                isStale: (bool) ($data['stale'] ?? false),
            );
        } catch (InvalidArgumentException) {
            return null;
        } catch (\Throwable) {
            return null;
        }
    }
}
