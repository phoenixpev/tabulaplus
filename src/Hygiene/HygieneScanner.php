<?php

declare(strict_types=1);

namespace Tabula\Hygiene;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Tabula\Columns\Column;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Enums\HygieneRuleType;
use Tabula\Enums\HygieneSeverity;
use Tabula\Exports\ExportValueExtractor;
use Tabula\Query\TableQueryEngine;
use Tabula\Security\TableGuardrails;
use Tabula\Support\ContainerConfig;
use Tabula\Support\ScalarNormalizer;
use Tabula\TableBuilder;
use Throwable;

/**
 * Stateless evaluator for all six HygieneRuleType variants with O(1) batched broken_relation lookups (zero N+1).
 */
final class HygieneScanner
{
    private const int MAX_FORMAT_SUBJECT_LENGTH = 2048;

    /**
     * Collect sensitive, MaskedTextCell, and derived-formula column targets across all table columns.
     *
     * @return array{keys: array<string, true>, attributes: array<string, true>}
     */
    public static function resolveSensitiveTargets(TableBuilder $builder): array
    {
        $targets = TableQueryEngine::resolveSensitiveColumnTargets($builder, true);

        foreach ($builder->columns() as $col) {
            if ($col->isSensitive()) {
                $targets['keys'][$col->getKey()] = true;
                $targets['attributes'][$col->getKey()] = true;
                $targets['attributes'][$col->getAttribute()] = true;

                if ($col->getJsonPath() !== null) {
                    $targets['attributes'][(string) $col->getJsonPath()] = true;
                }
            }
        }

        return $targets;
    }

