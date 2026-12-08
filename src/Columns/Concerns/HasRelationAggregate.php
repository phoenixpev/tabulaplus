<?php

declare(strict_types=1);

namespace Tabula\Columns\Concerns;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Shared relation-aggregate state and Eloquent query application for Count, Exists, and Sum columns.
 *
 * @internal
 */
trait HasRelationAggregate
{
    protected ?string $relationName = null;

    protected ?Closure $relationConstraint = null;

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

    public function isRelationAggregate(): bool
    {
        return true;
    }

    /**
     * @param  Builder<Model>  $query
     */
    public function applyAggregate(Builder $query): void
    {
        if (! $this->canApplyAggregate()) {
            return;
        }

        $method = $this->aggregateMethod();
        $alias = "{$this->relationName} as {$this->attribute}";
        $relationArg = $this->relationConstraint === null
            ? [$alias]
            : [$alias => $this->relationConstraint];

        $columnArg = $this->aggregateColumn();

        if ($columnArg !== null) {
            $query->{$method}($relationArg, $columnArg);

            return;
        }

        $query->{$method}($relationArg);
    }

    abstract protected function aggregateMethod(): string;

    protected function canApplyAggregate(): bool
    {
        return $this->relationName !== null;
    }

    protected function aggregateColumn(): ?string
    {
        return null;
    }

    protected function setRelationAggregate(string $relation, ?Closure $constraint = null): static
    {
        $this->relationName = $relation;
        $this->relationConstraint = $constraint;

        return $this;
    }
}
