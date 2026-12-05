<?php

declare(strict_types=1);

namespace Tabula\Columns;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Traits\Macroable;
use Tabula\Components\CellComponent;
use Tabula\Components\Cells\TextCell;
use Tabula\Enums\Alignment;
use Tabula\Enums\NullsPosition;
use Tabula\Enums\PinPosition;
use Tabula\Enums\WrapMode;

/**
 * Base declarative table column definition and schema serializer.
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 */
class Column
{
    use Macroable;

    protected string $key;

    protected string $label;

    protected string $attribute;

    /** @var CellComponent<TRow> */
    protected CellComponent $component;

    protected ?Closure $valueResolver = null;

    /** @var list<string> */
    protected array $selectColumns = [];

    /** @var list<string> */
    protected array $eagerLoads = [];

    protected bool|Closure $sortable = false;

    protected ?NullsPosition $nulls = null;

    protected mixed $coalesce = null;

    protected bool $hasCoalesce = false;

    protected bool $isDefaultSort = false;

    protected string $defaultSortDirection = 'asc';

    protected int $defaultSortPriority = 0;

    protected bool|Closure $searchable = false;

    protected ?string $description = null;

    protected ?string $unit = null;

    protected bool $dynamic = false;

    protected Alignment $align = Alignment::Left;

    protected bool $toggleable = true;

    protected bool $hiddenByDefault = false;

    protected bool $pinnable = true;

    protected ?PinPosition $defaultPin = null;

    protected bool $resizable = true;

    protected WrapMode $wrap = WrapMode::Truncate;

    protected ?string $width = null;

    protected ?string $minWidth = null;

    protected ?string $maxWidth = null;

    protected bool|Closure $visible = true;

    /** @var array<string, mixed> */
    protected array $meta = [];

    final protected function __construct(string $key, ?string $label = null)
    {
        $this->key = $key;
        $this->label = $label ?? Str::headline($key);
        $this->attribute = $key;
        $this->component = TextCell::make();

        $this->setUp();
    }

    public static function make(string $key, ?string $label = null): static
    {
        return new static($key, $label);
    }

    protected function setUp(): void {}

    /**
     * @param  CellComponent<TRow>  $component
     */
    public function component(CellComponent $component): static
    {
        $this->component = $component;

        return $this;
    }

    public function attribute(string $column): static
    {
        $this->attribute = $column;

        return $this;
    }

    public function value(Closure $resolver): static
    {
        $this->valueResolver = $resolver;

        return $this;
    }

    /**
     * @param  list<string>  $columns
     */
    public function select(array $columns): static
    {
        $this->selectColumns = array_values($columns);

        return $this;
    }

    /**
     * @param  list<string>|string  $relations
     */
    public function with(array|string $relations): static
    {
        $this->eagerLoads = array_values(is_array($relations) ? $relations : [$relations]);

        return $this;
    }

    public function sortable(bool|Closure $sortable = true): static
    {
        $this->sortable = $sortable;

        return $this;
    }

    public function nulls(?NullsPosition $position): static
    {
        $this->nulls = $position;

        return $this;
    }

    public function coalesce(mixed $value): static
    {
        $this->coalesce = $value;
        $this->hasCoalesce = true;

        return $this;
    }

    public function defaultSort(string $direction = 'asc', int $priority = 0): static
    {
        $normalized = strtolower($direction);
        $this->isDefaultSort = true;
        $this->defaultSortDirection = $normalized === 'desc' ? 'desc' : 'asc';
        $this->defaultSortPriority = $priority;

        return $this;
    }

    public function searchable(bool|Closure $searchable = true): static
    {
        $this->searchable = $searchable;

        return $this;
    }

    public function description(?string $description): static
    {
        $this->description = $description;

        return $this;
    }

    public function unit(?string $unit): static
    {
        $this->unit = $unit;

        return $this;
    }

    public function dynamic(bool $dynamic = true): static
    {
        $this->dynamic = $dynamic;

        return $this;
    }

    public function align(Alignment $alignment): static
    {
        $this->align = $alignment;

        return $this;
    }

    public function alignLeft(): static
    {
        return $this->align(Alignment::Left);
    }

    public function alignCenter(): static
    {
        return $this->align(Alignment::Center);
    }

    public function alignRight(): static
    {
        return $this->align(Alignment::Right);
    }

    public function toggleable(bool $toggleable = true): static
    {
        $this->toggleable = $toggleable;

        return $this;
    }

    public function hiddenByDefault(bool $hidden = true): static
    {
        $this->hiddenByDefault = $hidden;

        return $this;
    }

    public function pinnable(bool $pinnable = true): static
    {
        $this->pinnable = $pinnable;

        return $this;
    }

    public function defaultPin(?PinPosition $pin): static
    {
        $this->defaultPin = $pin;

        return $this;
    }

    public function resizable(bool $resizable = true): static
    {
        $this->resizable = $resizable;

        return $this;
    }

    public function wrap(WrapMode $wrap): static
    {
        $this->wrap = $wrap;

        return $this;
    }

