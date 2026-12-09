<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tabula\AbstractTable;
use Tabula\Actions\ActionField;
use Tabula\Actions\QuickCreateConfig;
use Tabula\Ai\DTO\AiQuickCreateDriverResponse;
use Tabula\Ai\DTO\AiQuickCreateFieldResult;
use Tabula\Ai\DTO\AiQuickCreateProposal;
use Tabula\Ai\DTO\AiQuickCreateSchema;
use Tabula\Exceptions\AiProposalException;
use Tabula\Support\Iso4217;
use Tabula\Support\ScalarNormalizer;
use Tabula\TableConfig;
use Throwable;

/**
 * Stateless 7-stage server validator, deterministic ISO-4217 money scaler,
 * conditional field resolver, and ActionField::validateFields() dry-run engine for FEAT-20.
 *
 * Strictly read-only: NEVER calls createUsing(), Model::save(), or database write paths.
 */
final class AiQuickCreateProposalValidator
{
    private const int MAX_DECIMAL_SCALE_EXP = 1000;

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $existingValues
     * @param  'fill_empty'|'overwrite'  $mergeMode
     */
    public function validate(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        QuickCreateConfig $quickCreate,
        AiQuickCreateSchema $schema,
        AiQuickCreateDriverResponse $response,
        array $existingValues,
        string $mergeMode,
        Request $request,
        bool $cached = false,
    ): AiQuickCreateProposal {
        $effectiveMergeMode = $mergeMode === 'overwrite' ? 'overwrite' : 'fill_empty';
        $overallConfidence = max(0.0, min(1.0, (float) $response->confidence));
        $explanation = $this->sanitizeText($response->explanation, 300);
        $topWarnings = $this->sanitizeWarnings($response->warnings);
        $droppedFields = [];

        /** @var array<string, ActionField> $allFieldsByName */
        $allFieldsByName = [];
        foreach ($quickCreate->getFields() as $field) {
            $allFieldsByName[$field->getName()] = $field;
        }

        /** @var array<string, array<string, mixed>> $allowedSchemaByName */
        $allowedSchemaByName = [];
        foreach ($schema->fields as $fieldSchema) {
            $name = is_string($fieldSchema['name'] ?? null) ? $fieldSchema['name'] : '';

            if ($name !== '') {
                $allowedSchemaByName[$name] = $fieldSchema;
            }
        }

        $sanitizedExisting = $this->sanitizeExistingValues($existingValues, $allowedSchemaByName);
        $sanitizedFieldMeta = $this->sanitizeFieldMetaMap($response->fieldMeta);

        /** @var array<string, mixed> $unwrappedValues */
        $unwrappedValues = [];
        /** @var array<string, array{confidence: float, source_excerpt: ?string, warning: ?string}> $fieldMeta */
        $fieldMeta = [];
        /** @var array<string, list<string>> $rejectedWarnings */
        $rejectedWarnings = [];

        // Stage 1: Prototype-pollution & unknown/excluded-field rejection.
        foreach ($response->extractedValues as $rawKey => $rawEntry) {
            $key = (string) $rawKey;

            if (self::isPrototypePollutionKey($key) || (is_array($rawEntry) && self::hasPrototypePollutionKeys($rawEntry))) {
                $droppedFields[] = $key;

                continue;
            }

            if (! isset($allowedSchemaByName[$key])) {
                $droppedFields[] = $key;

                continue;
            }

            $fieldSchema = $allowedSchemaByName[$key];
            $kind = is_string($fieldSchema['kind'] ?? null) ? $fieldSchema['kind'] : 'text';
            $baseMeta = $sanitizedFieldMeta[$key] ?? [];

            if (is_array($rawEntry)) {
                $hasStructuredEnvelope = array_key_exists('value', $rawEntry)
                    || array_key_exists('major_amount', $rawEntry)
                    || array_key_exists('currency', $rawEntry)
                    || array_key_exists('raw_text', $rawEntry);

                if (! $hasStructuredEnvelope) {
                    $droppedFields[] = $key;
                    $rejectedWarnings[$key][] = "Invalid structured payload for {$allFieldsByName[$key]->getLabel()}.";

                    continue;
                }

                $fieldMeta[$key] = $this->mergeEntryMeta($rawEntry, $baseMeta, $overallConfidence);
                $unwrappedValues[$key] = $kind === 'money'
                    ? [
                        'major_amount' => $rawEntry['major_amount'] ?? ($rawEntry['value'] ?? null),
                        'currency' => $rawEntry['currency'] ?? null,
                        'raw_text' => $rawEntry['raw_text'] ?? null,
                    ]
                    : ($rawEntry['value'] ?? null);

                continue;
            }

            $fieldMeta[$key] = $this->mergeEntryMeta([], $baseMeta, $overallConfidence);
            $unwrappedValues[$key] = $rawEntry;
        }

        // Stage 2 (Pass 1): Non-money independent field coercion (including sibling currency fields).
        /** @var array<string, mixed> $pass1Values */
        $pass1Values = [];
        /** @var array<string, string> $deferredDependentSelects */
        $deferredDependentSelects = [];
        /** @var array<string, string> $normalizedNotes */
        $normalizedNotes = [];
        /** @var array<string, list<string>> $fieldWarnings */
        $fieldWarnings = [];
        /** @var array<string, bool> $highSeverityReview */
        $highSeverityReview = [];

        foreach ($allowedSchemaByName as $name => $fieldSchema) {
            $kind = is_string($fieldSchema['kind'] ?? null) ? $fieldSchema['kind'] : 'text';

            if ($kind === 'money' || ! array_key_exists($name, $unwrappedValues)) {
                continue;
            }

            $field = $allFieldsByName[$name] ?? null;

            if (! $field instanceof ActionField) {
                continue;
            }

            $meta = $fieldMeta[$name] ?? ['confidence' => $overallConfidence, 'source_excerpt' => null, 'warning' => null];

            if ($meta['warning'] !== null) {
                $fieldWarnings[$name][] = $meta['warning'];
            }

            $rawValue = $unwrappedValues[$name];

            if ($rawValue === null) {
                continue;
            }

            $coerced = $this->coerceNonMoneyField(
                field: $field,
                kind: $kind,
                rawValue: $rawValue,
                schema: $schema,
                sourceExcerpt: $meta['source_excerpt'],
                request: $request,
            );

            if ($coerced['status'] === 'omit') {
                continue;
            }

            if ($coerced['status'] === 'reject') {
                $droppedFields[] = $name;
                $rejectedWarnings[$name][] = $coerced['warning'] ?? "Invalid value for {$field->getLabel()}.";

                continue;
            }

            if ($coerced['status'] === 'defer_dependent_select') {
                $deferredDependentSelects[$name] = (string) $coerced['value'];

                continue;
            }

            $pass1Values[$name] = $coerced['value'];

            if ($coerced['note'] !== null) {
                $normalizedNotes[$name] = $coerced['note'];
            }
        }

        // Stage 3 (Pass 2): Deterministic ISO-4217 money conversion (zero float multiplication).
        /** @var array<string, mixed> $pass2Values */
        $pass2Values = [];
        /** @var array<string, string> $autoFilledCurrency */
        $autoFilledCurrency = [];

        foreach ($allowedSchemaByName as $name => $fieldSchema) {
            $kind = is_string($fieldSchema['kind'] ?? null) ? $fieldSchema['kind'] : 'text';

            if ($kind !== 'money' || ! array_key_exists($name, $unwrappedValues)) {
                continue;
            }

            $field = $allFieldsByName[$name] ?? null;

            if (! $field instanceof ActionField) {
                continue;
            }

            $meta = $fieldMeta[$name] ?? ['confidence' => $overallConfidence, 'source_excerpt' => null, 'warning' => null];

            if ($meta['warning'] !== null) {
                $fieldWarnings[$name][] = $meta['warning'];
            }

            $rawMoney = $unwrappedValues[$name];

            if ($rawMoney === null) {
                continue;
            }

            $moneyResult = $this->convertMoneyField(
                field: $field,
                fieldSchema: $fieldSchema,
                rawMoney: $rawMoney,
                pass1Values: $pass1Values,
                sanitizedExisting: $sanitizedExisting,
                allFieldsByName: $allFieldsByName,
                allowedSchemaByName: $allowedSchemaByName,
                mergeMode: $effectiveMergeMode,
                request: $request,
            );

            if ($moneyResult['status'] === 'omit') {
                continue;
            }

            if ($moneyResult['status'] === 'reject') {
                $droppedFields[] = $name;
                $rejectedWarnings[$name][] = $moneyResult['warning'] ?? "Invalid monetary amount for {$field->getLabel()}.";

                continue;
            }

            $pass2Values[$name] = $moneyResult['value'];

            if ($moneyResult['note'] !== null) {
                $normalizedNotes[$name] = $moneyResult['note'];
            }

            if ($moneyResult['mismatch_warning'] !== null) {
                $fieldWarnings[$name][] = $moneyResult['mismatch_warning'];
                $highSeverityReview[$name] = true;
                $fieldMeta[$name] = [
                    'confidence' => min($meta['confidence'], 0.55),
                    'source_excerpt' => $meta['source_excerpt'],
                    'warning' => $meta['warning'],
                ];
            }

            if ($moneyResult['auto_fill_currency'] !== null) {
                [$currencyFieldName, $currencyValue, $currencyNote] = $moneyResult['auto_fill_currency'];
                $autoFilledCurrency[$currencyFieldName] = $currencyValue;
                $normalizedNotes[$currencyFieldName] ??= $currencyNote;
                $fieldMeta[$currencyFieldName] ??= [
                    'confidence' => $meta['confidence'],
                    'source_excerpt' => $meta['source_excerpt'],
                    'warning' => null,
                ];
            }
        }

        // Stage 4 (Pass 3): Merge strategy & conditional field resolution (visibleWhen, optionsMap).
        /** @var array<string, mixed> $mergedValues */
        $mergedValues = [];

        foreach ($quickCreate->getFields() as $field) {
            $name = $field->getName();

            if ($field->hasDefault()) {
                $defaultVal = ScalarNormalizer::enumValue($field->getDefault());
                $mergedValues[$name] = $defaultVal;
            }
        }

        foreach ($sanitizedExisting as $name => $val) {
            $mergedValues[$name] = $val;
        }

        /** @var array<string, mixed> $extractedCandidates */
        $extractedCandidates = [...$pass1Values, ...$pass2Values, ...$deferredDependentSelects];

        foreach ($autoFilledCurrency as $currField => $currVal) {
            if (! array_key_exists($currField, $extractedCandidates)) {
                $extractedCandidates[$currField] = $currVal;
            }
        }

        /** @var array<string, true> $extractedApplied */
        $extractedApplied = [];

        foreach ($extractedCandidates as $name => $candidateValue) {
            $field = $allFieldsByName[$name] ?? null;

            if (! $field instanceof ActionField) {
                continue;
            }

            if ($effectiveMergeMode === 'fill_empty'
                && array_key_exists($name, $sanitizedExisting)
                && ! $this->isExistingValueEmptyForMerge($field, $sanitizedExisting[$name])
            ) {
                $mergedValues[$name] = $sanitizedExisting[$name];

                continue;
            }

            $mergedValues[$name] = $candidateValue;
            $extractedApplied[$name] = true;
        }

        // Resolve visibility iteratively so chained visibleWhen conditions settle cleanly.
        $maxPasses = max(1, count($allFieldsByName));
        for ($pass = 0; $pass < $maxPasses; $pass++) {
            $changed = false;

            foreach ($quickCreate->getFields() as $field) {
                $name = $field->getName();

                if (! $field->isVisible($mergedValues)) {
                    if (array_key_exists($name, $mergedValues)) {
                        unset($mergedValues[$name]);
                        $changed = true;
                    }

                    if (isset($extractedApplied[$name])) {
                        unset($extractedApplied[$name]);
                        $droppedFields[] = $name;
                        $changed = true;
                    }
                }
            }

            if (! $changed) {
                break;
            }
        }

        // Re-validate dependent optionsMap selects against the resolved parent value.
        foreach ($quickCreate->getFields() as $field) {
            $name = $field->getName();

            if (! $field->isVisible($mergedValues)) {
                continue;
            }

            if ($field->getType() !== 'select' || $field->getOptionsMapField() === null) {
                continue;
            }

            if (! isset($extractedApplied[$name])) {
                continue;
            }

            $parentField = $field->getOptionsMapField();
            $parentVal = $mergedValues[$parentField] ?? null;
            $parentKey = is_scalar($parentVal) ? (string) $parentVal : '';
            $optionsMap = $field->resolveOptionsMap();
            $allowedOptions = $optionsMap[$parentKey] ?? [];

            $candidateStr = is_scalar($mergedValues[$name] ?? null) ? (string) $mergedValues[$name] : '';
            $matched = $this->matchSelectOption($candidateStr, $allowedOptions);

            if ($matched === null) {
                unset($extractedApplied[$name], $mergedValues[$name]);
                $droppedFields[] = $name;
                $rejectedWarnings[$name][] = "Value '{$candidateStr}' is not valid for selected {$parentField}.";

                if ($effectiveMergeMode === 'fill_empty' && array_key_exists($name, $sanitizedExisting)) {
                    $mergedValues[$name] = $sanitizedExisting[$name];
                }

                continue;
            }

            $mergedValues[$name] = $matched['value'];

            if ($matched['note'] !== null) {
                $normalizedNotes[$name] = $matched['note'];
            }
        }

        $droppedFields = array_values(array_unique($droppedFields));

        // Stage 5: Empty-extraction guard -> 422 ai_proposal_empty.
        if ($extractedApplied === []) {
            throw AiProposalException::emptyProposal(
                ambiguities: $topWarnings,
                droppedFields: $droppedFields,
            );
        }

        // Stage 6: Authoritative Laravel validation / Precognition dry-run (NEVER writes to DB).
        /** @var array<string, list<string>> $dryRunErrors */
        $dryRunErrors = [];

        try {
            ActionField::validateFields(
                fields: $quickCreate->getFields(),
                rawInput: $mergedValues,
                request: $request,
            );
        } catch (ValidationException $e) {
            foreach ($e->errors() as $errKey => $messages) {
                $dryRunErrors[(string) $errKey] = array_values(array_map('strval', $messages));
            }
        }

        /** @var array<string, list<string>> $validationErrors */
        $validationErrors = [];
        /** @var list<array{field: string, label: string, reason: string}> $missingRequiredFields */
        $missingRequiredFields = [];
        /** @var array<string, true> $missingFieldSet */
        $missingFieldSet = [];

        foreach ($quickCreate->getFields() as $field) {
            $name = $field->getName();

            if (! $field->isVisible($mergedValues)) {
                continue;
            }

            $fieldErrors = $dryRunErrors[$name] ?? [];
            $isMissingRequired = $field->isRequiredFor($mergedValues) && $this->isFieldValueMissing($name, $mergedValues);

            if ($isMissingRequired && ! isset($extractedApplied[$name])) {
                $missingFieldSet[$name] = true;
                $missingRequiredFields[] = [
                    'field' => $name,
                    'label' => $field->getLabel(),
                    'reason' => $fieldErrors[0] ?? "{$field->getLabel()} is required.",
                ];

                continue;
            }

            if ($fieldErrors !== []) {
                $validationErrors[$name] = $fieldErrors;
            }
        }

        // Stage 7: Assemble proposal values, per-field results, and readiness flags.
        /** @var array<string, mixed> $proposalValues */
        $proposalValues = [];
        /** @var array<string, AiQuickCreateFieldResult> $fieldResults */
        $fieldResults = [];
        $anyNeedsReview = false;

        foreach ($quickCreate->getFields() as $field) {
            $name = $field->getName();

            if (! $field->isVisible($mergedValues)) {
                continue;
            }

            $hasValue = array_key_exists($name, $mergedValues)
                && $mergedValues[$name] !== null
                && $mergedValues[$name] !== '';

            if ($hasValue) {
                $proposalValues[$name] = $mergedValues[$name];
            }

            $errors = $validationErrors[$name] ?? [];
            $warnings = array_values(array_unique(array_merge(
                $fieldWarnings[$name] ?? [],
                $rejectedWarnings[$name] ?? [],
            )));

            if (isset($missingFieldSet[$name])) {
                $status = 'missing_required';
                $confidence = 0.0;
                $value = null;
            } elseif (isset($rejectedWarnings[$name]) && ! isset($extractedApplied[$name])) {
                $status = 'rejected';
                $confidence = 0.0;
                $value = $hasValue ? $mergedValues[$name] : null;
            } elseif (isset($extractedApplied[$name])) {
                if ($errors !== [] || isset($highSeverityReview[$name])) {
                    $status = 'needs_review';
                    $anyNeedsReview = true;
                } else {
                    $status = 'filled';
                }

                $confidence = $fieldMeta[$name]['confidence'] ?? $overallConfidence;
                $value = $proposalValues[$name] ?? null;
            } else {
                $status = 'unchanged';
                $confidence = 1.0;
                $value = $hasValue ? $mergedValues[$name] : null;
            }

            $fieldResults[$name] = new AiQuickCreateFieldResult(
                field: $name,
                label: $field->getLabel(),
                status: $status,
                value: $value,
                confidence: $confidence,
                sourceExcerpt: $fieldMeta[$name]['source_excerpt'] ?? null,
                normalizedNote: $normalizedNotes[$name] ?? null,
                warnings: $warnings,
                validationErrors: $errors,
            );
        }

        $readyToCreate = $missingRequiredFields === [] && $validationErrors === [] && ! $anyNeedsReview;

        return new AiQuickCreateProposal(
            proposalId: (string) Str::ulid(),
            schemaHash: $schema->schemaHash,
            mergeMode: $effectiveMergeMode,
            values: $proposalValues,
            fields: $fieldResults,
            validationErrors: $validationErrors,
            missingRequiredFields: $missingRequiredFields,
            droppedFields: $droppedFields,
            warnings: $topWarnings,
            explanation: $explanation,
            confidence: $overallConfidence,
            readyToCreate: $readyToCreate,
            cached: $cached,
            usage: $response->usage,
        );
    }

