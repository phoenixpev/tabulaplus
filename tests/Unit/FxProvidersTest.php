<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Carbon\CarbonImmutable;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;
use Tabula\Contracts\FxRateProvider;
use Tabula\Exceptions\FxRateUnavailableException;
use Tabula\Fx\FxRateKey;
use Tabula\Fx\FxRateQuote;
use Tabula\Fx\Providers\CacheFxRateProvider;
use Tabula\Fx\Providers\NullFxRateProvider;
use Tabula\Fx\Providers\StaticFxRateProvider;
use Tabula\Tests\TestCase;

final class FxProvidersTest extends TestCase
{
    public function test_null_provider_returns_null_for_single_and_batch_lookups(): void
    {
        $provider = new NullFxRateProvider;

        $this->assertNull($provider->rate('EUR', 'USD'));
        $this->assertSame([
            'EUR:USD:spot' => null,
            'GBP:USD:2026-01-15' => null,
        ], $provider->rates([
            ['from' => 'EUR', 'to' => 'USD'],
            ['from' => 'GBP', 'to' => 'USD', 'as_of' => CarbonImmutable::parse('2026-01-15', 'UTC')],
        ]));
    }

    public function test_static_provider_supports_direct_inverse_triangulation_and_dated_lookups(): void
    {
        $provider = new StaticFxRateProvider(
            rates: [
                'EUR:USD' => '1.20',
                'GBP/USD' => '1.20',
                'CHF->USD' => '1.10',
                'JPY' => ['USD' => '0.0067'],
                'EUR:USD@2026-01-15' => '1.08',
                '2026-01-20' => [
                    'EUR' => ['USD' => '1.12'],
                    'GBP:USD' => '1.25',
                ],
            ],
            baseCurrency: 'USD',
            allowInverse: true,
            source: 'treasury',
            asOf: '2026-01-01T00:00:00Z',
        );

        // Same currency identity.
        $identity = $provider->rate('usd', 'USD');
        $this->assertNotNull($identity);
        $this->assertSame('1', $identity->rate);
        $this->assertSame('identity', $identity->source);

        // Direct flat & nested formats.
        $this->assertSame('1.2', $provider->rate('EUR', 'USD')?->rate);
        $this->assertSame('1.1', $provider->rate('CHF', 'USD')?->rate);
        $this->assertSame('0.0067', $provider->rate('JPY', 'USD')?->rate);
        $this->assertSame('treasury', $provider->rate('EUR', 'USD')?->source);

        // Inverse.
        $this->assertSame('0.833333333333', $provider->rate('USD', 'EUR')?->rate);

        // Triangulation cancels exactly when both legs share equal rational ratio (1.20 / 1.20 = 1).
        $this->assertSame('1', $provider->rate('EUR', 'GBP')?->rate);

        // Triangulation across mixed legs: CHF->USD (1.10) * USD->EUR (1/1.20) = 0.916666666667.
        $this->assertSame('0.916666666667', $provider->rate('CHF', 'EUR')?->rate);

        // Missing leg returns null.
        $this->assertNull($provider->rate('EUR', 'XYZ'));

        // Dated lookups.
        $dated1 = $provider->rate('EUR', 'USD', CarbonImmutable::parse('2026-01-15', 'UTC'));
        $this->assertSame('1.08', $dated1?->rate);
        $this->assertSame('2026-01-15T00:00:00+00:00', $dated1?->asOf->toIso8601String());

        $dated2 = $provider->rate('GBP', 'USD', CarbonImmutable::parse('2026-01-20', 'UTC'));
        $this->assertSame('1.25', $dated2?->rate);

        // Dated triangulation: 2026-01-20 EUR->GBP = 1.12 / 1.25 = 0.896 (Wait: spot direct/inverse checked first only for EUR->GBP? No spot EUR->GBP exists, so triangulation uses dated legs!).
        $datedTriangulated = $provider->rate('EUR', 'GBP', CarbonImmutable::parse('2026-01-20', 'UTC'));
        $this->assertSame('0.896', $datedTriangulated?->rate);

        // Unseeded date falls back to spot rate when spot exists.
        $this->assertSame('1.2', $provider->rate('EUR', 'USD', CarbonImmutable::parse('2026-02-01', 'UTC'))?->rate);

        // Batch rates().
        $batch = $provider->rates([
            ['from' => 'EUR', 'to' => 'USD'],
            ['from' => 'EUR', 'to' => 'USD', 'as_of' => CarbonImmutable::parse('2026-01-15', 'UTC')],
            ['from' => 'EUR', 'to' => 'XYZ'],
        ]);
        $this->assertSame('1.2', $batch['EUR:USD:spot']?->rate);
        $this->assertSame('1.08', $batch['EUR:USD:2026-01-15']?->rate);
        $this->assertNull($batch['EUR:XYZ:spot']);
    }

