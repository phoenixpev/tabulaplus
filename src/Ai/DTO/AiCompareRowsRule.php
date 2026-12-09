<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable validated row-comparison resolution rule (cache-safe; zero row payloads or keys).
 */
final readonly class AiCompareRowsRule
{
    /**
     * @param  array<string, mixed>  $filterState
     * @param  list<string>  $searchTerms
     * @param  list<array{column: string, direction: 'asc'|'desc'}>  $sort
     * @param  list<string>  $filterPresets
     * @param  list<string>  $focusColumns
     * @param  list<array{type: string, key: string, label: string, value_label: string}>  $ruleChips
     */
    public function __construct(
        public array $filterState,
        public ?string $search,
        public array $searchTerms,
        public array $sort,
        public ?string $tab,
        public array $filterPresets,
        public ?string $dateStart,
        public ?string $dateEnd,
        public ?string $datePeriod,
        public int $limit,
        public int $requestedLimit,
        public int $minRows,
        public int $maxRows,
        public bool $clamped,
        public bool $highlightDifferencesOnly,
        public array $focusColumns,
        public array $ruleChips,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'filter_state' => $this->filterState,
            'search' => $this->search,
            'search_terms' => $this->searchTerms,
            'sort' => $this->sort,
            'tab' => $this->tab,
            'filter_presets' => $this->filterPresets,
            'date_start' => $this->dateStart,
            'date_end' => $this->dateEnd,
            'date_period' => $this->datePeriod,
            'limit' => $this->limit,
            'requested_limit' => $this->requestedLimit,
            'min_rows' => $this->minRows,
            'max_rows' => $this->maxRows,
            'clamped' => $this->clamped,
            'highlight_differences_only' => $this->highlightDifferencesOnly,
            'focus_columns' => $this->focusColumns,
            'rule_chips' => $this->ruleChips,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        /** @var array<string, mixed> $filterState */
        $filterState = is_array($data['filter_state'] ?? null) ? $data['filter_state'] : [];

        $search = is_string($data['search'] ?? null) && $data['search'] !== '' ? $data['search'] : null;

        /** @var list<string> $searchTerms */
        $searchTerms = is_array($data['search_terms'] ?? null)
            ? array_values(array_map('strval', array_filter($data['search_terms'], 'is_scalar')))
            : [];

        /** @var list<array{column: string, direction: 'asc'|'desc'}> $sort */
        $sort = [];

        if (is_array($data['sort'] ?? null)) {
            foreach ($data['sort'] as $clause) {
                if (is_array($clause) && is_string($clause['column'] ?? null) && $clause['column'] !== '') {
                    $sort[] = [
                        'column' => $clause['column'],
                        'direction' => strtolower((string) ($clause['direction'] ?? 'asc')) === 'desc' ? 'desc' : 'asc',
                    ];
                }
            }
        }

        $tab = is_string($data['tab'] ?? null) && $data['tab'] !== '' ? $data['tab'] : null;

        /** @var list<string> $filterPresets */
        $filterPresets = is_array($data['filter_presets'] ?? null)
            ? array_values(array_map('strval', array_filter($data['filter_presets'], 'is_scalar')))
            : [];

        $dateStart = is_string($data['date_start'] ?? null) && $data['date_start'] !== '' ? $data['date_start'] : null;
        $dateEnd = is_string($data['date_end'] ?? null) && $data['date_end'] !== '' ? $data['date_end'] : null;
        $datePeriod = is_string($data['date_period'] ?? null) && $data['date_period'] !== '' ? $data['date_period'] : null;

        $minRows = max(2, is_numeric($data['min_rows'] ?? null) ? (int) $data['min_rows'] : 2);
        $maxRows = max($minRows, is_numeric($data['max_rows'] ?? null) ? (int) $data['max_rows'] : 4);
        $limit = max($minRows, min($maxRows, is_numeric($data['limit'] ?? null) ? (int) $data['limit'] : $minRows));
        $requestedLimit = is_numeric($data['requested_limit'] ?? null) ? (int) $data['requested_limit'] : $limit;

        /** @var list<string> $focusColumns */
        $focusColumns = is_array($data['focus_columns'] ?? null)
            ? array_values(array_map('strval', array_filter($data['focus_columns'], 'is_scalar')))
            : [];

        /** @var list<array{type: string, key: string, label: string, value_label: string}> $ruleChips */
        $ruleChips = [];

        if (is_array($data['rule_chips'] ?? null)) {
            foreach ($data['rule_chips'] as $chip) {
                if (is_array($chip) && isset($chip['type'], $chip['key'], $chip['label'], $chip['value_label'])) {
                    $ruleChips[] = [
                        'type' => (string) $chip['type'],
                        'key' => (string) $chip['key'],
                        'label' => (string) $chip['label'],
                        'value_label' => (string) $chip['value_label'],
                    ];
                }
            }
        }

        return new self(
            filterState: $filterState,
            search: $search,
            searchTerms: $searchTerms,
            sort: $sort,
            tab: $tab,
            filterPresets: $filterPresets,
            dateStart: $dateStart,
            dateEnd: $dateEnd,
            datePeriod: $datePeriod,
            limit: $limit,
            requestedLimit: $requestedLimit,
            minRows: $minRows,
            maxRows: $maxRows,
            clamped: (bool) ($data['clamped'] ?? false),
            highlightDifferencesOnly: (bool) ($data['highlight_differences_only'] ?? false),
            focusColumns: $focusColumns,
            ruleChips: $ruleChips,
        );
    }
}