    /**
     * Determine whether a hygiene rule references any sensitive, masked, or derived-sensitive column target.
     *
     * @param  array{keys: array<string, true>, attributes: array<string, true>}  $targets
     */
    public static function ruleTargetsSensitive(HygieneRule $rule, array $targets): bool
    {
        if ($targets['keys'] === [] && $targets['attributes'] === []) {
            return false;
        }

        $candidates = $rule->getColumns();

        if ($rule->getColumn() !== null) {
            $candidates[] = $rule->getColumn();
        }

        if ($rule->getFixInlineColumn() !== null) {
            $candidates[] = $rule->getFixInlineColumn();
        }

        foreach ($candidates as $candidate) {
            if (isset($targets['keys'][$candidate])
                || TableQueryEngine::matchesSensitiveTarget($candidate, $targets['attributes'])
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Evaluate hygiene rules strictly against the current page rows (zero full-table scans, zero N+1).
     *
     * @param  iterable<mixed>  $rows
     * @param  array<int|string, Column<mixed>>  $columns
     * @return array<string, list<HygieneIssueData>> Keyed by rowId
     */
    public function evaluatePageRows(
        DataHygieneConfig $config,
        iterable $rows,
        array $columns = [],
        string $tableName = '',
        ?string $tenantScope = null,
        string $rowKeyColumn = 'id',
        ?CarbonImmutable $now = null,
    ): array {
        $rules = $config->getRules();

        if ($rules === []) {
            return [];
        }

        $materialized = [];
        $rowIds = [];

        foreach ($rows as $row) {
            $rowId = $this->extractRowId($row, $rowKeyColumn);

            if ($rowId === null) {
                continue;
            }

            $materialized[] = $row;
            $rowIds[] = $rowId;
        }

        if ($materialized === []) {
            return [];
        }

        $issues = $this->evaluateBatch(
            rules: $rules,
            rows: $materialized,
            rowIds: $rowIds,
            columnLookup: $this->buildColumnLookup($columns),
            tableName: $tableName,
            tenantScope: $tenantScope,
            now: ($now ?? CarbonImmutable::now('UTC'))->utc(),
        );

        $grouped = [];

        foreach ($issues as $issue) {
            $grouped[$issue->rowId][] = $issue;
        }

        return $grouped;
    }

    /**
     * Scan an iterable dataset up to DataHygieneConfig::getMaxScanRows() and produce issues plus summary counts.
     *
     * @param  iterable<mixed>  $rows
     * @param  array<int|string, Column<mixed>>  $columns
     * @return array{issues: list<HygieneIssueData>, summary: HygieneSummaryData, scanned_rows: int, truncated: bool}
     */
    public function scan(
        DataHygieneConfig $config,
        iterable $rows,
        string $tableName,
        ?string $tenantScope = null,
        array $columns = [],
        string $rowKeyColumn = 'id',
        ?CarbonImmutable $now = null,
    ): array {
        $effectiveNow = ($now ?? CarbonImmutable::now('UTC'))->utc();
        $rules = $config->getRules();

        if ($rules === []) {
            return [
                'issues' => [],
                'summary' => new HygieneSummaryData(
                    issuesCount: 0,
                    errorsCount: 0,
                    warningsCount: 0,
                    infoCount: 0,
                    duplicateClustersCount: 0,
                    duplicateRowsCount: 0,
                    scannedRows: 0,
                    truncated: false,
                    lastScannedAt: $effectiveNow,
                ),
                'scanned_rows' => 0,
                'truncated' => false,
            ];
        }

        $maxScanRows = $config->getMaxScanRows();
        $columnLookup = $this->buildColumnLookup($columns);
        $chunkSize = 250;
        $bufferRows = [];
        $bufferIds = [];
        $allIssues = [];
        $scannedRows = 0;
        $truncated = false;

        foreach ($rows as $row) {
            if ($scannedRows >= $maxScanRows) {
                $truncated = true;

                break;
            }

            $rowId = $this->extractRowId($row, $rowKeyColumn);

            if ($rowId === null) {
                continue;
            }

            $bufferRows[] = $row;
            $bufferIds[] = $rowId;
            $scannedRows++;

            if (count($bufferRows) >= $chunkSize) {
                $allIssues = array_merge(
                    $allIssues,
                    $this->evaluateBatch($rules, $bufferRows, $bufferIds, $columnLookup, $tableName, $tenantScope, $effectiveNow),
                );
                $bufferRows = [];
                $bufferIds = [];
            }
        }

        if ($bufferRows !== []) {
            $allIssues = array_merge(
                $allIssues,
                $this->evaluateBatch($rules, $bufferRows, $bufferIds, $columnLookup, $tableName, $tenantScope, $effectiveNow),
            );
        }

        $summary = self::buildSummaryFromIssues($allIssues, $scannedRows, $truncated, $effectiveNow);

        return [
            'issues' => $allIssues,
            'summary' => $summary,
            'scanned_rows' => $scannedRows,
            'truncated' => $truncated,
        ];
    }

    /**
     * Execute a bounded hygiene scan against an Eloquent query inside TableGuardrails::runWithTimeout().
     *
     * @param  Builder<Model>  $query
     * @param  array<int|string, Column<mixed>>  $columns
     * @return array{issues: list<HygieneIssueData>, summary: HygieneSummaryData, scanned_rows: int, truncated: bool}
     */
    public function scanFromQuery(
        DataHygieneConfig $config,
        Builder $query,
        string $tableName,
        ?string $tenantScope = null,
        array $columns = [],
        ?string $rowKeyColumn = null,
        ?CarbonImmutable $now = null,
        ?TableGuardrails $guardrails = null,
    ): array {
        $connection = $query->getConnection();
        $keyName = $rowKeyColumn ?? $query->getModel()->getKeyName();
        $effectiveGuardrails = $guardrails ?? TableGuardrails::make()->maxExecutionMs(
            ContainerConfig::int('tabula.hygiene.max_execution_ms', 3000, 1),
        );

        /** @var array{issues: list<HygieneIssueData>, summary: HygieneSummaryData, scanned_rows: int, truncated: bool} */
        return $effectiveGuardrails->runWithTimeout(
            $connection,
            function () use ($config, $query, $tableName, $tenantScope, $columns, $keyName, $now): array {
                $maxScanRows = $config->getMaxScanRows();
                $fetched = (clone $query)->limit($maxScanRows + 1)->get();
                $truncated = $fetched->count() > $maxScanRows;

                if ($truncated) {
                    $fetched = $fetched->take($maxScanRows);
                }

                $result = $this->scan(
                    config: $config,
                    rows: $fetched,
                    tableName: $tableName,
                    tenantScope: $tenantScope,
                    columns: $columns,
                    rowKeyColumn: $keyName,
                    now: $now,
                );

                if ($truncated && ! $result['truncated']) {
                    $summary = new HygieneSummaryData(
                        issuesCount: $result['summary']->issuesCount,
                        errorsCount: $result['summary']->errorsCount,
                        warningsCount: $result['summary']->warningsCount,
                        infoCount: $result['summary']->infoCount,
                        duplicateClustersCount: $result['summary']->duplicateClustersCount,
                        duplicateRowsCount: $result['summary']->duplicateRowsCount,
                        scannedRows: $result['scanned_rows'],
                        truncated: true,
                        lastScannedAt: $result['summary']->lastScannedAt,
                        stale: $result['summary']->stale,
                        ruleCounts: $result['summary']->ruleCounts,
                    );

                    $result['truncated'] = true;
                    $result['summary'] = $summary;
                }

                return $result;
            },
            $tableName,
        );
    }

    /**
     * Build a HygieneSummaryData from a list of issues (zero duplicate counts).
     *
     * @param  list<HygieneIssueData>  $issues
     */
    public static function buildSummaryFromIssues(
        array $issues,
        int $scannedRows,
        bool $truncated,
        CarbonImmutable $scannedAt,
        int $duplicateClustersCount = 0,
        int $duplicateRowsCount = 0,
    ): HygieneSummaryData {
        $errors = 0;
        $warnings = 0;
        $info = 0;
        $ruleCounts = [];

        foreach ($issues as $issue) {
            match ($issue->severity) {
                HygieneSeverity::Error => $errors++,
                HygieneSeverity::Warning => $warnings++,
                HygieneSeverity::Info => $info++,
            };

            $ruleCounts[$issue->ruleKey] = ($ruleCounts[$issue->ruleKey] ?? 0) + 1;
        }

        return new HygieneSummaryData(
            issuesCount: count($issues),
            errorsCount: $errors,
            warningsCount: $warnings,
            infoCount: $info,
            duplicateClustersCount: $duplicateClustersCount,
            duplicateRowsCount: $duplicateRowsCount,
            scannedRows: $scannedRows,
            truncated: $truncated,
            lastScannedAt: $scannedAt->utc(),
            stale: false,
            ruleCounts: $ruleCounts,
        );
    }

    /**
     * Convert a row's HygieneIssueData list into the TableRowHygieneMeta wire shape.
     *
     * @param  list<HygieneIssueData>  $issues
     * @param  array<string, HygieneRule>  $rulesByKey
     * @return array{severity: string, issue_count: int, duplicate_cluster_key?: string|null, issues: list<array<string, mixed>>}
     */
    public static function formatRowMeta(
        array $issues,
        array $rulesByKey = [],
        ?string $duplicateClusterKey = null,
    ): array {
        $highest = HygieneSeverity::Info;
        $formatted = [];

        foreach ($issues as $issue) {
            $highest = HygieneSeverity::max($highest, $issue->severity);
            $rule = $rulesByKey[$issue->ruleKey] ?? null;
            $formatted[] = [
                'rule_key' => $issue->ruleKey,
                'label' => $rule?->getLabel() ?? $issue->ruleKey,
                'severity' => $issue->severity->value,
                'column' => $issue->columnKey,
                'message' => $issue->message,
                'fix_action' => $rule?->getFixActionKey(),
                'fix_inline_column' => $rule?->getFixInlineColumn(),
            ];
        }

        $meta = [
            'severity' => $highest->value,
            'issue_count' => count($formatted),
            'issues' => $formatted,
        ];

        if ($duplicateClusterKey !== null) {
            $meta['duplicate_cluster_key'] = $duplicateClusterKey;
        }

        return $meta;
    }

    /**
     * @param  list<HygieneRule>  $rules
     * @param  list<mixed>  $rows
     * @param  list<string>  $rowIds
     * @param  array<string, Column<mixed>>  $columnLookup
     * @return list<HygieneIssueData>
     */
    private function evaluateBatch(
        array $rules,
        array $rows,
        array $rowIds,
        array $columnLookup,
        string $tableName,
        ?string $tenantScope,
        CarbonImmutable $now,
    ): array {
        // Pre-resolve broken_relation existence sets in a single batched query per rule (O(1) queries, zero N+1).
        /** @var array<string, array<string, true>|null> $brokenRelationSets */
        $brokenRelationSets = [];

        foreach ($rules as $rule) {
            if ($rule->getType() !== HygieneRuleType::BrokenRelation) {
                continue;
            }

            $brokenRelationSets[$rule->getKey()] = $this->resolveExistingRelationKeys($rule, $rows, $columnLookup);
        }

        $issues = [];

        foreach ($rows as $idx => $row) {
            $rowId = $rowIds[$idx];

            foreach ($rules as $rule) {
                $message = $this->evaluateRuleForRow(
                    rule: $rule,
                    row: $row,
                    columnLookup: $columnLookup,
                    now: $now,
                    existingRelationKeys: $brokenRelationSets[$rule->getKey()] ?? null,
                );

                if ($message === null) {
                    continue;
                }

                $issues[] = new HygieneIssueData(
                    tableName: $tableName,
                    tenantScope: $tenantScope,
                    rowId: $rowId,
                    ruleKey: $rule->getKey(),
                    severity: $rule->getSeverity(),
                    columnKey: $rule->getColumn(),
                    message: $message,
                    scannedAt: $now,
                );
            }
        }

        return $issues;
    }

    /**
     * @param  array<string, Column<mixed>>  $columnLookup
     * @param  array<string, true>|null  $existingRelationKeys
     */
    private function evaluateRuleForRow(
        HygieneRule $rule,
        mixed $row,
        array $columnLookup,
        CarbonImmutable $now,
        ?array $existingRelationKeys,
    ): ?string {
        return match ($rule->getType()) {
            HygieneRuleType::MissingRequired => $this->evaluateMissingRequired($rule, $row, $columnLookup),
            HygieneRuleType::StaleStatus => $this->evaluateStaleStatus($rule, $row, $columnLookup, $now),
            HygieneRuleType::InvalidFormat => $this->evaluateInvalidFormat($rule, $row, $columnLookup),
            HygieneRuleType::OutlierRange => $this->evaluateOutlierRange($rule, $row, $columnLookup),
            HygieneRuleType::BrokenRelation => $this->evaluateBrokenRelation($rule, $row, $columnLookup, $existingRelationKeys),
            HygieneRuleType::Custom => $this->evaluateCustom($rule, $row, $now),
        };
    }

    /**
     * @param  array<string, Column<mixed>>  $columnLookup
     */
    private function evaluateMissingRequired(HygieneRule $rule, mixed $row, array $columnLookup): ?string
    {
        foreach ($rule->getColumns() as $colName) {
            $value = $this->extractFieldValue($row, $colName, $columnLookup);
            $normalized = ScalarNormalizer::enumValue($value);

            $isMissing = $normalized === null
                || (is_string($normalized) && trim($normalized) === '')
                || (is_array($normalized) && $normalized === []);

            if ($isMissing) {
                $colLabel = $this->columnLabel($colName, $columnLookup);

                return $rule->getMessageTemplate() ?? "{$colLabel} is required.";
            }
        }

        return null;
    }

    /**
     * @param  array<string, Column<mixed>>  $columnLookup
     */
    private function evaluateStaleStatus(
        HygieneRule $rule,
        mixed $row,
        array $columnLookup,
        CarbonImmutable $now,
    ): ?string {
        $statusCol = $rule->getColumns()[0] ?? null;
        $tsCol = $rule->getTimestampColumn();
        $hours = $rule->getOlderThanHours();

        if ($statusCol === null || $tsCol === null || $hours === null) {
            return null;
        }

        $statusVal = ScalarNormalizer::toNullableString($this->extractFieldValue($row, $statusCol, $columnLookup), allowBool: false);

        if ($statusVal === null || ! in_array($statusVal, $rule->getStatuses(), true)) {
            return null;
        }

        $tsVal = $this->extractFieldValue($row, $tsCol, $columnLookup);
        $parsedTs = $this->parseTimestamp($tsVal);

        if ($parsedTs === null) {
            return null;
        }

        $cutoff = $now->subHours($hours);

        if ($parsedTs->lt($cutoff)) {
            $isMasked = $this->isMaskedColumn($statusCol, $columnLookup);
            $colLabel = $this->columnLabel($statusCol, $columnLookup);

            if ($rule->getMessageTemplate() !== null) {
                return $rule->getMessageTemplate();
            }

            return $isMasked
                ? "{$colLabel} has remained stale for over {$hours} hours."
                : "{$colLabel} has remained '{$statusVal}' for over {$hours} hours.";
        }

        return null;
    }

    /**
     * @param  array<string, Column<mixed>>  $columnLookup
     */
    private function evaluateInvalidFormat(HygieneRule $rule, mixed $row, array $columnLookup): ?string
    {
        $colName = $rule->getColumns()[0] ?? null;
        $format = $rule->getFormat();

        if ($colName === null || $format === null) {
            return null;
        }

        $raw = $this->extractFieldValue($row, $colName, $columnLookup);
        $value = ScalarNormalizer::toNullableString($raw, allowBool: false);

        if ($value === null || trim($value) === '') {
            return null;
        }

        $trimmed = trim($value);

        if (strlen($trimmed) > self::MAX_FORMAT_SUBJECT_LENGTH) {
            $valid = false;
        } else {
            $valid = match ($format) {
                'email' => filter_var($trimmed, FILTER_VALIDATE_EMAIL) !== false,
                'url' => filter_var($trimmed, FILTER_VALIDATE_URL) !== false && preg_match('#^https?://#i', $trimmed) === 1,
                'e164_phone' => preg_match('/^\+[1-9]\d{6,14}$/', $trimmed) === 1,
                'uuid' => preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $trimmed) === 1,
                'iso_date' => $this->isValidIsoDate($trimmed),
                'iso_currency' => preg_match('/^[A-Z]{3}$/', $trimmed) === 1,
                'postal_code' => preg_match('/^[A-Za-z0-9][A-Za-z0-9\s-]{1,10}[A-Za-z0-9]$/', $trimmed) === 1,
                default => @preg_match($format, $trimmed) === 1 && preg_last_error() === PREG_NO_ERROR,
            };
        }

        if (! $valid) {
            $colLabel = $this->columnLabel($colName, $columnLookup);

            // Never interpolate the raw value so MaskedTextCell / PII values can never leak into issue messages.
            return $rule->getMessageTemplate() ?? "{$colLabel} has an invalid format.";
        }

        return null;
    }

    /**
     * @param  array<string, Column<mixed>>  $columnLookup
     */
    private function evaluateOutlierRange(HygieneRule $rule, mixed $row, array $columnLookup): ?string
    {
        $colName = $rule->getColumns()[0] ?? null;

        if ($colName === null) {
            return null;
        }

        $raw = ScalarNormalizer::enumValue($this->extractFieldValue($row, $colName, $columnLookup));

        if ($raw === null || $raw === '' || is_bool($raw) || is_array($raw) || is_object($raw) || ! is_numeric($raw)) {
            return null;
        }

        $num = (float) $raw;

        if (! is_finite($num)) {
            return null;
        }

        $min = $rule->getMin();
        $max = $rule->getMax();
        $outOfRange = ($min !== null && $num < $min) || ($max !== null && $num > $max);

        if ($outOfRange) {
            $colLabel = $this->columnLabel($colName, $columnLookup);

            return $rule->getMessageTemplate() ?? "{$colLabel} is outside the expected range.";
        }

        return null;
    }

    /**
     * @param  list<mixed>  $rows
     * @param  array<string, Column<mixed>>  $columnLookup
     * @return array<string, true>|null Null when no Eloquent model sample is available for batched lookup
     */
    private function resolveExistingRelationKeys(HygieneRule $rule, array $rows, array $columnLookup): ?array
    {
        $fkCol = $rule->getForeignKeyColumn();
        $relationName = $rule->getRelationName();

        if ($fkCol === null || $relationName === null) {
            return null;
        }

        $sampleModel = null;

        foreach ($rows as $row) {
            if ($row instanceof Model) {
                $sampleModel = $row;

                break;
            }
        }

        if ($sampleModel === null || ! Column::isSafeRelationMethod($sampleModel, $relationName)) {
            return null;
        }

        $fkValues = [];

        foreach ($rows as $row) {
            $rawFk = ScalarNormalizer::toNullableString($this->extractFieldValue($row, $fkCol, $columnLookup), allowBool: false);

            if ($rawFk !== null && $rawFk !== '') {
                $fkValues[$rawFk] = true;
            }
        }

        if ($fkValues === []) {
            return [];
        }

        try {
            $relation = Relation::noConstraints(static fn (): mixed => $sampleModel->{$relationName}());
        } catch (Throwable) {
            return null;
        }

        if (! $relation instanceof Relation) {
            return null;
        }

        $relatedModel = $relation->getRelated();
        $ownerKey = $relation instanceof BelongsTo
            ? $relation->getOwnerKeyName()
            : $relatedModel->getKeyName();
        $qualifiedOwnerKey = $relatedModel->qualifyColumn($ownerKey);
        $isIntKey = $ownerKey === $relatedModel->getKeyName()
            && in_array($relatedModel->getKeyType(), ['int', 'integer'], true);

        $lookupValues = [];

        foreach (array_keys($fkValues) as $rawKey) {
            $rawKeyStr = (string) $rawKey;

            if ($isIntKey) {
                if (preg_match('/^-?\d+$/', $rawKeyStr) === 1) {
                    $lookupValues[] = (int) $rawKeyStr;
                }
            } else {
                $lookupValues[] = $rawKeyStr;
            }
        }

        if ($lookupValues === []) {
            return [];
        }

        $existingSet = [];

        foreach (array_chunk($lookupValues, 500) as $chunk) {
            $keys = $relation->getQuery()
                ->whereIn($qualifiedOwnerKey, $chunk)
                ->pluck($qualifiedOwnerKey);

            foreach ($keys as $key) {
                $normalized = ScalarNormalizer::toNullableString($key, allowBool: false);

                if ($normalized !== null && $normalized !== '') {
                    $existingSet[$normalized] = true;
                }
            }
        }

        return $existingSet;
    }

    /**
     * @param  array<string, Column<mixed>>  $columnLookup
     * @param  array<string, true>|null  $existingRelationKeys
     */
    private function evaluateBrokenRelation(
        HygieneRule $rule,
        mixed $row,
        array $columnLookup,
        ?array $existingRelationKeys,
    ): ?string {
        $fkCol = $rule->getForeignKeyColumn();
        $relationName = $rule->getRelationName();

        if ($fkCol === null || $relationName === null) {
            return null;
        }

        $fkVal = ScalarNormalizer::toNullableString($this->extractFieldValue($row, $fkCol, $columnLookup), allowBool: false);

        if ($fkVal === null || $fkVal === '') {
            return null;
        }

        $isBroken = false;

        if ($existingRelationKeys !== null) {
            $isBroken = ! isset($existingRelationKeys[$fkVal]);
        } elseif ($row instanceof Model && $row->relationLoaded($relationName)) {
            $isBroken = $row->getRelation($relationName) === null;
        }

        if ($isBroken) {
            $colLabel = $this->columnLabel($fkCol, $columnLookup);

            return $rule->getMessageTemplate() ?? "{$colLabel} references a missing {$relationName} record.";
        }

        return null;
    }

    private function evaluateCustom(HygieneRule $rule, mixed $row, CarbonImmutable $now): ?string
    {
        $evaluator = $rule->getEvaluator();

        if ($evaluator === null) {
            return null;
        }

        $result = $evaluator($row, $now);

        if ($result === true) {
            return $rule->getMessageTemplate() ?? "{$rule->getLabel()} check failed.";
        }

        if (is_string($result) && trim($result) !== '') {
            return trim($result);
        }

        return null;
    }

    private function isValidIsoDate(string $value): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $matches) === 1) {
            return checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1]);
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}:?\d{2})?$/i', $value) !== 1) {
            return false;
        }

        try {
            CarbonImmutable::parse($value);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private function parseTimestamp(mixed $value): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->utc();
        }

        if (! is_string($value)) {
            return null;
        }

        try {
            return CarbonImmutable::parse(trim($value), 'UTC')->utc();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<int|string, Column<mixed>>  $columns
     * @return array<string, Column<mixed>>
     */
    private function buildColumnLookup(array $columns): array
    {
        $lookup = [];

        foreach ($columns as $column) {
            if (! $column instanceof Column) {
                continue;
            }

            $lookup[$column->getKey()] = $column;
            $attribute = $column->getAttribute();

            if ($attribute !== '' && ! isset($lookup[$attribute])) {
                $lookup[$attribute] = $column;
            }
        }

        return $lookup;
    }

    /**
     * @param  array<string, Column<mixed>>  $columnLookup
     */
    private function extractFieldValue(mixed $row, string $fieldName, array $columnLookup): mixed
    {
        $column = $columnLookup[$fieldName] ?? null;

        if ($column !== null) {
            return $column->extractValue($row);
        }

        return ExportValueExtractor::extract($row, $fieldName);
    }

    /**
     * @param  array<string, Column<mixed>>  $columnLookup
     */
    private function columnLabel(string $fieldName, array $columnLookup): string
    {
        return isset($columnLookup[$fieldName]) ? $columnLookup[$fieldName]->getLabel() : $fieldName;
    }

    /**
     * @param  array<string, Column<mixed>>  $columnLookup
     */
    private function isMaskedColumn(string $fieldName, array $columnLookup): bool
    {
        $column = $columnLookup[$fieldName] ?? null;

        return $column !== null && ($column->isSensitive() || $column->getComponent() instanceof MaskedTextCell);
    }

    private function extractRowId(mixed $row, string $rowKeyColumn): ?string
    {
        if ($row instanceof Model) {
            $key = $rowKeyColumn === $row->getKeyName()
                ? $row->getKey()
                : data_get($row, $rowKeyColumn);
        } else {
            $key = data_get($row, $rowKeyColumn);
        }

        $normalized = ScalarNormalizer::toNullableString($key, allowBool: false);

        return $normalized !== null && $normalized !== '' ? $normalized : null;
    }
}
