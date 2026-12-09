<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Tabula\AbstractTable;
use Tabula\Actions\Action;
use Tabula\Actions\ActionField;
use Tabula\Actions\BulkEditAction;
use Tabula\Ai\DTO\AiActionCatalog;
use Tabula\Ai\DTO\AiActionDescriptor;
use Tabula\Ai\DTO\AiActionDriverResponse;
use Tabula\Ai\DTO\AiTableSchema;
use Tabula\Exceptions\AiProposalException;
use Tabula\Query\TableQueryState;
use Tabula\Query\TableRequestValidator;
use Tabula\Security\PolicyResolver;
use Tabula\TableConfig;

/**
 * Validates untrusted AI action proposals against the actor catalog, schema constraints, and ActionFields.
 */
final class AiActionProposalValidator
{
    /** @var list<string> */
    private const array TARGET_MODES = [
        'query',
        'current_selection',
        'context_row',
    ];

    public function __construct(
        private readonly AiActionCatalogBuilder $catalogBuilder,
        private readonly AiQueryProposalValidator $queryValidator,
        private readonly TableRequestValidator $requestValidator,
    ) {}

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $currentState
     * @return array{
     *     descriptor: AiActionDescriptor,
     *     action: Action<mixed>,
     *     scope: 'row'|'bulk',
     *     target_mode: 'query'|'current_selection'|'context_row',
     *     target_state: TableQueryState,
     *     input_values: array<string, mixed>,
     *     checked_fields: list<string>,
     *     input_errors: array<string, list<string>>,
     *     fields: list<array<string, mixed>>,
     *     is_bulk_edit: bool,
     *     dropped_fields: list<string>,
     *     explanation: string,
     *     confidence: float,
     *     ambiguities: list<string>,
     * }
     */
    public function validate(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        AiTableSchema $schema,
        AiActionCatalog $catalog,
        AiActionDriverResponse $response,
        array $currentState,
        bool $hasSelection,
        mixed $contextRowId,
        Request $request,
    ): array {
        $ambiguities = $this->sanitizeAmbiguities($response->ambiguities);
        $explanation = AiQueryProposalValidator::sanitizePlainText($response->explanation, 400);
        $confidence = max(0.0, min(1.0, $response->confidence));

        $actionKey = trim($response->actionKey);
        $scope = strtolower(trim($response->scope));

        if (! in_array($scope, ['row', 'bulk'], true) || $actionKey === '') {
            throw AiProposalException::actionNotAllowed(
                ambiguities: $ambiguities,
                provider: null,
                model: $response->model,
            );
        }

        /** @var 'row'|'bulk' $scope */
        $descriptor = $catalog->find($actionKey, $scope);
        $action = $descriptor !== null
            ? $this->catalogBuilder->findCallableAction($table, $config, $request, $actionKey, $scope)
            : null;

        if ($descriptor === null
            || $action === null
            || ! $action->isAiCallable()
            || ! PolicyResolver::authorizeAction($action, $table, $config, $request, null)
        ) {
            throw AiProposalException::actionNotAllowed(
                ambiguities: $ambiguities,
                model: $response->model,
            );
        }

        $droppedFields = [];
        $targetMode = strtolower(trim($response->targetMode));

        if (! in_array($targetMode, self::TARGET_MODES, true)) {
            throw AiProposalException::emptyProposal(
                ambiguities: $ambiguities,
                droppedFields: ['target_mode'],
                model: $response->model,
                reason: 'invalid_target_mode',
                message: trans('tabula::tabula.ai.actions.proposal_empty'),
            );
        }

        if ($targetMode === 'context_row') {
            if ($contextRowId === null) {
                throw AiProposalException::emptyProposal(
                    ambiguities: $ambiguities,
                    droppedFields: $droppedFields,
                    model: $response->model,
                    reason: 'missing_context_row',
                    message: trans('tabula::tabula.ai.actions.proposal_empty'),
                );
            }

            $targetState = $this->validateBaseQueryState($table, $config, $currentState, $request);
        } elseif ($targetMode === 'current_selection') {
            if (! $hasSelection) {
                throw AiProposalException::emptyProposal(
                    ambiguities: $ambiguities,
                    droppedFields: $droppedFields,
                    model: $response->model,
                    reason: 'missing_selection',
                    message: trans('tabula::tabula.ai.actions.proposal_empty'),
                );
            }

            $targetState = $this->validateBaseQueryState($table, $config, $currentState, $request);
        } else {
            // 'query': validate proposed target_query strictly through AiQueryProposalValidator in replace mode
            // and fail closed if dropping unsafe/invalid fields leaves an unconstrained query.
            $rawTargetQuery = $response->targetQuery;

            if ($rawTargetQuery === null || $rawTargetQuery === []) {
                throw AiProposalException::emptyProposal(
                    ambiguities: $ambiguities,
                    droppedFields: $droppedFields,
                    model: $response->model,
                    reason: 'empty_target_query',
                    message: trans('tabula::tabula.ai.actions.proposal_empty'),
                );
            }

            $filteredTargetQuery = $rawTargetQuery;

            foreach (['date_start', 'date_end', 'date_period'] as $dateKey) {
                if (array_key_exists($dateKey, $filteredTargetQuery)) {
                    if ($filteredTargetQuery[$dateKey] !== null && $filteredTargetQuery[$dateKey] !== '') {
                        $droppedFields[] = $dateKey;
                    }

                    unset($filteredTargetQuery[$dateKey]);
                }
            }

            if ($filteredTargetQuery === []) {
                throw AiProposalException::emptyProposal(
                    ambiguities: $ambiguities,
                    droppedFields: array_values(array_unique($droppedFields)),
                    model: $response->model,
                    reason: 'unconstrained_target_query',
                    message: trans('tabula::tabula.ai.actions.proposal_empty'),
                );
            }

            $queryProposal = $this->queryValidator->validate(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                schema: $schema,
                response: new DTO\AiQueryDriverResponse(
                    proposedState: $filteredTargetQuery,
                    explanation: $explanation,
                    confidence: $confidence,
                    ambiguities: $ambiguities,
                    usage: $response->usage,
                    model: $response->model,
                ),
                currentState: [],
                mergeMode: 'replace',
                request: $request,
                cached: false,
            );

            $droppedFields = array_merge($droppedFields, $queryProposal->droppedFields);
            $qs = $queryProposal->validatedState;
            $patch = $queryProposal->patch;

            $hasConstrainingPatch = isset($patch['search'])
                || isset($patch['filters'])
                || isset($patch['filter_presets'])
                || isset($patch['tab']);

            $hasActiveFilter = false;

            foreach ($qs->filters as $filterVal) {
                if ($this->hasNonEmptyConstraintValue($filterVal)) {
                    $hasActiveFilter = true;

                    break;
                }
            }

            $isUnconstrained = ! $hasConstrainingPatch
                || ($qs->search === ''
                    && ! $hasActiveFilter
                    && $qs->filterPresets === []
                    && $qs->tab === null);

            if ($isUnconstrained) {
                throw AiProposalException::emptyProposal(
                    ambiguities: $ambiguities,
                    droppedFields: array_values(array_unique($droppedFields)),
                    model: $response->model,
                    reason: 'unconstrained_target_query',
                    message: trans('tabula::tabula.ai.actions.proposal_empty'),
                );
            }

            $targetState = $qs;
        }

        $validatedInputs = $this->sanitizeAndValidateActionInputs(
            action: $action,
            rawInput: $response->inputValues,
            table: $table,
            request: $request,
            useDefaultsWhenMissing: true,
        );

        $droppedFields = array_values(array_unique(array_merge($droppedFields, $validatedInputs['dropped_fields'])));

        return [
            'descriptor' => $descriptor,
            'action' => $action,
            'scope' => $scope,
            'target_mode' => $targetMode,
            'target_state' => $targetState,
            'input_values' => $validatedInputs['input_values'],
            'checked_fields' => $validatedInputs['checked_fields'],
            'input_errors' => $validatedInputs['input_errors'],
            'fields' => $validatedInputs['fields'],
            'is_bulk_edit' => $action instanceof BulkEditAction,
            'dropped_fields' => $droppedFields,
            'explanation' => $explanation,
            'confidence' => $confidence,
            'ambiguities' => $ambiguities,
        ];
    }

