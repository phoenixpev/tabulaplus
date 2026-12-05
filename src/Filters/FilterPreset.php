<?php

declare(strict_types=1);

namespace Tabula\Filters;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Traits\Macroable;
use Tabula\Query\TableQueryContext;

/**
 * Declarative composable filter preset chip applied cleanly with AND alongside standard filters.
 */
class FilterPreset
{
    use Macroable;

    protected string $key;

    protected string $label;

    protected ?string $icon = null;

    protected ?string $badge = null;

    protected ?Closure $queryCallback = null;

    protected ?Closure $matchesCallback = null;

    protected bool|Closure $authorize = true;

    final protected function __construct(string $key, ?string $label = null)
    {
        $this->key = $key;
        $this->label = $label ?? Str::headline($key);
    }

    public static function make(string $key, ?string $label = null): static
    {
        return new static($key, $label);
    }

    public function label(string $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function icon(?string $icon): static
    {
        $this->icon = $icon;

        return $this;
    }

    public function badge(?string $badge): static
    {
        $this->badge = $badge;

        return $this;
    }

    public function query(Closure $callback): static
    {
        $this->queryCallback = $callback;

        return $this;
    }

    /**
     * Optional in-memory row predicate used when running on CollectionDataSource / ScoutDataSource.
     */
    public function matches(Closure $predicate): static
    {
        $this->matchesCallback = $predicate;

        return $this;
    }

    public function authorize(bool|Closure $condition): static
    {
        $this->authorize = $condition;

        return $this;
    }

    public function isAuthorized(Request $request): bool
    {
        if (is_bool($this->authorize)) {
            return $this->authorize;
        }

        return (bool) ($this->authorize)($request);
    }

    public function apply(object $query, TableQueryContext $context): void
    {
        if ($this->queryCallback !== null) {
            ($this->queryCallback)($query, $context);
        }
    }

    public function matchesRow(mixed $row, TableQueryContext $context): bool
    {
        if ($this->matchesCallback !== null) {
            return (bool) ($this->matchesCallback)($row, $context);
        }

        return true;
    }

    public function getQueryCallback(): ?Closure
    {
        return $this->queryCallback;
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
     * @return array<string, mixed>
     */
    public function toSchema(): array
    {
        $schema = [
            'key' => $this->key,
            'label' => $this->label,
        ];

        if ($this->icon !== null) {
            $schema['icon'] = $this->icon;
        }

        if ($this->badge !== null) {
            $schema['badge'] = $this->badge;
        }

        return $schema;
    }
}
