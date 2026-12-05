<?php

declare(strict_types=1);

namespace Tabula\Filters;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Tabula\Columns\ExistsColumn;
use Tabula\Query\TableQueryContext;
use Tabula\Support\JsonPathSql;

/**
 * Boolean filter supporting custom true/false query callbacks and ExistsColumn relation targets.
 *
 * @template TRow of Model = Model
 *
 * @extends Filter<TRow>
 */
class BooleanFilter extends Filter
{
    protected ?Closure $trueQueryCallback = null;

    protected ?Closure $falseQueryCallback = null;

    public function type(): string
    {
        return 'boolean';
    }

    public function trueQuery(Closure $callback): static
    {
        $this->trueQueryCallback = $callback;

        return $this;
    }

    public function falseQuery(Closure $callback): static
    {
        $this->falseQueryCallback = $callback;

        return $this;
    }

    public function validationRules(Request $request): array
    {
        return [
            '' => ['nullable', 'boolean'],
        ];
    }

    public function apply(Builder $query, mixed $value, TableQueryContext $context): void
    {
        $bool = $this->normalizeBoolean($value);

        if ($bool === null) {
            return;
        }

        if ($this->queryCallback !== null) {
            ($this->queryCallback)($query, $bool, $context);

            return;
        }

        if ($bool && $this->trueQueryCallback !== null) {
            ($this->trueQueryCallback)($query, $context);

            return;
        }

        if (! $bool && $this->falseQueryCallback !== null) {
            ($this->falseQueryCallback)($query, $context);

            return;
        }

        $targetColumn = $this->findTargetColumn($context);

        if ($targetColumn instanceof ExistsColumn && $targetColumn->getRelationName() !== null) {
            $relation = $targetColumn->getRelationName();
            $constraint = $targetColumn->getRelationConstraint();

            if ($bool) {
                $query->whereHas($relation, $constraint);
            } else {
                $query->whereDoesntHave($relation, $constraint);
            }

            return;
        }

        if ($this->jsonPath !== null) {
            $query->where(JsonPathSql::expression($query, $this->jsonPath, 'boolean'), '=', $bool);

            return;
        }

        $this->applyQualifiedColumn($query, static function (Builder $q, string $qualifiedColumn) use ($bool): void {
            $q->where($qualifiedColumn, $bool);
        });
    }

    private function normalizeBoolean(mixed $value): ?bool
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value)) {
            return match ($value) {
                1 => true,
                0 => false,
                default => null,
            };
        }

        if (is_string($value)) {
            return match (strtolower($value)) {
                '1', 'true' => true,
                '0', 'false' => false,
                default => null,
            };
        }

        return null;
    }
}
