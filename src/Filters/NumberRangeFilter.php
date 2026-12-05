<?php

declare(strict_types=1);

namespace Tabula\Filters;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Expression;
use Illuminate\Http\Request;
use Tabula\Columns\CountColumn;
use Tabula\Columns\SumColumn;
use Tabula\Query\TableQueryContext;
use Tabula\Support\JsonPathSql;

/**
 * Numeric range filter supporting multiplier scaling and CountColumn/SumColumn relation aggregate targets.
 *
 * @template TRow of Model = Model
 *
 * @extends Filter<TRow>
 */
class NumberRangeFilter extends Filter
{
    protected int|float $multiplier = 1;

    protected int|float|null $min = null;

    protected int|float|null $max = null;

    protected int|float|null $step = null;

    public function type(): string
    {
        return 'number_range';
    }

    public function multiplier(int|float $factor = 1): static
    {
        $this->multiplier = $factor;

        return $this;
    }

    public function getMultiplier(): int|float
    {
        return $this->multiplier;
    }

    public function min(int|float|null $min): static
    {
        $this->min = $min;

        return $this;
    }

    public function max(int|float|null $max): static
    {
        $this->max = $max;

        return $this;
    }

    public function step(int|float|null $step): static
    {
        $this->step = $step;

        return $this;
    }

    public function validationRules(Request $request): array
    {
        $minRules = ['nullable', 'numeric'];
        $maxRules = ['nullable', 'numeric'];

        if ($this->min !== null) {
            $minRules[] = "min:{$this->min}";
            $maxRules[] = "min:{$this->min}";
        }

        if ($this->max !== null) {
            $minRules[] = "max:{$this->max}";
            $maxRules[] = "max:{$this->max}";
        }

        return [
            '' => [
                'nullable',
                'array',
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_array($value)) {
                        return;
                    }

                    $min = $value['min'] ?? null;
                    $max = $value['max'] ?? null;

                    if (is_numeric($min) && is_numeric($max) && (float) $max < (float) $min) {
                        $fail('The maximum value must be greater than or equal to the minimum value.');
                    }
                },
            ],
            'min' => $minRules,
            'max' => $maxRules,
        ];
    }

    public function apply(Builder $query, mixed $value, TableQueryContext $context): void
    {
        if (! is_array($value) || $value === []) {
            return;
        }

        $rawMin = $value['min'] ?? null;
        $rawMax = $value['max'] ?? null;

        $scaledMin = is_numeric($rawMin) ? $this->scaleBound((float) $rawMin) : null;
        $scaledMax = is_numeric($rawMax) ? $this->scaleBound((float) $rawMax) : null;

        if ($scaledMin === null && $scaledMax === null) {
            return;
        }

        if ($this->queryCallback !== null) {
            $callbackValue = $this->multiplier == 1
                ? $value
                : ['min' => $scaledMin, 'max' => $scaledMax];

            ($this->queryCallback)($query, $callbackValue, $context);

            return;
        }

        $targetColumn = $this->findTargetColumn($context);

        if ($targetColumn instanceof CountColumn && $targetColumn->getRelationName() !== null) {
            $relation = $targetColumn->getRelationName();
            $constraint = $targetColumn->getRelationConstraint();

            if ($scaledMin !== null) {
                $query->has($relation, '>=', (int) ceil((float) $scaledMin), 'and', $constraint);
            }

            if ($scaledMax !== null) {
                $query->has($relation, '<=', (int) floor((float) $scaledMax), 'and', $constraint);
            }

            return;
        }

        if ($targetColumn instanceof SumColumn && $targetColumn->getRelationName() !== null && $targetColumn->getSumColumn() !== null) {
            $this->applySumAggregateRange(
                $query,
                $targetColumn->getRelationName(),
                $targetColumn->getSumColumn(),
                $targetColumn->getRelationConstraint(),
                $scaledMin,
                $scaledMax,
            );

            return;
        }

        if ($this->jsonPath !== null) {
            $expr = JsonPathSql::expression($query, $this->jsonPath, 'numeric');

            if ($scaledMin !== null) {
                $query->where($expr, '>=', $scaledMin);
            }

            if ($scaledMax !== null) {
                $query->where($expr, '<=', $scaledMax);
            }

            return;
        }

        $this->applyQualifiedColumn($query, static function (Builder $q, string $qualifiedColumn) use ($scaledMin, $scaledMax): void {
            if ($scaledMin !== null) {
                $q->where($qualifiedColumn, '>=', $scaledMin);
            }

            if ($scaledMax !== null) {
                $q->where($qualifiedColumn, '<=', $scaledMax);
            }
        });
    }

    public function toSchema(Request $request): array
    {
        return [
            ...parent::toSchema($request),
            'min' => $this->min,
            'max' => $this->max,
            'step' => $this->step,
        ];
    }

    private function scaleBound(float $bound): int|float
    {
        $scaled = round($bound * $this->multiplier, 6);

        if (fmod($scaled, 1.0) === 0.0) {
            return (int) $scaled;
        }

        return $scaled;
    }

    /**
     * @param  Builder<TRow>  $query
     */
    private function applySumAggregateRange(
        Builder $query,
        string $relationName,
        string $sumColumn,
        ?Closure $constraint,
        int|float|null $scaledMin,
        int|float|null $scaledMax,
    ): void {
        $relation = Relation::noConstraints(static fn (): Relation => $query->getModel()->{$relationName}());
        $grammar = $query->getQuery()->getGrammar();

        $hashedColumn = str_contains($sumColumn, '.')
            ? $sumColumn
            : ($query->getQuery()->from === $relation->getQuery()->getQuery()->from
                ? $relation->getRelationCountHash(false).'.'.$sumColumn
                : $relation->getRelated()->qualifyColumn($sumColumn));

        $wrappedColumn = $grammar->wrap($hashedColumn);

        $subQuery = $relation->getRelationExistenceQuery(
            $relation->getRelated()->newQueryWithoutRelationships(),
            $query,
            new Expression(sprintf('COALESCE(SUM(%s), 0)', $wrappedColumn)),
        )->setBindings([], 'select');

        if ($constraint !== null) {
            $subQuery->callScope($constraint);
        }

        $baseSub = $subQuery->mergeConstraintsFrom($relation->getQuery())->toBase();
        $baseSub->orders = null;
        $baseSub->setBindings([], 'order');

        if (count($baseSub->columns) > 1) {
            $baseSub->columns = [$baseSub->columns[0]];
        }

        if ($scaledMin !== null) {
            $query->where(clone $baseSub, '>=', $scaledMin);
        }

        if ($scaledMax !== null) {
            $query->where(clone $baseSub, '<=', $scaledMax);
        }
    }
}
