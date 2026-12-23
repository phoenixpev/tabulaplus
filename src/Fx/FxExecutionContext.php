<?php

declare(strict_types=1);

namespace Tabula\Fx;

use Carbon\CarbonImmutable;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Log;
use Tabula\Contracts\FxRateProvider;
use Tabula\Enums\FxFallbackBehavior;
use Tabula\Enums\FxRateMode;
use Tabula\Exceptions\FxRateUnavailableException;
use Tabula\Support\ContainerConfig;
use Throwable;

/**
 * Strictly request-scoped FX execution state shared across summaries, groups, charts, pivot, and rows.
 */
final class FxExecutionContext
{
    /** @var array<string, FxRateQuote> */
    private array $quotes = [];

    /** @var array<string, true> */
    private array $missingPairs = [];

    /** @var array<string, FxRateQuote> */
    private array $usedQuotes = [];

    private int $unconvertibleCount = 0;

    private bool $stale = false;

    /**
     * @param  array<string, FxRateQuote>  $quotes
     * @param  list<string>  $missingPairs
     */
    public function __construct(
        public readonly bool $active,
        public readonly ?string $reportingCurrency,
        public readonly FxRateMode $rateMode = FxRateMode::Spot,
        public readonly FxFallbackBehavior $fallbackBehavior = FxFallbackBehavior::OmitUnconvertible,
        public readonly bool $showNativeSubtitle = true,
        public readonly ?string $fxColumn = null,
        public readonly ?string $dateColumn = null,
        public readonly int $maxDistinctCurrencies = 200,
        public readonly int $maxDistinctRatePairs = 500,
        public readonly int $sqlCasePairThreshold = 100,
        public readonly int $maxInMemoryRows = 50000,
        public readonly FxConverter $converter = new FxConverter,
        array $quotes = [],
        array $missingPairs = [],
        private bool $usesChunkedFallback = false,
        private ?string $fallbackReason = null,
    ) {
        foreach ($quotes as $key => $quote) {
            $normalizedKey = is_string($key) && $key !== ''
                ? $key
                : FxRateKey::make($quote->from, $quote->to, $this->rateMode === FxRateMode::TransactionDate ? $quote->asOf : null);
            $this->quotes[$normalizedKey] = $quote;

            if ($quote->isStale) {
                $this->stale = true;
            }
        }

        foreach ($missingPairs as $pair) {
            $trimmed = trim($pair);

            if ($trimmed !== '') {
                $this->missingPairs[$trimmed] = true;
            }
        }
    }

    public static function inactive(
        FxRateMode $rateMode = FxRateMode::Spot,
        FxFallbackBehavior $fallbackBehavior = FxFallbackBehavior::OmitUnconvertible,
    ): self {
        return new self(
            active: false,
            reportingCurrency: null,
            rateMode: $rateMode,
            fallbackBehavior: $fallbackBehavior,
        );
    }

    /**
     * @param  array<string, FxRateQuote>  $quotes
     * @param  list<string>  $missingPairs
     */
    public static function fromConfig(
        FxConfig $config,
        ?string $activeCurrency,
        array $quotes = [],
        array $missingPairs = [],
        bool $usesChunkedFallback = false,
        ?string $fallbackReason = null,
        ?FxConverter $converter = null,
    ): self {
        $trimmed = $activeCurrency !== null ? trim($activeCurrency) : '';

        if ($trimmed === '' || strtolower($trimmed) === 'native') {
            return self::inactive($config->getRateMode(), $config->getFallbackBehavior());
        }

        $reportingCurrency = FxRateKey::assertValidCurrency($trimmed);

        return new self(
            active: true,
            reportingCurrency: $reportingCurrency,
            rateMode: $config->getRateMode(),
            fallbackBehavior: $config->getFallbackBehavior(),
            showNativeSubtitle: $config->showsNativeSubtitle(),
            fxColumn: $config->getFxColumn(),
            dateColumn: $config->getDateColumn(),
            maxDistinctCurrencies: ContainerConfig::int('tabula.fx.max_distinct_currencies', 200, 1),
            maxDistinctRatePairs: ContainerConfig::int('tabula.fx.max_distinct_rate_pairs', 500, 1),
            sqlCasePairThreshold: ContainerConfig::int('tabula.fx.sql_case_pair_threshold', 100, 1),
            maxInMemoryRows: ContainerConfig::int('tabula.fx.max_in_memory_rows', 50000, 1),
            converter: $converter ?? new FxConverter,
            quotes: $quotes,
            missingPairs: $missingPairs,
            usesChunkedFallback: $usesChunkedFallback,
            fallbackReason: $fallbackReason,
        );
    }