    /**
     * Exact string-decimal ISO-4217 money scaling without float multiplication.
     */
    public static function scaleDecimalMoney(string $decimalStr, int $exponent, bool $inMinorUnits): int|float|null
    {
        $trimmed = trim($decimalStr);

        if (preg_match('/^([+-])?(?:(\d+)(?:\.(\d*))?|\.(\d+))(?:[eE]([+-]?\d+))?$/', $trimmed, $matches) !== 1) {
            return null;
        }

        $sign = $matches[1] ?? '';
        $negative = $sign === '-';
        $intPart = $matches[2] ?? '';
        $fracPart = ($matches[3] ?? '') !== '' ? $matches[3] : ($matches[4] ?? '');
        $sciExpRaw = $matches[5] ?? '';
        $sciExp = $sciExpRaw !== '' ? (int) $sciExpRaw : 0;

        if (abs($sciExp) > self::MAX_DECIMAL_SCALE_EXP || $exponent < 0 || $exponent > 8) {
            return null;
        }

        $digits = $intPart.$fracPart;
        $decPos = strlen($intPart) + $sciExp;
        $cutIndex = $decPos + $exponent;

        if ($cutIndex < 0) {
            $scaledAbs = 0;
        } else {
            if ($cutIndex === 0) {
                $wholeDigits = '0';
                $nextDigit = strlen($digits) > 0 ? $digits[0] : '0';
            } else {
                $padded = strlen($digits) < $cutIndex
                    ? str_pad($digits, $cutIndex, '0', STR_PAD_RIGHT)
                    : $digits;
                $wholeDigits = substr($padded, 0, $cutIndex);
                $nextDigit = strlen($padded) > $cutIndex ? $padded[$cutIndex] : '0';
            }

            $wholeDigits = ltrim($wholeDigits, '0');
            $wholeDigits = $wholeDigits === '' ? '0' : $wholeDigits;

            if ($nextDigit >= '5') {
                $wholeDigits = self::incrementDigitString($wholeDigits);
            }

            $maxAllowedStr = (string) intdiv(PHP_INT_MAX, 2);

            if (strlen($wholeDigits) > strlen($maxAllowedStr)
                || (strlen($wholeDigits) === strlen($maxAllowedStr) && strcmp($wholeDigits, $maxAllowedStr) > 0)
            ) {
                return null;
            }

            $scaledAbs = (int) $wholeDigits;
        }

        $signedMinor = ($negative && $scaledAbs !== 0) ? -$scaledAbs : $scaledAbs;

        if ($inMinorUnits || $exponent === 0) {
            return $signedMinor;
        }

        $absStr = (string) abs($signedMinor);

        if (strlen($absStr) <= $exponent) {
            $absStr = str_pad($absStr, $exponent + 1, '0', STR_PAD_LEFT);
        }

        $splitAt = strlen($absStr) - $exponent;
        $majorInt = substr($absStr, 0, $splitAt);
        $majorFrac = rtrim(substr($absStr, $splitAt), '0');
        $prefix = $signedMinor < 0 ? '-' : '';

        if ($majorFrac === '') {
            return (int) ($prefix.$majorInt);
        }

        return (float) ($prefix.$majorInt.'.'.$majorFrac);
    }

