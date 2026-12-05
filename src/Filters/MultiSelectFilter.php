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
 * Multi-value allowlisted filter applying whereIn().
 *
 * @template TRow of Model = Model
 *
 * @extends Filter<TRow>
 */
class MultiSelectFilter extends Filter
{
    /** @var array<int|string, mixed>|Closure|class-string<BackedEnum> */
    protected array|Closure|string $options = [];

    public function type(): string
    {
        return 'multi_select';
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
            '' => ['nullable', 'array'],
            '*' => ['string', Rule::in($values)],
        ];
    }

    public function apply(Builder $query, mixed $value, TableQueryContext $context): void
    {
        if (! is_array($value) || $value === []) {
            return;
        }

        $values = array_values(array_map(
            static fn (mixed $item): string => (string) $item,
            array_filter($value, static fn (mixed $item): bool => $item !== null && $item !== ''),
        ));

        if ($values === []) {
            return;
        }

        if ($this->queryCallback !== null) {
            ($this->queryCallback)($query, $values, $context);

            return;
        }

        $this->applyQualifiedColumn($query, static function (Builder $q, string $qualifiedColumn) use ($values): void {
            $q->whereIn($qualifiedColumn, $values);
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
