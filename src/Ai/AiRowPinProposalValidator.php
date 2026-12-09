<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Tabula\AbstractTable;
use Tabula\Ai\DTO\AiRowPinRule;
use Tabula\Ai\DTO\AiTableSchema;
use Tabula\Query\TableQueryState;
use Tabula\Query\TableRequestValidator;
use Tabula\TableConfig;

/**
 * Stateless validator sanitizing untrusted LLM row_pinning rules through TableRequestValidator,
 * enforcing maxRows caps, prototype-pollution guards, and criteria completeness.
 */
final class AiRowPinProposalValidator
{
    /** @var list<string> */
    private const array ALLOWED_KEYS = [
        'unpin',
        'unpin_all',
        'position',
        'limit',
        'filter_state',
        'search',
        'sort',
        'tab',
        'filter_presets',
        'date_start',
        'date_end',
        'date_period',
    ];

    /** @var list<string> */
    private const array CRITERIA_KEYS = [
        'filter_state',
        'search',
        'sort',
        'tab',
        'filter_presets',
        'date_start',
        'date_end',
        'date_period',
    ];

    public function __construct(
        private readonly TableRequestValidator $requestValidator,
    ) {}

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<mixed>  $rawRowPinning
     * @param  list<string>  $droppedFields
     * @param  list<string>  $ambiguities
     */
    public function validate(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        AiTableSchema $schema,
        array $rawRowPinning,
        Request $request,
        array &$droppedFields,
        array &$ambiguities,
    ): ?AiRowPinRule {
        if (! $schema->pinRowsEnabled || ! $config->allowsRowPinning() || ! $aiConfig->allowsPinRows()) {
            $droppedFields[] = 'row_pinning';

            return null;
        }

        if ($rawRowPinning === [] || array_is_list($rawRowPinning) || AiQueryProposalValidator::hasPrototypePollutionKeys($rawRowPinning)) {
            $droppedFields[] = 'row_pinning';

            return null;
        }

        foreach (array_keys($rawRowPinning) as $rawKey) {
            $key = (string) $rawKey;

            if (! in_array($key, self::ALLOWED_KEYS, true)) {
                $droppedFields[] = "row_pinning.{$key}";
            }
        }

        $unpin = (bool) ($rawRowPinning['unpin'] ?? false);
        $unpinAll = $unpin && (bool) ($rawRowPinning['unpin_all'] ?? false);
        $position = $this->normalizePosition($rawRowPinning['position'] ?? null, $unpin, $droppedFields);

        $maxRows = $schema->maxPinRows > 0
            ? min(AiConfig::HARD_MAX_PIN_ROWS, $schema->maxPinRows)
            : $aiConfig->getMaxPinRows();

        [$effectiveLimit, $requestedLimit, $clamped] = $this->normalizeLimit(
            $rawRowPinning['limit'] ?? null,
            $maxRows,
            $droppedFields,
            $ambiguities,
        );

        $lookups = AiQueryProposalValidator::buildSchemaLookups($schema);
        $hadNonEmptyCriteria = false;
        $candidateState = $this->sanitizeCriteria(
            rawRowPinning: $rawRowPinning,
            schema: $schema,
            lookups: $lookups,
            droppedFields: $droppedFields,
            hadNonEmptyCriteria: $hadNonEmptyCriteria,
        );

        if (! $unpin && $candidateState === []) {
            $droppedFields[] = 'row_pinning';
            $this->appendAmbiguity($ambiguities, 'Row pinning rule requires at least one valid filter, search, or sort criterion.');

            return null;
        }

        if ($unpin && ! $unpinAll && $candidateState === [] && $hadNonEmptyCriteria) {
            $droppedFields[] = 'row_pinning';
            $this->appendAmbiguity($ambiguities, 'Unpin rule criteria could not be validated against this table schema.');

            return null;
        }

        // Prevent a table's default RowGroup or date-paginated view mode from altering pin limit/order.
        $validationState = $candidateState;
        $validationState['group_by'] = null;
        $hasTableMode = isset($lookups['modeLabels']['table']);

        if ($hasTableMode) {
            $validationState['mode'] = 'table';
        }

        $strictConfig = (clone $config)->strictApiValidation(true);
        $validatedState = $this->validateCandidateIteratively(
            table: $table,
            strictConfig: $strictConfig,
            validationState: $validationState,
            request: $request,
            droppedFields: $droppedFields,
        );

        if ($validatedState === null) {
            $droppedFields[] = 'row_pinning';

            return null;
        }

        $rulePatch = $this->extractSurvivingRulePatch($validationState);

        if (! $unpin && $rulePatch === []) {
            $droppedFields[] = 'row_pinning';
            $this->appendAmbiguity($ambiguities, 'Row pinning rule had no valid filter, search, or sort criteria.');

            return null;
        }

        if ($unpin && ! $unpinAll && $rulePatch === []) {
            if ($hadNonEmptyCriteria) {
                $droppedFields[] = 'row_pinning';
                $this->appendAmbiguity($ambiguities, 'Unpin rule criteria could not be validated against this table schema.');

                return null;
            }

            $unpinAll = true;
        }

        $finalQueryState = new TableQueryState(
            page: 1,
            cursor: null,
            perPage: $effectiveLimit,
            sort: $validatedState->sort,
            search: $validatedState->search,
            filters: ($unpinAll && $rulePatch === []) ? [] : $validatedState->filters,
            tab: ($unpinAll && ! array_key_exists('tab', $rulePatch)) ? null : $validatedState->tab,
            filterPresets: $validatedState->filterPresets,
            groupBy: null,
            view: $validatedState->view,
            mode: $validatedState->mode,
            now: $validatedState->now,
            timezone: $validatedState->timezone,
            dateStart: $validatedState->dateStart,
            dateEnd: $validatedState->dateEnd,
            datePeriod: $validatedState->datePeriod,
        );

        $chipInput = $rulePatch;

        if (isset($chipInput['filter_state'])) {
            $chipInput['filters'] = $chipInput['filter_state'];
            unset($chipInput['filter_state']);
        }

        $ruleChips = AiQueryProposalValidator::buildChipsForPatch($chipInput, $lookups);

        if (! $unpin) {
            $ruleChips[] = [
                'type' => 'limit',
                'key' => 'limit',
                'label' => 'Limit',
                'value_label' => (string) $effectiveLimit,
            ];
        }

        return new AiRowPinRule(
            unpin: $unpin,
            unpinAll: $unpinAll,
            position: $position,
            limit: $effectiveLimit,
            requestedLimit: $requestedLimit,
            clamped: $clamped,
            rulePatch: $rulePatch,
            validatedQueryState: $finalQueryState,
            ruleChips: $ruleChips,
        );
    }

