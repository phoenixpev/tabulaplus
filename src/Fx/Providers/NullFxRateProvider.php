<?php

declare(strict_types=1);

namespace Tabula\Fx\Providers;

use Carbon\CarbonImmutable;
use Tabula\Contracts\FxRateProvider;
use Tabula\Fx\FxRateKey;
use Tabula\Fx\FxRateQuote;

/**
 * Default no-op FX provider returning null for all rate lookups.
 */
final class NullFxRateProvider implements FxRateProvider
{
    public function rate(string $from, string $to, ?CarbonImmutable $asOf = null): ?FxRateQuote
    {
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
            $key = FxRateKey::make($request['from'], $request['to'], $request['as_of'] ?? null);
            $results[$key] = null;
        }

        return $results;
    }
}
