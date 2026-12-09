<?php

declare(strict_types=1);

namespace Tabula\Filters;

use BackedEnum;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Tabula\AbstractTable;
use Tabula\Query\TableQueryContext;
use Tabula\Support\JsonPathSql;

/**
 * Single-value or multi-value allowlisted select filter with optional async, query-derived, and cascading options.
 *
 * @template TRow of Model = Model
 *
 * @extends Filter<TRow>
 */
class SelectFilter extends Filter
{
    /** @var array<int|string, mixed>|Closure|class-string<BackedEnum> */
    protected array|Closure|string $options = [];

    protected bool $searchable = false;

    protected bool $multiple = false;

    protected bool $jsonArray = false;

    protected bool $optionsFromQuery = false;

    protected ?string $optionsFromQueryLabelColumn = null;

    protected ?string $optionsFromQueryValueColumn = null;

    protected ?Closure $asyncBaseQuery = null;

    protected ?Closure $asyncSearchUsing = null;

    protected string $asyncValueKey = 'id';

    protected string $asyncLabelKey = 'name';

    public function type(): string
    {
        return $this->multiple ? 'multi_select' : 'select';
    }

    /**
     * @param  array<int|string, mixed>|Closure|class-string<BackedEnum>  $options
     */
    public function options(array|Closure|string $options): static
    {
        $this->options = $options;

        return $this;
    }

    public function searchable(bool $searchable = true): static
    {
        $this->searchable = $searchable;

        return $this;
    }

    public function multiple(bool $enabled = true): static
    {
        $this->multiple = $enabled;

        return $this;
    }

    public function jsonArray(bool $enabled = true): static
    {
        $this->jsonArray = $enabled;

        return $this;
    }

    public function optionsFromQuery(?string $labelColumn = null, ?string $valueColumn = null): static
    {
        $this->optionsFromQuery = true;
        $this->optionsFromQueryLabelColumn = $labelColumn;
        $this->optionsFromQueryValueColumn = $valueColumn;

        return $this;
    }

    public function asyncOptions(
        Closure $baseQuery,
        ?Closure $searchUsing = null,
        string $valueKey = 'id',
        string $labelKey = 'name',
    ): static {
        $this->asyncBaseQuery = $baseQuery;
        $this->asyncSearchUsing = $searchUsing;
        $this->asyncValueKey = $valueKey;
        $this->asyncLabelKey = $labelKey;

        return $this;
    }

    public function isSearchable(): bool
    {
        return $this->searchable;
    }

    public function isMultiple(): bool
    {
        return $this->multiple;
    }

    public function isJsonArray(): bool
    {
        return $this->jsonArray;
    }

    public function isAsync(): bool
    {
        return $this->asyncBaseQuery !== null || $this->optionsFromQuery;
    }

    public function supportsOptionsEndpoint(): bool
    {
        return $this->isAsync() || $this->searchable;
    }

    /**
     * @param  array<string, mixed>  $depends
     * @return array{options: list<array{value: string, label: string}>, has_more: bool}
     */
    public function fetchOptions(
        AbstractTable $table,
        Request $request,
        string $search = '',
        int $page = 1,
        int $perPage = 25,
        array $depends = [],
    ): array {
        $customDs = $table->dataSource();

        if ($customDs !== null && $this->asyncBaseQuery === null && $this->optionsFromQuery) {
            return $this->isMissingRequiredParent($depends)
                ? ['options' => [], 'has_more' => false]
                : DataSourceOptionResolver::fetch($customDs, $table, $this, $this->optionsFromQueryValueColumn, $request, $search, $page, $perPage, $depends);
        }

        return $this->queryFilterOptions(
            table: $table,
            request: $request,
            search: $search,
            page: $page,
            perPage: $perPage,
            depends: $depends,
            asyncBaseQuery: $this->asyncBaseQuery,
            asyncSearchUsing: $this->asyncSearchUsing,
            asyncValueKey: $this->asyncValueKey,
            asyncLabelKey: $this->asyncLabelKey,
            optionsFromQuery: $this->optionsFromQuery,
            optionsLabelColumn: $this->optionsFromQueryLabelColumn,
            optionsValueColumn: $this->optionsFromQueryValueColumn,
            staticOptions: $this->options,
        );
    }

