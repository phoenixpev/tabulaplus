<?php

declare(strict_types=1);

namespace Tabula\Exceptions;

use Illuminate\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Throwable;

/**
 * Thrown when FX normalization cannot satisfy a required rate or cardinality bound.
 */
final class FxRateUnavailableException extends RuntimeException
{
    /** @var list<string> */
    public readonly array $missingPairs;

    /**
     * @param  list<string>  $missingPairs
     */
    public function __construct(
        array $missingPairs = [],
        string $message = '',
        public readonly ?string $reportingCurrency = null,
        public readonly string $reason = 'missing_rate',
        ?Throwable $previous = null,
    ) {
        $normalized = [];

        foreach ($missingPairs as $pair) {
            $trimmed = trim($pair);

            if ($trimmed !== '') {
                $normalized[$trimmed] = $trimmed;
            }
        }

        ksort($normalized);
        $this->missingPairs = array_values($normalized);

        $resolvedMessage = $message !== ''
            ? $message
            : self::translateUnavailable($this->missingPairs !== [] ? implode(', ', $this->missingPairs) : 'unknown');

        parent::__construct($resolvedMessage, 422, $previous);
    }

    public static function forPair(string $from, string $to, ?Throwable $previous = null): self
    {
        $normFrom = strtoupper(trim($from));
        $normTo = strtoupper(trim($to));
        $pair = "{$normFrom}->{$normTo}";
        $displayPair = "{$normFrom} -> {$normTo}";

        return new self(
            missingPairs: [$pair],
            message: self::translateUnavailable($displayPair),
            reportingCurrency: $normTo !== '' ? $normTo : null,
            reason: 'missing_rate',
            previous: $previous,
        );
    }

    public static function pairLimitExceeded(int $found, int $limit, ?string $reportingCurrency = null): self
    {
        return new self(
            missingPairs: [],
            message: "FX normalization exceeded the maximum of {$limit} distinct (currency, date) pairs (found {$found}).",
            reportingCurrency: $reportingCurrency,
            reason: 'pair_limit_exceeded',
        );
    }

    public static function rowLimitExceeded(int $limit, ?string $reportingCurrency = null): self
    {
        return new self(
            missingPairs: [],
            message: "FX normalization exceeded the maximum of {$limit} rows for in-memory transaction-date accumulation.",
            reportingCurrency: $reportingCurrency,
            reason: 'row_limit_exceeded',
        );
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => 'fx_rate_unavailable',
            'missing_pairs' => $this->missingPairs,
        ], 422);
    }

    private static function translateUnavailable(string $pair): string
    {
        $container = Container::getInstance();

        if ($container->bound('translator')) {
            $translated = $container->make('translator')->get('tabula::tabula.fx.rate_unavailable', ['pair' => $pair]);

            if (is_string($translated) && $translated !== 'tabula::tabula.fx.rate_unavailable') {
                return $translated;
            }
        }

        return "Exchange rate unavailable for {$pair}.";
    }
}
