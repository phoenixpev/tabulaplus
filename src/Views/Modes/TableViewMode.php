<?php

declare(strict_types=1);

namespace Tabula\Views\Modes;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Traits\Macroable;
use Tabula\AbstractTable;
use Tabula\Query\TableQueryContext;
use Tabula\TableConfig;

/**
 * Base class for extensible table layout view modes (Table, List, Split, Grid, Kanban, Calendar, Timeline, Map, Custom).
 */
abstract class TableViewMode
{
    use Macroable;

    protected bool $isDefault = false;

    protected bool|Closure $authorize = true;

    protected ?string $customLabel = null;

    protected ?string $customIcon = null;

    abstract public function key(): string;

    /**
     * @return string
     */
    abstract public function label();

    /**
     * @return string
     */
    abstract public function component();

    /**
     * @return string|null
     */
    public function icon()
    {
        return $this->customIcon;
    }

    public function default(bool $default = true): static
    {
        $this->isDefault = $default;

        return $this;
    }

    public function isDefault(): bool
    {
        return $this->isDefault;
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

    public function withLabel(?string $label): static
    {
        $this->customLabel = $label;

        return $this;
    }

    public function withIcon(?string $icon): static
    {
        $this->customIcon = $icon;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function schemaProps(Request $request): array
    {
        return [];
    }

    public function modifyQuery(TableQueryContext $context): void {}

    public function isDatePaginated(): bool
    {
        return false;
    }

    public function defaultSortColumn(): ?string
    {
        return null;
    }

    public function defaultSortDirection(): string
    {
        return 'asc';
    }

    public function getDefaultDatePeriod(): string
    {
        return 'month';
    }

    /**
     * @param  AbstractTable<mixed>|null  $table
     * @return array{
     *     key: string,
     *     label: string,
     *     icon: string|null,
     *     component: string,
     *     default: bool,
     *     props: array<string, mixed>,
     * }
     */
    public function toSchema(
        Request $request,
        bool $isDefault,
        ?AbstractTable $table = null,
        ?TableConfig $config = null,
    ): array {
        $resolvedLabel = $this->customLabel ?? $this->label();
        $resolvedIcon = $this->customIcon ?? $this->icon();
        $props = ($this instanceof KanbanView || $this instanceof CalendarView)
            ? $this->schemaProps($request, $table, $config)
            : $this->schemaProps($request);

        return [
            'key' => $this->key(),
            'label' => is_string($resolvedLabel) ? $resolvedLabel : $this->key(),
            'icon' => is_string($resolvedIcon) ? $resolvedIcon : null,
            'component' => (string) $this->component(),
            'default' => $isDefault,
            'props' => $props,
        ];
    }
}