    /**
     * Sanitize and non-fatally validate candidate action field inputs for both normal actions and BulkEditAction.
     *
     * @param  Action<mixed>  $action
     * @param  array<string, mixed>  $rawInput
     * @param  AbstractTable<mixed>  $table
     * @return array{
     *     input_values: array<string, mixed>,
     *     checked_fields: list<string>,
     *     input_errors: array<string, list<string>>,
     *     fields: list<array<string, mixed>>,
     *     dropped_fields: list<string>,
     * }
     */
    public function sanitizeAndValidateActionInputs(
        Action $action,
        array $rawInput,
        AbstractTable $table,
        Request $request,
        bool $useDefaultsWhenMissing = false,
        mixed $row = null,
    ): array {
        $isBulkEdit = $action instanceof BulkEditAction;
        $fieldSchemas = $action->resolveFieldsForTable($table, $request, $row);
        $fieldsByName = [];

        foreach ($action->getFields() as $field) {
            $fieldsByName[$field->getName()] = $field;
        }

        $schemaByName = [];

        foreach ($fieldSchemas as $fieldSchema) {
            if (is_string($fieldSchema['name'] ?? null)) {
                $schemaByName[$fieldSchema['name']] = $fieldSchema;
            }
        }

        $candidateMap = $rawInput;

        if ($isBulkEdit
            && array_key_exists('fields', $rawInput)
            && is_array($rawInput['fields'])
            && count($rawInput) === 1
        ) {
            /** @var array<string, mixed> $candidateMap */
            $candidateMap = $rawInput['fields'];
        }

        $droppedFields = [];
        $sanitizedValues = [];
        $checkedFields = [];

        foreach ($candidateMap as $rawKey => $value) {
            $key = (string) $rawKey;

            if (AiQueryProposalValidator::isPrototypePollutionKey($key)
                || (is_array($value) && AiQueryProposalValidator::hasPrototypePollutionKeys($value))
                || ! isset($fieldsByName[$key])
            ) {
                $droppedFields[] = "input.{$key}";

                continue;
            }

            $fieldObj = $fieldsByName[$key];
            $fieldSchema = $schemaByName[$key] ?? [];
            [$ok, $cleanValue, $partialDrop] = $this->sanitizeSingleFieldValue($fieldObj, $fieldSchema, $value);

            if ($partialDrop) {
                $droppedFields[] = "input.{$key}";
            }

            if (! $ok) {
                $droppedFields[] = "input.{$key}";

                continue;
            }

            $sanitizedValues[$key] = $cleanValue;

            if ($isBulkEdit && $cleanValue !== null && $cleanValue !== '') {
                $checkedFields[] = $key;
            }
        }

        if ($useDefaultsWhenMissing && ! $isBulkEdit) {
            foreach ($fieldSchemas as $fieldSchema) {
                $name = is_string($fieldSchema['name'] ?? null) ? $fieldSchema['name'] : '';

                if ($name === '' || array_key_exists($name, $sanitizedValues)) {
                    continue;
                }

                if (array_key_exists('default', $fieldSchema)) {
                    $sanitizedValues[$name] = $fieldSchema['default'];
                }
            }
        }

        $inputErrors = $this->collectNonFatalInputErrors(
            action: $action,
            isBulkEdit: $isBulkEdit,
            values: $sanitizedValues,
            checkedFields: $checkedFields,
            request: $request,
        );

        return [
            'input_values' => $sanitizedValues,
            'checked_fields' => array_values(array_unique($checkedFields)),
            'input_errors' => $inputErrors,
            'fields' => $fieldSchemas,
            'dropped_fields' => array_values(array_unique($droppedFields)),
        ];
    }

