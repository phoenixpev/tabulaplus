<?php

declare(strict_types=1);

namespace Tabula\Views;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tabula\Formatting\ConditionalFormattingRule;
use Tabula\Sorting\SortClause;

/**
 * Code-defined immutable preset view merged ahead of user saved views.
 */
class PresetView
{
    protected string $label;

    protected ?string $group = null;

    /** @var array<string, mixed> */
    protected array $filters = [];

    protected ?string $search = null;

    /** @var list<array{column: string, direction: string}> */
    protected array $sort = [];

    protected ?int $perPage = null;

    protected ?string $tab = null;

    /** @var list<string> */
    protected array $filterPresets = [];

    protected ?string $groupBy = null;

    protected ?string $mode = null;

    /** @var list<string>|null */
    protected ?array $visibleColumns = null;

    /** @var list<string>|null */
    protected ?array $columnOrder = null;

    /** @var array{left: list<string>, right: list<string>}|null */
    protected ?array $pinnedColumns = null;

    /** @var array<string, int|float> */
    protected array $widths = [];

    protected bool $isPinned = false;

    protected bool $isDefault = false;

    protected bool|Closure $authorize = true;

    /** @var list<array<string, mixed>> */
    protected array $formattingRules = [];

    final protected function __construct(
        protected readonly string $key,
        ?string $label = null,
    ) {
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

    public function group(?string $group): static
    {
        $this->group = $group;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function filters(array $filters): static
    {
        $this->filters = $filters;

        return $this;
    }

    public function search(?string $search): static
    {
        $this->search = $search;

        return $this;
    }

    /**
     * @param  list<SortClause|array{column: string, direction?: string}>  $sort
     */
    public function sort(array $sort): static
    {
        $normalized = [];

        foreach ($sort as $entry) {
            if ($entry instanceof SortClause) {
                $normalized[] = $entry->toArray();
            } elseif (is_array($entry) && is_string($entry['column'] ?? null)) {
                $dir = strtolower((string) ($entry['direction'] ?? 'asc'));
                $normalized[] = [
                    'column' => $entry['column'],
                    'direction' => $dir === 'desc' ? 'desc' : 'asc',
                ];
            }
        }

        $this->sort = $normalized;

        return $this;
    }

    public function perPage(?int $perPage): static
    {
        $this->perPage = $perPage;

        return $this;
    }

    public function tab(?string $tab): static
    {
        $this->tab = $tab;

        return $this;
    }

    /**
     * @param  list<string>  $presets
     */
    public function filterPresets(array $presets): static
    {
        $this->filterPresets = array_values(array_map('strval', $presets));

        return $this;
    }

    public function groupBy(?string $groupBy): static
    {
        $this->groupBy = $groupBy;

        return $this;
    }

    public function mode(?string $mode): static
    {
        $this->mode = $mode;

        return $this;
    }

    /**
     * @param  list<string>  $columns
     */
    public function visibleColumns(array $columns): static
    {
        $this->visibleColumns = array_values(array_map('strval', $columns));

        return $this;
    }

    /**
     * @param  list<string>  $order
     */
    public function columnOrder(array $order): static
    {
        $this->columnOrder = array_values(array_map('strval', $order));

        return $this;
    }

    /**
     * @param  list<string>  $left
     * @param  list<string>  $right
     */
    public function pinnedColumns(array $left = [], array $right = []): static
    {
        $this->pinnedColumns = [
            'left' => array_values(array_map('strval', $left)),
            'right' => array_values(array_map('strval', $right)),
        ];

        return $this;
    }

    /**
     * @param  array<string, int|float>  $widths
     */
    public function widths(array $widths): static
    {
        $this->widths = $widths;

        return $this;
    }

    public function pinned(bool $pinned = true): static
    {
        $this->isPinned = $pinned;

        return $this;
    }

    public function default(bool $default = true): static
    {
        $this->isDefault = $default;

        return $this;
    }

    public function authorize(bool|Closure $condition): static
    {
        $this->authorize = $condition;

        return $this;
    }

    /**
     * @param  list<ConditionalFormattingRule|array<string, mixed>>  $rules
     */
    public function formattingRules(array $rules): static
    {
        $normalized = [];

        foreach ($rules as $rule) {
            if ($rule instanceof ConditionalFormattingRule) {
                $normalized[] = $rule->toArray();
            } elseif (is_array($rule)) {
                $normalized[] = $rule;
            }
        }

        $this->formattingRules = $normalized;

        return $this;
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function getId(): string
    {
        return str_starts_with($this->key, 'preset:') ? $this->key : "preset:{$this->key}";
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function isDefault(): bool
    {
        return $this->isDefault;
    }

    public function isAuthorized(Request $request): bool
    {
        if ($this->authorize instanceof Closure) {
            return (bool) ($this->authorize)($request);
        }

        return $this->authorize;
    }

    public function toSavedViewData(int $schemaVersion = 1): SavedViewData
    {
        $state = [];

        if ($this->filters !== []) {
            $state['filters'] = $this->filters;
        }

        if ($this->search !== null) {
            $state['search'] = $this->search;
        }

        if ($this->sort !== []) {
            $state['sort'] = $this->sort;
        }

        if ($this->perPage !== null) {
            $state['per_page'] = $this->perPage;
        }

        if ($this->tab !== null) {
            $state['tab'] = $this->tab;
        }

        if ($this->filterPresets !== []) {
            $state['filter_presets'] = $this->filterPresets;
        }

        if ($this->groupBy !== null) {
            $state['group_by'] = $this->groupBy;
        }

        if ($this->mode !== null) {
            $state['mode'] = $this->mode;
        }

        $columns = [];

        if ($this->visibleColumns !== null) {
            $columns['visible'] = $this->visibleColumns;

            if ($this->columnOrder === null) {
                $columns['order'] = $this->visibleColumns;
            }
        }

        if ($this->columnOrder !== null) {
            $columns['order'] = $this->columnOrder;
        }

        if ($this->pinnedColumns !== null) {
            $columns['pinned'] = $this->pinnedColumns;
        }

        if ($this->widths !== []) {
            $columns['widths'] = $this->widths;
        }

        if ($columns !== []) {
            $state['columns'] = $columns;
        }

        if ($this->formattingRules !== []) {
            $state['formatting_rules'] = $this->formattingRules;
        }

        return new SavedViewData(
            id: $this->getId(),
            name: $this->label,
            group: $this->group,
            isPreset: true,
            isShared: true,
            isLocked: false,
            isPinned: $this->isPinned,
            isDefault: $this->isDefault,
            canEdit: false,
            state: $state,
            schemaVersion: $schemaVersion,
        );
    }
}
