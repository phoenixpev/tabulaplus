<?php

declare(strict_types=1);

namespace Tabula\Columns;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Relation count column registering Eloquent withCount(["{$relation} as {$attribute}"]).
 *
 * @template TRow of Model = Model
 *
 * @extends NumberColumn<TRow>
 */
class CountColumn extends NumberColumn
{
    protected ?string $relationName = null;

    protected ?Closure $relationConstraint = null;

    public function relation(string $relation, ?Closure $constraint = null): static
    {
        $this->relationName = $relation;
        $this->relationConstraint = $constraint;

        return $this;
    }

    public function getRelationName(): ?string
    {
        return $this->relationName;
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
        if ($this->relationName === null) {
            return;
        }

        $alias = "{$this->relationName} as {$this->attribute}";

        if ($this->relationConstraint === null) {
            $query->withCount([$alias]);

            return;
        }

        $query->withCount([$alias => $this->relationConstraint]);
    }
}