    /**
     * @return array<string, list<string>>
     */
    private function collectNonFatalInputErrors(
        Action $action,
        bool $isBulkEdit,
        array $values,
        array $checkedFields,
        Request $request,
    ): array {
        if ($action->getFields() === []) {
            return [];
        }

        if ($isBulkEdit) {
            $checkedValues = [];

            foreach ($checkedFields as $name) {
                if (array_key_exists($name, $values)) {
                    $checkedValues[$name] = $values[$name];
                }
            }

            if ($checkedValues === []) {
                return [];
            }

            $payload = ['fields' => $checkedValues];
        } else {
            $payload = $values;
        }

        try {
            $action->validateInput($payload, $request);

            return [];
        } catch (ValidationException $e) {
            $clean = [];

            foreach ($e->errors() as $errorKey => $messages) {
                $stripped = $errorKey;

                if (str_starts_with($stripped, 'input.fields.')) {
                    $stripped = substr($stripped, 13);
                } elseif (str_starts_with($stripped, 'input.')) {
                    $stripped = substr($stripped, 6);
                } elseif (str_starts_with($stripped, 'fields.')) {
                    $stripped = substr($stripped, 7);
                }

                if ($stripped === 'input' || $stripped === 'fields') {
                    $stripped = '_form';
                }

                $clean[$stripped] = array_values(array_map('strval', $messages));
            }

            return $clean;
        }
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array{0: bool, 1: mixed, 2: bool}
     */
    private function sanitizeSingleFieldValue(ActionField $field, array $schema, mixed $value): array
    {
        if ($value === null) {
            return [true, null, false];
        }

        $type = $field->getType();

        if ($type === 'multiselect' || $type === 'multi_select') {
            if (! is_array($value)) {
                return [false, null, true];
            }

            $allowed = $this->extractAllowedOptionValues($schema);
            $items = [];
            $partialDrop = false;

            foreach ($value as $entry) {
                if (! is_scalar($entry)) {
                    return [false, null, true];
                }

                $clean = trim(AiQueryProposalValidator::stripControlChars((string) $entry));

                if ($allowed !== [] && ! in_array($clean, $allowed, true)) {
                    $partialDrop = true;

                    continue;
                }

                $items[] = $clean;
            }

            return [true, array_values(array_unique($items)), $partialDrop];
        }

        if (is_array($value) || is_object($value)) {
            return [false, null, true];
        }

        if ($type === 'checkbox' || $type === 'toggle') {
            if (is_bool($value)) {
                return [true, $value, false];
            }

            if ($value === 1 || $value === '1' || (is_string($value) && strtolower(trim($value)) === 'true')) {
                return [true, true, false];
            }

            if ($value === 0 || $value === '0' || (is_string($value) && strtolower(trim($value)) === 'false')) {
                return [true, false, false];
            }

            return [false, null, true];
        }

        if ($type === 'number') {
            if (! is_numeric($value)) {
                return [true, is_string($value) ? AiQueryProposalValidator::sanitizePlainText($value, 120) : $value, false];
            }

            return [true, str_contains((string) $value, '.') ? (float) $value : (int) $value, false];
        }

        if (! is_scalar($value)) {
            return [false, null, true];
        }

        $cleanStr = AiQueryProposalValidator::sanitizePlainText((string) $value, 2000);

        if ($type === 'date' || $type === 'datetime') {
            if ($cleanStr === '') {
                return [true, '', false];
            }

            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $cleanStr) === 1) {
                $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $cleanStr);
                $errors = \DateTimeImmutable::getLastErrors();

                if ($dt === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
                    return [false, null, true];
                }

                return [true, $cleanStr, false];
            }

