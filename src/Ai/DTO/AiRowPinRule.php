<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Query\TableQueryState;
use Tabula\Query\TableRequestValidator;
use Tabula\Sorting\SortClause;
use Tabula\TableConfig;

/**
 * Immutable validated row-matching rule for AI row pinning/unpinning (cacheable without row data).
 */
final readonly class AiRowPinRule
{
    /**
     * @param  'top'|'bottom'|null  $position
     * @param  array<string, mixed>  $rulePatch
     * @param  list<array{type: string, key: string, label: string, value_label: string}>  $ruleChips
     */
    public function __construct(
        public bool $unpin,
        public bool $unpinAll,
        public ?string $position,
        public int $limit,
        public int $requestedLimit,
        public bool $clamped,
        public array $rulePatch,
        public TableQueryState $validatedQueryState,
        public array $ruleChips,
    ) {}

    /**
     * Wire representation embedded under AiRowPinProposal['rule'].
     *
     * @return array{
     *     unpin: bool,
     *     unpin_all: bool,
     *     position: 'top'|'bottom'|null,
     *     limit: int,
     *     requested_limit: int,
     *     clamped: bool,
     *     rule_chips: list<array{type: string, key: string, label: string, value_label: string}>,
     * }
     */
    public function toSummaryArray(): array
    {
        return [
            'unpin' => $this->unpin,
            'unpin_all' => $this->unpinAll,
            'position' => $this->position,
            'limit' => $this->limit,
            'requested_limit' => $this->requestedLimit,
            'clamped' => $this->clamped,
            'rule_chips' => $this->ruleChips,
        ];
    }

    /**
     * @return array{
     *     unpin: bool,
     *     unpin_all: bool,
     *     position: 'top'|'bottom'|null,
     *     limit: int,
     *     requested_limit: int,
     *     clamped: bool,
     *     rule_chips: list<array{type: string, key: string, label: string, value_label: string}>,
     * }
     */
    public function toArray(): array
    {
        return $this->toSummaryArray();
    }

    /**
     * Pure rule serialization for cache storage (never contains resolved rows or row keys).
     *
     * @return array<string, mixed>
     */
    public function toCacheArray(): array
    {
        return [
            'unpin' => $this->unpin,
            'unpin_all' => $this->unpinAll,
            'position' => $this->position,
            'limit' => $this->limit,
            'requested_limit' => $this->requestedLimit,
            'clamped' => $this->clamped,
            'rule_patch' => $this->rulePatch,
            'validated_query_state' => $this->validatedQueryState->toArray(),
            'rule_chips' => $this->ruleChips,
        ];
    }

    /**
     * Rehydrate a cached rule and reconstruct a fresh request-scoped TableQueryState.
     *
     * @param  array<string, mixed>  $data
     * @param  AbstractTable<mixed>  $table
     */
    public static function fromCachedArray(
        array $data,
        TableConfig $config,
        AbstractTable $table,
        Request $request,
    ): ?self {
        if (! $config->allowsRowPinning()) {
            return null;
        }

        $unpin = (bool) ($data['unpin'] ?? false);
        $unpinAll = $unpin && (bool) ($data['unpin_all'] ?? false);
        $rawPosition = $data['position'] ?? null;

        if ($rawPosition !== null && $rawPosition !== 'top' && $rawPosition !== 'bottom') {
            return null;
        }

        if (! $unpin && $rawPosition === null) {
            $rawPosition = 'top';
        }

        $rawLimit = $data['limit'] ?? null;

        if (! is_numeric($rawLimit) || (int) $rawLimit < 1) {
            return null;
        }

        $limit = min(AiConfig::HARD_MAX_PIN_ROWS, (int) $rawLimit);
        $requestedLimit = is_numeric($data['requested_limit'] ?? null)
            ? (int) $data['requested_limit']
            : $limit;
        $clamped = (bool) ($data['clamped'] ?? false);

        /** @var array<string, mixed> $rulePatch */
        $rulePatch = is_array($data['rule_patch'] ?? null) ? $data['rule_patch'] : [];

        if (! $unpin && $rulePatch === []) {
            return null;
        }

        $ruleChips = [];

        foreach (is_array($data['rule_chips'] ?? null) ? $data['rule_chips'] : [] as $chip) {
            if (! is_array($chip)) {
                continue;
            }

            $ruleChips[] = [
                'type' => (string) ($chip['type'] ?? ''),
                'key' => (string) ($chip['key'] ?? ''),
                'label' => (string) ($chip['label'] ?? ''),
                'value_label' => (string) ($chip['value_label'] ?? ''),
            ];
        }

        $timezone = $config->resolveTimezone($request);
        $now = CarbonImmutable::now('UTC')->toIso8601ZuluString();

        if (is_array($data['validated_query_state'] ?? null)) {
            $rawState = $data['validated_query_state'];
            $sorts = [];

            foreach (is_array($rawState['sort'] ?? null) ? $rawState['sort'] : [] as $clause) {
                if (is_array($clause) && is_string($clause['column'] ?? null)) {
                    $sorts[] = new SortClause(
                        column: $clause['column'],
                        direction: strtolower((string) ($clause['direction'] ?? 'asc')) === 'desc' ? 'desc' : 'asc',
                    );
                }
            }

            $validatedQueryState = new TableQueryState(
                page: 1,
                cursor: null,
                perPage: $limit,
                sort: $sorts,
                search: is_string($rawState['search'] ?? null) ? $rawState['search'] : '',
                filters: is_array($rawState['filters'] ?? null) ? $rawState['filters'] : [],
                tab: is_string($rawState['tab'] ?? null) && $rawState['tab'] !== '' ? $rawState['tab'] : null,
                filterPresets: is_array($rawState['filter_presets'] ?? null)
                    ? array_values(array_map('strval', $rawState['filter_presets']))
                    : [],
                groupBy: null,
                view: is_string($rawState['view'] ?? null) && $rawState['view'] !== '' ? $rawState['view'] : null,
                mode: is_string($rawState['mode'] ?? null) && $rawState['mode'] !== '' ? $rawState['mode'] : 'table',
                now: $now,
                timezone: $timezone,
                dateStart: is_string($rawState['date_start'] ?? null) && $rawState['date_start'] !== '' ? $rawState['date_start'] : null,
                dateEnd: is_string($rawState['date_end'] ?? null) && $rawState['date_end'] !== '' ? $rawState['date_end'] : null,
                datePeriod: is_string($rawState['date_period'] ?? null) && $rawState['date_period'] !== '' ? $rawState['date_period'] : null,
            );
        } else {
            $candidate = ['group_by' => null];

            if (isset($rulePatch['filter_state']) && is_array($rulePatch['filter_state'])) {
                $candidate['filters'] = $rulePatch['filter_state'];
            }

            foreach (['search', 'sort', 'tab', 'filter_presets', 'date_start', 'date_end', 'date_period'] as $key) {
                if (array_key_exists($key, $rulePatch)) {
                    $candidate[$key] = $rulePatch[$key];
                }
            }

            try {
                $validated = (new TableRequestValidator)->validateQueryStateArray(
                    $table,
                    (clone $config)->strictApiValidation(true),
                    $candidate,
                    $request,
                );
            } catch (ValidationException) {
                return null;
            }

            $validatedQueryState = new TableQueryState(
                page: 1,
                cursor: null,
                perPage: $limit,
                sort: $validated->sort,
                search: $validated->search,
                filters: ($unpinAll && $rulePatch === []) ? [] : $validated->filters,
                tab: ($unpinAll && ! array_key_exists('tab', $rulePatch)) ? null : $validated->tab,
                filterPresets: $validated->filterPresets,
                groupBy: null,
                view: $validated->view,
                mode: $validated->mode,
                now: $now,
                timezone: $timezone,
                dateStart: $validated->dateStart,
                dateEnd: $validated->dateEnd,
                datePeriod: $validated->datePeriod,
            );
        }

        return new self(
            unpin: $unpin,
            unpinAll: $unpinAll,
            position: $rawPosition,
            limit: $limit,
            requestedLimit: $requestedLimit,
            clamped: $clamped,
            rulePatch: $rulePatch,
            validatedQueryState: $validatedQueryState,
            ruleChips: $ruleChips,
        );
    }
}
