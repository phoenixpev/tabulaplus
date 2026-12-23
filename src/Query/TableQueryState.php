<?php

declare(strict_types=1);

namespace Tabula\Query;

use Tabula\Sorting\SortClause;

/**
 * Canonical, immutable query state shared across HTTP GET, Inertia hydration, and backend operations.
 */
final readonly class TableQueryState
{
    /**
     * @param  list<SortClause>  $sort
     * @param  array<string, mixed>  $filters
     * @param  list<string>  $filterPresets
     * @param  array<string, mixed>  $viewOptions
     */
    public function __construct(
        public int $page = 1,
        public ?string $cursor = null,
        public int $perPage = 10,
        public array $sort = [],
        public string $search = '',
        public array $filters = [],
        public ?string $tab = null,
        public array $filterPresets = [],
        public ?string $groupBy = null,
        public ?string $view = null,
        public string $mode = 'table',
        public string $now = '',
        public string $timezone = 'UTC',
        public ?string $dateStart = null,
        public ?string $dateEnd = null,
        public ?string $datePeriod = null,
        public ?int $rangeOffset = null,
        public ?int $rangeLimit = null,
        public array $viewOptions = [],
        public ?string $compare = null,
        public ?string $compareStart = null,
        public ?string $compareEnd = null,
        public ?string $currency = null,
    ) {}

    /**
     * Parse the canonical comma-delimited group_by string into ordered level keys.
     *
     * @return list<string>
     */
    public function groupByLevels(): array
    {
        if ($this->groupBy === null || $this->groupBy === '') {
            return [];
        }

        return array_values(array_filter(
            array_map('trim', explode(',', $this->groupBy)),
            static fn (string $level): bool => $level !== '',
        ));
    }

    /**
     * @return array{
     *     page: int,
     *     cursor: string|null,
     *     per_page: int,
     *     sort: list<array{column: string, direction: string}>,
     *     search: string,
     *     filters: array<string, mixed>,
     *     tab: string|null,
     *     filter_presets: list<string>,
     *     group_by: string|null,
     *     group_by_levels?: list<string>,
     *     view: string|null,
     *     mode: string,
     *     now: string,
     *     timezone: string,
     *     date_start: string|null,
     *     date_end: string|null,
     *     date_period: string|null,
     *     view_options?: array<string, mixed>,
     *     compare?: string,
     *     compare_start?: string,
     *     compare_end?: string,
     *     currency?: string,
     * }
     */
    public function toArray(): array
    {
        $state = [
            'page' => $this->page,
            'cursor' => $this->cursor,
            'per_page' => $this->perPage,
            'sort' => array_map(
                static fn (SortClause $clause): array => $clause->toArray(),
                $this->sort,
            ),
            'search' => $this->search,
            'filters' => $this->filters,
            'tab' => $this->tab,
            'filter_presets' => $this->filterPresets,
            'group_by' => $this->groupBy,
            'view' => $this->view,
            'mode' => $this->mode,
            'now' => $this->now,
            'timezone' => $this->timezone,
            'date_start' => $this->dateStart,
            'date_end' => $this->dateEnd,
            'date_period' => $this->datePeriod,
        ];

        $levels = $this->groupByLevels();

        if (count($levels) > 1) {
            $state['group_by_levels'] = $levels;
        }

        if ($this->viewOptions !== []) {
            $state['view_options'] = $this->viewOptions;
        }

        if ($this->compare !== null) {
            $state['compare'] = $this->compare;
        }

        if ($this->compareStart !== null) {
            $state['compare_start'] = $this->compareStart;
        }

        if ($this->compareEnd !== null) {
            $state['compare_end'] = $this->compareEnd;
        }

        if ($this->currency !== null) {
            $state['currency'] = $this->currency;
        }

        return $state;
    }
}
