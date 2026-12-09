<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Deterministic numeric amount constraint extracted from a triage prompt in PHP memory.
 */
final readonly class PromptAmountThreshold
{
    /**
     * @param  'gte'|'gt'|'lte'|'lt'  $operator
     */
    public function __construct(
        public string $operator,
        public float $amountMajor,
        public ?string $currencyHint = null,
    ) {}

    public function matches(float $majorAmount, ?string $currency = null): bool
    {
        if ($this->currencyHint !== null && $currency !== null && strtoupper($this->currencyHint) !== strtoupper($currency)) {
            return false;
        }

        return match ($this->operator) {
            'gte' => $majorAmount >= $this->amountMajor,
            'gt' => $majorAmount > $this->amountMajor,
            'lte' => $majorAmount <= $this->amountMajor,
            'lt' => $majorAmount < $this->amountMajor,
            default => false,
        };
    }

    /**
     * @return array{operator: 'gte'|'gt'|'lte'|'lt', amount_major: float, currency_hint: string|null}
     */
    public function toArray(): array
    {
        return [
            'operator' => $this->operator,
            'amount_major' => $this->amountMajor,
            'currency_hint' => $this->currencyHint,
        ];
    }
}
