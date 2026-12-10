<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tabula\AbstractTable;
use Tabula\Ai\DTO\AiCompoundProposal;
use Tabula\Ai\DTO\AiFormattingDriverResponse;
use Tabula\Ai\DTO\AiFormattingProposal;
use Tabula\Ai\DTO\AiFormattingSchema;
use Tabula\Columns\Column;
use Tabula\Contracts\AiFormattingRuleSanitizer;
use Tabula\Exceptions\AiProposalException;
use Tabula\Query\TableQueryEngine;
use Tabula\TableBuilder;
use Tabula\TableConfig;

/**
 * Sanitizes untrusted AI conditional formatting rule proposals, enforces prototype-pollution and sensitivity
 * guards, delegates authoritative validation to FEAT-06, and emits non-oracle diagnostics.
 */
final readonly class AiFormattingProposalValidator
{
    /** @var array<string, string> */
    private const array OPERATOR_ALIASES = [
        '=' => 'equals',
        '!=' => 'not_equals',
        '>' => 'gt',
        '>=' => 'gte',
        '<' => 'lt',
        '<=' => 'lte',
    ];

    public function __construct(
        private ?AiFormattingRuleSanitizer $ruleSanitizer = null,
        private ?ConditionalFormattingBridge $bridge = null,
    ) {}

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  list<array<string, mixed>>  $sanitizedExistingRules
     */
    public function validate(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        AiFormattingSchema $schema,
        AiFormattingDriverResponse $response,
        array $sanitizedExistingRules,
        string $mergeMode,
        array $visibleColumns,
        TableBuilder $builder,
        bool $cached = false,
    ): AiFormattingProposal {
        $bridge = $this->bridge ?? new ConditionalFormattingBridge;
        $sanitizer = $bridge->resolveRuleSanitizer($this->ruleSanitizer);

        if ($sanitizer === null) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        $effectiveMergeMode = strtolower(trim($mergeMode)) === 'replace' ? 'replace' : 'merge';
        $existingCount = $effectiveMergeMode === 'merge' ? count($sanitizedExistingRules) : 0;
        $remainingCapacity = max(0, $schema->maxRules - $existingCount);
        $maxAccept = min(20, $remainingCapacity);

        $targets = TableQueryEngine::resolveSensitiveColumnTargets($builder);
        $sensitiveKeys = $targets['keys'];
        $sensitiveAttributes = $targets['attributes'];
        $excludedColumns = array_flip($aiConfig->getExcludedColumns());

        $allowedFieldKeys = [];

        foreach ($schema->fields as $field) {
            if (is_string($field['key'] ?? null) && $field['key'] !== '') {
                $allowedFieldKeys[$field['key']] = true;
            }
        }

        $baseRules = $effectiveMergeMode === 'merge' ? $sanitizedExistingRules : [];
        $ambiguities = $this->sanitizeAmbiguities($response->ambiguities);

        $sanitized = $this->sanitizeRuleList(
            rawRules: $response->proposedRules,
            baseRules: $baseRules,
            sanitizer: $sanitizer,
            config: $config,
            visibleColumns: $visibleColumns,
            builder: $builder,
            allowedFieldKeys: $allowedFieldKeys,
            sensitiveKeys: $sensitiveKeys,
            sensitiveAttributes: $sensitiveAttributes,
            excludedColumns: $excludedColumns,
            maxRules: $schema->maxRules,
            maxAccept: $maxAccept,
            idPrefix: 'ai_',
            forceFreshId: false,
            tokenPrefix: 'rule_',
            ambiguities: $ambiguities,
        );

        $droppedRules = $sanitized['dropped_rules'];
        $droppedFieldTokens = $sanitized['dropped_tokens'];
        $acceptedRules = array_column($sanitized['accepted_entries'], 'rule');

        if ($acceptedRules === []) {
            throw AiProposalException::emptyProposal(
                ambiguities: array_slice(array_values(array_unique($ambiguities)), 0, 6),
                droppedFields: array_values(array_unique($droppedFieldTokens)),
                message: trans('tabula::tabula.ai.formatting.proposal_empty'),
            );
        }

        $nextPriority = $effectiveMergeMode === 'merge' ? count($sanitizedExistingRules) : 0;

        foreach ($acceptedRules as &$rule) {
            $rule['priority'] = $nextPriority++;
        }
        unset($rule);

        try {
            $validatedProposed = $sanitizer->validateOrFail($acceptedRules, $config, $visibleColumns, $builder);

            if ($effectiveMergeMode === 'merge' && $sanitizedExistingRules !== []) {
                $sanitizer->validateOrFail([...$sanitizedExistingRules, ...$validatedProposed], $config, $visibleColumns, $builder);
            }
        } catch (ValidationException) {
            throw AiProposalException::emptyProposal(
                ambiguities: array_slice(array_values(array_unique($ambiguities)), 0, 6),
                droppedFields: array_values(array_unique([...$droppedFieldTokens, 'batch_validation_failed'])),
                message: trans('tabula::tabula.ai.formatting.proposal_empty'),
            );
        }

        return new AiFormattingProposal(
            proposalId: (string) Str::ulid(),
            schemaHash: $schema->schemaHash,
            mergeMode: $effectiveMergeMode,
            proposedRules: $validatedProposed,
            explanation: self::sanitizeText($response->explanation, 300),
            confidence: max(0.0, min(1.0, $response->confidence)),
            ambiguities: array_slice(array_values(array_unique($ambiguities)), 0, 6),
            droppedRules: $droppedRules,
            cached: $cached,
            usage: $response->usage,
            transient: $aiConfig->allowsTransientHighlights(),
            maxTransientRules: min(AiCompoundProposal::MAX_TRANSIENT_RULES, $schema->maxRules),
        );
    }

    /**
     * @param  array<mixed>  $rawRules
     * @param  list<array<string, mixed>>  $baseRules
     * @param  array<string, true>  $allowedFieldKeys
     * @param  array<string, true>  $sensitiveKeys
     * @param  array<string, true>  $sensitiveAttributes
     * @param  array<string, int>  $excludedColumns
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  list<string>  $ambiguities
     * @return array{
     *     accepted_entries: list<array{index: int, name: ?string, rule: array<string, mixed>}>,
     *     dropped_rules: list<array{index: int, name: ?string, reason: string}>,
     *     dropped_tokens: list<string>,
     * }
     */
    public function sanitizeRuleList(
        array $rawRules,
        array $baseRules,
        AiFormattingRuleSanitizer $sanitizer,
        TableConfig $config,
        array $visibleColumns,
        TableBuilder $builder,
        array $allowedFieldKeys,
        array $sensitiveKeys,
        array $sensitiveAttributes,
        array $excludedColumns,
        int $maxRules,
        int $maxAccept,
        string $idPrefix,
        bool $forceFreshId,
        string $tokenPrefix,
        array &$ambiguities,
    ): array {
        $usedRuleIds = [];

        foreach ($baseRules as $existingRule) {
            $existingId = $existingRule['id'] ?? null;

            if (is_string($existingId) && $existingId !== '') {
                $usedRuleIds[$existingId] = true;
            }
        }

        $droppedRules = [];
        $droppedTokens = [];
        $acceptedEntries = [];
        $capacityNoticeAdded = false;

        foreach ($rawRules as $rawKey => $rawRule) {
            $ruleIndex = is_int($rawKey) ? $rawKey : count($droppedRules) + count($acceptedEntries);

            if (AiQueryProposalValidator::isPrototypePollutionKey($rawKey) || ! is_array($rawRule)) {
                $droppedRules[] = ['index' => $ruleIndex, 'name' => null, 'reason' => 'invalid_structure'];
                $droppedTokens[] = "{$tokenPrefix}{$ruleIndex}:invalid_structure";

                continue;
            }

            $safeName = is_scalar($rawRule['name'] ?? null)
                ? self::sanitizeText((string) $rawRule['name'], 80)
                : '';
            $diagnosticName = $safeName !== '' ? $safeName : null;

            if (self::hasPrototypePollutionKeys($rawRule)) {
                $droppedRules[] = ['index' => $ruleIndex, 'name' => $diagnosticName, 'reason' => 'invalid_structure'];
                $droppedTokens[] = "{$tokenPrefix}{$ruleIndex}:invalid_structure";

                continue;
            }

            $rawScope = is_string($rawRule['scope'] ?? null)
                ? strtolower(trim($rawRule['scope']))
                : 'cell';
            $condition = $rawRule['condition'] ?? null;

            if (! is_array($condition) || ! is_array($condition['rules'] ?? null)) {
                $droppedRules[] = ['index' => $ruleIndex, 'name' => $diagnosticName, 'reason' => 'invalid_structure'];
                $droppedTokens[] = "{$tokenPrefix}{$ruleIndex}:invalid_structure";

                continue;
            }

            if ($this->ruleReferencesDisallowedField(
                rule: $rawRule,
                scope: $rawScope,
                allowedFieldKeys: $allowedFieldKeys,
                sensitiveKeys: $sensitiveKeys,
                sensitiveAttributes: $sensitiveAttributes,
                excludedColumns: $excludedColumns,
            )) {
                $droppedRules[] = ['index' => $ruleIndex, 'name' => $diagnosticName, 'reason' => 'disallowed_field'];
                $droppedTokens[] = "{$tokenPrefix}{$ruleIndex}:disallowed_field";

                continue;
            }

            if (! is_array($rawRule['style'] ?? null)) {
                $droppedRules[] = ['index' => $ruleIndex, 'name' => $diagnosticName, 'reason' => 'disallowed_style'];
                $droppedTokens[] = "{$tokenPrefix}{$ruleIndex}:disallowed_style";

                continue;
            }

            $candidate = $this->normalizeRule(
                rule: $rawRule,
                usedRuleIds: $usedRuleIds,
                idPrefix: $idPrefix,
                forceFreshId: $forceFreshId,
            );

            try {
                $validatedSingle = $sanitizer->validateOrFail([$candidate], $config, $visibleColumns, $builder);
            } catch (ValidationException $e) {
                $reason = $this->classifyValidationException($e);
                $droppedRules[] = ['index' => $ruleIndex, 'name' => $diagnosticName, 'reason' => $reason];
                $droppedTokens[] = "{$tokenPrefix}{$ruleIndex}:{$reason}";

                continue;
            }

            $validatedRule = $validatedSingle[0] ?? $candidate;

            if (count($acceptedEntries) >= $maxAccept) {
                $droppedRules[] = ['index' => $ruleIndex, 'name' => $diagnosticName, 'reason' => 'capacity_exceeded'];
                $droppedTokens[] = "{$tokenPrefix}{$ruleIndex}:capacity_exceeded";

                if (! $capacityNoticeAdded) {
                    $ambiguities[] = "Some proposed rules were omitted because the table rule capacity ({$maxRules}) was reached.";
                    $capacityNoticeAdded = true;
                }

                continue;
            }

            $acceptedId = $validatedRule['id'] ?? null;

            if (is_string($acceptedId) && $acceptedId !== '') {
                $usedRuleIds[$acceptedId] = true;
            }

            $acceptedEntries[] = [
                'index' => $ruleIndex,
                'name' => $diagnosticName,
                'rule' => $validatedRule,
            ];
        }

        return [
            'accepted_entries' => $acceptedEntries,
            'dropped_rules' => $droppedRules,
            'dropped_tokens' => $droppedTokens,
        ];
    }

    /**
     * @param  array<mixed>  $data
     */
    public static function hasPrototypePollutionKeys(array $data): bool
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && in_array($key, ['__proto__', 'constructor', 'prototype'], true)) {
                return true;
            }

            if (is_array($value) && self::hasPrototypePollutionKeys($value)) {
                return true;
            }
        }

        return false;
    }

    public static function sanitizeText(string $text, int $maxLength): string
    {
        return mb_substr(trim(self::stripControlBytes($text)), 0, $maxLength);
    }

    public static function stripControlBytes(string $value): string
    {
        $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value);

        if ($cleaned === null) {
            $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value);
        }

        return (string) $cleaned;
    }

    /**
     * @param  array<string, mixed>  $rule
     * @param  array<string, true>  $allowedFieldKeys
     * @param  array<string, true>  $sensitiveKeys
     * @param  array<string, true>  $sensitiveAttributes
     * @param  array<string, int>  $excludedColumns
     */
    public function ruleReferencesDisallowedField(
        array $rule,
        string $scope,
        array $allowedFieldKeys,
        array $sensitiveKeys,
        array $sensitiveAttributes,
        array $excludedColumns,
    ): bool {
        $targetColumn = $rule['target_column'] ?? null;

        if ($scope === 'cell') {
            if (is_string($targetColumn) && $targetColumn !== '') {
                if ($this->isDisallowedColumnKey($targetColumn, $allowedFieldKeys, $sensitiveKeys, $sensitiveAttributes, $excludedColumns)) {
                    return true;
                }
            } elseif ($targetColumn !== null) {
                return true;
            }
        } elseif ($scope === 'row' && is_string($targetColumn) && $targetColumn !== '') {
            if ($this->isSensitiveOrExcludedColumnKey($targetColumn, $sensitiveKeys, $sensitiveAttributes, $excludedColumns)) {
                return true;
            }
        }

        /** @var array<string, mixed> $condition */
        $condition = $rule['condition'];

        return $this->conditionReferencesDisallowedField(
            node: $condition,
            allowedFieldKeys: $allowedFieldKeys,
            sensitiveKeys: $sensitiveKeys,
            sensitiveAttributes: $sensitiveAttributes,
            excludedColumns: $excludedColumns,
        );
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, true>  $allowedFieldKeys
     * @param  array<string, true>  $sensitiveKeys
     * @param  array<string, true>  $sensitiveAttributes
     * @param  array<string, int>  $excludedColumns
     */
    private function conditionReferencesDisallowedField(
        array $node,
        array $allowedFieldKeys,
        array $sensitiveKeys,
        array $sensitiveAttributes,
        array $excludedColumns,
    ): bool {
        $rules = $node['rules'] ?? null;

        if (! is_array($rules)) {
            return false;
        }

        foreach ($rules as $child) {
            if (! is_array($child)) {
                continue;
            }

            if (array_key_exists('rules', $child) || (array_key_exists('combinator', $child) && ! array_key_exists('field', $child))) {
                if ($this->conditionReferencesDisallowedField($child, $allowedFieldKeys, $sensitiveKeys, $sensitiveAttributes, $excludedColumns)) {
                    return true;
                }

                continue;
            }

            $field = $child['field'] ?? null;

            if (! is_string($field)
                || $field === ''
                || $this->isDisallowedColumnKey($field, $allowedFieldKeys, $sensitiveKeys, $sensitiveAttributes, $excludedColumns)) {
                return true;
            }

            $valueType = is_string($child['value_type'] ?? null)
                ? strtolower(trim($child['value_type']))
                : 'literal';
            $compareColumn = $child['compare_column'] ?? null;

            if ($valueType === 'column' || (is_string($compareColumn) && $compareColumn !== '')) {
                if (! is_string($compareColumn)
                    || $compareColumn === ''
                    || $this->isDisallowedColumnKey($compareColumn, $allowedFieldKeys, $sensitiveKeys, $sensitiveAttributes, $excludedColumns)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<string, true>  $allowedFieldKeys
     * @param  array<string, true>  $sensitiveKeys
     * @param  array<string, true>  $sensitiveAttributes
     * @param  array<string, int>  $excludedColumns
     */
    private function isDisallowedColumnKey(
        string $columnKey,
        array $allowedFieldKeys,
        array $sensitiveKeys,
        array $sensitiveAttributes,
        array $excludedColumns,
    ): bool {
        if ($this->isSensitiveOrExcludedColumnKey($columnKey, $sensitiveKeys, $sensitiveAttributes, $excludedColumns)) {
            return true;
        }

        return ! isset($allowedFieldKeys[$columnKey]);
    }

    /**
     * @param  array<string, true>  $sensitiveKeys
     * @param  array<string, true>  $sensitiveAttributes
     * @param  array<string, int>  $excludedColumns
     */
    private function isSensitiveOrExcludedColumnKey(
        string $columnKey,
        array $sensitiveKeys,
        array $sensitiveAttributes,
        array $excludedColumns,
    ): bool {
        return isset($sensitiveKeys[$columnKey])
            || isset($excludedColumns[$columnKey])
            || TableQueryEngine::matchesSensitiveTarget($columnKey, $sensitiveAttributes);
    }

    /**
     * @param  array<string, mixed>  $rule
     * @param  array<string, true>  $usedRuleIds
     * @return array<string, mixed>
     */
    public function normalizeRule(
        array $rule,
        array &$usedRuleIds,
        string $idPrefix = 'ai_',
        bool $forceFreshId = false,
    ): array {
        $rawId = $rule['id'] ?? null;
        $id = $forceFreshId ? '' : (is_string($rawId) ? trim($rawId) : '');

        if ($id === '' || preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $id) !== 1 || isset($usedRuleIds[$id])) {
            do {
                $id = $idPrefix.(string) Str::ulid();
            } while (isset($usedRuleIds[$id]));
        }

        $usedRuleIds[$id] = true;

        $scope = is_string($rule['scope'] ?? null)
            ? strtolower(trim($rule['scope']))
            : 'cell';

        $targetColumn = $scope === 'row'
            ? null
            : (is_string($rule['target_column'] ?? null) ? trim($rule['target_column']) : null);

        if ($targetColumn === '') {
            $targetColumn = null;
        }

        /** @var array<string, mixed> $rawCondition */
        $rawCondition = $rule['condition'];

        /** @var array<string, mixed> $rawStyle */
        $rawStyle = $rule['style'];

        return [
            'id' => $id,
            'name' => self::sanitizeText(is_scalar($rule['name'] ?? null) ? (string) $rule['name'] : '', 80),
            'enabled' => is_bool($rule['enabled'] ?? null) ? $rule['enabled'] : true,
            'priority' => 0,
            'scope' => $scope,
            'target_column' => $targetColumn,
            'condition' => $this->normalizeConditionGroup($rawCondition),
            'style' => $this->normalizeStyle($rawStyle),
        ];
    }

    /**
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>
     */
    private function normalizeConditionGroup(array $node): array
    {
        $combinator = is_string($node['combinator'] ?? null)
            ? strtolower(trim($node['combinator']))
            : 'and';

        $normalizedChildren = [];
        $rawRules = is_array($node['rules'] ?? null) ? $node['rules'] : [];

        foreach ($rawRules as $child) {
            if (! is_array($child)) {
                continue;
            }

            if (array_key_exists('rules', $child) || (array_key_exists('combinator', $child) && ! array_key_exists('field', $child))) {
                $normalizedChildren[] = $this->normalizeConditionGroup($child);

                continue;
            }

            $operator = $child['operator'] ?? null;

            if (is_string($operator)) {
                $trimmedOp = trim($operator);
                $operator = self::OPERATOR_ALIASES[$trimmedOp] ?? $trimmedOp;
            }

            $valueType = is_string($child['value_type'] ?? null)
                ? strtolower(trim($child['value_type']))
                : 'literal';

            $leaf = [
                'field' => $child['field'] ?? null,
                'operator' => $operator,
                'value_type' => $valueType,
            ];

            if (array_key_exists('value', $child)) {
                $leaf['value'] = $child['value'];
            }

            if ($valueType === 'column') {
                $leaf['compare_column'] = is_string($child['compare_column'] ?? null)
                    ? trim($child['compare_column'])
                    : ($child['compare_column'] ?? null);
            } else {
                $leaf['compare_column'] = null;
            }

            $normalizedChildren[] = $leaf;
        }

        return [
            'combinator' => $combinator,
            'rules' => $normalizedChildren,
        ];
    }

    /**
     * @param  array<string, mixed>  $style
     * @return array<string, mixed>
     */
    private function normalizeStyle(array $style): array
    {
        $tone = $style['tone'] ?? null;
        $palette = $style['palette'] ?? null;
        $hasTone = is_string($tone) && trim($tone) !== '';
        $hasPalette = is_string($palette) && trim($palette) !== '';

        if ($hasTone && $hasPalette) {
            $style['palette'] = null;
        }

        if (is_string($style['tooltip'] ?? null)) {
            $cleanTooltip = self::sanitizeText($style['tooltip'], 160);
            $style['tooltip'] = $cleanTooltip !== '' ? $cleanTooltip : null;
        }

        if (is_array($style['indicator'] ?? null) && is_string($style['indicator']['label'] ?? null)) {
            $cleanLabel = self::sanitizeText($style['indicator']['label'], 32);
            $style['indicator']['label'] = $cleanLabel !== '' ? $cleanLabel : null;
        }

        return $style;
    }

    public function classifyValidationException(ValidationException $exception): string
    {
        $errors = $exception->errors();

        foreach ($errors as $key => $messages) {
            $keyLower = strtolower((string) $key);
            $joinedMsg = strtolower(implode(' ', array_map('strval', is_array($messages) ? $messages : [])));

            if (str_contains($keyLower, 'style')
                || str_contains($keyLower, '.tone')
                || str_contains($keyLower, '.palette')
                || str_contains($keyLower, '.emphasis')
                || str_contains($keyLower, '.font_weight')
                || str_contains($keyLower, '.text_decoration')
                || str_contains($keyLower, '.indicator')
                || str_contains($keyLower, '.tooltip')) {
                return 'disallowed_style';
            }

            if (str_contains($keyLower, '.operator') || $keyLower === 'operator') {
                return 'invalid_operator';
            }

            if (str_ends_with($keyLower, '.target_column')
                || str_ends_with($keyLower, '.field')
                || str_ends_with($keyLower, '.compare_column')) {
                return 'disallowed_field';
            }

            if (str_contains($joinedMsg, 'depth')
                || str_contains($joinedMsg, 'predicate')
                || str_contains($joinedMsg, 'max')
                || str_contains($joinedMsg, 'limit')
                || str_contains($joinedMsg, 'exceed')) {
                return 'depth_or_limit_exceeded';
            }

            if (str_contains($keyLower, 'combinator')
                || str_ends_with($keyLower, '.condition')
                || str_ends_with($keyLower, '.rules')
                || str_contains($joinedMsg, 'prototype')
                || str_contains($joinedMsg, 'structure')) {
                return 'invalid_structure';
            }

            if (str_contains($joinedMsg, 'operator')) {
                return 'invalid_operator';
            }

            if (str_contains($joinedMsg, 'field') || str_contains($joinedMsg, 'column') || str_contains($joinedMsg, 'masked')) {
                return 'disallowed_field';
            }

            if (str_contains($joinedMsg, 'style') || str_contains($joinedMsg, 'palette') || str_contains($joinedMsg, 'tone')) {
                return 'disallowed_style';
            }
        }

        return 'invalid_rule';
    }

    /**
     * @param  list<string>  $rawAmbiguities
     * @return list<string>
     */
    private function sanitizeAmbiguities(array $rawAmbiguities): array
    {
        $clean = [];

        foreach ($rawAmbiguities as $item) {
            if (! is_scalar($item)) {
                continue;
            }

            $sanitized = self::sanitizeText((string) $item, 200);

            if ($sanitized !== '') {
                $clean[] = $sanitized;
            }

            if (count($clean) >= 6) {
                break;
            }
        }

        return $clean;
    }
}