            $parsed = date_parse($cleanStr);

            if ($parsed['error_count'] > 0 || $parsed['warning_count'] > 0 || $parsed['year'] === false || $parsed['month'] === false || $parsed['day'] === false) {
                return [false, null, true];
            }

            return [true, $cleanStr, false];
        }

        if ($type === 'select') {
            $allowed = $this->extractAllowedOptionValues($schema);

            if ($allowed !== [] && $cleanStr !== '' && ! in_array($cleanStr, $allowed, true)) {
                // Reject hallucinated out-of-range option into dropped_fields so validation/human sees it was stripped.
                return [false, null, true];
            }
        }

        return [true, $cleanStr, false];
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return list<string>
     */
    private function extractAllowedOptionValues(array $schema): array
    {
        $allowed = [];

        foreach (is_array($schema['options'] ?? null) ? $schema['options'] : [] as $opt) {
            if (is_array($opt) && array_key_exists('value', $opt)) {
                $allowed[] = (string) $opt['value'];
            }
        }

        if (is_array($schema['options_map']['options'] ?? null)) {
            foreach ($schema['options_map']['options'] as $group) {
                if (! is_array($group)) {
                    continue;
                }

                foreach ($group as $opt) {
                    if (is_array($opt) && array_key_exists('value', $opt)) {
                        $allowed[] = (string) $opt['value'];
                    }
                }
            }
        }

        return array_values(array_unique($allowed));
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $currentState
     */
    private function validateBaseQueryState(
        AbstractTable $table,
        TableConfig $config,
        array $currentState,
        Request $request,
    ): TableQueryState {
        if ($currentState === []) {
            return $this->requestValidator->validateQueryStateArray($table, $config, [], $request);
        }

        try {
            return $this->requestValidator->validateQueryStateArray(
                $table,
                (clone $config)->strictApiValidation(false),
                $currentState,
                $request,
            );
        } catch (ValidationException) {
            return $this->requestValidator->validateQueryStateArray($table, $config, [], $request);
        }
    }

    /**
     * @param  list<string>  $ambiguities
     * @return list<string>
     */
    private function sanitizeAmbiguities(array $ambiguities): array
    {
        $cleaned = [];

        foreach ($ambiguities as $item) {
            if (! is_scalar($item)) {
                continue;
            }

            $text = AiQueryProposalValidator::sanitizePlainText((string) $item, 240);

            if ($text !== '') {
                $cleaned[] = $text;
            }

            if (count($cleaned) >= 5) {
                break;
            }
        }

        return $cleaned;
    }

    private function hasNonEmptyConstraintValue(mixed $value): bool
    {
        if ($value === null || $value === '' || $value === []) {
            return false;
        }

        if (is_array($value)) {
            foreach ($value as $entry) {
                if ($this->hasNonEmptyConstraintValue($entry)) {
                    return true;
                }
            }

            return false;
        }

        return true;
    }
}
