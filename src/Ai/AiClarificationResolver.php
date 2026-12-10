<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Tabula\AbstractTable;
use Tabula\Ai\DTO\AiClarificationOption;
use Tabula\Ai\DTO\AiClarificationPrompt;
use Tabula\Ai\DTO\AiQueryProposal;
use Tabula\Ai\DTO\AiTableSchema;
use Tabula\Filters\Filter;
use Tabula\Filters\NumberRangeFilter;
use Tabula\Query\DateWindowResolver;
use Tabula\Support\Bcp47Locale;
use Tabula\TableBuilder;
use Tabula\TableConfig;

/**
 * Sanitizes untrusted AI clarification chips, validates option state_patch deltas structurally
 * against the frozen AiTableSchema, and injects deterministic scale clarifications.
 */
final class AiClarificationResolver
{
    public const int MAX_QUESTIONS = 3;

    public const int MAX_OPTIONS = 4;

    public const int MAX_QUESTION_LENGTH = 160;

    public const int MAX_LABEL_LENGTH = 60;

    public const int MAX_PROMPT_PATCH_LENGTH = 120;

    /** @var list<string> */
    private const array ALLOWED_STATE_KEYS = [
        'search',
        'filters',
        'sort',
        'tab',
        'filter_presets',
        'group_by',
        'per_page',
        'date_start',
        'date_end',
        'date_period',
    ];

