<?php

declare(strict_types=1);

namespace Tabula\Query;

use BackedEnum;
use DateTimeInterface;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Model;
use Tabula\Sorting\SortClause;
use UnitEnum;

/**
 * Immutable request-scoped pre-fill directives across query state, preloaded rows, row selection, quick-create, and draft cell edits.
 */
final readonly class TablePrefill
{
    /**
     * @param  array<string, mixed>  $filters
     * @param  list<array{column: string, direction: 'asc'|'desc'}>  $sort
     * @param  list<string>  $filterPresets
     * @param  iterable<mixed>|LengthAwarePaginator<int, mixed>|Paginator<int, mixed>|CursorPaginator<int, mixed>|null  $rows
     * @param  list<mixed>  $selectedRows
     * @param  array<string, mixed>  $quickCreateValues
     * @param  list<array{row: mixed, column: string, value: mixed, interaction?: string}>  $draftEdits
     */
    public function __construct(
        public array $filters = [],
        public ?string $search = null,
        public array $sort = [],
        public ?string $tab = null,
        public ?int $page = null,
        public ?int $perPage = null,
        public ?string $view = null,
        public ?string $mode = null,
        public ?string $groupBy = null,
        public array $filterPresets = [],
        public iterable|LengthAwarePaginator|Paginator|CursorPaginator|null $rows = null,
        public ?int $rowsTotal = null,
        public array $selectedRows = [],
        public array $quickCreateValues = [],
        public array $draftEdits = [],
    ) {}

    public static function make(): self
    {
        return new self;
    }

    public function isEmpty(): bool
    {
        return $this->filters === []
            && $this->search === null
            && $this->sort === []
            && $this->tab === null
            && $this->page === null
            && $this->perPage === null
            && $this->view === null
            && $this->mode === null
            && $this->groupBy === null
            && $this->filterPresets === []
            && $this->rows === null
            && $this->rowsTotal === null
            && $this->selectedRows === []
            && $this->quickCreateValues === []
            && $this->draftEdits === [];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function withFilters(array $filters): self
    {
        return new self(
            filters: $filters,
            search: $this->search,
            sort: $this->sort,
            tab: $this->tab,
            page: $this->page,
            perPage: $this->perPage,
            view: $this->view,
            mode: $this->mode,
            groupBy: $this->groupBy,
            filterPresets: $this->filterPresets,
            rows: $this->rows,
            rowsTotal: $this->rowsTotal,
            selectedRows: $this->selectedRows,
            quickCreateValues: $this->quickCreateValues,
            draftEdits: $this->draftEdits,
        );
    }

    public function withSearch(?string $search): self
    {
        return new self(
            filters: $this->filters,
            search: $search,
            sort: $this->sort,
            tab: $this->tab,
            page: $this->page,
            perPage: $this->perPage,
            view: $this->view,
            mode: $this->mode,
            groupBy: $this->groupBy,
            filterPresets: $this->filterPresets,
            rows: $this->rows,
            rowsTotal: $this->rowsTotal,
            selectedRows: $this->selectedRows,
            quickCreateValues: $this->quickCreateValues,
            draftEdits: $this->draftEdits,
        );
    }

    /**
     * @param  string|array<int|string, mixed>  $sort
     */
    public function withSort(string|array $sort, string $direction = 'asc'): self
    {
        return new self(
            filters: $this->filters,
            search: $this->search,
            sort: self::normalizeSort($sort, $direction),
            tab: $this->tab,
            page: $this->page,
            perPage: $this->perPage,
            view: $this->view,
            mode: $this->mode,
            groupBy: $this->groupBy,
            filterPresets: $this->filterPresets,
            rows: $this->rows,
            rowsTotal: $this->rowsTotal,
            selectedRows: $this->selectedRows,
            quickCreateValues: $this->quickCreateValues,
            draftEdits: $this->draftEdits,
        );
    }

    public function withTab(?string $tab): self
    {
        return new self(
            filters: $this->filters,
            search: $this->search,
            sort: $this->sort,
            tab: $tab,
            page: $this->page,
            perPage: $this->perPage,
            view: $this->view,
            mode: $this->mode,
            groupBy: $this->groupBy,
            filterPresets: $this->filterPresets,
            rows: $this->rows,
            rowsTotal: $this->rowsTotal,
            selectedRows: $this->selectedRows,
            quickCreateValues: $this->quickCreateValues,
            draftEdits: $this->draftEdits,
        );
    }

    public function withPage(?int $page): self
    {
        return new self(
            filters: $this->filters,
            search: $this->search,
            sort: $this->sort,
            tab: $this->tab,
            page: $page,
            perPage: $this->perPage,
            view: $this->view,
            mode: $this->mode,
            groupBy: $this->groupBy,
            filterPresets: $this->filterPresets,
            rows: $this->rows,
            rowsTotal: $this->rowsTotal,
            selectedRows: $this->selectedRows,
            quickCreateValues: $this->quickCreateValues,
            draftEdits: $this->draftEdits,
        );
    }

    public function withPerPage(?int $perPage): self
    {
        return new self(
            filters: $this->filters,
            search: $this->search,
            sort: $this->sort,
            tab: $this->tab,
            page: $this->page,
            perPage: $perPage,
            view: $this->view,
            mode: $this->mode,
            groupBy: $this->groupBy,
            filterPresets: $this->filterPresets,
            rows: $this->rows,
            rowsTotal: $this->rowsTotal,
            selectedRows: $this->selectedRows,
            quickCreateValues: $this->quickCreateValues,
            draftEdits: $this->draftEdits,
        );
    }

    public function withView(?string $view): self
    {
        return new self(
            filters: $this->filters,
            search: $this->search,
            sort: $this->sort,
            tab: $this->tab,
            page: $this->page,
            perPage: $this->perPage,
            view: $view,
            mode: $this->mode,
            groupBy: $this->groupBy,
            filterPresets: $this->filterPresets,
            rows: $this->rows,
            rowsTotal: $this->rowsTotal,
            selectedRows: $this->selectedRows,
            quickCreateValues: $this->quickCreateValues,
            draftEdits: $this->draftEdits,
        );
    }

    public function withMode(?string $mode): self
    {
        return new self(
            filters: $this->filters,
            search: $this->search,
            sort: $this->sort,
            tab: $this->tab,
            page: $this->page,
            perPage: $this->perPage,
            view: $this->view,
            mode: $mode,
            groupBy: $this->groupBy,
            filterPresets: $this->filterPresets,
            rows: $this->rows,
            rowsTotal: $this->rowsTotal,
            selectedRows: $this->selectedRows,
            quickCreateValues: $this->quickCreateValues,
            draftEdits: $this->draftEdits,
        );
    }

    public function withGroupBy(?string $groupBy): self
    {
        return new self(
            filters: $this->filters,
            search: $this->search,
            sort: $this->sort,
            tab: $this->tab,
            page: $this->page,
            perPage: $this->perPage,
            view: $this->view,
            mode: $this->mode,
            groupBy: $groupBy,
            filterPresets: $this->filterPresets,
            rows: $this->rows,
            rowsTotal: $this->rowsTotal,
            selectedRows: $this->selectedRows,
            quickCreateValues: $this->quickCreateValues,
            draftEdits: $this->draftEdits,
        );
    }

    /**
     * @param  list<string>  $presets
     */
    public function withFilterPresets(array $presets): self
    {
        return new self(
            filters: $this->filters,
            search: $this->search,
            sort: $this->sort,
            tab: $this->tab,
            page: $this->page,
            perPage: $this->perPage,
            view: $this->view,
            mode: $this->mode,
            groupBy: $this->groupBy,
            filterPresets: self::normalizePresetList($presets),
            rows: $this->rows,
            rowsTotal: $this->rowsTotal,
            selectedRows: $this->selectedRows,
            quickCreateValues: $this->quickCreateValues,
            draftEdits: $this->draftEdits,
        );
    }

    /**
     * @param  array<string, mixed>  $state
     */
    public function withQueryState(array $state): self
    {
        $filters = $this->filters;
        $search = $this->search;
        $sort = $this->sort;
        $tab = $this->tab;
        $page = $this->page;
        $perPage = $this->perPage;
        $view = $this->view;
        $mode = $this->mode;
        $groupBy = $this->groupBy;
        $filterPresets = $this->filterPresets;

        if (array_key_exists('filters', $state) && is_array($state['filters'])) {
            /** @var array<string, mixed> $filtersInput */
            $filtersInput = $state['filters'];
            $filters = $filtersInput;
        }

        if (array_key_exists('search', $state)) {
            $search = $state['search'] === null ? null : (string) $state['search'];
        }

        if (array_key_exists('sort', $state)) {
            if ($state['sort'] === null) {
                $sort = [];
            } elseif (is_string($state['sort']) || is_array($state['sort'])) {
                $direction = is_string($state['direction'] ?? null) ? $state['direction'] : 'asc';
                $sort = self::normalizeSort($state['sort'], $direction);
            }
        }

        if (array_key_exists('tab', $state)) {
            $tab = $state['tab'] === null ? null : (string) $state['tab'];
        }

        if (array_key_exists('page', $state)) {
            $page = $state['page'] === null
                ? null
                : (is_numeric($state['page']) ? (int) $state['page'] : null);
        }

        if (array_key_exists('per_page', $state) || array_key_exists('perPage', $state)) {
            $rawPerPage = array_key_exists('per_page', $state) ? $state['per_page'] : $state['perPage'];
            $perPage = $rawPerPage === null
                ? null
                : (is_numeric($rawPerPage) ? (int) $rawPerPage : null);
        }

        if (array_key_exists('view', $state)) {
            $view = $state['view'] === null ? null : (string) $state['view'];
        }

        if (array_key_exists('mode', $state)) {
            $mode = $state['mode'] === null ? null : (string) $state['mode'];
        }

        if (array_key_exists('group_by', $state) || array_key_exists('groupBy', $state)) {
            $rawGroupBy = array_key_exists('group_by', $state) ? $state['group_by'] : $state['groupBy'];
            $groupBy = $rawGroupBy === null ? null : (string) $rawGroupBy;
        }

        if (array_key_exists('filter_presets', $state) || array_key_exists('filterPresets', $state) || array_key_exists('presets', $state)) {
            $rawPresets = array_key_exists('filter_presets', $state)
                ? $state['filter_presets']
                : (array_key_exists('filterPresets', $state) ? $state['filterPresets'] : $state['presets']);

            if ($rawPresets === null) {
                $filterPresets = [];
            } elseif (is_string($rawPresets)) {
                $filterPresets = self::normalizePresetList(explode(',', $rawPresets));
            } elseif (is_array($rawPresets)) {
                $filterPresets = self::normalizePresetList($rawPresets);
            }
        }

        return new self(
            filters: $filters,
            search: $search,
            sort: $sort,
            tab: $tab,
            page: $page,
            perPage: $perPage,
            view: $view,
            mode: $mode,
            groupBy: $groupBy,
            filterPresets: $filterPresets,
            rows: $this->rows,
            rowsTotal: $this->rowsTotal,
            selectedRows: $this->selectedRows,
            quickCreateValues: $this->quickCreateValues,
            draftEdits: $this->draftEdits,
        );
    }

    /**
     * @param  iterable<mixed>|LengthAwarePaginator<int, mixed>|Paginator<int, mixed>|CursorPaginator<int, mixed>|null  $rows
     */
    public function withRows(
        iterable|LengthAwarePaginator|Paginator|CursorPaginator|null $rows,
        ?int $total = null,
    ): self {
        return new self(
            filters: $this->filters,
            search: $this->search,
            sort: $this->sort,
            tab: $this->tab,
            page: $this->page,
            perPage: $this->perPage,
            view: $this->view,
            mode: $this->mode,
            groupBy: $this->groupBy,
            filterPresets: $this->filterPresets,
            rows: $rows,
            rowsTotal: $rows === null ? null : $total,
            selectedRows: $this->selectedRows,
            quickCreateValues: $this->quickCreateValues,
            draftEdits: $this->draftEdits,
        );
    }

    /**
     * @param  iterable<mixed>  $rowsOrIds
     */
    public function withSelectedRows(iterable $rowsOrIds): self
    {
        $items = [];

        foreach ($rowsOrIds as $item) {
            $items[] = $item;
        }

        return new self(
            filters: $this->filters,
            search: $this->search,
            sort: $this->sort,
            tab: $this->tab,
            page: $this->page,
            perPage: $this->perPage,
            view: $this->view,
            mode: $this->mode,
            groupBy: $this->groupBy,
            filterPresets: $this->filterPresets,
            rows: $this->rows,
            rowsTotal: $this->rowsTotal,
            selectedRows: $items,
            quickCreateValues: $this->quickCreateValues,
            draftEdits: $this->draftEdits,
        );
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function withQuickCreateValues(array $values): self
    {
        return new self(
            filters: $this->filters,
            search: $this->search,
            sort: $this->sort,
            tab: $this->tab,
            page: $this->page,
            perPage: $this->perPage,
            view: $this->view,
            mode: $this->mode,
            groupBy: $this->groupBy,
            filterPresets: $this->filterPresets,
            rows: $this->rows,
            rowsTotal: $this->rowsTotal,
            selectedRows: $this->selectedRows,
            quickCreateValues: $values,
            draftEdits: $this->draftEdits,
        );
    }

    /**
     * @param  array<mixed>  $drafts
     */
    public function withDraftEdits(array $drafts): self
    {
        return new self(
            filters: $this->filters,
            search: $this->search,
            sort: $this->sort,
            tab: $this->tab,
            page: $this->page,
            perPage: $this->perPage,
            view: $this->view,
            mode: $this->mode,
            groupBy: $this->groupBy,
            filterPresets: $this->filterPresets,
            rows: $this->rows,
            rowsTotal: $this->rowsTotal,
            selectedRows: $this->selectedRows,
            quickCreateValues: $this->quickCreateValues,
            draftEdits: self::normalizeDraftEdits($drafts),
        );
    }

    public function merge(self $override): self
    {
        if ($override->isEmpty()) {
            return $this;
        }

        if ($this->isEmpty()) {
            return $override;
        }

        $filters = $this->filters;

        foreach ($override->filters as $key => $value) {
            $filters[$key] = $value;
        }

        $quickCreateValues = $this->quickCreateValues;

        foreach ($override->quickCreateValues as $key => $value) {
            $quickCreateValues[$key] = $value;
        }

        $rows = $override->rows !== null ? $override->rows : $this->rows;
        $rowsTotal = $override->rows !== null
            ? $override->rowsTotal
            : ($override->rowsTotal ?? $this->rowsTotal);

        return new self(
            filters: $filters,
            search: $override->search ?? $this->search,
            sort: $override->sort !== [] ? $override->sort : $this->sort,
            tab: $override->tab ?? $this->tab,
            page: $override->page ?? $this->page,
            perPage: $override->perPage ?? $this->perPage,
            view: $override->view ?? $this->view,
            mode: $override->mode ?? $this->mode,
            groupBy: $override->groupBy ?? $this->groupBy,
            filterPresets: $override->filterPresets !== [] ? $override->filterPresets : $this->filterPresets,
            rows: $rows,
            rowsTotal: $rowsTotal,
            selectedRows: $override->selectedRows !== [] ? $override->selectedRows : $this->selectedRows,
            quickCreateValues: $quickCreateValues,
            draftEdits: $override->draftEdits !== [] ? $override->draftEdits : $this->draftEdits,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toQueryInput(): array
    {
        $input = [];

        if ($this->filters !== []) {
            $input['filters'] = $this->filters;
        }

        if ($this->search !== null) {
            $input['search'] = $this->search;
        }

        if ($this->sort !== []) {
            $input['sort'] = $this->sort;
        }

        if ($this->tab !== null) {
            $input['tab'] = $this->tab;
        }

        if ($this->page !== null) {
            $input['page'] = $this->page;
        }

        if ($this->perPage !== null) {
            $input['per_page'] = $this->perPage;
        }

        if ($this->view !== null) {
            $input['view'] = $this->view;
        }

        if ($this->mode !== null) {
            $input['mode'] = $this->mode;
        }

        if ($this->groupBy !== null) {
            $input['group_by'] = $this->groupBy;
        }

        if ($this->filterPresets !== []) {
            $input['filter_presets'] = $this->filterPresets;
        }

        return $input;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function cacheFingerprint(): ?array
    {
        if ($this->isEmpty()) {
            return null;
        }

        $selected = array_map(
            static fn (mixed $item): mixed => self::normalizeForFingerprint($item),
            $this->selectedRows,
        );

        $drafts = array_map(
            static function (array $draft): array {
                $entry = [
                    'row' => self::normalizeForFingerprint($draft['row']),
                    'column' => $draft['column'],
                    'value' => self::normalizeForFingerprint($draft['value']),
                ];

                if (isset($draft['interaction'])) {
                    $entry['interaction'] = $draft['interaction'];
                }

                return $entry;
            },
            $this->draftEdits,
        );

        return [
            'filters' => self::normalizeForFingerprint($this->filters),
            'search' => $this->search,
            'sort' => $this->sort,
            'tab' => $this->tab,
            'page' => $this->page,
            'per_page' => $this->perPage,
            'view' => $this->view,
            'mode' => $this->mode,
            'group_by' => $this->groupBy,
            'filter_presets' => $this->filterPresets,
            'rows_prefilled' => $this->rows !== null,
            'rows_total' => $this->rowsTotal,
            'selected_rows' => $selected,
            'quick_create_values' => self::normalizeForFingerprint($this->quickCreateValues),
            'draft_edits' => $drafts,
        ];
    }

    /**
     * @param  string|array<int|string, mixed>  $sort
     * @return list<array{column: string, direction: 'asc'|'desc'}>
     */
    private static function normalizeSort(string|array $sort, string $direction = 'asc'): array
    {
        $defaultDir = strtolower($direction) === 'desc' ? 'desc' : 'asc';

        if (is_string($sort)) {
            $col = trim($sort);

            return $col === '' ? [] : [['column' => $col, 'direction' => $defaultDir]];
        }

        if (array_key_exists('column', $sort) && is_string($sort['column'])) {
            $col = trim($sort['column']);

            if ($col === '') {
                return [];
            }

            $dir = is_string($sort['direction'] ?? null)
                ? (strtolower($sort['direction']) === 'desc' ? 'desc' : 'asc')
                : $defaultDir;

            return [['column' => $col, 'direction' => $dir]];
        }

        $normalized = [];

        foreach ($sort as $key => $entry) {
            if ($entry instanceof SortClause) {
                $col = trim($entry->column);

                if ($col !== '') {
                    $normalized[] = [
                        'column' => $col,
                        'direction' => $entry->direction === 'desc' ? 'desc' : 'asc',
                    ];
                }

                continue;
            }

            if (is_array($entry)) {
                $col = $entry['column'] ?? null;

                if (! is_string($col) || trim($col) === '') {
                    continue;
                }

                $dir = is_string($entry['direction'] ?? null)
                    ? (strtolower($entry['direction']) === 'desc' ? 'desc' : 'asc')
                    : $defaultDir;

                $normalized[] = [
                    'column' => trim($col),
                    'direction' => $dir,
                ];

                continue;
            }

            if (is_string($key) && trim($key) !== '' && is_string($entry)) {
                $normalized[] = [
                    'column' => trim($key),
                    'direction' => strtolower($entry) === 'desc' ? 'desc' : 'asc',
                ];

                continue;
            }

            if (is_int($key) && is_string($entry) && trim($entry) !== '') {
                $normalized[] = [
                    'column' => trim($entry),
                    'direction' => $defaultDir,
                ];
            }
        }

        return $normalized;
    }

    /**
     * @param  array<mixed>  $presets
     * @return list<string>
     */
    private static function normalizePresetList(array $presets): array
    {
        $normalized = [];

        foreach ($presets as $preset) {
            if (! is_scalar($preset)) {
                continue;
            }

            $str = trim((string) $preset);

            if ($str !== '') {
                $normalized[] = $str;
            }
        }

        return array_values(array_unique($normalized));
    }

    /**
     * @param  array<mixed>  $drafts
     * @return list<array{row: mixed, column: string, value: mixed, interaction?: string}>
     */
    private static function normalizeDraftEdits(array $drafts): array
    {
        if (
            array_key_exists('row', $drafts)
            && array_key_exists('column', $drafts)
            && is_string($drafts['column'])
            && array_key_exists('value', $drafts)
        ) {
            $single = [
                'row' => $drafts['row'],
                'column' => $drafts['column'],
                'value' => $drafts['value'],
            ];

            if (isset($drafts['interaction']) && is_string($drafts['interaction']) && $drafts['interaction'] !== '') {
                $single['interaction'] = $drafts['interaction'];
            }

            return [$single];
        }

        $normalized = [];

        foreach ($drafts as $rowOrIndex => $entry) {
            if (
                is_int($rowOrIndex)
                && is_array($entry)
                && array_key_exists('row', $entry)
                && array_key_exists('column', $entry)
                && is_string($entry['column'])
                && array_key_exists('value', $entry)
            ) {
                $item = [
                    'row' => $entry['row'],
                    'column' => $entry['column'],
                    'value' => $entry['value'],
                ];

                if (isset($entry['interaction']) && is_string($entry['interaction']) && $entry['interaction'] !== '') {
                    $item['interaction'] = $entry['interaction'];
                }

                $normalized[] = $item;

                continue;
            }

            if (! is_array($entry)) {
                continue;
            }

            foreach ($entry as $column => $value) {
                if (! is_string($column) || $column === '') {
                    continue;
                }

                $normalized[] = [
                    'row' => $rowOrIndex,
                    'column' => $column,
                    'value' => $value,
                ];
            }
        }

        return $normalized;
    }

    private static function normalizeForFingerprint(mixed $value): mixed
    {
        if ($value instanceof Model) {
            return [$value::class, $value->getKey()];
        }

        if ($value instanceof BackedEnum) {
            return [$value::class, $value->value];
        }

        if ($value instanceof UnitEnum) {
            return [$value::class, $value->name];
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format(DateTimeInterface::ATOM);
        }

        if (is_array($value)) {
            $out = [];

            foreach ($value as $k => $v) {
                $out[$k] = self::normalizeForFingerprint($v);
            }

            return $out;
        }

        if (is_object($value)) {
            return $value::class.':'.spl_object_id($value);
        }

        return $value;
    }
}
