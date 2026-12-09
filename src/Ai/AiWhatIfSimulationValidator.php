<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Ai\DTO\AiSimulatableColumn;
use Tabula\Ai\DTO\AiTableSchema;
use Tabula\Ai\DTO\AiWhatIfCatalog;
use Tabula\Ai\DTO\AiWhatIfSimulationDriverResponse;
use Tabula\Ai\DTO\AiWhatIfSpec;
use Tabula\Ai\Enums\AiWhatIfOperation;
use Tabula\Exceptions\AiProposalException;
use Tabula\Query\TableRequestValidator;
use Tabula\TableConfig;

/**
 * Authoritatively validates both untrusted LLM What-If simulation responses and client spec_override payloads.
 */
final class AiWhatIfSimulationValidator
{
    /** @var list<string> */
    private const array SCOPE_PATCH_KEYS = [
        'search',
        'filters',
        'tab',
        'filter_presets',
        'date_start',
        'date_end',
        'date_period',
    ];

    /** @var list<string> */
    private const array BASE_STATE_KEYS = [
        'search',
        'filters',
        'tab',
        'filter_presets',
        'mode',
        'date_start',
        'date_end',
        'date_period',
        'now',
        'timezone',
    ];

    private const string MAX_CONSTANT_BOUND = '1000000000';

    private const string MIN_CONSTANT_BOUND = '-1000000000';

    public function __construct(
        private readonly TableRequestValidator $requestValidator,
    ) {}