    /**
     * Batch-resolve all distinct currencies (spot) or (currency, date) pairs (transaction_date)
     * in a single FxRateProvider::rates() call.
     *
     * @param  list<string>  $currencies
     * @param  list<array{currency: string, date: string|null}>  $datedPairs
     */
    public static function resolveBatch(
        FxRateProvider $provider,
        FxConfig $config,
        ?string $activeCurrency,
        array $currencies = [],
        array $datedPairs = [],
        ?FxConverter $converter = null,
    ): self {
        $trimmed = $activeCurrency !== null ? trim($activeCurrency) : '';

        if ($trimmed === '' || strtolower($trimmed) === 'native') {
            return self::inactive($config->getRateMode(), $config->getFallbackBehavior());
        }

        $reportingCurrency = FxRateKey::assertValidCurrency($trimmed);
        $rateMode = $config->getRateMode();
        $fallbackBehavior = $config->getFallbackBehavior();
        $maxDistinctCurrencies = ContainerConfig::int('tabula.fx.max_distinct_currencies', 200, 1);
        $maxDistinctRatePairs = ContainerConfig::int('tabula.fx.max_distinct_rate_pairs', 500, 1);
        $sqlCasePairThreshold = ContainerConfig::int('tabula.fx.sql_case_pair_threshold', 100, 1);
        $maxInMemoryRows = ContainerConfig::int('tabula.fx.max_in_memory_rows', 50000, 1);

        $requests = [];
        $requestMeta = [];
        $usesChunkedFallback = false;
        $fallbackReason = null;

        if ($rateMode === FxRateMode::TransactionDate && $datedPairs !== []) {
            $uniquePairs = [];

            foreach ($datedPairs as $pair) {
                $from = FxRateKey::normalizeCurrency($pair['currency']);

                if ($from === '' || $from === $reportingCurrency) {
                    continue;
                }

                $dateStr = $pair['date'] !== null && trim($pair['date']) !== '' ? trim($pair['date']) : null;
                $dedupKey = "{$from}|".($dateStr ?? '');
                $uniquePairs[$dedupKey] = ['currency' => $from, 'date' => $dateStr];
            }

            ksort($uniquePairs);
            $pairCount = count($uniquePairs);

            if ($pairCount > $maxDistinctRatePairs) {
                if ($fallbackBehavior === FxFallbackBehavior::Fail) {
                    throw FxRateUnavailableException::pairLimitExceeded($pairCount, $maxDistinctRatePairs, $reportingCurrency);
                }

                $usesChunkedFallback = true;
                $fallbackReason = 'max_distinct_rate_pairs_exceeded';
                $uniquePairs = array_slice($uniquePairs, 0, $maxDistinctRatePairs, true);
                self::logWarning('FX distinct (currency, date) pairs truncated to configured maximum; using chunked fallback.', [
                    'reporting_currency' => $reportingCurrency,
                    'found' => $pairCount,
                    'limit' => $maxDistinctRatePairs,
                    'reason' => $fallbackReason,
                ]);
            } elseif ($pairCount > $sqlCasePairThreshold) {
                $usesChunkedFallback = true;
                $fallbackReason = 'sql_case_pair_threshold_exceeded';
                self::logWarning('FX distinct (currency, date) pairs exceeded SQL CASE threshold; using chunked PHP fallback.', [
                    'reporting_currency' => $reportingCurrency,
                    'found' => $pairCount,
                    'threshold' => $sqlCasePairThreshold,
                    'reason' => $fallbackReason,
                ]);
            }

            foreach ($uniquePairs as $entry) {
                $asOf = $entry['date'] !== null ? self::parseDateString($entry['date']) : null;
                $rateKey = FxRateKey::make($entry['currency'], $reportingCurrency, $asOf);
                $requests[$rateKey] = [
                    'from' => $entry['currency'],
                    'to' => $reportingCurrency,
                    'as_of' => $asOf,
                ];
                $requestMeta[$rateKey] = ['from' => $entry['currency'], 'to' => $reportingCurrency];
            }
        } else {
            $uniqueCurrencies = [];

            foreach ($currencies as $currency) {
                $from = FxRateKey::normalizeCurrency($currency);

                if ($from === '' || $from === $reportingCurrency) {
                    continue;
                }

                $uniqueCurrencies[$from] = $from;
            }

            ksort($uniqueCurrencies);

            $foundCurrencies = count($uniqueCurrencies);

            if ($foundCurrencies > $maxDistinctCurrencies) {
                if ($fallbackBehavior === FxFallbackBehavior::Fail) {
                    throw FxRateUnavailableException::pairLimitExceeded($foundCurrencies, $maxDistinctCurrencies, $reportingCurrency);
                }

                $uniqueCurrencies = array_slice($uniqueCurrencies, 0, $maxDistinctCurrencies, true);
                self::logWarning('FX distinct currencies truncated to configured maximum.', [
                    'reporting_currency' => $reportingCurrency,
                    'found' => $foundCurrencies,
                    'limit' => $maxDistinctCurrencies,
                    'reason' => 'max_distinct_currencies_exceeded',
                ]);
            }

            foreach ($uniqueCurrencies as $from) {
                $rateKey = FxRateKey::make($from, $reportingCurrency, null);
                $requests[$rateKey] = [
                    'from' => $from,
                    'to' => $reportingCurrency,
                    'as_of' => null,
                ];
                $requestMeta[$rateKey] = ['from' => $from, 'to' => $reportingCurrency];
            }
        }

        $quotes = [];
        $missingPairs = [];

        if ($requests !== []) {
            try {
                $resolved = $provider->rates(array_values($requests));
            } catch (FxRateUnavailableException $e) {
                throw $e;
            } catch (Throwable $e) {
                self::logWarning('FX rate provider batch lookup failed.', [
                    'provider' => $provider::class,
                    'reporting_currency' => $reportingCurrency,
                    'pair_count' => count($requests),
                    'exception' => $e::class,
                    'error' => $e->getMessage(),
                ]);

                if ($fallbackBehavior === FxFallbackBehavior::Fail) {
                    $pairs = array_values(array_unique(array_map(
                        static fn (array $meta): string => FxRateKey::pair($meta['from'], $meta['to']),
                        $requestMeta,
                    )));

                    throw new FxRateUnavailableException(
                        missingPairs: $pairs,
                        reportingCurrency: $reportingCurrency,
                        reason: 'provider_error',
                        previous: $e,
                    );
                }

                $resolved = [];
            }

            foreach ($requestMeta as $rateKey => $meta) {
                $quote = $resolved[$rateKey] ?? null;

                if ($quote instanceof FxRateQuote) {
                    $quotes[$rateKey] = $quote;
                } else {
                    $missingPairs[] = FxRateKey::pair($meta['from'], $meta['to']);
                }
            }
        }

        $context = new self(
            active: true,
            reportingCurrency: $reportingCurrency,
            rateMode: $rateMode,
            fallbackBehavior: $fallbackBehavior,
            showNativeSubtitle: $config->showsNativeSubtitle(),
            fxColumn: $config->getFxColumn(),
            dateColumn: $config->getDateColumn(),
            maxDistinctCurrencies: $maxDistinctCurrencies,
            maxDistinctRatePairs: $maxDistinctRatePairs,
            sqlCasePairThreshold: $sqlCasePairThreshold,
            maxInMemoryRows: $maxInMemoryRows,
            converter: $converter ?? new FxConverter,
            quotes: $quotes,
            missingPairs: $missingPairs,
            usesChunkedFallback: $usesChunkedFallback,
            fallbackReason: $fallbackReason,
        );

        $context->assertNoMissingRatesIfFailMode();

        return $context;
    }