    /**
     * @param  list<string>  $droppedFields
     * @return 'top'|'bottom'|null
     */
    private function normalizePosition(mixed $rawPosition, bool $unpin, array &$droppedFields): ?string
    {
        if ($rawPosition === null || $rawPosition === '') {
            return $unpin ? null : 'top';
        }

        if (! is_string($rawPosition)) {
            $droppedFields[] = 'row_pinning.position';

            return $unpin ? null : 'top';
        }

        $normalized = strtolower(trim($rawPosition));

        if (! in_array($normalized, ['top', 'bottom'], true)) {
            $droppedFields[] = 'row_pinning.position';

            return $unpin ? null : 'top';
        }

        return $normalized;
    }

    /**
     * @param  list<string>  $droppedFields
     * @param  list<string>  $ambiguities
     * @return array{0: int, 1: int, 2: bool}
     */
    private function normalizeLimit(
        mixed $rawLimit,
        int $maxRows,
        array &$droppedFields,
        array &$ambiguities,
    ): array {
        if ($rawLimit === null || $rawLimit === '') {
            return [$maxRows, $maxRows, false];
        }

        if (is_int($rawLimit)) {
            $requestedLimit = $rawLimit;
        } elseif (is_numeric($rawLimit)) {
            $requestedLimit = (int) $rawLimit;
        } else {
            $droppedFields[] = 'row_pinning.limit';

            return [$maxRows, $maxRows, false];
        }

        $effectiveLimit = max(1, min($maxRows, $requestedLimit));
        $clamped = $requestedLimit > $maxRows;

        if ($clamped) {
            $this->appendAmbiguity(
                $ambiguities,
                "Row limit was capped from {$requestedLimit} to the table maximum of {$maxRows}.",
            );
        }

        return [$effectiveLimit, $requestedLimit, $clamped];
    }

