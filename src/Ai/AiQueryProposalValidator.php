<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tabula\AbstractTable;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Ai\DTO\AiQueryProposal;
use Tabula\Ai\DTO\AiTableSchema;
use Tabula\Exceptions\AiProposalException;
use Tabula\Query\TableRequestValidator;
use Tabula\TableConfig;

/**
 * Sanitizes untrusted AI driver query proposals, validates strictly through TableRequestValidator,
 * records dropped/hallucinated fields, and builds preview chips for human confirmation.
 */
final class AiQueryProposalValidator
{
    /** @var list<string> */
    private const array ALLOWED_KEYS = [
        'search',
        'filters',
        'sort',
        'tab',
        'filter_presets',
        'group_by',
        'mode',
        'date_start',
        'date_end',
        'date_period',
        'per_page',
    ];

    public function __construct(
        private readonly TableRequestValidator $requestValidator,
    ) {}

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $currentState
     */
    public function validate(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        AiTableSchema $schema,
        AiQueryDriverResponse $response,
        array $currentState,
        string $mergeMode,
        Request $request,
        bool $cached = false,
    ): AiQueryProposal {
        $ambiguities = AiStatePatchHelper::sanitizeAmbiguities($response->ambiguities);
        $droppedFields = [];

        [$filtersByKey, $qbAllowedFields] = AiStatePatchHelper::indexSchemaFilters($schema);
        $sortableSet = array_flip($schema->sortableColumns);
        $tabLabels = AiStatePatchHelper::mapLabels($schema->tabs);
        $presetLabels = AiStatePatchHelper::mapLabels($schema->filterPresets);
        $groupLabels = AiStatePatchHelper::mapLabels($schema->groupByOptions);
        $modeLabels = AiStatePatchHelper::mapLabels($schema->viewModes);
        $colLabels = AiStatePatchHelper::mapLabels($schema->columns);

        $patch = [];

        foreach ($response->proposedState as $rawKey => $value) {
            $key = (string) $rawKey;

            if (AiStatePatchHelper::isPrototypePollutionKey($key) || ! in_array($key, self::ALLOWED_KEYS, true)) {
                $droppedFields[] = $key;

                continue;
            }

            if ($key === 'search') {
                if (! $schema->searchEnabled) {
                    if ($value !== null && $value !== '') {
                        $droppedFields[] = 'search';
                    }

                    continue;
                }

                if ($value === null || $value === '') {
                    if ($mergeMode === 'merge' && is_string($currentState['search'] ?? null) && $currentState['search'] !== '') {
                        $patch['search'] = null;
                    }

                    continue;
                }

                if (! is_string($value)) {
                    $droppedFields[] = 'search';

                    continue;
                }

                $cleaned = trim(AiStatePatchHelper::stripControlBytes($value));

                if ($cleaned !== '') {
                    $patch['search'] = $cleaned;
                } elseif ($mergeMode === 'merge' && is_string($currentState['search'] ?? null) && $currentState['search'] !== '') {
                    $patch['search'] = null;
                }

                continue;
            }

            if ($key === 'filters') {
                if (! is_array($value)) {
                    $droppedFields[] = 'filters';

                    continue;
                }

                $currentFilters = is_array($currentState['filters'] ?? null) ? $currentState['filters'] : [];
                $sanitizedFilters = [];

                foreach ($value as $rawFilterKey => $filterValue) {
                    $filterKey = (string) $rawFilterKey;

                    if (AiStatePatchHelper::isPrototypePollutionKey($filterKey)
                        || (is_array($filterValue) && AiStatePatchHelper::hasPrototypePollutionKeys($filterValue))) {
                        $droppedFields[] = "filters.{$filterKey}";

                        continue;
                    }

                    if (! isset($filtersByKey[$filterKey])) {
                        $droppedFields[] = "filters.{$filterKey}";

                        continue;
                    }

                    if (($filtersByKey[$filterKey]['type'] ?? null) === 'query_builder' && is_array($filterValue)) {
                        if (AiStatePatchHelper::queryBuilderNodeHasDisallowedField($filterValue, $qbAllowedFields[$filterKey] ?? [])) {
                            $droppedFields[] = "filters.{$filterKey}";

                            continue;
                        }
                    }

                    if ($filterValue === null || $filterValue === '' || $filterValue === []) {
                        $existingVal = $currentFilters[$filterKey] ?? null;

                        if ($mergeMode === 'merge' && $existingVal !== null && $existingVal !== '' && $existingVal !== []) {
                            $sanitizedFilters[$filterKey] = null;
                        }

                        continue;
                    }

                    $sanitizedFilters[$filterKey] = $filterValue;
                }

                if ($sanitizedFilters !== []) {
                    $patch['filters'] = $sanitizedFilters;
                }

                continue;
            }

            if ($key === 'sort') {
                if (! is_array($value) || AiStatePatchHelper::hasPrototypePollutionKeys($value)) {
                    $droppedFields[] = 'sort';

                    continue;
                }

                $validSorts = [];
                $seenCols = [];

                foreach ($value as $entry) {
                    if (! is_array($entry)) {
                        $droppedFields[] = 'sort';

                        continue;
                    }

                    $col = $entry['column'] ?? null;
                    $dir = $entry['direction'] ?? 'asc';

                    if (! is_string($col) || $col === '' || ! isset($sortableSet[$col])) {
                        $suffix = is_scalar($col) && (string) $col !== '' ? '.'.(string) $col : '';
                        $droppedFields[] = "sort{$suffix}";

                        continue;
                    }

                    if (! is_string($dir) || ! in_array(strtolower($dir), ['asc', 'desc'], true)) {
                        $droppedFields[] = "sort.{$col}";

                        continue;
                    }

                    if (isset($seenCols[$col])) {
                        continue;
                    }

                    if (count($validSorts) >= $schema->maxSortColumns) {
                        $droppedFields[] = "sort.{$col}";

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
                if ($value === null || $value === '') {
                    if ($mergeMode === 'merge' && is_string($currentState['tab'] ?? null) && $currentState['tab'] !== '') {
                        $patch['tab'] = null;
                    }

                    continue;
                }

                if (! is_string($value) || $tabLabels === [] || ! isset($tabLabels[$value])) {
                    $droppedFields[] = 'tab';

                    continue;
                }

                $patch['tab'] = $value;

                continue;
            }

            if ($key === 'filter_presets') {
                if (! is_array($value) || AiStatePatchHelper::hasPrototypePollutionKeys($value)) {
                    $droppedFields[] = 'filter_presets';

                    continue;
                }

                $validPresets = AiStatePatchHelper::sanitizePresetList($value, $presetLabels, $droppedFields);

                if ($validPresets !== []) {
                    $patch['filter_presets'] = $validPresets;
                }

                continue;
            }

            if ($key === 'group_by') {
                if ($value === null || $value === '') {
                    if ($mergeMode === 'merge' && is_string($currentState['group_by'] ?? null) && $currentState['group_by'] !== '') {
                        $patch['group_by'] = null;
                    }

                    continue;
                }

                if (! is_string($value) || ! isset($groupLabels[$value])) {
                    $droppedFields[] = 'group_by';

                    continue;
                }

                $patch['group_by'] = $value;

                continue;
            }

            if ($key === 'mode') {
                if ($value === null || $value === '') {
                    continue;
                }

                if (! is_string($value) || ! isset($modeLabels[$value])) {
                    $droppedFields[] = 'mode';

                    continue;
                }

                $patch['mode'] = $value;

                continue;
            }

            if ($key === 'per_page') {
                if ($value === null || $value === '') {
                    continue;
                }

                $intVal = is_int($value) ? $value : (is_string($value) && ctype_digit($value) ? (int) $value : null);

                if ($intVal === null || ($schema->perPageOptions !== [] && ! in_array($intVal, $schema->perPageOptions, true))) {
                    $droppedFields[] = 'per_page';

                    continue;
                }

                $patch['per_page'] = $intVal;

                continue;
            }

            if (in_array($key, ['date_start', 'date_end', 'date_period'], true)) {
                if ($value === null || $value === '') {
                    if ($mergeMode === 'merge' && is_string($currentState[$key] ?? null) && $currentState[$key] !== '') {
                        $patch[$key] = null;
                    }

                    continue;
                }

                $sanitizedDate = AiStatePatchHelper::sanitizeDateValue($key, $value, $droppedFields);

                if ($sanitizedDate !== null) {
                    $patch[$key] = $sanitizedDate;
                }
            }
        }

        $droppedFields = array_values(array_unique($droppedFields));

        if ($patch === []) {
            throw AiProposalException::emptyProposal($ambiguities, $droppedFields);
        }

        $baseState = $mergeMode === 'merge'
            ? AiStatePatchHelper::sanitizeBaseState($this->requestValidator, $table, $config, $currentState, $request, self::ALLOWED_KEYS)
            : [];

        $strictConfig = (clone $config)->strictApiValidation(true);
        $validatedState = AiStatePatchHelper::validatePatchIteratively(
            requestValidator: $this->requestValidator,
            table: $table,
            strictConfig: $strictConfig,
            baseState: $baseState,
            patch: $patch,
            mergeMode: $mergeMode,
            request: $request,
            droppedFields: $droppedFields,
        );

        if ($validatedState === null) {
            throw AiProposalException::emptyProposal($ambiguities, array_values(array_unique($droppedFields)));
        }

        $appliedChips = AiStatePatchHelper::buildAppliedChips(
            patch: $patch,
            filtersByKey: $filtersByKey,
            colLabels: $colLabels,
            tabLabels: $tabLabels,
            presetLabels: $presetLabels,
            groupLabels: $groupLabels,
            modeLabels: $modeLabels,
        );

        return new AiQueryProposal(
            proposalId: (string) Str::ulid(),
            validatedState: $validatedState,
            patch: $patch,
            appliedChips: $appliedChips,
            explanation: AiStatePatchHelper::sanitizeText($response->explanation, 500),
            confidence: max(0.0, min(1.0, $response->confidence)),
            ambiguities: $ambiguities,
            droppedFields: array_values(array_unique($droppedFields)),
            cached: $cached,
            schemaHash: $schema->schemaHash,
            usage: $response->usage,
        );
    }
}