    public function width(?string $width, ?string $minWidth = null, ?string $maxWidth = null): static
    {
        $this->width = $width;
        $this->minWidth = $minWidth;
        $this->maxWidth = $maxWidth;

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

    public function getKey(): string
    {
        return $this->key;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getAttribute(): string
    {
        return $this->attribute;
    }

    /**
     * @return CellComponent<TRow>
     */
    public function getComponent(): CellComponent
    {
        return $this->component;
    }

    public function getValueResolver(): ?Closure
    {
        return $this->valueResolver;
    }

    /**
     * @return list<string>
     */
    public function getSelectColumns(): array
    {
        return $this->selectColumns;
    }

    /**
     * @return list<string>
     */
    public function getEagerLoads(): array
    {
        return $this->eagerLoads;
    }

    public function isSortable(): bool
    {
        return $this->sortable !== false;
    }

    public function getSortCallback(): ?Closure
    {
        return $this->sortable instanceof Closure ? $this->sortable : null;
    }

    public function getNullsPosition(): ?NullsPosition
    {
        return $this->nulls;
    }

    public function hasCoalesce(): bool
    {
        return $this->hasCoalesce;
    }

    public function getCoalesceValue(): mixed
    {
        return $this->coalesce;
    }

    public function hasDefaultSort(): bool
    {
        return $this->isDefaultSort;
    }

    public function getDefaultSortDirection(): string
    {
        return $this->defaultSortDirection;
    }

    public function getDefaultSortPriority(): int
    {
        return $this->defaultSortPriority;
    }

    public function isSearchable(): bool
    {
        return $this->searchable !== false;
    }

    public function getSearchCallback(): ?Closure
    {
        return $this->searchable instanceof Closure ? $this->searchable : null;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function getUnit(): ?string
    {
        return $this->unit;
    }

    public function isDynamic(): bool
    {
        return $this->dynamic;
    }

    public function getAlign(): Alignment
    {
        return $this->align;
    }

    public function isToggleable(): bool
    {
        return $this->toggleable;
    }

    public function isHiddenByDefault(): bool
    {
        return $this->hiddenByDefault;
    }

    public function isPinnable(): bool
    {
        return $this->pinnable;
    }

    public function getDefaultPin(): ?PinPosition
    {
        return $this->defaultPin;
    }

    public function isResizable(): bool
    {
        return $this->resizable;
    }

    public function getWrap(): WrapMode
    {
        return $this->wrap;
    }

    public function getWidth(): ?string
    {
        return $this->width;
    }

    public function getMinWidth(): ?string
    {
        return $this->minWidth;
    }

    public function getMaxWidth(): ?string
    {
        return $this->maxWidth;
    }

    public function isVisible(Request $request): bool
    {
        if ($this->visible instanceof Closure) {
            return (bool) ($this->visible)($request);
        }

        return $this->visible;
    }

    /**
     * @return array<string, mixed>
     */
    public function getMeta(): array
    {
        return $this->meta;
    }

    public function isSubqueryAlias(): bool
    {
        return false;
    }

    public function usesDotRelation(): bool
    {
        return str_contains($this->attribute, '.');
    }

    /**
     * @param  TRow  $row
     */
    public function extractValue(mixed $row): mixed
    {
        if ($this->valueResolver !== null) {
            return ($this->valueResolver)($row);
        }

        return data_get($row, $this->attribute);
    }

    /**
     * @return array{
     *     key: string,
     *     label: string,
     *     description: string|null,
     *     unit: string|null,
     *     dynamic: bool,
     *     align: string,
     *     sortable: bool,
     *     nulls: string|null,
     *     searchable: bool,
     *     toggleable: bool,
     *     hidden_by_default: bool,
     *     pinnable: bool,
     *     default_pin: string|null,
     *     resizable: bool,
     *     wrap: string,
     *     width: string|null,
     *     min_width: string|null,
     *     max_width: string|null,
     *     component: array{name: string, props: array<string, mixed>, interactions: list<mixed>},
     *     meta: array<string, mixed>,
     * }
     */
    public function toSchema(Request $request): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'description' => $this->description,
            'unit' => $this->unit,
            'dynamic' => $this->dynamic,
            'align' => $this->align->value,
            'sortable' => $this->isSortable(),
            'nulls' => $this->nulls?->value,
            'searchable' => $this->isSearchable(),
            'toggleable' => $this->toggleable,
            'hidden_by_default' => $this->hiddenByDefault,
            'pinnable' => $this->pinnable,
            'default_pin' => $this->defaultPin?->value,
            'resizable' => $this->resizable,
            'wrap' => $this->wrap->value,
            'width' => $this->width,
            'min_width' => $this->minWidth,
            'max_width' => $this->maxWidth,
            'component' => [
                'name' => $this->component->component(),
                'props' => $this->component->schemaProps($request),
                'interactions' => $this->component->interactions(),
            ],
            'meta' => $this->meta,
        ];
    }
}