    /**
     * @param  array<mixed>  $rawRowPinning
     * @param  array<string, mixed>  $lookups
     * @param  list<string>  $droppedFields
     * @return array<string, mixed>
     */
    private function sanitizeCriteria(
        array $rawRowPinning,
        AiTableSchema $schema,
        array $lookups,
        array &$droppedFields,
        bool &$hadNonEmptyCriteria,
    ): array {
        $candidateState = [];
        $hadNonEmptyCriteria = false;

        if (array_key_exists('filter_state', $rawRowPinning)) {
            $rawFilters = $rawRowPinning['filter_state'];

            if ($rawFilters !== null && $rawFilters !== '' && $rawFilters !== []) {
                $hadNonEmptyCriteria = true;
                $sanitizedFilters = AiQueryProposalValidator::sanitizeFiltersMap(
                    value: $rawFilters,
                    filtersByKey: $lookups['filtersByKey'],
                    qbAllowedFields: $lookups['qbAllowedFields'],
                    currentState: [],
                    mergeMode: 'replace',
                    droppedFields: $droppedFields,
                    dropKey: 'row_pinning.filter_state',
                );

                if ($sanitizedFilters !== null && $sanitizedFilters !== []) {
                    $candidateState['filters'] = $sanitizedFilters;
                }
            }
        }

        if (array_key_exists('search', $rawRowPinning)) {
            $rawSearch = $rawRowPinning['search'];

            if ($rawSearch !== null && $rawSearch !== '') {
                $hadNonEmptyCriteria = true;
                $res = AiQueryProposalValidator::sanitizeSearchValue(
                    value: $rawSearch,
                    schema: $schema,
                    currentState: [],
                    mergeMode: 'replace',
                    droppedFields: $droppedFields,
                    dropPrefix: 'row_pinning.',
                );

                if ($res['present'] && $res['value'] !== null) {
                    $candidateState['search'] = $res['value'];
                }
            }
        }

        if (array_key_exists('sort', $rawRowPinning)) {
            $rawSort = $rawRowPinning['sort'];

            if ($rawSort !== null && $rawSort !== []) {
                $hadNonEmptyCriteria = true;
                $validSorts = AiQueryProposalValidator::sanitizeSortList(
                    value: $rawSort,
                    sortableSet: $lookups['sortableSet'],
                    maxSortColumns: $schema->maxSortColumns,
                    droppedFields: $droppedFields,
                    dropKey: 'row_pinning.sort',
                );

                if ($validSorts !== []) {
                    $candidateState['sort'] = $validSorts;
                }
            }
        }

        if (array_key_exists('tab', $rawRowPinning)) {
            $rawTab = $rawRowPinning['tab'];

            if ($rawTab !== null && $rawTab !== '') {
                $hadNonEmptyCriteria = true;

                if (! is_string($rawTab) || $lookups['tabLabels'] === [] || ! isset($lookups['tabLabels'][$rawTab])) {
                    $droppedFields[] = 'row_pinning.tab';
                } else {
                    $candidateState['tab'] = $rawTab;
                }
            }
        }

        if (array_key_exists('filter_presets', $rawRowPinning)) {
            $rawPresets = $rawRowPinning['filter_presets'];

            if ($rawPresets !== null && $rawPresets !== []) {
                $hadNonEmptyCriteria = true;
                $validPresets = AiQueryProposalValidator::sanitizePresetList(
                    value: $rawPresets,
                    presetLabels: $lookups['presetLabels'],
                    droppedFields: $droppedFields,
                    dropKey: 'row_pinning.filter_presets',
                );

                if ($validPresets !== []) {
                    $candidateState['filter_presets'] = $validPresets;
                }
            }
        }

        foreach (['date_start', 'date_end', 'date_period'] as $dateKey) {
            if (! array_key_exists($dateKey, $rawRowPinning)) {
                continue;
            }

            $rawDate = $rawRowPinning[$dateKey];

            if ($rawDate === null || $rawDate === '') {
                continue;
            }

            $hadNonEmptyCriteria = true;
            $dateRes = AiQueryProposalValidator::sanitizeDateField(
                key: $dateKey,
                value: $rawDate,
                currentState: [],
                mergeMode: 'replace',
                droppedFields: $droppedFields,
                dropPrefix: 'row_pinning.',
            );

            if ($dateRes['present'] && $dateRes['value'] !== null) {
                $candidateState[$dateKey] = $dateRes['value'];
            }
        }

        return $candidateState;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $validationState
     * @param  list<string>  $droppedFields
     */
    private function validateCandidateIteratively(
        AbstractTable $table,
        TableConfig $strictConfig,
        array &$validationState,
        Request $request,
        array &$droppedFields,
    ): ?TableQueryState {
        $emptyBase = [];

        for ($attempt = 0; $attempt < 40; $attempt++) {
            try {
                return $this->requestValidator->validateQueryStateArray($table, $strictConfig, $validationState, $request);
            } catch (ValidationException $e) {
                $errors = $e->errors();

                if (isset($errors['mode'])) {
                    unset($validationState['mode']);

                    continue;
                }

                $changed = AiQueryProposalValidator::stripFailingFieldsFromPatch(
                    patch: $validationState,
                    baseState: $emptyBase,
                    errors: $errors,
                    droppedFields: $droppedFields,
                    dropPrefix: 'row_pinning.',
                    filtersDropKey: 'filter_state',
                );

                if (! $changed) {
                    return null;
                }
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $validationState
     * @return array<string, mixed>
     */
    private function extractSurvivingRulePatch(array $validationState): array
    {
        $rulePatch = [];

        if (isset($validationState['filters']) && is_array($validationState['filters']) && $validationState['filters'] !== []) {
            $rulePatch['filter_state'] = $validationState['filters'];
        }

        foreach (self::CRITERIA_KEYS as $key) {
            if ($key === 'filter_state') {
                continue;
            }

            if (array_key_exists($key, $validationState) && $validationState[$key] !== null && $validationState[$key] !== '' && $validationState[$key] !== []) {
                $rulePatch[$key] = $validationState[$key];
            }
        }

        return $rulePatch;
    }

    /**
     * @param  list<string>  $ambiguities
     */
    private function appendAmbiguity(array &$ambiguities, string $message): void
    {
        $clean = AiQueryProposalValidator::sanitizeText($message, 240);

        if ($clean !== '' && ! in_array($clean, $ambiguities, true) && count($ambiguities) < 10) {
            $ambiguities[] = $clean;
        }
    }
}