    private static function incrementDigitString(string $digits): string
    {
        $chars = str_split($digits);
        $carry = 1;

        for ($i = count($chars) - 1; $i >= 0 && $carry > 0; $i--) {
            $sum = ((int) $chars[$i]) + $carry;
            $chars[$i] = (string) ($sum % 10);
            $carry = intdiv($sum, 10);
        }

        if ($carry > 0) {
            array_unshift($chars, (string) $carry);
        }

        return implode('', $chars);
    }

    /**
     * @return array{status: 'ok'|'omit'|'reject'|'defer_dependent_select', value?: mixed, note?: ?string, warning?: ?string}
     */
    private function coerceNonMoneyField(
        ActionField $field,
        string $kind,
        mixed $rawValue,
        AiQuickCreateSchema $schema,
        ?string $sourceExcerpt,
        Request $request,
    ): array {
        if ($kind === 'text' || $kind === 'textarea') {
            if (! is_string($rawValue) && ! is_int($rawValue) && ! is_float($rawValue)) {
                return ['status' => 'reject', 'warning' => "Expected text value for {$field->getLabel()}."];
            }

            $text = (string) $rawValue;

            if ($kind === 'textarea') {
                $text = str_replace(["\r\n", "\r"], "\n", $text);
                $text = trim($this->stripControlBytes($text));
            } else {
                $text = preg_replace('/[\r\n\t]+/', ' ', $text) ?? $text;
                $text = trim($this->stripControlBytes($text));
            }

            if ($text === '') {
                return ['status' => 'omit'];
            }

            return ['status' => 'ok', 'value' => $text, 'note' => null];
        }

        if ($kind === 'number') {
            $parsed = $this->parseNumericScalar($rawValue);

            if ($parsed['status'] !== 'ok') {
                return ['status' => $parsed['status'], 'warning' => "Invalid numeric value for {$field->getLabel()}."];
            }

            $numeric = $parsed['value'];
            $hasIntegerRule = in_array('integer', $field->getRules(), true);

            if ($hasIntegerRule && is_float($numeric) && fmod($numeric, 1.0) === 0.0 && abs($numeric) <= (float) PHP_INT_MAX) {
                $numeric = (int) $numeric;
            }

            return ['status' => 'ok', 'value' => $numeric, 'note' => $parsed['note']];
        }

        if ($kind === 'select') {
            if (! is_string($rawValue) && ! is_int($rawValue) && ! is_float($rawValue)) {
                return ['status' => 'reject', 'warning' => "Expected option value for {$field->getLabel()}."];
            }

            $rawStr = trim($this->stripControlBytes((string) $rawValue));

            if ($rawStr === '') {
                return ['status' => 'omit'];
            }

            if ($field->getOptionsMapField() !== null) {
                return ['status' => 'defer_dependent_select', 'value' => $rawStr];
            }

            $matched = $this->matchSelectOption($rawStr, $field->resolveOptions($request));

            if ($matched === null) {
                return [
                    'status' => 'reject',
                    'warning' => "Value '{$rawStr}' is not a valid option for {$field->getLabel()}.",
                ];
            }

            return ['status' => 'ok', 'value' => $matched['value'], 'note' => $matched['note']];
        }

        if ($kind === 'date') {
            if (! is_string($rawValue)) {
                return ['status' => 'reject', 'warning' => "Expected YYYY-MM-DD date for {$field->getLabel()}."];
            }

            $clean = trim($this->stripControlBytes($rawValue));

            if ($clean === '') {
                return ['status' => 'omit'];
            }

            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $clean) !== 1) {
                return ['status' => 'reject', 'warning' => "Date '{$clean}' must match YYYY-MM-DD."];
            }

