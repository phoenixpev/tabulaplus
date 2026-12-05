<?php

declare(strict_types=1);

namespace Tabula\Filters;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Tabula\Query\TableQueryContext;

/**
 * Relationship existence and count threshold filter ('has' | 'doesnt_have' | {op, count}).
 *
 * @template TRow of Model = Model
 *
 * @extends Filter<TRow>
 */
class HasRelationFilter extends Filter
{
    protected string $relationName = '';

    protected ?Closure $constraint = null;

    protected bool $allowCount = true;

    protected function setUp(): void
    {
        $this->relationName = $this->key;
    }

    public function type(): string
    {
        return 'has_relation';
    }

    public function relation(string $relation): static
    {
        $this->relationName = $relation;

        return $this;
    }

    public function constraint(Closure $constraint): static
    {
        $this->constraint = $constraint;

        return $this;
    }

    public function allowCount(bool $allow = true): static
    {
        $this->allowCount = $allow;

        return $this;
    }

    public function validationRules(Request $request): array
    {
        $allowCount = $this->allowCount;

        return [
            '' => [
                'nullable',
                static function (string $attribute, mixed $value, Closure $fail) use ($allowCount): void {
                    if ($value === null || $value === '') {
                        return;
                    }

                    if (is_string($value)) {
                        if (! in_array($value, ['has', 'doesnt_have'], true)) {
                            $fail('The selected relation filter value is invalid.');
                        }

                        return;
                    }

                    if (! $allowCount || ! is_array($value)) {
                        $fail('The selected relation filter value is invalid.');

                        return;
                    }

                    $op = $value['op'] ?? null;
                    $count = $value['count'] ?? null;

                    if (! is_string($op) || ! in_array($op, ['gte', 'lte', 'eq'], true)) {
                        $fail('The relation filter operator must be gte, lte, or eq.');

                        return;
                    }

                    if (filter_var($count, FILTER_VALIDATE_INT) === false || (int) $count < 0) {
                        $fail('The relation filter count must be a non-negative integer.');
                    }
                },
            ],
        ];
    }

    public function apply(Builder $query, mixed $value, TableQueryContext $context): void
    {
        if ($value === null || $value === '') {
            return;
        }

        if ($this->queryCallback !== null) {
            ($this->queryCallback)($query, $value, $context);

            return;
        }

        if ($value === 'has') {
            $query->whereHas($this->relationName, $this->constraint);

            return;
        }

        if ($value === 'doesnt_have') {
            $query->whereDoesntHave($this->relationName, $this->constraint);

            return;
        }

        if (is_array($value) && $this->allowCount) {
            $opMap = [
                'gte' => '>=',
                'lte' => '<=',
                'eq' => '=',
            ];

            $op = $value['op'] ?? null;
            $count = $value['count'] ?? null;

            if (is_string($op) && isset($opMap[$op]) && is_numeric($count)) {
                $query->has($this->relationName, $opMap[$op], max(0, (int) $count), 'and', $this->constraint);
            }
        }
    }

    public function toSchema(Request $request): array
    {
        return [
            ...parent::toSchema($request),
            'relation' => $this->relationName,
            'allow_count' => $this->allowCount,
        ];
    }
}
