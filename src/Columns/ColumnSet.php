<?php

declare(strict_types=1);

namespace Tabula\Columns;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Lightweight named column preset allowing users to swap visible columns without resetting filters or sorting.
 */
class ColumnSet
{
    protected string $label;

    /** @var list<string> */
    protected array $columns = [];

    protected bool|Closure $visible = true;

    /**
     * @param  list<string>  $columns
     */
    final protected function __construct(
        protected readonly string $key,
        ?string $label = null,
        array $columns = [],
    ) {
        $this->label = $label ?? Str::headline($key);
        $this->columns = array_values(array_unique(array_map('strval', $columns)));
    }

    /**
     * @param  list<string>  $columns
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
     * @param  list<string>  $columns
     */
    public function columns(array $columns): static
    {
        $this->columns = array_values(array_unique(array_map('strval', $columns)));

        return $this;
    }

    public function visible(bool|Closure $condition): static
    {
        $this->visible = $condition;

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

    /**
     * @return list<string>
     */
    public function getColumns(): array
    {
        return $this->columns;
    }

    public function isVisible(Request $request): bool
    {
        if ($this->visible instanceof Closure) {
            return (bool) ($this->visible)($request);
        }

        return $this->visible;
    }

    /**
     * @param  list<string>|null  $visibleColumnKeys
     * @return array{key: string, label: string, columns: list<string>}
     */
    public function toSchema(?array $visibleColumnKeys = null): array
    {
        $columns = $this->columns;

        if ($visibleColumnKeys !== null) {
            $columns = array_values(array_filter(
                $columns,
                static fn (string $key): bool => in_array($key, $visibleColumnKeys, true),
            ));
        }

        return [
            'key' => $this->key,
            'label' => $this->label,
            'columns' => $columns,
        ];
    }
}
