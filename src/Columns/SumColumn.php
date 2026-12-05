<?php

declare(strict_types=1);

namespace Tabula\Columns;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Tabula\Components\Cells\MoneyCell;
use Tabula\Components\Cells\NumberCell;

/**
 * Relation sum aggregate column registering Eloquent withSum(["{$relation} as {$attribute}"], $column).
 *
 * @template TRow of Model = Model
 *
 * @extends NumberColumn<TRow>
 */
class SumColumn extends NumberColumn
{
    protected ?string $relationName = null;

    protected ?string $sumColumn = null;

    protected ?Closure $relationConstraint = null;

    public function relation(string $relation, string $column, ?Closure $constraint = null): static
    {
        $this->relationName = $relation;
        $this->sumColumn = $column;
        $this->relationConstraint = $constraint;

        return $this;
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

    public function getRelationName(): ?string
    {
        return $this->relationName;
    }

    public function getSumColumn(): ?string
    {
        return $this->sumColumn;
    }

    public function getRelationConstraint(): ?Closure
    {
        return $this->relationConstraint;
    }

    public function isSubqueryAlias(): bool
    {
        return $this->relationName !== null;
    }

    /**
     * @param  Builder<Model>  $query
     */
    public function applyAggregate(Builder $query): void
    {
        if ($this->relationName === null || $this->sumColumn === null) {
            return;
        }

        $alias = "{$this->relationName} as {$this->attribute}";

        if ($this->relationConstraint === null) {
            $query->withSum([$alias], $this->sumColumn);

            return;
        }

        $query->withSum([$alias => $this->relationConstraint], $this->sumColumn);
    }
}