    public function quoteFor(string $fromCurrency, ?CarbonImmutable $asOf = null): ?FxRateQuote
    {
        if (! $this->active || $this->reportingCurrency === null) {
            return null;
        }

        $normFrom = FxRateKey::normalizeCurrency($fromCurrency);

        if ($normFrom === '') {
            return null;
        }

        if ($normFrom === $this->reportingCurrency) {
            return FxRateQuote::identity($normFrom, $asOf);
        }

        $effectiveAsOf = $this->rateMode === FxRateMode::TransactionDate ? $asOf : null;
        $key = FxRateKey::make($normFrom, $this->reportingCurrency, $effectiveAsOf);
        $quote = $this->quotes[$key] ?? null;

        if ($quote === null) {
            return null;
        }

        $this->usedQuotes[$key] = $quote;

        if ($quote->isStale) {
            $this->stale = true;
        }

        return $quote;
    }

    public function quoteForDate(string $fromCurrency, ?string $dateYmd): ?FxRateQuote
    {
        $asOf = $dateYmd !== null && trim($dateYmd) !== ''
            ? self::parseDateString(trim($dateYmd))
            : null;

        return $this->quoteFor($fromCurrency, $asOf);
    }

    public function multiplierFor(
        string $fromCurrency,
        ?CarbonImmutable $asOf = null,
        bool $inCents = true,
    ): ?string {
        if (! $this->active || $this->reportingCurrency === null) {
            return null;
        }

        $quote = $this->quoteFor($fromCurrency, $asOf);

        if ($quote === null) {
            return null;
        }

        return $this->converter->sqlMultiplier($quote->rate, $quote->from, $this->reportingCurrency, $inCents);
    }