    /** @var list<string> */
    private const array OPTION_SUFFIXES = ['a', 'b', 'c', 'd'];

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<array<string, mixed>>|null  $rawClarifications
     * @param  list<string>  $droppedFields
     * @param  array<string, mixed>  $currentState
     * @param  list<string>  $ambiguities
     * @return list<AiClarificationPrompt>
     */
    public function resolve(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        AiTableSchema $schema,
        AiQueryProposal $proposal,
        ?array $rawClarifications,
        Request $request,
        array &$droppedFields,
        array $currentState = [],
        ?string $prompt = null,
        array &$ambiguities = [],
    ): array {
        if (! $schema->clarificationChipsEnabled || ! $aiConfig->allowsClarificationChips()) {
            if (is_array($rawClarifications) && $rawClarifications !== []) {
                $droppedFields[] = 'clarifications';
                $droppedFields = array_values(array_unique($droppedFields));
            }

            return [];
        }

        $lookups = $this->buildLookups($table, $config, $schema, $request);
        $deterministic = $this->buildDeterministicScaleClarifications($schema, $proposal, $lookups, $request, $currentState, $prompt);

        $needsClarification = $proposal->ambiguities !== []
            || $proposal->confidence < $aiConfig->getClarificationConfidenceThreshold();

        if (! $needsClarification && $deterministic === []) {
            return [];
        }

        $driverPrompts = $needsClarification && is_array($rawClarifications)
            ? $this->sanitizeDriverClarifications($rawClarifications, $schema, $lookups, $table, $request, $droppedFields)
            : [];

        $combined = [...$deterministic, ...$driverPrompts];

        if ($combined === []) {
            return [];
        }

        $deduped = [];
        $seenHashes = [];
        $maxQuestions = min(self::MAX_QUESTIONS, max(1, $schema->maxClarifications));

        foreach ($combined as $entry) {
            $hash = sha1($entry['question']);

            if (isset($seenHashes[$hash])) {
                continue;
            }

            $seenHashes[$hash] = true;
            $deduped[] = $entry;

            if (count($deduped) >= $maxQuestions) {
                break;
            }
        }

        $prompts = [];

        foreach ($deduped as $qIndex => $item) {
            $promptId = 'clar-'.($qIndex + 1);
            $options = [];

            foreach (array_slice($item['options'], 0, self::MAX_OPTIONS) as $oIndex => $opt) {
                $suffix = self::OPTION_SUFFIXES[$oIndex] ?? (string) ($oIndex + 1);
                $options[] = new AiClarificationOption(
                    id: "{$promptId}-{$suffix}",
                    label: $opt['label'],
                    promptPatch: $opt['prompt_patch'],
                    stateOverride: $opt['state_override'],
                );
            }

            if (count($options) >= 2) {
                $prompts[] = new AiClarificationPrompt(
                    id: $promptId,
                    question: $item['question'],
                    options: $options,
                );
            }
        }

        if ($prompts !== [] && $deterministic !== [] && $proposal->ambiguities === [] && $ambiguities === []) {
            $ambiguities[] = 'Confirm whether numeric filter values use stored minor units or display units.';
        }

        $droppedFields = array_values(array_unique($droppedFields));

        return $prompts;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array{
     *     filtersByKey: array<string, array<string, mixed>>,
     *     qbAllowedFields: array<string, array<string, true>>,
     *     filterObjects: array<string, Filter<Model>>,
     *     filterColumnAliases: array<string, string>,
     *     columnsByKey: array<string, array<string, mixed>>,
     *     sortableSet: array<string, int>,
     *     tabSet: array<string, int>,
     *     presetSet: array<string, int>,
     *     groupSet: array<string, int>,
     *     perPageSet: array<int, int>,
     * }
     */
    private function buildLookups(
        AbstractTable $table,
        TableConfig $config,
        AiTableSchema $schema,
        Request $request,
    ): array {
        [$filtersByKey, $qbAllowedFields] = AiStatePatchHelper::indexSchemaFilters($schema);

        $columnsByKey = [];

        foreach ($schema->columns as $colSchema) {
            $cKey = is_string($colSchema['key'] ?? null) ? $colSchema['key'] : '';

            if ($cKey !== '') {
                $columnsByKey[$cKey] = $colSchema;
            }
        }

        $filterColumnAliases = [];
        $filterObjects = [];
        $builder = TableBuilder::resolve($table, $config, $request);

        foreach ($builder->filters() as $filter) {
            if (! $filter->isVisible($request)) {
                continue;
            }

            $fKey = $filter->getKey();

            if (! isset($filtersByKey[$fKey])) {
                continue;
            }

            $filterObjects[$fKey] = $filter;
            $colAttr = $filter->getColumn();

            if ($colAttr !== '' && ! isset($filtersByKey[$colAttr]) && ! isset($filterColumnAliases[$colAttr])) {
                $filterColumnAliases[$colAttr] = $fKey;
            }
        }

        return [
            'filtersByKey' => $filtersByKey,
            'qbAllowedFields' => $qbAllowedFields,
            'filterObjects' => $filterObjects,
            'filterColumnAliases' => $filterColumnAliases,
            'columnsByKey' => $columnsByKey,
            'sortableSet' => array_flip($schema->sortableColumns),
            'tabSet' => array_flip(array_values(array_filter(array_column($schema->tabs, 'key'), 'is_string'))),
            'presetSet' => array_flip(array_values(array_filter(array_column($schema->filterPresets, 'key'), 'is_string'))),
            'groupSet' => array_flip(array_values(array_filter(array_column($schema->groupByOptions, 'key'), 'is_string'))),
            'perPageSet' => array_flip($schema->perPageOptions),
        ];
    }

    /**
     * @param  array{
     *     filtersByKey: array<string, array<string, mixed>>,
     *     qbAllowedFields: array<string, array<string, true>>,
     *     filterObjects: array<string, Filter<Model>>,
     *     filterColumnAliases: array<string, string>,
     *     columnsByKey: array<string, array<string, mixed>>,
     *     sortableSet: array<string, int>,
     *     tabSet: array<string, int>,
     *     presetSet: array<string, int>,
     *     groupSet: array<string, int>,
     *     perPageSet: array<int, int>,
     * }  $lookups
     * @param  array<string, mixed>  $currentState
     * @return list<array{question: string, options: list<array{label: string, prompt_patch: ?string, state_override: ?array<string, mixed>}>}>
     */
    private function buildDeterministicScaleClarifications(
        AiTableSchema $schema,
        AiQueryProposal $proposal,
        array $lookups,
        Request $request,
        array $currentState = [],
        ?string $prompt = null,
    ): array {
        $filters = $proposal->patch['filters'] ?? null;

        if (! is_array($filters) || $filters === []) {
            return [];
        }

        $promptInput = $prompt ?? $request->input('prompt');
        $rawPrompt = is_string($promptInput) ? strtolower($promptInput) : '';
        $currentFilters = is_array($currentState['filters'] ?? null) ? $currentState['filters'] : [];
        $prompts = [];

        foreach ($filters as $rawFilterKey => $filterValue) {
            $filterKey = (string) $rawFilterKey;
            $filterSchema = $lookups['filtersByKey'][$filterKey] ?? null;

            if ($filterSchema === null || ($filterSchema['type'] ?? null) !== 'number_range' || ! is_array($filterValue)) {
                continue;
            }

            if ($rawPrompt !== '' && str_contains($rawPrompt, strtolower("the stored values in {$filterKey} are already in major units"))) {
                continue;
            }

            $columnSchema = $this->matchFilterColumnSchema($filterKey, $lookups['columnsByKey'], $lookups['filterColumnAliases']);

            if ($columnSchema === null) {
                continue;
            }

            $scale = $columnSchema['minor_unit_scale'] ?? null;

            if (! is_int($scale) || $scale <= 1) {
                continue;
            }

            $filterObject = $lookups['filterObjects'][$filterKey] ?? null;

            if ($filterObject instanceof NumberRangeFilter && $filterObject->getMultiplier() > 1) {
                $scale = (int) round($scale / $filterObject->getMultiplier());

                if ($scale <= 1) {
                    continue;
                }
            }

            $rawMin = $filterValue['min'] ?? null;
            $rawMax = $filterValue['max'] ?? null;
            $min = is_numeric($rawMin) ? (float) $rawMin : null;
            $max = is_numeric($rawMax) ? (float) $rawMax : null;

            if ($min === null && $max === null) {
                continue;
            }

            if (($min === null || $min == 0.0) && ($max === null || $max == 0.0)) {
                continue;
            }

            if ($min !== null && (! is_finite($min * $scale) || abs($min * $scale) > PHP_INT_MAX)) {
                continue;
            }

            if ($max !== null && (! is_finite($max * $scale) || abs($max * $scale) > PHP_INT_MAX)) {
                continue;
            }

            $scaledMin = $min !== null ? $this->scaleBound($min, $scale) : null;
            $scaledMax = $max !== null ? $this->scaleBound($max, $scale) : null;
            $currentFilter = $currentFilters[$filterKey] ?? null;

            if ($this->boundsEqual($currentFilter, $min, $max)
                || $this->boundsEqual($currentFilter, $scaledMin, $scaledMax)) {
                continue;
            }

            $primaryBound = ($min !== null && $min != 0.0) ? $min : (float) $max;
            $primaryScaled = ($min !== null && $min != 0.0) ? $scaledMin : $scaledMax;

            $displayBound = $this->formatNumber($primaryBound);
            $displayScaled = $this->formatNumber((float) $primaryScaled);

            $colLabel = is_string($columnSchema['label'] ?? null) && trim($columnSchema['label']) !== ''
                ? trim($columnSchema['label'])
                : (is_string($filterSchema['label'] ?? null) && trim($filterSchema['label']) !== ''
                    ? trim($filterSchema['label'])
                    : $filterKey);

            $question = $this->sanitizeText("Compare {$colLabel} against stored minor units or display units?", self::MAX_QUESTION_LENGTH);
            $optALabel = $this->sanitizeText("Use stored minor units: {$displayBound} → {$displayScaled}", self::MAX_LABEL_LENGTH);
            $optBLabel = $this->sanitizeText("Keep {$displayBound} as the stored value", self::MAX_LABEL_LENGTH);
            $optBPatch = $this->sanitizeText("the stored values in {$filterKey} are already in major units", self::MAX_PROMPT_PATCH_LENGTH);

            if ($question === '' || $optALabel === '' || $optBLabel === '' || $optBPatch === '') {
                continue;
            }

            $prompts[] = [
                'question' => $question,
                'options' => [
                    [
                        'label' => $optALabel,
                        'prompt_patch' => null,
                        'state_override' => [
                            'filters' => [
                                $filterKey => [
                                    'min' => $scaledMin,
                                    'max' => $scaledMax,
                                ],
                            ],
                        ],
                    ],
                    [
                        'label' => $optBLabel,
                        'prompt_patch' => $optBPatch,
                        'state_override' => null,
                    ],
                ],
            ];

            if (count($prompts) >= self::MAX_QUESTIONS) {
                break;
            }
        }

        return $prompts;
    }

    /**
     * @param  array<string, array<string, mixed>>  $columnsByKey
     * @param  array<string, string>  $filterColumnAliases
     * @return array<string, mixed>|null
     */
    private function matchFilterColumnSchema(string $filterKey, array $columnsByKey, array $filterColumnAliases): ?array
    {
        if (isset($columnsByKey[$filterKey])) {
            return $columnsByKey[$filterKey];
        }

        foreach ($filterColumnAliases as $columnAttr => $aliasedFilterKey) {
            if ($aliasedFilterKey === $filterKey && isset($columnsByKey[$columnAttr])) {
                return $columnsByKey[$columnAttr];
            }
        }

        return null;
    }

    /**
     * @param  array<mixed>  $rawClarifications
     * @param  array{
     *     filtersByKey: array<string, array<string, mixed>>,
     *     qbAllowedFields: array<string, array<string, true>>,
     *     filterObjects: array<string, Filter<Model>>,
     *     filterColumnAliases: array<string, string>,
     *     columnsByKey: array<string, array<string, mixed>>,
     *     sortableSet: array<string, int>,
     *     tabSet: array<string, int>,
     *     presetSet: array<string, int>,
     *     groupSet: array<string, int>,
     *     perPageSet: array<int, int>,
     * }  $lookups
     * @param  AbstractTable<mixed>  $table
     * @param  list<string>  $droppedFields
     * @return list<array{question: string, options: list<array{label: string, prompt_patch: ?string, state_override: ?array<string, mixed>}>}>
     */
    private function sanitizeDriverClarifications(
        array $rawClarifications,
        AiTableSchema $schema,
        array $lookups,
        AbstractTable $table,
        Request $request,
        array &$droppedFields,
    ): array {
        $sanitized = [];

        foreach (array_slice($rawClarifications, 0, 16) as $rawPrompt) {
            if (! is_array($rawPrompt)) {
                continue;
            }

            $rawQuestion = $rawPrompt['question'] ?? null;

            if (! is_string($rawQuestion)) {
                continue;
            }

            $question = $this->sanitizeText($rawQuestion, self::MAX_QUESTION_LENGTH);

            if ($question === '') {
                continue;
            }

            $rawOptions = $rawPrompt['options'] ?? null;

            if (! is_array($rawOptions)) {
                continue;
            }

            $options = [];

            foreach ($rawOptions as $rawOption) {
                if (! is_array($rawOption)) {
                    continue;
                }

                $rawLabel = $rawOption['label'] ?? null;

                if (! is_string($rawLabel)) {
                    continue;
                }

                $label = $this->sanitizeText($rawLabel, self::MAX_LABEL_LENGTH);

                if ($label === '') {
                    continue;
                }

                $rawPromptPatch = $rawOption['prompt_patch'] ?? null;
                $promptPatch = is_string($rawPromptPatch)
                    ? $this->sanitizeText($rawPromptPatch, self::MAX_PROMPT_PATCH_LENGTH)
                    : '';
                $resolvedPromptPatch = $promptPatch !== '' ? $promptPatch : null;

                $rawStatePatch = $rawOption['state_patch'] ?? null;
                $stateOverride = is_array($rawStatePatch)
                    ? $this->validateStatePatch($rawStatePatch, $schema, $lookups, $table, $request, $droppedFields)
                    : null;

                if ($resolvedPromptPatch === null && $stateOverride === null) {
                    continue;
                }

                $options[] = [
                    'label' => $label,
                    'prompt_patch' => $resolvedPromptPatch,
                    'state_override' => $stateOverride,
                ];

                if (count($options) >= self::MAX_OPTIONS) {
                    break;
                }
            }

            if (count($options) < 2) {
                continue;
            }

            $sanitized[] = [
                'question' => $question,
                'options' => $options,
            ];
        }

        return $sanitized;
    }

    /**
     * @param  array<mixed>  $rawPatch
     * @param  array{
     *     filtersByKey: array<string, array<string, mixed>>,
     *     qbAllowedFields: array<string, array<string, true>>,
     *     filterObjects: array<string, Filter<Model>>,
     *     filterColumnAliases: array<string, string>,
     *     columnsByKey: array<string, array<string, mixed>>,
     *     sortableSet: array<string, int>,
     *     tabSet: array<string, int>,
     *     presetSet: array<string, int>,
     *     groupSet: array<string, int>,
     *     perPageSet: array<int, int>,
     * }  $lookups
     * @param  AbstractTable<mixed>  $table
     * @param  list<string>  $droppedFields
     * @return array<string, mixed>|null
     */
    private function validateStatePatch(
        array $rawPatch,
        AiTableSchema $schema,
        array $lookups,
        AbstractTable $table,
        Request $request,
        array &$droppedFields,
    ): ?array {
        if ($rawPatch === [] || array_is_list($rawPatch)) {
            return null;
        }

        $patch = [];

        foreach ($rawPatch as $rawKey => $value) {
            $key = (string) $rawKey;

            if (AiStatePatchHelper::isPrototypePollutionKey($key) || ! in_array($key, self::ALLOWED_STATE_KEYS, true)) {
                $droppedFields[] = "clarifications.state_patch.{$key}";

                continue;
            }

            if ($key === 'search') {
                if (! $schema->searchEnabled) {
                    $droppedFields[] = 'clarifications.state_patch.search';

                    continue;
                }

                if ($value === null) {
                    $patch['search'] = null;

                    continue;
                }

                if (! is_string($value)) {
                    $droppedFields[] = 'clarifications.state_patch.search';

                    continue;
                }

                $cleanSearch = $this->sanitizeText($value, max(1, $schema->searchMaxLength));

                if ($cleanSearch === '') {
                    $droppedFields[] = 'clarifications.state_patch.search';

                    continue;
                }

                $patch['search'] = $cleanSearch;

                continue;
            }

            if ($key === 'filters') {
                if (! is_array($value)) {
                    $droppedFields[] = 'clarifications.state_patch.filters';

                    continue;
                }

                $sanitizedFilters = [];

                foreach ($value as $rawFilterKey => $filterValue) {
                    $filterKey = (string) $rawFilterKey;

                    if (AiStatePatchHelper::isPrototypePollutionKey($filterKey)
                        || (is_array($filterValue) && AiStatePatchHelper::hasPrototypePollutionKeys($filterValue))
                    ) {
                        $droppedFields[] = "clarifications.state_patch.filters.{$filterKey}";

                        continue;
                    }

                    $resolvedFilterKey = isset($lookups['filtersByKey'][$filterKey])
                        ? $filterKey
                        : ($lookups['filterColumnAliases'][$filterKey] ?? null);

                    if ($resolvedFilterKey === null) {
                        $droppedFields[] = "clarifications.state_patch.filters.{$filterKey}";

                        continue;
                    }

                    [$validFilterValue, $cleanFilterValue] = $this->validateFilterPatchValue(
                        filterKey: $resolvedFilterKey,
                        filterValue: $filterValue,
                        filterSchema: $lookups['filtersByKey'][$resolvedFilterKey],
                        qbAllowedFields: $lookups['qbAllowedFields'][$resolvedFilterKey] ?? [],
                        filterObject: $lookups['filterObjects'][$resolvedFilterKey] ?? null,
                        table: $table,
                        request: $request,
                    );

                    if (! $validFilterValue) {
                        $droppedFields[] = "clarifications.state_patch.filters.{$filterKey}";

                        continue;
                    }

                    $sanitizedFilters[$resolvedFilterKey] = $cleanFilterValue;
                }

                if ($sanitizedFilters !== []) {
                    $patch['filters'] = $sanitizedFilters;
                }

                continue;
            }

            if ($key === 'sort') {
                if (! is_array($value) || ($value !== [] && ! array_is_list($value)) || AiStatePatchHelper::hasPrototypePollutionKeys($value)) {
                    $droppedFields[] = 'clarifications.state_patch.sort';

                    continue;
                }

                $validSorts = [];
                $seenCols = [];

                foreach ($value as $clause) {
                    if (! is_array($clause)) {
                        $droppedFields[] = 'clarifications.state_patch.sort';

                        continue;
                    }

                    $col = $clause['column'] ?? null;
                    $dir = $clause['direction'] ?? 'asc';

                    if (! is_string($col) || $col === '' || ! isset($lookups['sortableSet'][$col])) {
                        $suffix = is_scalar($col) && (string) $col !== '' ? '.'.(string) $col : '';
                        $droppedFields[] = "clarifications.state_patch.sort{$suffix}";

                        continue;
                    }

                    if (! is_string($dir) || ! in_array(strtolower($dir), ['asc', 'desc'], true)) {
                        $droppedFields[] = "clarifications.state_patch.sort.{$col}";

                        continue;
                    }

                    if (isset($seenCols[$col]) || count($validSorts) >= max(1, $schema->maxSortColumns)) {
                        continue;
                    }

                    $seenCols[$col] = true;
                    $validSorts[] = [
                        'column' => $col,
                        'direction' => strtolower($dir),
                    ];
                }

                if ($validSorts !== []) {
                    $patch['sort'] = $validSorts;
                }

                continue;
            }

            if ($key === 'tab') {
                if ($value === null && $lookups['tabSet'] !== []) {
                    $patch['tab'] = null;

                    continue;
                }

                if (! is_string($value) || ! isset($lookups['tabSet'][$value])) {
                    $droppedFields[] = 'clarifications.state_patch.tab';

                    continue;
                }

                $patch['tab'] = $value;

                continue;
            }

            if ($key === 'group_by') {
                if ($value === null && $lookups['groupSet'] !== []) {
                    $patch['group_by'] = null;

                    continue;
                }

                if (! is_string($value) || ! isset($lookups['groupSet'][$value])) {
                    $droppedFields[] = 'clarifications.state_patch.group_by';

                    continue;
                }

                $patch['group_by'] = $value;

                continue;
            }

            if ($key === 'filter_presets') {
                if (! is_array($value) || ($value !== [] && ! array_is_list($value)) || AiStatePatchHelper::hasPrototypePollutionKeys($value)) {
                    $droppedFields[] = 'clarifications.state_patch.filter_presets';

                    continue;
                }

                $validPresets = [];

                foreach ($value as $presetKey) {
                    if (! is_string($presetKey) || ! isset($lookups['presetSet'][$presetKey])) {
                        $suffix = is_scalar($presetKey) && (string) $presetKey !== '' ? '.'.(string) $presetKey : '';
                        $droppedFields[] = "clarifications.state_patch.filter_presets{$suffix}";

                        continue;
                    }

                    if (! in_array($presetKey, $validPresets, true)) {
                        $validPresets[] = $presetKey;
                    }
                }

                if ($validPresets !== []) {
                    $patch['filter_presets'] = $validPresets;
                }

                continue;
            }

            if ($key === 'per_page') {
                $intVal = is_int($value) ? $value : (is_string($value) && ctype_digit($value) ? (int) $value : null);

                if ($intVal === null || $intVal < 1 || ($lookups['perPageSet'] !== [] && ! isset($lookups['perPageSet'][$intVal]))) {
                    $droppedFields[] = 'clarifications.state_patch.per_page';

                    continue;
                }

                $patch['per_page'] = $intVal;

                continue;
            }

            if ($key === 'date_start' || $key === 'date_end') {
                if ($value === null) {
                    $patch[$key] = null;

                    continue;
                }

                if (! is_string($value)) {
                    $droppedFields[] = "clarifications.state_patch.{$key}";

                    continue;
                }

                $cleanedDate = trim(Bcp47Locale::stripUnsafeBidiAndControl($value));

                if (! $this->isValidDateString($cleanedDate)) {
                    $droppedFields[] = "clarifications.state_patch.{$key}";

                    continue;
                }

                $patch[$key] = $cleanedDate;

                continue;
            }

            if ($key === 'date_period') {
                if ($value === null) {
                    $patch['date_period'] = null;

                    continue;
                }

                if (! is_string($value)) {
                    $droppedFields[] = 'clarifications.state_patch.date_period';

                    continue;
                }

                $normalizedPeriod = strtolower(trim(Bcp47Locale::stripUnsafeBidiAndControl($value)));

                if (! in_array($normalizedPeriod, DateWindowResolver::PERIODS, true)) {
                    $droppedFields[] = 'clarifications.state_patch.date_period';

                    continue;
                }

                $patch['date_period'] = $normalizedPeriod;
            }
        }

        return $patch === [] ? null : $patch;
    }

    private function isValidDateString(string $value): bool
    {
        $trimmed = trim(Bcp47Locale::stripUnsafeBidiAndControl($value));

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $trimmed, $m) !== 1) {
            return false;
        }

