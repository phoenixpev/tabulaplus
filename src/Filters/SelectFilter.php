<?php

declare(strict_types=1);

namespace Tabula\Filters;

use BackedEnum;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Tabula\Query\TableQueryContext;

/**
 * Single-value allowlisted select filter.
 *
 * @template TRow of Model = Model
 *
 * @extends Filter<TRow>
 */
class SelectFilter extends Filter
{
    /** @var array<int|string, mixed>|Closure|class-string<BackedEnum> */
    protected array|Closure|string $options = [];

    public function type(): string
    {
        return 'select';
    }

    /**
     * @param  array<int|string, mixed>|Closure|class-string<BackedEnum>  $options
     */
    public function options(array|Closure|string $options): static
    {
        $this->options = $options;

        return $this;
    }

    public function validationRules(Request $request): array
    {
        $values = array_column($this->normalizeOptions($this->options, $request), 'value');

        return [
            '' => ['nullable', 'string', Rule::in($values)],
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

        $scalar = (string) $value;

        $this->applyQualifiedColumn($query, static function (Builder $q, string $qualifiedColumn) use ($scalar): void {
            $q->where($qualifiedColumn, $scalar);
        });
    }

    public function toSchema(Request $request): array
    {
        return [
            ...parent::toSchema($request),
            'options' => $this->normalizeOptions($this->options, $request),
        ];
    }
}
