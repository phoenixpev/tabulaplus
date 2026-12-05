<?php

declare(strict_types=1);

namespace Tabula\Components\Cells;

use BackedEnum;
use Illuminate\Http\Request;
use UnitEnum;

/**
 * Currency cell component ("tabula:money") supporting fixed or per-row dynamic currencies.
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 *
 * @extends NumberCell<TRow>
 */
class MoneyCell extends NumberCell
{
    protected string $currency = 'USD';

    protected ?string $currencyColumn = null;

    protected bool $inCents = true;

    public function component(): string
    {
        return 'tabula:money';
    }

    public function currency(string $currency): static
    {
        $this->currency = $currency;

        return $this;
    }

    public function currencyColumn(?string $column): static
    {
        $this->currencyColumn = $column;

        return $this;
    }

    public function inCents(bool $inCents = true): static
    {
        $this->inCents = $inCents;

        return $this;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function getCurrencyColumn(): ?string
    {
        return $this->currencyColumn;
    }

    public function isInCents(): bool
    {
        return $this->inCents;
    }

    /**
     * @return array{
     *     decimals: int,
     *     prefix: string|null,
     *     suffix: string|null,
     *     locale: string|null,
     *     currency: string,
     *     currency_column: string|null,
     *     in_cents: bool,
     * }
     */
    public function schemaProps(Request $request): array
    {
        return [
            ...parent::schemaProps($request),
            'currency' => $this->currency,
            'currency_column' => $this->currencyColumn,
            'in_cents' => $this->inCents,
        ];
    }

    /**
     * @return array{currency?: string}
     */
    public function rowProps(mixed $row, mixed $value, Request $request): array
    {
        if ($this->currencyColumn === null) {
            return [];
        }

        $currency = data_get($row, $this->currencyColumn);

        if ($currency instanceof BackedEnum) {
            $currency = (string) $currency->value;
        } elseif ($currency instanceof UnitEnum) {
            $currency = $currency->name;
        }

        return is_string($currency) && $currency !== ''
            ? ['currency' => $currency]
            : [];
    }
}
