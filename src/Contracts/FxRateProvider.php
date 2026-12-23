<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Carbon\CarbonImmutable;
use Tabula\Fx\FxRateQuote;

/**
 * Contract for resolving foreign-exchange rate quotes between ISO-4217 currencies.
 */
interface FxRateProvider
{
    public function rate(string $from, string $to, ?CarbonImmutable $asOf = null): ?FxRateQuote;

    /**
     * Resolve a batch of FX quote requests keyed by FxRateKey::make().
     *
     * @param  array<int|string, array{from: string, to: string, as_of?: CarbonImmutable|null}>  $requests
     * @return array<string, FxRateQuote|null>
     */
    public function rates(array $requests): array;
}