        $year = (int) $m[1];
        $month = (int) $m[2];
        $day = (int) $m[3];

        return $year >= 1970 && $year <= 2100 && checkdate($month, $day, $year);
    }

    private function scaleBound(float $bound, int $scale): int|float
    {
        $scaled = round($bound * $scale, 6);

        if (fmod($scaled, 1.0) === 0.0 && abs($scaled) <= PHP_INT_MAX) {
            return (int) $scaled;
        }

        return $scaled;
    }

    private function formatNumber(float $value): string
    {
        $rounded = round($value, 6);

        if (fmod($rounded, 1.0) === 0.0 && abs($rounded) <= PHP_INT_MAX) {
            return (string) (int) $rounded;
        }

        return rtrim(rtrim(number_format($rounded, 6, '.', ''), '0'), '.');
    }

    /**
     * @param  array<string, mixed>  $filterSchema
     * @param  array<string, true>  $qbAllowedFields
     * @param  Filter<Model>|null  $filterObject
     * @param  AbstractTable<mixed>  $table
     * @return array{0: bool, 1: mixed}
     */
    private function validateFilterPatchValue(
        string $filterKey,
        mixed $filterValue,
        array $filterSchema,
        array $qbAllowedFields,
        ?Filter $filterObject,
        AbstractTable $table,
        Request $request,
    ): array {
        if ($filterValue === null) {
            return [true, null];
        }

        if ($filterValue === '' || $filterValue === []) {
            return [false, null];
        }

        $type = is_string($filterSchema['type'] ?? null) ? $filterSchema['type'] : 'callback';
        $isMultipleSelect = $type === 'multi_select'
            || (($type === 'select' || $type === 'async_select') && (bool) ($filterSchema['multiple'] ?? false));

        if ($isMultipleSelect) {
            if (! is_array($filterValue)) {
                return [false, null];
            }

            $items = [];

            foreach ($filterValue as $itemKey => $item) {
                if (! is_int($itemKey) || (! is_string($item) && ! is_int($item) && ! (is_float($item) && is_finite($item)))) {
                    return [false, null];
                }

                $clean = trim(Bcp47Locale::stripUnsafeBidiAndControl((string) $item));

                if ($clean === '') {
                    return [false, null];
                }

                $items[] = $clean;
            }

            if ($items === []) {
                return [false, null];
            }

            $cleanValue = array_values($items);
        } elseif ($type === 'select' || $type === 'trashed' || $type === 'async_select') {
            if (! is_string($filterValue) && ! is_int($filterValue) && ! (is_float($filterValue) && is_finite($filterValue))) {
                return [false, null];
            }

            $cleanValue = trim(Bcp47Locale::stripUnsafeBidiAndControl((string) $filterValue));

            if ($cleanValue === '') {
                return [false, null];
            }
        } elseif ($type === 'boolean') {
            if (is_bool($filterValue)) {
                $cleanValue = $filterValue;
            } elseif ($filterValue === 1 || $filterValue === 0) {
                $cleanValue = $filterValue === 1;
            } elseif (is_string($filterValue)) {
                $lower = strtolower(trim(Bcp47Locale::stripUnsafeBidiAndControl($filterValue)));

                if ($lower === 'true' || $lower === '1') {
                    $cleanValue = true;
                } elseif ($lower === 'false' || $lower === '0') {
                    $cleanValue = false;
                } else {
                    return [false, null];
                }
            } else {
                return [false, null];
            }
        } elseif ($type === 'number_range') {
            if (! is_array($filterValue) || $filterValue === [] || array_is_list($filterValue)) {
                return [false, null];
            }

            foreach (array_keys($filterValue) as $boundKey) {
                if (! in_array($boundKey, ['min', 'max'], true)) {
                    return [false, null];
                }
            }

            $rebuilt = [];
            $hasActiveBound = false;

            foreach (['min', 'max'] as $boundKey) {
                if (! array_key_exists($boundKey, $filterValue)) {
                    continue;
                }

                $bound = $filterValue[$boundKey];

                if ($bound === null || $bound === '') {
                    $rebuilt[$boundKey] = null;

                    continue;
                }

                if (is_int($bound) || (is_float($bound) && is_finite($bound))) {
                    $rebuilt[$boundKey] = $bound;
                    $hasActiveBound = true;

                    continue;
                }

                if (is_string($bound)) {
                    $clean = trim(Bcp47Locale::stripUnsafeBidiAndControl($bound));

                    if ($clean === '') {
                        $rebuilt[$boundKey] = null;

                        continue;
                    }

                    if (! is_numeric($clean)) {
                        return [false, null];
                    }

                    $rebuilt[$boundKey] = $clean;
                    $hasActiveBound = true;

                    continue;
                }

                return [false, null];
            }

            if (! $hasActiveBound) {
                return [false, null];
            }

            $cleanValue = $rebuilt;
        } elseif ($type === 'date_range') {
            if (! is_array($filterValue) || $filterValue === [] || array_is_list($filterValue)) {
                return [false, null];
            }

            foreach (array_keys($filterValue) as $dateKey) {
                if (! in_array($dateKey, ['from', 'to', 'preset'], true)) {
                    return [false, null];
                }
            }

            $rebuilt = [];
            $hasActiveField = false;

            foreach (['from', 'to', 'preset'] as $dateKey) {
                if (! array_key_exists($dateKey, $filterValue)) {
                    continue;
                }

                $entry = $filterValue[$dateKey];

                if ($entry === null || $entry === '') {
                    $rebuilt[$dateKey] = null;

                    continue;
                }

                if (! is_string($entry)) {
                    return [false, null];
                }

                $clean = trim(Bcp47Locale::stripUnsafeBidiAndControl($entry));

                if ($clean === '') {
                    $rebuilt[$dateKey] = null;

                    continue;
                }

                $rebuilt[$dateKey] = $clean;
                $hasActiveField = true;
            }

            if (! $hasActiveField) {
                return [false, null];
            }

            $cleanValue = $rebuilt;
        } elseif ($type === 'has_relation') {
            if (is_string($filterValue)) {
                $cleanOp = trim(Bcp47Locale::stripUnsafeBidiAndControl($filterValue));

                if (! in_array($cleanOp, ['has', 'doesnt_have'], true)) {
                    return [false, null];
                }

                $cleanValue = $cleanOp;
            } elseif ((bool) ($filterSchema['allow_count'] ?? true) && is_array($filterValue) && $filterValue !== [] && ! array_is_list($filterValue)) {
                foreach (array_keys($filterValue) as $relKey) {
                    if (! in_array($relKey, ['op', 'count'], true)) {
                        return [false, null];
                    }
                }

                $op = $filterValue['op'] ?? null;
                $count = $filterValue['count'] ?? null;

                if (! is_string($op)) {
                    return [false, null];
                }

                $cleanOp = trim(Bcp47Locale::stripUnsafeBidiAndControl($op));

                if (! in_array($cleanOp, ['gte', 'lte', 'eq'], true)) {
                    return [false, null];
                }

                if (is_int($count)) {
                    $intCount = $count;
                } elseif (is_string($count)) {
                    $cleanCount = trim(Bcp47Locale::stripUnsafeBidiAndControl($count));

                    if (filter_var($cleanCount, FILTER_VALIDATE_INT) === false) {
                        return [false, null];
                    }

                    $intCount = (int) $cleanCount;
                } else {
                    return [false, null];
                }

                if ($intCount < 0) {
                    return [false, null];
                }

                $cleanValue = ['op' => $cleanOp, 'count' => $intCount];
            } else {
                return [false, null];
            }
        } elseif ($type === 'query_builder') {
            if (! is_array($filterValue) || $filterValue === [] || array_is_list($filterValue) || $qbAllowedFields === []) {
                return [false, null];
            }

            if (AiStatePatchHelper::queryBuilderNodeHasDisallowedField($filterValue, $qbAllowedFields)) {
                return [false, null];
            }

            $cleanValue = $filterValue;
        } else {
            if (is_string($filterValue)) {
                $cleanValue = trim(Bcp47Locale::stripUnsafeBidiAndControl($filterValue));

                if ($cleanValue === '') {
                    return [false, null];
                }
            } elseif (is_int($filterValue) || (is_float($filterValue) && is_finite($filterValue)) || is_bool($filterValue) || is_array($filterValue)) {
                $cleanValue = $filterValue;
            } else {
                return [false, null];
            }
        }

        if ($filterObject !== null && Container::getInstance()->bound('validator')) {
            $filterRules = [];

            foreach ($filterObject->validationRulesForTable($table, $request, [$filterKey => $cleanValue]) as $subKey => $subRules) {
                $path = $subKey === '' ? $filterKey : "{$filterKey}.{$subKey}";
                $filterRules[$path] = $subRules;
            }

            if (Validator::make([$filterKey => $cleanValue], $filterRules)->fails()) {
                return [false, null];
            }
        }

        return [true, $cleanValue];
    }

    private function boundsEqual(mixed $currentFilter, int|float|null $targetMin, int|float|null $targetMax): bool
    {
        if (! is_array($currentFilter)) {
            return false;
        }

        $currMin = isset($currentFilter['min']) && is_numeric($currentFilter['min']) ? (float) $currentFilter['min'] : null;
        $currMax = isset($currentFilter['max']) && is_numeric($currentFilter['max']) ? (float) $currentFilter['max'] : null;
        $expMin = $targetMin !== null ? (float) $targetMin : null;
        $expMax = $targetMax !== null ? (float) $targetMax : null;

        $minMatches = ($currMin === null && $expMin === null)
            || ($currMin !== null && $expMin !== null && abs($currMin - $expMin) < 1e-9);
        $maxMatches = ($currMax === null && $expMax === null)
            || ($currMax !== null && $expMax !== null && abs($currMax - $expMax) < 1e-9);

        return $minMatches && $maxMatches;
    }

    private function sanitizeText(string $value, int $maxLength): string
    {
        $clean = Bcp47Locale::stripUnsafeBidiAndControl($value);
        $clean = (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $clean);
        $clean = trim($clean);

        return $clean !== '' ? mb_substr($clean, 0, $maxLength) : '';
    }
}
