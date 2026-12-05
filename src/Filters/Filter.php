<?php

declare(strict_types=1);

namespace Tabula\Filters;

use BackedEnum;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Traits\Macroable;
use Tabula\Columns\Column;
use Tabula\Query\TableQueryContext;

/**
 * Base declarative filter definition deriving UI schema, validation rules, and query clauses.
 *
 * @template TRow of Model = Model
 */
abstract class Filter
{
    use Macroable;

    protected string $key;

    protected string $label;

    protected string $column;

    protected ?Closure $queryCallback = null;

    protected mixed $default = null;

    protected ?string $placeholder = null;

    protected bool|Closure $visible = true;

    /** @var array<string, mixed> */
    protected array $meta = [];

    final protected function __construct(string $key, ?string $label = null)
    {
        $this->key = $key;
        $this->label = $label ?? Str::headline($key);
        $this->column = $key;

        $this->setUp();
    }

    public static function make(string $key, ?string $label = null): static
    {
        return new static($key, $label);
    }

    protected function setUp(): void {}

    public function column(string $column): static
    {
        $this->column = $column;

        return $this;
    }

    public function query(Closure $callback): static
    {
        $this->queryCallback = $callback;

        return $this;
    }

    public function default(mixed $value): static
    {
        $this->default = $value;

        return $this;
    }

    public function placeholder(?string $placeholder): static
    {
        $this->placeholder = $placeholder;

        return $this;
    }

    public function visible(bool|Closure $condition): static
    {
        $this->visible = $condition;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    public function meta(array $meta): static
    {
        $this->meta = $meta;

        return $this;
    }

    abstract public function type(): string;

    /**
     * Validation rule map relative to this filter's key ('' represents the filter key itself).
     *
     * @return array<string, list<mixed>>
     */
    abstract public function validationRules(Request $request): array;

    /**
     * @param  Builder<TRow>  $query
     */
    abstract public function apply(Builder $query, mixed $value, TableQueryContext $context): void;

    public function isVisible(Request $request): bool
    {
        if ($this->visible instanceof Closure) {
            return (bool) ($this->visible)($request);
        }

        return $this->visible;
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getColumn(): string
    {
        return $this->column;
    }

    public function getDefault(): mixed
    {
        return $this->default;
    }

    public function getPlaceholder(): ?string
    {
        return $this->placeholder;
    }

    /**
     * @return array<string, mixed>
     */
    public function getMeta(): array
    {
        return $this->meta;
    }

    /**
     * @return array<string, mixed>
     */
    public function toSchema(Request $request): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'type' => $this->type(),
            'placeholder' => $this->placeholder,
            'default' => $this->default,
            'meta' => $this->meta,
        ];
    }

    protected function usesDotRelation(): bool
    {
        return str_contains($this->column, '.');
    }

    /**
     * @return array{0: string, 1: string}
     */
    protected function splitDotRelation(): array
    {
        $pos = (int) strrpos($this->column, '.');

        return [
            substr($this->column, 0, $pos),
            substr($this->column, $pos + 1),
        ];
    }

    /**
     * @param  Builder<TRow>  $query
     * @param  Closure(Builder<Model>, string): void  $callback
     */
    protected function applyQualifiedColumn(Builder $query, Closure $callback): void
    {
        if ($this->usesDotRelation()) {
            [$relation, $column] = $this->splitDotRelation();

            $query->whereHas($relation, static function (Builder $relationQuery) use ($callback, $column): void {
                $callback($relationQuery, $relationQuery->getModel()->qualifyColumn($column));
            });

            return;
        }

        $callback($query, $query->getModel()->qualifyColumn($this->column));
    }

    /**
     * @return Column<mixed>|null
     */
    protected function findTargetColumn(TableQueryContext $context): ?Column
    {
        foreach ($context->visibleColumns as $column) {
            if ($column->getKey() === $this->column || $column->getAttribute() === $this->column) {
                return $column;
            }
        }

        return null;
    }

    /**
     * @param  array<int|string, mixed>|Closure|class-string<BackedEnum>  $source
     * @return list<array{value: string, label: string}>
     */
    protected function normalizeOptions(array|Closure|string $source, Request $request): array
    {
        if ($source instanceof Closure) {
            $source = $source($request);
        }

        if (is_string($source) && enum_exists($source) && is_subclass_of($source, BackedEnum::class)) {
            $items = [];

            foreach ($source::cases() as $case) {
                $items[] = [
                    'value' => (string) $case->value,
                    'label' => method_exists($case, 'label')
                        ? (string) $case->label()
                        : Str::headline($case->name),
                ];
            }

            return $items;
        }

        if (! is_array($source)) {
            return [];
        }

        $items = [];

        foreach ($source as $key => $entry) {
            if (is_array($entry) && array_key_exists('value', $entry)) {
                $items[] = [
                    'value' => (string) $entry['value'],
                    'label' => (string) ($entry['label'] ?? $entry['value']),
                ];

                continue;
            }

            $items[] = [
                'value' => (string) $key,
                'label' => is_scalar($entry) ? (string) $entry : (string) $key,
            ];
        }

        return $items;
    }
}