    /**
     * Spot multipliers keyed by uppercase currency code.
     *
     * @return array<string, string>
     */
    public function spotMultipliers(bool $inCents = true): array
    {
        if (! $this->active || $this->reportingCurrency === null) {
            return [];
        }

        $map = [$this->reportingCurrency => '1'];

        foreach ($this->quotes as $key => $quote) {
            if ($quote->to !== $this->reportingCurrency || ! str_ends_with($key, ':spot')) {
                continue;
            }

            $map[$quote->from] = $this->converter->sqlMultiplier($quote->rate, $quote->from, $this->reportingCurrency, $inCents);
        }

        ksort($map);

        return $map;
    }

    /**
     * Dated multipliers keyed deterministically by "CURRENCY|YYYY-MM-DD" (or "CURRENCY|" for null date).
     *
     * @return array<string, array{currency: string, date: string|null, multiplier: string}>
     */
    public function datedMultipliers(bool $inCents = true): array
    {
        if (! $this->active || $this->reportingCurrency === null) {
            return [];
        }

        $map = [];

        foreach ($this->quotes as $key => $quote) {
            if ($quote->to !== $this->reportingCurrency) {
                continue;
            }

            $parts = explode(':', $key, 3);
            $dateSegment = $parts[2] ?? 'spot';
            $date = $dateSegment === 'spot' ? null : $dateSegment;
            $entryKey = $quote->from.'|'.($date ?? '');

            $map[$entryKey] = [
                'currency' => $quote->from,
                'date' => $date,
                'multiplier' => $this->converter->sqlMultiplier($quote->rate, $quote->from, $this->reportingCurrency, $inCents),
            ];
        }

        ksort($map);

        return $map;
    }

    /**
     * Convert a cell value and record FX usage / missing-rate accounting for the current request.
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
    public function convertCell(
        int|float|string|null $amount,
        string $nativeCurrency,
        bool $inCents = true,
        ?int $decimals = null,
        ?CarbonImmutable $asOf = null,
    ): ?array {
        if (! $this->active || $this->reportingCurrency === null || $amount === null) {
            return null;
        }

        $normFrom = FxRateKey::normalizeCurrency($nativeCurrency);
        $quote = $this->quoteFor($normFrom, $asOf);
        $meta = $this->converter->buildCellMeta($amount, $normFrom, $this->reportingCurrency, $quote, $inCents, $decimals);

        if ($meta !== null && $meta['unconvertible']) {
            $this->recordMissingPair($normFrom !== '' ? $normFrom : 'UNKNOWN', $this->reportingCurrency);
            $this->recordUnconvertible();
            $this->assertNoMissingRatesIfFailMode();
        }

        return $meta;
    }

    public function recordMissingPair(string $fromCurrency, ?string $toCurrency = null): void
    {
        $target = $toCurrency ?? $this->reportingCurrency ?? '';

        if ($target === '') {
            return;
        }

        $pair = FxRateKey::pair($fromCurrency, $target);
        $this->missingPairs[$pair] = true;
    }

    public function recordUnconvertible(int $count = 1): void
    {
        if ($count > 0) {
            $this->unconvertibleCount += $count;
        }
    }

    /**
     * @return list<string>
     */
    public function getMissingPairs(): array
    {
        $pairs = array_keys($this->missingPairs);
        sort($pairs);

        return $pairs;
    }

