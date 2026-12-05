<?php

declare(strict_types=1);

namespace Tabula\Filters;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Tabula\Query\TableQueryContext;

/**
 * SoftDeletes trashed-record visibility filter ('with' | 'only').
 *
 * @template TRow of Model = Model
 *
 * @extends Filter<TRow>
 */
class TrashedFilter extends Filter
{
    public function type(): string
    {
        return 'trashed';
    }

    public function validationRules(Request $request): array
    {
        return [
            '' => ['nullable', 'string', Rule::in(['with', 'only'])],
        ];
    }

    public function apply(Builder $query, mixed $value, TableQueryContext $context): void
    {
        if (! is_string($value) || $value === '') {
            return;
        }

        if ($this->queryCallback !== null) {
            ($this->queryCallback)($query, $value, $context);

            return;
        }

        if ($value === 'with' && $query->hasMacro('withTrashed')) {
            $query->withTrashed();

            return;
        }

        if ($value === 'only' && $query->hasMacro('onlyTrashed')) {
            $query->onlyTrashed();
        }
    }

    public function toSchema(Request $request): array
    {
        return [
            ...parent::toSchema($request),
            'options' => [
                ['value' => 'with', 'label' => trans('tabula::tabula.filters.with_trashed')],
                ['value' => 'only', 'label' => trans('tabula::tabula.filters.only_trashed')],
            ],
        ];
    }
}
