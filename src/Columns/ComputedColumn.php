<?php

declare(strict_types=1);

namespace Tabula\Columns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * SQL- or PHP-computed column supporting selectRaw() expressions and dependsOn() column selection.
 *
 * @template TRow of mixed = Model
 *
 * @extends Column<TRow>
 */
class ComputedColumn extends Column
{
    protected ?string $selectRaw = null;

    public function selectRaw(string $expression): static
    {
        $this->selectRaw = $expression;

        return $this;
    }

    /**
     * @param  list<string>|string  $columns
     */
    public function dependsOn(array|string $columns): static
    {
        $items = is_array($columns) ? $columns : [$columns];
        $this->selectColumns = array_values(array_unique(array_merge($this->selectColumns, $items)));

        return $this;
    }

    public function getSelectRaw(): ?string
    {
        return $this->selectRaw;
    }

    public function isSubqueryAlias(): bool
    {
        return $this->selectRaw !== null;
    }

    /**
     * @param  Builder<Model>  $query
     */
    public function applySelectRaw(Builder $query): void
    {
        if ($this->selectRaw === null) {
            return;
        }

        if ($query->getQuery()->columns === null) {
            $query->select([$query->getModel()->qualifyColumn('*')]);
        }

        $query->selectRaw($this->selectRaw);
    }
}