    /**
     * Reject prototype-pollution keys anywhere in untrusted client request arrays.
     *
     * @param  array<mixed>  $data
     */
    public static function assertNoPrototypePollution(array $data, string $field = 'state'): void
    {
        AiStatePatchHelper::assertNoPrototypePollution($data, $field);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $rawCurrentState
     */
    public function validate(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        AiTableSchema $schema,
        AiWhatIfCatalog $catalog,
        AiWhatIfSimulationDriverResponse $response,
        array $rawCurrentState,
        Request $request,
        bool $isOverride = false,
    ): AiWhatIfSpec {
        self::assertNoPrototypePollution($rawCurrentState, 'state');

        if ($isOverride) {
            self::assertNoPrototypePollution($response->scopePatch, 'spec_override.scope_patch');
        }

        $ambiguities = AiStatePatchHelper::sanitizeAmbiguities($response->ambiguities);
        $droppedFields = [];

        if ($catalog->isEmpty()) {
            throw AiProposalException::simulationNoColumns($ambiguities, $droppedFields);
        }

        $targetCol = $catalog->findColumn($response->targetColumn);

        if ($targetCol === null) {
            throw AiProposalException::simulationInvalidTarget($response->targetColumn, $ambiguities, $droppedFields);
        }

        $operation = AiWhatIfOperation::tryFrom(strtolower(trim($response->operation)));

        if ($operation === null) {
            throw AiProposalException::simulationInvalidOperation($response->operation, $ambiguities, $droppedFields);
        }

        if (! (is_int($response->value) || is_float($response->value)) || ! is_finite((float) $response->value)) {
            throw AiProposalException::simulationInvalidOperand('Simulation operand must be a finite number.', $ambiguities, $droppedFields);
        }

        $valueDecimal = AiDecimalMath::normalizeDecimal($response->value);
        $this->assertOperandWithinBounds($operation, $valueDecimal, $targetCol, $ambiguities, $droppedFields);

        [$clampMinDecimal, $clampMaxDecimal] = $this->resolveClampBounds(
            rawClampMin: $response->clampMin,
            rawClampMax: $response->clampMax,
            operation: $operation,
            valueDecimal: $valueDecimal,
            targetCol: $targetCol,
            ambiguities: $ambiguities,
            droppedFields: $droppedFields,
        );

        $rawScopeApp = strtolower(trim($response->scopeApplication));
        if (in_array($rawScopeApp, ['active_view', 'full_table'], true)) {
            /** @var 'active_view'|'full_table' $scopeApplication */
            $scopeApplication = $rawScopeApp;
        } else {
            $scopeApplication = 'active_view';
            $droppedFields[] = 'scope_application';
        }

        $baseStateArray = $scopeApplication === 'active_view'
            ? AiStatePatchHelper::sanitizeBaseState($this->requestValidator, $table, $config, $rawCurrentState, $request, self::BASE_STATE_KEYS)
            : [];

        $baseState = $this->requestValidator->validateQueryStateArray(
            $table,
            (clone $config)->strictApiValidation(false),
            $baseStateArray,
            $request,
        );

        [$filtersByKey, $qbAllowedFields] = AiStatePatchHelper::indexSchemaFilters($schema);
        $tabLabels = AiStatePatchHelper::mapLabels($schema->tabs);
        $presetLabels = AiStatePatchHelper::mapLabels($schema->filterPresets);

        [$scopePatch, $expressedSubsetConstraint] = $this->sanitizeScopePatch(
            rawPatch: $response->scopePatch,
            schema: $schema,
            filtersByKey: $filtersByKey,
            qbAllowedFields: $qbAllowedFields,
            tabLabels: $tabLabels,
            presetLabels: $presetLabels,
            baseFilters: $baseState->filters,
            droppedFields: $droppedFields,
        );

        $strictConfig = (clone $config)->strictApiValidation(true);

        if ($scopePatch !== []) {
            $affectedState = AiStatePatchHelper::validatePatchIteratively(
                requestValidator: $this->requestValidator,
                table: $table,
                strictConfig: $strictConfig,
                baseState: $baseStateArray,
                patch: $scopePatch,
                mergeMode: 'merge',
                request: $request,
                droppedFields: $droppedFields,
            ) ?? $baseState;
        } else {
            $affectedState = $baseState;
        }

        if ($expressedSubsetConstraint && $scopePatch === []) {
            throw AiProposalException::simulationInvalidScope($ambiguities, array_values(array_unique($droppedFields)));
        }

        $groupBy = null;
        if ($response->groupBy !== null && trim($response->groupBy) !== '') {
            $candidateGroup = trim($response->groupBy);

            if ($catalog->findDimension($candidateGroup) !== null) {
                $groupBy = $candidateGroup;
            } else {
                $droppedFields[] = 'group_by';
            }
        }

        $scopeChips = AiStatePatchHelper::buildAppliedChips(
            patch: $scopePatch,
            filtersByKey: $filtersByKey,
            tabLabels: $tabLabels,
            presetLabels: $presetLabels,
        );

        $scenarioLabel = AiStatePatchHelper::sanitizeText($response->scenarioLabel, 120);
        if ($scenarioLabel === '') {
            $scenarioLabel = $this->defaultScenarioLabel($targetCol, $operation, $valueDecimal);
        }

        $explanation = AiStatePatchHelper::sanitizeText($response->explanation, 500);
        if ($explanation === '') {
            $explanation = $this->defaultExplanation($targetCol, $operation, $valueDecimal, $scopePatch);
        }

        return new AiWhatIfSpec(
            targetColumn: $targetCol->key,
            operation: $operation,
            valueDecimal: $valueDecimal,
            clampMinDecimal: $clampMinDecimal,
            clampMaxDecimal: $clampMaxDecimal,
            scopeApplication: $scopeApplication,
            baseState: $baseState,
            affectedState: $affectedState,
            scopePatch: $scopePatch,
            scopeChips: $scopeChips,
            groupBy: $groupBy,
            scenarioLabel: $scenarioLabel,
            explanation: $explanation,
            confidence: max(0.0, min(1.0, $response->confidence)),
            ambiguities: array_slice(array_values(array_unique($ambiguities)), 0, 10),
            droppedFields: array_values(array_unique($droppedFields)),
        );
    }

    /**
     * @param  list<string>  $ambiguities
     * @param  list<string>  $droppedFields
     * @return array{0: string|null, 1: string|null}
     */
    private function resolveClampBounds(
        int|float|null $rawClampMin,
        int|float|null $rawClampMax,
        AiWhatIfOperation $operation,
        string $valueDecimal,
        AiSimulatableColumn $targetCol,
        array &$ambiguities,
        array &$droppedFields,
    ): array {
        $clampMinDecimal = $this->validateSingleClampBound($rawClampMin, 'clamp_min', $ambiguities, $droppedFields);
        $clampMaxDecimal = $this->validateSingleClampBound($rawClampMax, 'clamp_max', $ambiguities, $droppedFields);

        if ($clampMinDecimal !== null && $clampMaxDecimal !== null
            && AiDecimalMath::compare($clampMinDecimal, $clampMaxDecimal) > 0) {
            $droppedFields[] = 'clamp_min';
            $droppedFields[] = 'clamp_max';
            $ambiguities[] = 'Ignored conflicting clamp bounds because clamp_min exceeded clamp_max.';
            $clampMinDecimal = null;
            $clampMaxDecimal = null;
        }

        if (! $targetCol->allowNegative) {
            $autoClampedZero = false;

            if ($clampMinDecimal !== null && AiDecimalMath::compare($clampMinDecimal, '0') < 0) {
                $clampMinDecimal = '0';
                $autoClampedZero = true;
            }

            if ($clampMaxDecimal !== null && AiDecimalMath::compare($clampMaxDecimal, '0') < 0) {
                $clampMaxDecimal = '0';
                $clampMinDecimal = '0';
                $autoClampedZero = true;
            }

            $canCrossZero = ($operation === AiWhatIfOperation::AddConstant && AiDecimalMath::compare($valueDecimal, '0') < 0)
                || ($operation === AiWhatIfOperation::FloorMin && AiDecimalMath::compare($valueDecimal, '0') < 0)
                || ($operation === AiWhatIfOperation::CapMax && AiDecimalMath::compare($valueDecimal, '0') < 0);

            if ($canCrossZero) {
                if ($clampMinDecimal === null || AiDecimalMath::compare($clampMinDecimal, '0') < 0) {
                    $clampMinDecimal = '0';
                }
                $autoClampedZero = true;
            }

            if ($autoClampedZero) {
                $ambiguities[] = "Column '{$targetCol->label}' cannot be negative; simulated values are clamped at 0.";
            }
        }

        return [$clampMinDecimal, $clampMaxDecimal];
    }

    /**
     * @param  list<string>  $ambiguities
     * @param  list<string>  $droppedFields
     */
    private function validateSingleClampBound(
        int|float|null $rawBound,
        string $fieldName,
        array $ambiguities,
        array $droppedFields,
    ): ?string {
        if ($rawBound === null) {
            return null;
        }

        if (! (is_int($rawBound) || is_float($rawBound)) || ! is_finite((float) $rawBound)) {
            throw AiProposalException::simulationInvalidOperand("{$fieldName} must be a finite number.", $ambiguities, $droppedFields);
        }

        $decimal = AiDecimalMath::normalizeDecimal($rawBound);

        if (AiDecimalMath::compare($decimal, self::MIN_CONSTANT_BOUND) < 0
            || AiDecimalMath::compare($decimal, self::MAX_CONSTANT_BOUND) > 0) {
            throw AiProposalException::simulationInvalidOperand("{$fieldName} must be between -1,000,000,000 and 1,000,000,000.", $ambiguities, $droppedFields);
        }

        return $decimal;
    }

    /**
     * @param  list<string>  $ambiguities
     * @param  list<string>  $droppedFields
     */
    private function assertOperandWithinBounds(
        AiWhatIfOperation $operation,
        string $valueDecimal,
        AiSimulatableColumn $targetCol,
        array $ambiguities,
        array $droppedFields,
    ): void {
        $valid = match ($operation) {
            AiWhatIfOperation::DiscountPercent => AiDecimalMath::compare($valueDecimal, '0') > 0
                && AiDecimalMath::compare($valueDecimal, '100') <= 0,
            AiWhatIfOperation::MarkupPercent => AiDecimalMath::compare($valueDecimal, '0') > 0
                && AiDecimalMath::compare($valueDecimal, '1000') <= 0,
            AiWhatIfOperation::MultiplyPercent => AiDecimalMath::compare($valueDecimal, '0') >= 0
                && AiDecimalMath::compare($valueDecimal, '1000') <= 0,
            AiWhatIfOperation::AddConstant => AiDecimalMath::compare($valueDecimal, '0') !== 0
                && AiDecimalMath::compare($valueDecimal, self::MIN_CONSTANT_BOUND) >= 0
                && AiDecimalMath::compare($valueDecimal, self::MAX_CONSTANT_BOUND) <= 0,
            AiWhatIfOperation::SetConstant => AiDecimalMath::compare($valueDecimal, self::MIN_CONSTANT_BOUND) >= 0
                && AiDecimalMath::compare($valueDecimal, self::MAX_CONSTANT_BOUND) <= 0
                && ($targetCol->allowNegative || AiDecimalMath::compare($valueDecimal, '0') >= 0),
            AiWhatIfOperation::CapMax, AiWhatIfOperation::FloorMin => AiDecimalMath::compare($valueDecimal, self::MIN_CONSTANT_BOUND) >= 0
                && AiDecimalMath::compare($valueDecimal, self::MAX_CONSTANT_BOUND) <= 0,
        };

        if (! $valid) {
            $detail = match ($operation) {
                AiWhatIfOperation::DiscountPercent => 'discount_percent must be > 0 and <= 100.',
                AiWhatIfOperation::MarkupPercent => 'markup_percent must be > 0 and <= 1000.',
                AiWhatIfOperation::MultiplyPercent => 'multiply_percent must be between 0 and 1000.',
                AiWhatIfOperation::AddConstant => 'add_constant must be non-zero and between -1,000,000,000 and 1,000,000,000.',
                AiWhatIfOperation::SetConstant => $targetCol->allowNegative
                    ? 'set_constant must be between -1,000,000,000 and 1,000,000,000.'
                    : "set_constant cannot be negative for column '{$targetCol->key}'.",
                AiWhatIfOperation::CapMax, AiWhatIfOperation::FloorMin => "{$operation->value} must be between -1,000,000,000 and 1,000,000,000.",
            };

            throw AiProposalException::simulationInvalidOperand($detail, $ambiguities, $droppedFields);
        }
    }

    /**
     * @param  array<string, mixed>  $rawPatch
     * @param  array<string, array<string, mixed>>  $filtersByKey
     * @param  array<string, array<string, true>>  $qbAllowedFields
     * @param  array<string, string>  $tabLabels
     * @param  array<string, string>  $presetLabels
     * @param  array<string, mixed>  $baseFilters
     * @param  list<string>  $droppedFields
     * @return array{0: array<string, mixed>, 1: bool}
     */
    private function sanitizeScopePatch(
        array $rawPatch,
        AiTableSchema $schema,
        array $filtersByKey,
        array $qbAllowedFields,
        array $tabLabels,
        array $presetLabels,
        array $baseFilters,
        array &$droppedFields,
    ): array {
        $patch = [];
        $expressedSubsetConstraint = false;

        foreach ($rawPatch as $rawKey => $value) {
            $key = (string) $rawKey;

            if (AiStatePatchHelper::isPrototypePollutionKey($key) || ! in_array($key, self::SCOPE_PATCH_KEYS, true)) {
                $droppedFields[] = $key;

                if (! in_array($key, ['sort', 'per_page', 'mode', 'group_by', 'page', 'cursor'], true)
                    && $value !== null
                    && $value !== ''
                    && $value !== []) {
                    $expressedSubsetConstraint = true;
                }

                continue;
            }

            if ($key === 'search') {
                if ($value === null || $value === '') {
                    continue;
                }

                $expressedSubsetConstraint = true;

                if (! $schema->searchEnabled || ! is_string($value)) {
                    $droppedFields[] = 'search';

                    continue;
                }

                $cleaned = trim(AiStatePatchHelper::stripControlBytes($value));

                if ($cleaned !== '') {
                    $patch['search'] = $cleaned;
                } else {
                    $droppedFields[] = 'search';
                }

                continue;
            }

            if ($key === 'filters') {
                if ($value === null || $value === []) {
                    continue;
                }

                if (! is_array($value)) {
                    $expressedSubsetConstraint = true;
                    $droppedFields[] = 'filters';

                    continue;
                }

                $sanitizedFilters = [];

                foreach ($value as $rawFilterKey => $filterValue) {
                    $filterKey = (string) $rawFilterKey;

                    if ($filterValue === null || $filterValue === '' || $filterValue === []) {
                        continue;
                    }

                    $expressedSubsetConstraint = true;

                    if (AiStatePatchHelper::isPrototypePollutionKey($filterKey)
                        || (is_array($filterValue) && AiStatePatchHelper::hasPrototypePollutionKeys($filterValue))) {
                        $droppedFields[] = "filters.{$filterKey}";

                        continue;
                    }

                    if (! isset($filtersByKey[$filterKey])) {
                        $droppedFields[] = "filters.{$filterKey}";

                        continue;
                    }

                    $filterType = $filtersByKey[$filterKey]['type'] ?? null;

                    if ($filterType === 'trashed'
                        && ! AiStatePatchHelper::isNonWideningTrashedTransition($baseFilters[$filterKey] ?? null, $filterValue)) {
                        $droppedFields[] = "filters.{$filterKey}";

                        continue;
                    }

                    if ($filterType === 'query_builder' && is_array($filterValue)) {
                        if (AiStatePatchHelper::queryBuilderNodeHasDisallowedField($filterValue, $qbAllowedFields[$filterKey] ?? [])) {
                            $droppedFields[] = "filters.{$filterKey}";

                            continue;
                        }
                    }

                    $sanitizedFilters[$filterKey] = $filterValue;
                }

                if ($sanitizedFilters !== []) {
                    $patch['filters'] = $sanitizedFilters;
                }

                continue;
            }

            if ($key === 'tab') {
                if ($value === null || $value === '') {
                    continue;
                }

                $expressedSubsetConstraint = true;

                if (! is_string($value) || $tabLabels === [] || ! isset($tabLabels[$value])) {
                    $droppedFields[] = 'tab';

                    continue;
                }

                $patch['tab'] = $value;

                continue;
            }

            if ($key === 'filter_presets') {
                if ($value === null || $value === []) {
                    continue;
                }

                $expressedSubsetConstraint = true;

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

            if (in_array($key, ['date_start', 'date_end', 'date_period'], true)) {
                if ($value === null || $value === '') {
                    continue;
                }

                $expressedSubsetConstraint = true;
                $sanitizedDate = AiStatePatchHelper::sanitizeDateValue($key, $value, $droppedFields);

                if ($sanitizedDate !== null) {
                    $patch[$key] = $sanitizedDate;
                }
            }
        }

        return [$patch, $expressedSubsetConstraint];
    }

    private function defaultScenarioLabel(AiSimulatableColumn $col, AiWhatIfOperation $op, string $valueDecimal): string
    {
        $label = match ($op) {
            AiWhatIfOperation::DiscountPercent => "{$valueDecimal}% discount on {$col->label}",
            AiWhatIfOperation::MarkupPercent => "+{$valueDecimal}% markup on {$col->label}",
            AiWhatIfOperation::MultiplyPercent => "{$valueDecimal}% scale on {$col->label}",
            AiWhatIfOperation::AddConstant => (str_starts_with($valueDecimal, '-') ? '' : '+')."{$valueDecimal} adjustment to {$col->label}",
            AiWhatIfOperation::SetConstant => "Set {$col->label} to {$valueDecimal}",
            AiWhatIfOperation::CapMax => "Cap {$col->label} at {$valueDecimal}",
            AiWhatIfOperation::FloorMin => "Floor {$col->label} at {$valueDecimal}",
        };

        return mb_substr($label, 0, 120);
    }

    /**
     * @param  array<string, mixed>  $scopePatch
     */
    private function defaultExplanation(AiSimulatableColumn $col, AiWhatIfOperation $op, string $valueDecimal, array $scopePatch): string
    {
        $scopeNote = $scopePatch === [] ? 'across all rows in scope' : 'to the matching subset within scope';

        return mb_substr(
            sprintf('Simulates %s (%s) on %s %s.', $op->value, $valueDecimal, $col->label, $scopeNote),
            0,
            500,
        );
    }
}
