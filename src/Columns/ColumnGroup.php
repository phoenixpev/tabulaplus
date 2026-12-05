<?php

declare(strict_types=1);

namespace Tabula\Columns;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tabula\Enums\Alignment;

/**
 * Multi-level thead column header group wrapping leaf Columns while keeping visibility, pinning, and sorting on leaf columns.
 */
class ColumnGroup
{
    protected string $label;

    /** @var list<Column<mixed>|ColumnGroup> */
    protected array $columns = [];

    protected ?Alignment $align = null;

    protected bool|Closure $visible = true;

    /** @var array<string, mixed> */
    protected array $meta = [];

    /**
     * @param  list<Column<mixed>|ColumnGroup>  $columns
     */
    final protected function __construct(
        protected readonly string $key,
        ?string $label = null,
        array $columns = [],
    ) {
        $this->label = $label ?? Str::headline($key);
        $this->columns = array_values($columns);
    }

    /**
     * @param  list<Column<mixed>|ColumnGroup>  $columns
     */
    public static function make(string $key, ?string $label = null, array $columns = []): static
    {
        return new static($key, $label, $columns);
    }

    public function label(string $label): static
    {
        $this->label = $label;

        return $this;
    }

    /**
     * @param  list<Column<mixed>|ColumnGroup>  $columns
     */
    public function columns(array $columns): static
    {
        $this->columns = array_values($columns);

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

    public function getAlign(): ?Alignment
    {
        return $this->align;
    }

    /**
     * @return array<string, mixed>
     */
    public function getMeta(): array
    {
        return $this->meta;
    }

    public function isVisible(Request $request): bool
    {
        if ($this->visible instanceof Closure) {
            return (bool) ($this->visible)($request);
        }

        return $this->visible;
    }

    /**
     * Flatten all leaf Columns contained inside this group (respecting nested group visibility).
     *
     * @return list<Column<mixed>>
     */
    public function flattenColumns(?Request $request = null): array
    {
        $resolvedRequest = $request ?? Request::create('/');

        if (! $this->isVisible($resolvedRequest)) {
            return [];
        }

        $leaves = [];

        foreach ($this->columns as $item) {
            if ($item instanceof self) {
                foreach ($item->flattenColumns($resolvedRequest) as $leaf) {
                    $leaves[] = $leaf;
                }
            } elseif ($item instanceof Column) {
                $leaves[] = $item;
            }
        }

        return $leaves;
    }

    /**
     * @return list<string>
     */
    public function getLeafKeys(?Request $request = null): array
    {
        return array_map(
            static fn (Column $column): string => $column->getKey(),
            $this->flattenColumns($request),
        );
    }

    /**
     * @param  list<string>|null  $visibleColumnKeys
     * @return array{
     *     key: string,
     *     label: string,
     *     columns: list<string>,
     *     align?: string,
     *     meta?: array<string, mixed>,
     * }|null
     */
    public function toSchema(?array $visibleColumnKeys = null, ?Request $request = null): ?array
    {
        $keys = $this->getLeafKeys($request);

        if ($visibleColumnKeys !== null) {
            $keys = array_values(array_filter(
                $keys,
                static fn (string $colKey): bool => in_array($colKey, $visibleColumnKeys, true),
            ));
        }

        if ($keys === []) {
            return null;
        }

        $schema = [
            'key' => $this->key,
            'label' => $this->label,
            'columns' => $keys,
        ];

        if ($this->align !== null) {
            $schema['align'] = $this->align->value;
        }

        if ($this->meta !== []) {
            $schema['meta'] = $this->meta;
        }

        return $schema;
    }
}
