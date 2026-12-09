<?php

declare(strict_types=1);

namespace Tabula\Filters;

use BackedEnum;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Tabula\Query\TableQueryContext;
use Tabula\Support\JsonPathSql;

/**
 * Custom callback filter with explicit input type, validation rules, and query closure.
 *
 * @template TRow of Model = Model
 *
 * @extends Filter<TRow>
 */
class CallbackFilter extends Filter
{
    protected string $inputType = 'text';

    /** @var array<int|string, mixed>|Closure */
    protected array|Closure $customRules = [];

    /** @var array<int|string, mixed>|Closure|class-string<BackedEnum>|null */
    protected array|Closure|string|null $options = null;

    public function type(): string
    {
        return 'callback';
    }

    public function inputType(string $inputType): static
    {
        $this->inputType = $inputType;

        return $this;
    }

    public function getInputType(): string
    {
        return $this->inputType;
    }

    /**
     * @param  array<int|string, mixed>|Closure  $rules
     */
    public function rules(array|Closure $rules): static
    {
        $this->customRules = $rules;

        return $this;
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
        $resolved = $this->customRules instanceof Closure
            ? ($this->customRules)($request)
            : $this->customRules;

        if (! is_array($resolved) || $resolved === []) {
            return ['' => ['nullable']];
        }

        if (array_is_list($resolved)) {
            return ['' => $resolved];
        }

        $normalized = [];

        foreach ($resolved as $subKey => $rules) {
            $normalized[(string) $subKey] = is_array($rules) ? $rules : [$rules];
        }

        return $normalized;
    }

    public function apply(Builder $query, mixed $value, TableQueryContext $context): void
    {
        if ($value === null || $value === '' || $value === []) {
            return;
        }

        if ($this->queryCallback !== null) {
            ($this->queryCallback)($query, $value, $context);

            return;
        }

        if ($this->jsonPath !== null && $this->inputType === 'text' && is_scalar($value) && trim((string) $value) !== '') {
            JsonPathSql::applyTextLike($query, $this->jsonPath, trim((string) $value));
        }
    }

    public function toSchema(Request $request): array
    {
        $schema = [
            ...parent::toSchema($request),
            'input_type' => $this->inputType,
        ];

        if ($this->options !== null) {
            $schema['options'] = $this->normalizeOptions($this->options, $request);
        }

        return $schema;
    }
}
