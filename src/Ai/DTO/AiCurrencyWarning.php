<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable multi-currency financial safety warning emitted when MoneyColumn rows span multiple currencies.
 */
final readonly class AiCurrencyWarning
{
    /**
     * @param  'mixed_currencies_split'|'mixed_currencies_blocked'|'mixed_currencies_per_bucket'  $code
     * @param  list<string>  $detectedCurrencies
     */
    public function __construct(
        public string $code,
        public string $message,
        public array $detectedCurrencies,
        public string $currencyColumn,
        public ?string $currencyFilterKey = null,
    ) {}

    /**
     * @return array{
     *     code: 'mixed_currencies_split'|'mixed_currencies_blocked'|'mixed_currencies_per_bucket',
     *     message: string,
     *     detected_currencies: list<string>,
     *     currency_column: string,
     *     currency_filter_key: string|null,
     * }
     */
    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'message' => $this->message,
            'detected_currencies' => $this->detectedCurrencies,
            'currency_column' => $this->currencyColumn,
            'currency_filter_key' => $this->currencyFilterKey,
        ];
    }
}