    /**
     * @param  list<string|int>  $selectedValues
     * @param  AbstractTable<mixed>|null  $table
     * @param  array<string, mixed>  $allFilterValues
     * @return list<array{value: string, label: string}>
     */
    public function resolveSelected(
        array $selectedValues,
        Request $request,
        ?AbstractTable $table = null,
        array $allFilterValues = [],
    ): array {
        $customDs = $table?->dataSource();

        if ($customDs !== null && $this->asyncBaseQuery === null && $this->optionsFromQuery) {
            return $this->isMissingRequiredParent($allFilterValues)
                ? []
                : DataSourceOptionResolver::resolveSelected($customDs, $table, $this, $this->optionsFromQueryValueColumn, $selectedValues, $request, $allFilterValues);
        }

        return $this->resolveSelectedOptions(
            selectedValues: $selectedValues,
            request: $request,
            table: $table,
            allFilterValues: $allFilterValues,
            asyncBaseQuery: $this->asyncBaseQuery,
            asyncValueKey: $this->asyncValueKey,
            asyncLabelKey: $this->asyncLabelKey,
            optionsFromQuery: $this->optionsFromQuery,
            optionsLabelColumn: $this->optionsFromQueryLabelColumn,
            optionsValueColumn: $this->optionsFromQueryValueColumn,
            staticOptions: $this->options,
        );
    }

    public function validationRules(Request $request): array
    {
        if ($this->isAsync()) {
            return $this->multiple
                ? [
                    '' => ['nullable', 'array'],
                    '*' => ['string', 'max:255'],
                ]
                : [
                    '' => ['nullable', 'string', 'max:255'],
                ];
        }

        $values = array_column($this->normalizeOptions($this->options, $request), 'value');

        if ($this->multiple) {
            return [
                '' => ['nullable', 'array'],
                '*' => ['string', Rule::in($values)],
            ];
        }

        return [
            '' => ['nullable', 'string', Rule::in($values)],
        ];
    }

    public function validationRulesForTable(AbstractTable $table, Request $request, array $allFilterValues = []): array
    {
        if (! $this->isAsync()) {
            $rules = $this->validationRules($request);

            if ($this->disabledWhenParentEmpty && $this->dependsOn !== null) {
                $rules[''][] = function (string $attribute, mixed $value, Closure $fail) use ($allFilterValues): void {
                    if (! $this->isEmptyFilterValue($value) && $this->isMissingRequiredParent($allFilterValues)) {
                        $fail("Filter [{$this->key}] requires [{$this->dependsOn}] to be selected first.");
                    }
                };
            }

            return $rules;
        }

        if ($this->multiple) {
            return [
                '' => [
                    'nullable',
                    'array',
                    function (string $attribute, mixed $value, Closure $fail) use ($table, $request, $allFilterValues): void {
                        if (! is_array($value) || $value === []) {
                            return;
                        }

                        $normalized = array_values(array_unique(array_filter(
                            array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : '', $value),
                            static fn (string $v): bool => $v !== '',
                        )));

                        if ($normalized === []) {
                            return;
                        }

                        $resolved = $this->resolveSelected($normalized, $request, $table, $allFilterValues);

                        if (count($resolved) < count($normalized)) {
                            $fail("One or more selected values for {$this->key} are invalid.");
                        }
                    },
                ],
                '*' => ['string', 'max:255'],
            ];
        }

        return [
            '' => [
                'bail',
                'nullable',
                'string',
                'max:255',
                function (string $attribute, mixed $value, Closure $fail) use ($table, $request, $allFilterValues): void {
                    if (! is_string($value) || $value === '') {
                        return;
                    }

                    $resolved = $this->resolveSelected([$value], $request, $table, $allFilterValues);

                    if ($resolved === []) {
                        $fail("The selected {$this->key} is invalid.");
                    }
                },
            ],
        ];
    }

    public function apply(Builder $query, mixed $value, TableQueryContext $context): void
    {
        if ($this->multiple) {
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

            if ($this->jsonPath !== null) {
                if ($this->jsonArray) {
                    JsonPathSql::applyArrayContainment($query, $this->jsonPath, $values);

                    return;
                }

                $query->whereIn(JsonPathSql::expression($query, $this->jsonPath), $values);

                return;
            }

            $this->applyQualifiedColumn($query, static function (Builder $q, string $qualifiedColumn) use ($values): void {
                $q->whereIn($qualifiedColumn, $values);
            });

            return;
        }

        if ($value === null || $value === '') {
            return;
        }

        if ($this->queryCallback !== null) {
            ($this->queryCallback)($query, $value, $context);

            return;
        }

        $scalar = (string) $value;

        if ($this->jsonPath !== null) {
            $query->where(JsonPathSql::expression($query, $this->jsonPath), '=', $scalar);

            return;
        }

        $this->applyQualifiedColumn($query, static function (Builder $q, string $qualifiedColumn) use ($scalar): void {
            $q->where($qualifiedColumn, $scalar);
        });
    }

    public function toSchema(Request $request): array
    {
        return [
            ...parent::toSchema($request),
            'searchable' => $this->searchable,
            'async' => $this->isAsync(),
            'multiple' => $this->multiple,
            'options' => $this->isAsync() ? [] : $this->normalizeOptions($this->options, $request),
        ];
    }
}
