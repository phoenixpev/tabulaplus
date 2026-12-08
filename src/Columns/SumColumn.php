<?php

declare(strict_types=1);

namespace Tabula\Columns;

use Closure;
use Tabula\Columns\Concerns\HasRelationAggregate;
use Tabula\Components\Cells\MoneyCell;
use Tabula\Components\Cells\NumberCell;

/**
 * Relation sum aggregate column registering Eloquent withSum(["{$relation} as {$attribute}"], $column).
 *
 * @template TRow of \Illuminate\Database\Eloquent\Model = \Illuminate\Database\Eloquent\Model
 *
 * @extends NumberColumn<TRow>
 */
class SumColumn extends NumberColumn
{
    use HasRelationAggregate;

    protected ?string $sumColumn = null;

    public function relation(string $relation, string $column, ?Closure $constraint = null): static
    {
        $this->sumColumn = $column;

        return $this->setRelationAggregate($relation, $constraint);
    }

    public function money(string $currency = 'USD', bool $inCents = true, ?string $currencyColumn = null): static
    {
        $locale = $this->component instanceof NumberCell ? $this->component->getLocale() : null;

        $this->component = MoneyCell::make()
            ->currency($currency)
            ->inCents($inCents)
            ->currencyColumn($currencyColumn)
            ->locale($locale);

        return $this;
    }

    public function getSumColumn(): ?string
    {
        return $this->sumColumn;
    }

    protected function aggregateMethod(): string
    {
        return 'withSum';
    }

    protected function canApplyAggregate(): bool
    {
        return $this->relationName !== null && $this->sumColumn !== null;
    }

    protected function aggregateColumn(): ?string
    {
        return $this->sumColumn;
    }
}