    public function test_static_provider_respects_disabled_inverse_and_rejects_invalid_rates(): void
    {
        $provider = new StaticFxRateProvider(['EUR:USD' => '1.10'], allowInverse: false);
        $this->assertSame('1.1', $provider->rate('EUR', 'USD')?->rate);
        $this->assertNull($provider->rate('USD', 'EUR'));

        $this->expectException(InvalidArgumentException::class);
        new StaticFxRateProvider(['EUR:USD' => '0']);
    }

    public function test_cache_provider_caches_hits_batches_only_misses_and_serves_stale_on_error(): void
    {
        $cache = new CacheRepository(new ArrayStore);
        $calls = 0;
        $shouldThrow = false;
        $lastRequestedKeys = [];

        $inner = new class($calls, $shouldThrow, $lastRequestedKeys) implements FxRateProvider
        {
            /** @param list<string> $lastRequestedKeys */
            public function __construct(
                private int &$calls,
                private bool &$shouldThrow,
                private array &$lastRequestedKeys,
            ) {}

            public function rate(string $from, string $to, ?CarbonImmutable $asOf = null): ?FxRateQuote
            {
                return $this->rates([['from' => $from, 'to' => $to, 'as_of' => $asOf]])[FxRateKey::make($from, $to, $asOf)] ?? null;
            }

            public function rates(array $requests): array
            {
                $this->calls++;
                $this->lastRequestedKeys = array_map(
                    static fn (array $r): string => FxRateKey::make($r['from'], $r['to'], $r['as_of'] ?? null),
                    $requests,
                );

                if ($this->shouldThrow) {
                    throw new RuntimeException('Upstream FX service unavailable.');
                }

                $out = [];
                foreach ($requests as $r) {
                    $key = FxRateKey::make($r['from'], $r['to'], $r['as_of'] ?? null);
                    $out[$key] = match ($r['from'].':'.$r['to']) {
                        'EUR:USD' => new FxRateQuote('EUR', 'USD', '1.09', 'upstream', CarbonImmutable::parse('2026-01-10T12:00:00Z')),
                        'GBP:USD' => new FxRateQuote('GBP', 'USD', '1.27', 'upstream', CarbonImmutable::parse('2026-01-10T12:00:00Z')),
                        default => null,
                    };
                }

                return $out;
            }
        };

        $cached = new CacheFxRateProvider(
            inner: $inner,
            cache: $cache,
            ttlSeconds: 3600,
            staleWhileError: true,
            staleTtlSeconds: 86400,
        );

        // Same-currency short-circuits without hitting inner provider.
        $same = $cached->rate('USD', 'USD');
        $this->assertSame('1', $same?->rate);
        $this->assertSame(0, $calls);

        // First call populates both fresh and stale cache.
        $eur = $cached->rate('EUR', 'USD');
        $this->assertSame('1.09', $eur?->rate);
        $this->assertFalse($eur?->isStale ?? true);
        $this->assertSame(1, $calls);

        // Second call hits fresh cache (no inner call).
        $eurAgain = $cached->rate('EUR', 'USD');
        $this->assertSame('1.09', $eurAgain?->rate);
        $this->assertSame(1, $calls);

        // Batch containing cached EUR + uncached GBP + missing XYZ only queries GBP & XYZ.
        $batch = $cached->rates([
            ['from' => 'EUR', 'to' => 'USD'],
            ['from' => 'GBP', 'to' => 'USD'],
            ['from' => 'XYZ', 'to' => 'USD'],
        ]);
        $this->assertSame(2, $calls);
        $this->assertSame(['GBP:USD:spot', 'XYZ:USD:spot'], $lastRequestedKeys);
        $this->assertSame('1.09', $batch['EUR:USD:spot']?->rate);
        $this->assertSame('1.27', $batch['GBP:USD:spot']?->rate);
        $this->assertNull($batch['XYZ:USD:spot']);

        // Simulate fresh TTL expiry + upstream failure -> serves stale quote with isStale = true.
        $cache->forget($cached->freshCacheKey('EUR:USD:spot'));
        $shouldThrow = true;

        $staleEur = $cached->rate('EUR', 'USD');
        $this->assertSame(3, $calls);
        $this->assertNotNull($staleEur);
        $this->assertSame('1.09', $staleEur->rate);
        $this->assertTrue($staleEur->isStale);

        // Missing rate with no stale cache returns null instead of throwing.
        $this->assertNull($cached->rate('CHF', 'USD'));

        // Stale-while-error disabled returns null on error without using stale entry.
        $noStale = new CacheFxRateProvider(
            inner: $inner,
            cache: $cache,
            ttlSeconds: 3600,
            staleWhileError: false,
            staleTtlSeconds: 86400,
        );
        $this->assertNull($noStale->rate('EUR', 'USD'));
    }