            try {
                $parsedDate = CarbonImmutable::createFromFormat('!Y-m-d', $clean);
            } catch (Throwable) {
                $parsedDate = false;
            }

            if (! $parsedDate instanceof CarbonImmutable || $parsedDate->format('Y-m-d') !== $clean) {
                return ['status' => 'reject', 'warning' => "Date '{$clean}' is not a valid calendar date."];
            }

            $note = ($sourceExcerpt !== null && ! str_contains($sourceExcerpt, $clean))
                ? "Resolved relative to {$schema->currentDate} ({$schema->timezone})"
                : null;

            return ['status' => 'ok', 'value' => $clean, 'note' => $note];
        }

        if ($kind === 'boolean') {
            if (is_bool($rawValue)) {
                return ['status' => 'ok', 'value' => $rawValue, 'note' => null];
            }

            if ($rawValue === 1 || $rawValue === 0) {
                return ['status' => 'ok', 'value' => $rawValue === 1, 'note' => null];
            }

            if (is_string($rawValue)) {
                $normalized = strtolower(trim($this->stripControlBytes($rawValue)));

                if ($normalized === '') {
                    return ['status' => 'omit'];
                }

                if ($normalized === 'true' || $normalized === '1') {
                    return ['status' => 'ok', 'value' => true, 'note' => null];
                }

                if ($normalized === 'false' || $normalized === '0') {
                    return ['status' => 'ok', 'value' => false, 'note' => null];
                }
            }

            return ['status' => 'reject', 'warning' => "Ambiguous boolean value for {$field->getLabel()}."];
        }

        return ['status' => 'reject', 'warning' => "Unsupported field kind [{$kind}]."];
    }

    /**
     * @param  array<string, mixed>  $fieldSchema
     * @param  array<string, mixed>  $pass1Values
     * @param  array<string, mixed>  $sanitizedExisting
     * @param  array<string, ActionField>  $allFieldsByName
     * @param  array<string, array<string, mixed>>  $allowedSchemaByName
     * @param  'fill_empty'|'overwrite'  $mergeMode
     * @return array{
     *     status: 'ok'|'omit'|'reject',
     *     value?: int|float,
     *     note?: ?string,
     *     mismatch_warning?: ?string,
     *     auto_fill_currency?: array{0: string, 1: string, 2: string}|null,
     *     warning?: ?string,
     * }
     */
    private function convertMoneyField(
        ActionField $field,
        array $fieldSchema,
        mixed $rawMoney,
        array $pass1Values,
        array $sanitizedExisting,
        array $allFieldsByName,
        array $allowedSchemaByName,
        string $mergeMode,
        Request $request,
    ): array {
        $snippetCurrency = null;
        $rawText = null;

        if (is_array($rawMoney)) {
            $rawAmount = $rawMoney['major_amount'] ?? ($rawMoney['value'] ?? null);

            if (is_string($rawMoney['currency'] ?? null)) {
                $candidateCurr = strtoupper(trim($this->stripControlBytes($rawMoney['currency'])));

                if (preg_match('/^[A-Z]{3}$/', $candidateCurr) === 1) {
                    $snippetCurrency = $candidateCurr;
                }
            }

            if (is_string($rawMoney['raw_text'] ?? null)) {
                $cleanedRaw = $this->sanitizeText($rawMoney['raw_text'], 64);
                $rawText = $cleanedRaw !== '' ? $cleanedRaw : null;
            }
        } else {
            $rawAmount = $rawMoney;
        }

        if ($rawAmount === null || $rawAmount === '') {
            return ['status' => 'omit'];
        }

        $decimalParsed = $this->normalizeMoneyDecimalString($rawAmount);

        if ($decimalParsed === null) {
            return ['status' => 'reject', 'warning' => "Invalid monetary amount for {$field->getLabel()}."];
        }

        $moneyMeta = is_array($fieldSchema['money'] ?? null) ? $fieldSchema['money'] : [];
        $configuredCurrency = is_string($moneyMeta['currency'] ?? null) && $moneyMeta['currency'] !== ''
            ? strtoupper($moneyMeta['currency'])
            : 'USD';
        $currencyFieldName = is_string($moneyMeta['currency_field'] ?? null) && $moneyMeta['currency_field'] !== ''
            ? $moneyMeta['currency_field']
            : null;
        $inMinorUnits = (bool) ($moneyMeta['in_minor_units'] ?? false);

        $mismatchWarning = null;
        $autoFillCurrency = null;
        $effectiveCurrency = $configuredCurrency;

        if ($currencyFieldName !== null) {
            $currencyFieldObj = $allFieldsByName[$currencyFieldName] ?? null;
            $hasExistingCurrency = array_key_exists($currencyFieldName, $sanitizedExisting)
                && ! $this->isExistingValueEmptyForMerge($currencyFieldObj, $sanitizedExisting[$currencyFieldName]);
            $hasPass1Currency = array_key_exists($currencyFieldName, $pass1Values)
                && is_scalar($pass1Values[$currencyFieldName])
                && trim((string) $pass1Values[$currencyFieldName]) !== '';

            if ($mergeMode === 'fill_empty' && $hasExistingCurrency) {
                $effectiveCurrency = strtoupper(trim((string) $sanitizedExisting[$currencyFieldName]));

                if ($snippetCurrency !== null && $snippetCurrency !== $effectiveCurrency) {
                    $mismatchWarning = "Snippet mentioned {$snippetCurrency}, but {$currencyFieldName} is currently set to {$effectiveCurrency}. Verify the amount before creating.";
                }
            } elseif ($hasPass1Currency) {
                $effectiveCurrency = strtoupper(trim((string) $pass1Values[$currencyFieldName]));

                if ($snippetCurrency !== null && $snippetCurrency !== $effectiveCurrency) {
                    $mismatchWarning = "Snippet mentioned {$snippetCurrency}, but {$currencyFieldName} resolved to {$effectiveCurrency}. Verify the amount before creating.";
                }
            } elseif ($hasExistingCurrency) {
                $effectiveCurrency = strtoupper(trim((string) $sanitizedExisting[$currencyFieldName]));

                if ($snippetCurrency !== null && $snippetCurrency !== $effectiveCurrency) {
                    $mismatchWarning = "Snippet mentioned {$snippetCurrency}, but {$currencyFieldName} is set to {$effectiveCurrency}. Verify the amount before creating.";
                }
            } elseif ($snippetCurrency !== null) {
                $matchedCurrency = $this->resolveAllowedCurrencyForField($currencyFieldObj, $allowedSchemaByName, $snippetCurrency, $request);

                if ($matchedCurrency !== null) {
                    $effectiveCurrency = strtoupper($matchedCurrency);
                    $autoFillCurrency = [
                        $currencyFieldName,
                        $matchedCurrency,
                        "Auto-filled from {$field->getLabel()} currency ({$matchedCurrency})",
                    ];
                } else {
                    $defaultCurrency = $this->resolveCurrencyFieldDefault($currencyFieldObj);
                    $effectiveCurrency = $defaultCurrency ?? $configuredCurrency;
                    $mismatchWarning = "Snippet mentioned {$snippetCurrency}, which is not allowed for {$currencyFieldName}. Using {$effectiveCurrency}; verify the amount before creating.";
                }
            } else {
                $effectiveCurrency = $this->resolveCurrencyFieldDefault($currencyFieldObj) ?? $configuredCurrency;
            }
        } elseif ($snippetCurrency !== null && $snippetCurrency !== $effectiveCurrency) {
            $mismatchWarning = "Snippet mentioned {$snippetCurrency}, but this field is configured for {$effectiveCurrency}. Verify the amount before creating.";
        }

        $exponent = Iso4217::exponent($effectiveCurrency);
        $scaled = self::scaleDecimalMoney($decimalParsed, $exponent, $inMinorUnits);

        if ($scaled === null) {
            return ['status' => 'reject', 'warning' => "Monetary amount out of safe range for {$field->getLabel()}."];
        }

        $displayRaw = $rawText ?? $decimalParsed;
        $note = $inMinorUnits
            ? "Converted {$displayRaw} ({$effectiveCurrency}) to {$scaled} minor units"
            : ($rawText !== null ? "Normalized {$rawText} ({$effectiveCurrency}) to {$scaled}" : null);

        return [
            'status' => 'ok',
            'value' => $scaled,
            'note' => $note,
            'mismatch_warning' => $mismatchWarning,
            'auto_fill_currency' => $autoFillCurrency,
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $allowedSchemaByName
     */
    private function resolveAllowedCurrencyForField(
        ?ActionField $currencyFieldObj,
        array $allowedSchemaByName,
        string $snippetCurrency,
        Request $request,
    ): ?string {
        if (! $currencyFieldObj instanceof ActionField || ! isset($allowedSchemaByName[$currencyFieldObj->getName()])) {
            return null;
        }

        if ($currencyFieldObj->getType() !== 'select') {
            return $snippetCurrency;
        }

        $matched = $this->matchSelectOption($snippetCurrency, $currencyFieldObj->resolveOptions($request));

        return $matched !== null ? $matched['value'] : null;
    }

    private function resolveCurrencyFieldDefault(?ActionField $currencyFieldObj): ?string
    {
        if (! $currencyFieldObj instanceof ActionField || ! $currencyFieldObj->hasDefault()) {
            return null;
        }

        $def = ScalarNormalizer::enumValue($currencyFieldObj->getDefault());

        if (! is_scalar($def)) {
            return null;
        }

        $normalized = strtoupper(trim((string) $def));

        return $normalized !== '' ? $normalized : null;
    }

    private function normalizeMoneyDecimalString(mixed $rawAmount): ?string
    {
        if (is_bool($rawAmount) || is_array($rawAmount) || is_object($rawAmount)) {
            return null;
        }

        if (is_int($rawAmount)) {
            return (string) $rawAmount;
        }

        if (is_float($rawAmount)) {
            if (! is_finite($rawAmount)) {
                return null;
            }

            return (string) $rawAmount;
        }

        if (! is_string($rawAmount)) {
            return null;
        }

        $trimmed = trim($this->stripControlBytes($rawAmount));

        if ($trimmed === '') {
            return null;
        }

        if (str_contains($trimmed, ',')) {
            if (preg_match('/^[+-]?(?:\d{1,3}(?:,\d{3})+|\d+)(?:\.\d+)?$/', $trimmed) !== 1) {
                return null;
            }

            $trimmed = str_replace(',', '', $trimmed);
        }

        if (preg_match('/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?$/', $trimmed) !== 1) {
            return null;
        }

        return $trimmed;
    }

    /**
     * @return array{status: 'ok'|'omit'|'reject', value: int|float, note: ?string}
     */
    private function parseNumericScalar(mixed $rawValue): array
    {
        if (is_bool($rawValue) || is_array($rawValue) || is_object($rawValue)) {
            return ['status' => 'reject', 'value' => 0, 'note' => null];
        }

        if (is_int($rawValue)) {
            return ['status' => 'ok', 'value' => $rawValue, 'note' => null];
        }

        if (is_float($rawValue)) {
            if (! is_finite($rawValue)) {
                return ['status' => 'reject', 'value' => 0, 'note' => null];
            }

            return ['status' => 'ok', 'value' => $rawValue, 'note' => null];
        }

        if (! is_string($rawValue)) {
            return ['status' => 'reject', 'value' => 0, 'note' => null];
        }

        $trimmed = trim($this->stripControlBytes($rawValue));

        if ($trimmed === '') {
            return ['status' => 'omit', 'value' => 0, 'note' => null];
        }

        $note = null;
        $candidate = $trimmed;

        if (str_contains($trimmed, ',')) {
            if (preg_match('/^[+-]?(?:\d{1,3}(?:,\d{3})+|\d+)(?:\.\d+)?$/', $trimmed) !== 1) {
                return ['status' => 'reject', 'value' => 0, 'note' => null];
            }

            $candidate = str_replace(',', '', $trimmed);
            $note = "Normalized '{$trimmed}' to {$candidate}";
        }

        if (! is_numeric($candidate)) {
            return ['status' => 'reject', 'value' => 0, 'note' => null];
        }

        $floatVal = (float) $candidate;

        if (! is_finite($floatVal)) {
            return ['status' => 'reject', 'value' => 0, 'note' => null];
        }

        if (preg_match('/^[+-]?\d+$/', $candidate) === 1 && abs($floatVal) <= (float) PHP_INT_MAX) {
            return ['status' => 'ok', 'value' => (int) $candidate, 'note' => $note];
        }

        return ['status' => 'ok', 'value' => $floatVal, 'note' => $note];
    }

    /**
     * @param  list<array{value: string, label: string}>  $options
     * @return array{value: string, note: ?string}|null
     */
    private function matchSelectOption(string $rawValue, array $options): ?array
    {
        foreach ($options as $option) {
            if ($option['value'] === $rawValue) {
                return ['value' => $option['value'], 'note' => null];
            }
        }

        $needle = mb_strtolower($rawValue);

        $ciValueMatches = [];
        foreach ($options as $option) {
            if (mb_strtolower($option['value']) === $needle) {
                $ciValueMatches[] = $option;
            }
        }

        if (count($ciValueMatches) === 1) {
            $matched = $ciValueMatches[0];

            return [
                'value' => $matched['value'],
                'note' => "Matched '{$rawValue}' to option '{$matched['value']}'",
            ];
        }

        $ciLabelMatches = [];
        foreach ($options as $option) {
            if (mb_strtolower(trim($option['label'])) === $needle) {
                $ciLabelMatches[] = $option;
            }
        }

        if (count($ciLabelMatches) === 1) {
            $matched = $ciLabelMatches[0];

            return [
                'value' => $matched['value'],
                'note' => "Matched label '{$rawValue}' to option '{$matched['value']}'",
            ];
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $existingValues
     * @param  array<string, array<string, mixed>>  $allowedSchemaByName
     * @return array<string, mixed>
     */
    private function sanitizeExistingValues(array $existingValues, array $allowedSchemaByName): array
    {
        $clean = [];

        foreach ($existingValues as $rawKey => $value) {
            $key = (string) $rawKey;

            if (self::isPrototypePollutionKey($key) || ! isset($allowedSchemaByName[$key])) {
                continue;
            }

            if (is_array($value) || is_object($value)) {
                continue;
            }

            if (is_string($value)) {
                $clean[$key] = $this->stripControlBytes($value);

                continue;
            }

            if ($value === null || is_bool($value) || is_int($value) || (is_float($value) && is_finite($value))) {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }

    /**
     * @param  array<string, mixed>  $fieldMeta
     * @return array<string, array{confidence?: float, source_excerpt?: ?string, warning?: ?string}>
     */
    private function sanitizeFieldMetaMap(array $fieldMeta): array
    {
        $clean = [];

        foreach ($fieldMeta as $rawKey => $meta) {
            $key = (string) $rawKey;

            if (self::isPrototypePollutionKey($key) || ! is_array($meta) || self::hasPrototypePollutionKeys($meta)) {
                continue;
            }

            $entry = [];

            if (is_numeric($meta['confidence'] ?? null)) {
                $entry['confidence'] = max(0.0, min(1.0, (float) $meta['confidence']));
            }

            if (is_string($meta['source_excerpt'] ?? null)) {
                $excerpt = $this->sanitizeText($meta['source_excerpt'], 120);
                $entry['source_excerpt'] = $excerpt !== '' ? $excerpt : null;
            }

            if (is_string($meta['warning'] ?? null)) {
                $warning = $this->sanitizeText($meta['warning'], 240);
                $entry['warning'] = $warning !== '' ? $warning : null;
            }

            $clean[$key] = $entry;
        }

        return $clean;
    }

    /**
     * @param  array<string, mixed>  $entry
     * @param  array{confidence?: float, source_excerpt?: ?string, warning?: ?string}  $baseMeta
     * @return array{confidence: float, source_excerpt: ?string, warning: ?string}
     */
    private function mergeEntryMeta(array $entry, array $baseMeta, float $fallbackConfidence): array
    {
        $confidence = $baseMeta['confidence'] ?? $fallbackConfidence;

        if (is_numeric($entry['confidence'] ?? null)) {
            $confidence = max(0.0, min(1.0, (float) $entry['confidence']));
        }

        $sourceExcerpt = $baseMeta['source_excerpt'] ?? null;

        if (is_string($entry['source_excerpt'] ?? null)) {
            $clean = $this->sanitizeText($entry['source_excerpt'], 120);
            $sourceExcerpt = $clean !== '' ? $clean : null;
        }

        $warning = $baseMeta['warning'] ?? null;

        if (is_string($entry['warning'] ?? null)) {
            $clean = $this->sanitizeText($entry['warning'], 240);
            $warning = $clean !== '' ? $clean : null;
        }

        return [
            'confidence' => $confidence,
            'source_excerpt' => $sourceExcerpt,
            'warning' => $warning,
        ];
    }

    private function isExistingValueEmptyForMerge(?ActionField $field, mixed $value): bool
    {
        if ($value === null || $value === '' || $value === []) {
            return true;
        }

        if ($field instanceof ActionField && $field->getType() === 'checkbox' && $value === false) {
            return ! $field->hasDefault() || $field->getDefault() === false;
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $mergedValues
     */
    private function isFieldValueMissing(string $name, array $mergedValues): bool
    {
        if (! array_key_exists($name, $mergedValues)) {
            return true;
        }

        $val = $mergedValues[$name];

        return $val === null || $val === '';
    }

    /**
     * @param  list<string>  $warnings
     * @return list<string>
     */
    private function sanitizeWarnings(array $warnings): array
    {
        $clean = [];

        foreach ($warnings as $item) {
            if (! is_scalar($item)) {
                continue;
            }

            $text = $this->sanitizeText((string) $item, 240);

            if ($text !== '') {
                $clean[] = $text;
            }

            if (count($clean) >= 10) {
                break;
            }
        }

        return $clean;
    }

    private function sanitizeText(string $text, int $maxLength): string
    {
        $clean = trim($this->stripControlBytes($text));

        return mb_substr($clean, 0, $maxLength);
    }

    private function stripControlBytes(string $value): string
    {
        $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value);

        if ($cleaned === null) {
            $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value);
        }

        return (string) $cleaned;
    }

    private static function isPrototypePollutionKey(mixed $key): bool
    {
        return is_string($key) && in_array($key, ['__proto__', 'constructor', 'prototype'], true);
    }

    /**
     * @param  array<mixed>  $data
     */
    private static function hasPrototypePollutionKeys(array $data): bool
    {
        foreach ($data as $key => $value) {
            if (self::isPrototypePollutionKey($key)) {
                return true;
            }

            if (is_array($value) && self::hasPrototypePollutionKeys($value)) {
                return true;
            }
        }

        return false;
    }
}