    public function hasMissingRates(): bool
    {
        return $this->missingPairs !== [];
    }

    public function getUnconvertibleCount(): int
    {
        return $this->unconvertibleCount;
    }

    public function isStale(): bool
    {
        return $this->stale;
    }

    public function usesChunkedFallback(): bool
    {
        return $this->usesChunkedFallback;
    }

    public function setUsesChunkedFallback(bool $uses, ?string $reason = null): void
    {
        if ($uses && ! $this->usesChunkedFallback) {
            self::logWarning('FX execution switched to chunked fallback.', [
                'reporting_currency' => $this->reportingCurrency,
                'reason' => $reason,
            ]);
        }

        $this->usesChunkedFallback = $uses;
        $this->fallbackReason = $reason;
    }

    public function getFallbackReason(): ?string
    {
        return $this->fallbackReason;
    }

    /**
     * @return array<string, FxRateQuote>
     */
    public function getQuotes(): array
    {
        return $this->quotes;
    }

    /**
     * @return array<string, FxRateQuote>
     */
    public function getUsedQuotes(): array
    {
        return $this->usedQuotes;
    }

    public function assertNoMissingRatesIfFailMode(?Throwable $previous = null): void
    {
        if ($this->active && $this->fallbackBehavior === FxFallbackBehavior::Fail && $this->missingPairs !== []) {
            throw new FxRateUnavailableException(
                missingPairs: $this->getMissingPairs(),
                reportingCurrency: $this->reportingCurrency,
                previous: $previous,
            );
        }
    }

    public function cacheFingerprint(): string
    {
        if (! $this->active) {
            return 'fx:inactive';
        }

        $quoteParts = [];
        $quotes = $this->quotes;
        ksort($quotes);

        foreach ($quotes as $key => $quote) {
            $quoteParts[] = sprintf(
                '%s=%s@%s:%d',
                $key,
                $quote->rate,
                $quote->asOf->utc()->toIso8601String(),
                $quote->isStale ? 1 : 0,
            );
        }

        return sha1(implode('|', [
            'active',
            $this->reportingCurrency ?? '',
            $this->rateMode->value,
            $this->fallbackBehavior->value,
            implode(',', $quoteParts),
            implode(',', $this->getMissingPairs()),
        ]));
    }

    /**
     * @return array{
     *     active: bool,
     *     reporting_currency: string|null,
     *     rate_mode: string,
     *     fallback_behavior: string,
     *     rates_used: list<array{from: string, to: string, rate: string, source: string, as_of: string, stale: bool}>,
     *     rates_used_truncated?: bool,
     *     missing_rates: list<string>,
     *     unconvertible_count: int,
     *     stale: bool,
     * }
     */
    public function toMetaArray(int $maxRatesUsed = 100): array
    {
        $used = $this->usedQuotes !== [] ? $this->usedQuotes : $this->quotes;
        ksort($used);
        $truncated = count($used) > $maxRatesUsed;
        $slice = $truncated ? array_slice($used, 0, $maxRatesUsed, true) : $used;

        $meta = [
            'active' => $this->active,
            'reporting_currency' => $this->reportingCurrency,
            'rate_mode' => $this->rateMode->value,
            'fallback_behavior' => $this->fallbackBehavior->value,
            'rates_used' => array_values(array_map(
                static fn (FxRateQuote $quote): array => $quote->toMetaArray(),
                $slice,
            )),
            'missing_rates' => $this->getMissingPairs(),
            'unconvertible_count' => $this->unconvertibleCount,
            'stale' => $this->stale,
        ];

        if ($truncated) {
            $meta['rates_used_truncated'] = true;
        }

        return $meta;
    }

    private static function parseDateString(string $date): ?CarbonImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return null;
        }

        $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $date, 'UTC');

        return $parsed instanceof CarbonImmutable ? $parsed : null;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private static function logWarning(string $message, array $context): void
    {
        $container = Container::getInstance();

        if (! $container->bound('log')) {
            return;
        }

        try {
            if (Log::getFacadeApplication() !== null) {
                Log::warning($message, $context);
            } else {
                $logger = $container->make('log');

                if (is_object($logger) && method_exists($logger, 'warning')) {
                    $logger->warning($message, $context);
                }
            }
        } catch (Throwable) {
            // Ignore logger failures in degraded environments or unit tests.
        }
    }
}