    public function test_cache_provider_isolates_tenants_and_does_not_cache_already_stale_as_fresh(): void
    {
        $cache = new CacheRepository(new ArrayStore);
        $calls = 0;

        $inner = new class($calls) implements FxRateProvider
        {
            public function __construct(private int &$calls) {}

            public function rate(string $from, string $to, ?CarbonImmutable $asOf = null): ?FxRateQuote
            {
                return $this->rates([['from' => $from, 'to' => $to, 'as_of' => $asOf]])[FxRateKey::make($from, $to, $asOf)] ?? null;
            }

            public function rates(array $requests): array
            {
                $this->calls++;
                $rate = $this->calls === 1 ? '1.11' : '1.22';
                $stale = $this->calls === 1;

                $out = [];
                foreach ($requests as $r) {
                    $key = FxRateKey::make($r['from'], $r['to'], $r['as_of'] ?? null);
                    $out[$key] = new FxRateQuote($r['from'], $r['to'], $rate, 'upstream', CarbonImmutable::parse('2026-01-10T00:00:00Z'), $stale);
                }

                return $out;
            }
        };

        $tenantA = new CacheFxRateProvider($inner, $cache, ttlSeconds: 3600, tenantScope: 'tenant-a');
        $tenantB = new CacheFxRateProvider($inner, $cache, ttlSeconds: 3600, tenantScope: 'tenant-b');

        $first = $tenantA->rate('EUR', 'USD');
        $this->assertTrue($first?->isStale ?? false);
        $this->assertSame('1.11', $first?->rate);

        // Because the first quote was already stale, it must NOT have been cached under :fresh.
        $second = $tenantA->rate('EUR', 'USD');
        $this->assertFalse($second?->isStale ?? true);
        $this->assertSame('1.22', $second?->rate);
        $this->assertSame(2, $calls);

        // Tenant B must not read Tenant A's cache entry.
        $this->assertNotSame($tenantA->freshCacheKey('EUR:USD:spot'), $tenantB->freshCacheKey('EUR:USD:spot'));
        $tenantB->rate('EUR', 'USD');
        $this->assertSame(3, $calls);
    }

    public function test_fx_rate_unavailable_exception_renders_422_json_payload(): void
    {
        $exception = new FxRateUnavailableException(['XYZ->USD', 'ABC->USD', 'XYZ->USD']);
        $response = $exception->render(Request::create('/tables/orders/get'));

        $this->assertSame(422, $response->getStatusCode());
        $data = $response->getData(true);
        $this->assertSame('fx_rate_unavailable', $data['code']);
        $this->assertSame(['ABC->USD', 'XYZ->USD'], $data['missing_pairs']);
        $this->assertIsString($data['message']);
        $this->assertNotSame('', $data['message']);

        $pairException = FxRateUnavailableException::forPair('xyz', 'usd');
        $this->assertSame(['XYZ->USD'], $pairException->missingPairs);
        $this->assertSame('USD', $pairException->reportingCurrency);
    }
}
