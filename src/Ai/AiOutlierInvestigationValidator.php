<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Ai\DTO\AiColumnDistribution;
use Tabula\Ai\DTO\AiDistributionProfile;
use Tabula\Ai\DTO\AiOutlierInvestigationCard;
use Tabula\Ai\DTO\AiOutlierInvestigationDriverResponse;
use Tabula\Ai\DTO\AiOutlierInvestigationResult;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Ai\DTO\AiTableSchema;
use Tabula\Columns\Column;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\DataSources\CollectionDataSource;
use Tabula\DataSources\QueryBuilderDataSource;
use Tabula\Exceptions\AiProposalException;
use Tabula\Filters\Filter;
use Tabula\Filters\QueryBuilderFilter;
use Tabula\Query\SqlOutlierProfileCompiler;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\TableBuilder;
use Tabula\TableConfig;

/**
 * Validates untrusted AI outlier investigation cards, strips forbidden/masked references,
 * enforces unit-scaling guards and exact row counts, and builds clickable remediation states.
 */
final class AiOutlierInvestigationValidator
{
    /** @var list<string> */
    private const array CATEGORIES = [
        'numeric_outlier',
        'missing_data',
        'date_anomaly',
        'category_skew',
        'cross_column_inconsistency',
    ];

    /** @var list<string> */
    private const array SEVERITIES = [
        'info',
        'warning',
        'critical',
    ];

    private readonly TableQueryEngine $engine;

    public function __construct(
        private readonly AiQueryProposalValidator $proposalValidator,
        ?TableQueryEngine $engine = null,
    ) {
        $this->engine = $engine ?? new TableQueryEngine;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $activeState
     */
    public function validate(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        AiTableSchema $schema,
        AiDistributionProfile $profile,
        AiOutlierInvestigationDriverResponse $response,
        array $activeState,
        Request $request,
        string $investigationId,
        bool $cached = false,
    ): AiOutlierInvestigationResult {
        $normalizedStatus = strtolower(trim($response->status)) === 'clean' ? 'clean' : 'findings';
        $summary = $this->sanitizeText($response->summary, 240);

        $builder = TableBuilder::resolve($table, $config, $request);
        $forbidden = $this->collectForbiddenTargets($builder, $aiConfig, $schema, $request);

        $visibleColumns = array_values(array_filter(
            $builder->columns(),
            static fn ($col): bool => $col->isVisible($request),
        ));
        $visibleFilters = array_values(array_filter(
            $builder->filters(),
            static fn (Filter $filter): bool => $filter->isVisible($request),
        ));

        [$distByKey, $distByFilterKey] = $this->indexDistributions($profile);
        $qbMultipliers = $this->collectQueryBuilderMultipliers($visibleFilters);
        $allowedColumnKeys = $forbidden['allowed_column_keys'];

        $maxCards = $aiConfig->getOutlierMaxCards();
        $canVerifyExact = $profile->profileSource === 'collection'
            || ($profile->profileSource === 'sql' && $profile->totalRows !== null && $profile->totalRows <= 50_000);
        $effectiveMaxMs = AiOutlierProfiler::resolveEffectiveMaxExecutionMs($config, $aiConfig);
        $dataSource = $table->dataSource();

        $cards = [];
        $droppedCards = [];
        $verifiedCount = 0;

        foreach (array_slice($response->cards, 0, max($maxCards * 3, 12)) as $idx => $rawCard) {
            if (count($cards) >= $maxCards) {
                break;
            }

            if (! is_array($rawCard) || self::hasPrototypePollutionKeys($rawCard)) {
                $droppedCards[] = "card_{$idx}:invalid_card";

                continue;
            }

            $rawColumnKeys = $rawCard['column_keys'] ?? [];

            if (! is_array($rawColumnKeys)) {
                $droppedCards[] = "card_{$idx}:invalid_column_keys";

                continue;
            }

            if ($this->columnKeysContainForbiddenTarget($rawColumnKeys, $forbidden)) {
                $droppedCards[] = "card_{$idx}:forbidden_column";

                continue;
            }

            $rawPatch = $rawCard['patch'] ?? null;

            if (! is_array($rawPatch) || $rawPatch === [] || array_is_list($rawPatch)) {
                $droppedCards[] = "card_{$idx}:invalid_patch";

                continue;
            }

            if ($this->patchReferencesForbiddenTarget($rawPatch, $forbidden)) {
                $droppedCards[] = "card_{$idx}:forbidden_column";

                continue;
            }

            $category = is_string($rawCard['category'] ?? null) ? strtolower(trim($rawCard['category'])) : 'numeric_outlier';

            if (! in_array($category, self::CATEGORIES, true)) {
                $category = 'numeric_outlier';
            }

            $severity = is_string($rawCard['severity'] ?? null) ? strtolower(trim($rawCard['severity'])) : 'warning';

            if (! in_array($severity, self::SEVERITIES, true)) {
                $severity = 'warning';
            }

            $title = $this->sanitizeText(is_scalar($rawCard['title'] ?? null) ? (string) $rawCard['title'] : '', 120);
            $explanation = $this->sanitizeText(is_scalar($rawCard['explanation'] ?? null) ? (string) $rawCard['explanation'] : '', 300);

            if ($title === '' && $explanation === '') {
                $droppedCards[] = "card_{$idx}:empty_text";

                continue;
            }

            $metricBadgeRaw = $rawCard['metric_badge'] ?? null;
            $metricBadge = is_scalar($metricBadgeRaw) && trim((string) $metricBadgeRaw) !== ''
                ? $this->sanitizeText((string) $metricBadgeRaw, 60)
                : null;

            $confidence = is_numeric($rawCard['confidence'] ?? null)
                ? max(0.0, min(1.0, (float) $rawCard['confidence']))
                : 0.5;

            $columnKeys = [];

            foreach ($rawColumnKeys as $rawKey) {
                if (is_string($rawKey) && isset($allowedColumnKeys[$rawKey]) && ! in_array($rawKey, $columnKeys, true)) {
                    $columnKeys[] = $rawKey;
                }
            }

            try {
                $proposal = $this->proposalValidator->validate(
                    table: $table,
                    config: $config,
                    aiConfig: $aiConfig,
                    schema: $schema,
                    response: new AiQueryDriverResponse(
                        proposedState: $rawPatch,
                        explanation: $title !== '' ? $title : 'Outlier finding',
                        confidence: $confidence,
                        ambiguities: [],
                    ),
                    currentState: $activeState,
                    mergeMode: 'merge',
                    request: $request,
                    cached: false,
                    enforceQueryAuthorization: false,
                );
            } catch (AiProposalException) {
                $droppedCards[] = "card_{$idx}:invalid_patch";

                continue;
            }

            if ($this->hasMoneyUnitMismatch($proposal->patch, $distByKey, $distByFilterKey, $qbMultipliers)) {
                $droppedCards[] = "card_{$idx}:unit_mismatch";

                continue;
            }

            $estimatedRowCount = is_numeric($rawCard['estimated_row_count'] ?? null)
                ? (int) $rawCard['estimated_row_count']
                : null;

            if ($estimatedRowCount !== null) {
                $estimatedRowCount = max(0, $estimatedRowCount);

                if ($profile->totalRows !== null) {
                    $estimatedRowCount = min($estimatedRowCount, $profile->totalRows);
                }
            }

            $estimatedIsExact = false;

            if ($canVerifyExact && $verifiedCount < 3) {
                $verifiedCount++;
                $exactCount = $this->countExactMatches(
                    table: $table,
                    config: $config,
                    state: $proposal->validatedState,
                    request: $request,
                    visibleColumns: $visibleColumns,
                    visibleFilters: $visibleFilters,
                    dataSource: $dataSource,
                    maxExecutionMs: $effectiveMaxMs,
                );

                if ($exactCount === 0) {
                    $droppedCards[] = "card_{$idx}:zero_matches";

                    continue;
                }

                $estimatedRowCount = $exactCount;
                $estimatedIsExact = true;
            }

            $cardId = 'inv_'.(count($cards) + 1);

            $cards[] = new AiOutlierInvestigationCard(
                id: $cardId,
                category: $category,
                severity: $severity,
                title: $title !== '' ? $title : 'Outlier finding',
                explanation: $explanation,
                columnKeys: $columnKeys,
                metricBadge: $metricBadge,
                estimatedRowCount: $estimatedRowCount,
                estimatedRowCountIsExact: $estimatedIsExact,
                confidence: $confidence,
                patch: $proposal->patch,
                validatedState: $proposal->validatedState,
                appliedChips: $proposal->appliedChips,
            );
        }

        if ($cards === [] && ($response->cards !== [] || $normalizedStatus !== 'clean')) {
            throw AiProposalException::emptyProposal(
                ambiguities: [],
                droppedFields: array_values(array_unique($droppedCards)),
            );
        }

        return new AiOutlierInvestigationResult(
            investigationId: $investigationId,
            schemaHash: $schema->schemaHash,
            status: $cards === [] ? 'clean' : 'findings',
            summary: $summary !== '' ? $summary : ($cards === []
                ? trans('tabula::tabula.ai.investigate_outliers_clean')
                : trans('tabula::tabula.ai.investigate_outliers_title')),
            cards: $cards,
            profiledRowCount: $profile->profiledRows,
            profiledColumnCount: count($profile->columns),
            profileTruncated: $profile->truncated,
            droppedCards: array_values(array_unique($droppedCards)),
            cached: $cached,
            generatedAt: CarbonImmutable::now('UTC')->toIso8601ZuluString(),
            usage: $response->usage,
        );
    }

    /**
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  list<Filter<mixed>>  $visibleFilters
     */
    private function countExactMatches(
        AbstractTable $table,
        TableConfig $config,
        TableQueryState $state,
        Request $request,
        array $visibleColumns,
        array $visibleFilters,
        mixed $dataSource,
        ?int $maxExecutionMs,
    ): int {
        $verifyContext = new TableQueryContext(
            table: $table,
            config: $config,
            state: $state,
            request: $request,
            visibleColumns: $visibleColumns,
            visibleFilters: $visibleFilters,
            endpoint: 'ai_investigate',
        );

        if ($dataSource instanceof CollectionDataSource) {
            return $dataSource->countScoped($verifyContext);
        }

        if ($dataSource instanceof QueryBuilderDataSource) {
            return $dataSource->countScoped($verifyContext, $maxExecutionMs);
        }

        $query = $this->engine->buildScopedQuery($verifyContext, forListing: false);
        $connection = $query->getConnection();
        $guardrails = (clone $config->resolveGuardrails())->maxExecutionMs($maxExecutionMs);

        return (int) $guardrails->runWithTimeout(
            $connection,
            static fn (): int => SqlOutlierProfileCompiler::countQueryRows($query),
            $table::class,
        );
    }

    /**
     * @return array{
     *     allowed_column_keys: array<string, true>,
     *     forbidden_column_keys: array<string, true>,
     *     forbidden_attributes: array<string, true>,
     *     forbidden_filter_keys: array<string, true>,
     * }
     */
    private function collectForbiddenTargets(
        TableBuilder $builder,
        AiConfig $aiConfig,
        AiTableSchema $schema,
        Request $request,
    ): array {
        $allowedColumnKeys = [];

        foreach ($schema->columns as $colSchema) {
            if (is_string($colSchema['key'] ?? null)) {
                $allowedColumnKeys[$colSchema['key']] = true;
            }
        }

        $excludedSet = array_flip($aiConfig->getExcludedColumns());
        $exposedAllowedAttributes = [];

        foreach ($builder->columns() as $column) {
            $key = $column->getKey();

            if (! $column->isVisible($request)
                || $column->getComponent() instanceof MaskedTextCell
                || ! isset($allowedColumnKeys[$key])
                || isset($excludedSet[$key])) {
                continue;
            }

            $attr = $column->getAttribute();
            $jsonPath = $column->getJsonPath();

            if ($attr !== '' && ! isset($excludedSet[$attr])) {
                $exposedAllowedAttributes[$attr] = true;
            }

            if ($jsonPath !== null && $jsonPath !== '' && ! isset($excludedSet[$jsonPath])) {
                $exposedAllowedAttributes[$jsonPath] = true;
            }
        }

        $targets = TableQueryEngine::resolveSensitiveColumnTargets($builder);
        $forbiddenColKeys = $targets['keys'];
        $forbiddenAttributes = $targets['attributes'];

        foreach ($aiConfig->getExcludedColumns() as $excludedCol) {
            if ($excludedCol !== '') {
                $forbiddenColKeys[$excludedCol] = true;
                $forbiddenAttributes[$excludedCol] = true;
            }
        }

        foreach ($builder->columns() as $column) {
            $key = $column->getKey();
            $isMasked = $column->getComponent() instanceof MaskedTextCell;

            if (! $column->isVisible($request)
                || $isMasked
                || ! isset($allowedColumnKeys[$key])) {
                $forbiddenColKeys[$key] = true;

                if ($key !== '') {
                    $forbiddenAttributes[$key] = true;
                }

                $attr = $column->getAttribute();
                $jsonPath = $column->getJsonPath();

                if ($attr !== '' && ($isMasked || isset($excludedSet[$attr]) || ! isset($exposedAllowedAttributes[$attr]))) {
                    $forbiddenAttributes[$attr] = true;
                }

                if ($jsonPath !== null && $jsonPath !== '' && ($isMasked || isset($excludedSet[$jsonPath]) || ! isset($exposedAllowedAttributes[$jsonPath]))) {
                    $forbiddenAttributes[$jsonPath] = true;
                }
            }
        }

        $allowedFilterKeys = [];

        foreach ($schema->filters as $filterSchema) {
            if (is_string($filterSchema['key'] ?? null)) {
                $allowedFilterKeys[$filterSchema['key']] = true;
            }
        }

        $forbiddenFilterKeys = [];

        foreach ($aiConfig->getExcludedFilters() as $excludedFilter) {
            $forbiddenFilterKeys[$excludedFilter] = true;
        }

        foreach ($builder->filters() as $filter) {
            $fKey = $filter->getKey();

            if (! $filter->isVisible($request) || ! isset($allowedFilterKeys[$fKey])) {
                $forbiddenFilterKeys[$fKey] = true;
            }
        }

        unset($forbiddenAttributes['']);

        return [
            'allowed_column_keys' => $allowedColumnKeys,
            'forbidden_column_keys' => $forbiddenColKeys,
            'forbidden_attributes' => $forbiddenAttributes,
            'forbidden_filter_keys' => $forbiddenFilterKeys,
        ];
    }

    /**
     * @param  array<mixed>  $rawColumnKeys
     * @param  array{
     *     allowed_column_keys: array<string, true>,
     *     forbidden_column_keys: array<string, true>,
     *     forbidden_attributes: array<string, true>,
     *     forbidden_filter_keys: array<string, true>,
     * }  $forbidden
     */
    private function columnKeysContainForbiddenTarget(array $rawColumnKeys, array $forbidden): bool
    {
        foreach ($rawColumnKeys as $item) {
            if (! is_string($item)) {
                continue;
            }

            if (isset($forbidden['forbidden_column_keys'][$item])
                || TableQueryEngine::matchesSensitiveTarget($item, $forbidden['forbidden_attributes'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $patch
     * @param  array{
     *     allowed_column_keys: array<string, true>,
     *     forbidden_column_keys: array<string, true>,
     *     forbidden_attributes: array<string, true>,
     *     forbidden_filter_keys: array<string, true>,
     * }  $forbidden
     */
    private function patchReferencesForbiddenTarget(array $patch, array $forbidden): bool
    {
        if (isset($patch['sort']) && is_array($patch['sort'])) {
            foreach ($patch['sort'] as $clause) {
                $col = is_array($clause) ? ($clause['column'] ?? null) : null;

                if (is_string($col) && (isset($forbidden['forbidden_column_keys'][$col])
                    || TableQueryEngine::matchesSensitiveTarget($col, $forbidden['forbidden_attributes']))) {
                    return true;
                }
            }
        }

        if (isset($patch['group_by']) && is_string($patch['group_by'])) {
            $group = $patch['group_by'];

            if (isset($forbidden['forbidden_column_keys'][$group])
                || TableQueryEngine::matchesSensitiveTarget($group, $forbidden['forbidden_attributes'])) {
                return true;
            }
        }

        if (isset($patch['filters']) && is_array($patch['filters'])) {
            foreach ($patch['filters'] as $filterKey => $filterValue) {
                $fKey = (string) $filterKey;

                if (isset($forbidden['forbidden_filter_keys'][$fKey])
                    || isset($forbidden['forbidden_column_keys'][$fKey])
                    || TableQueryEngine::matchesSensitiveTarget($fKey, $forbidden['forbidden_attributes'])) {
                    return true;
                }

                if (is_array($filterValue) && $this->queryBuilderPatchHasForbiddenField($filterValue, $forbidden)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<mixed>  $node
     * @param  array{
     *     allowed_column_keys: array<string, true>,
     *     forbidden_column_keys: array<string, true>,
     *     forbidden_attributes: array<string, true>,
     *     forbidden_filter_keys: array<string, true>,
     * }  $forbidden
     */
    private function queryBuilderPatchHasForbiddenField(array $node, array $forbidden): bool
    {
        $rules = $node['rules'] ?? null;

        if (! is_array($rules)) {
            return false;
        }

        foreach ($rules as $child) {
            if (! is_array($child)) {
                continue;
            }

            if (array_key_exists('rules', $child) || (array_key_exists('combinator', $child) && ! array_key_exists('field', $child))) {
                if ($this->queryBuilderPatchHasForbiddenField($child, $forbidden)) {
                    return true;
                }

                continue;
            }

            $field = $child['field'] ?? null;

            if (is_string($field) && (isset($forbidden['forbidden_column_keys'][$field])
                || TableQueryEngine::matchesSensitiveTarget($field, $forbidden['forbidden_attributes']))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{0: array<string, AiColumnDistribution>, 1: array<string, AiColumnDistribution>}
     */
    private function indexDistributions(AiDistributionProfile $profile): array
    {
        $byKey = [];
        $byFilterKey = [];

        foreach ($profile->columns as $dist) {
            $byKey[$dist->key] = $dist;

            if ($dist->filterMeta !== null && is_string($dist->filterMeta['filter_key'] ?? null)) {
                $fKey = $dist->filterMeta['filter_key'];
                $byFilterKey[$fKey] = $dist;
            }
        }

        return [$byKey, $byFilterKey];
    }

    /**
     * @param  list<Filter<mixed>>  $visibleFilters
     * @return array<string, array<string, int|float>>
     */
    private function collectQueryBuilderMultipliers(array $visibleFilters): array
    {
        $map = [];

        foreach ($visibleFilters as $filter) {
            if (! $filter instanceof QueryBuilderFilter) {
                continue;
            }

            $fields = [];

            foreach ($filter->getFields() as $field) {
                $fields[$field->getKey()] = $field->getMultiplier();
            }

            $map[$filter->getKey()] = $fields;
        }

        return $map;
    }

    /**
     * Detect unit-confused money thresholds (e.g. emitting cents when the filter expects dollars with multiplier=100).
     *
     * @param  array<string, mixed>  $patch
     * @param  array<string, AiColumnDistribution>  $distByKey
     * @param  array<string, AiColumnDistribution>  $distByFilterKey
     * @param  array<string, array<string, int|float>>  $qbMultipliers
     */
    private function hasMoneyUnitMismatch(
        array $patch,
        array $distByKey,
        array $distByFilterKey,
        array $qbMultipliers,
    ): bool {
        $filters = $patch['filters'] ?? null;

        if (! is_array($filters)) {
            return false;
        }

        foreach ($filters as $filterKey => $filterValue) {
            $fKey = (string) $filterKey;
            $dist = $distByFilterKey[$fKey] ?? $distByKey[$fKey] ?? null;

            if ($dist !== null
                && $dist->filterMeta !== null
                && $dist->filterMeta['in_cents'] === true
                && (float) $dist->filterMeta['filter_multiplier'] === 100.0
                && is_numeric($dist->max)
                && (float) $dist->max > 0.0
                && is_array($filterValue)
                && ($dist->filterMeta['filter_type'] ?? '') === 'number_range'
            ) {
                $maxLimit = (float) $dist->max * 10.0;

                foreach (['min', 'max'] as $boundKey) {
                    $bound = $filterValue[$boundKey] ?? null;

                    if (! is_numeric($bound)) {
                        continue;
                    }

                    $num = (float) $bound;

                    if ($num > $maxLimit || ($num * 100.0) > $maxLimit) {
                        return true;
                    }
                }
            }

            if (isset($qbMultipliers[$fKey]) && is_array($filterValue)) {
                if ($this->qbNodeHasMoneyUnitMismatch($filterValue, $qbMultipliers[$fKey], $distByKey)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<mixed>  $node
     * @param  array<string, int|float>  $fieldMultipliers
     * @param  array<string, AiColumnDistribution>  $distByKey
     */
    private function qbNodeHasMoneyUnitMismatch(array $node, array $fieldMultipliers, array $distByKey): bool
    {
        $rules = $node['rules'] ?? null;

        if (! is_array($rules)) {
            return false;
        }

        foreach ($rules as $child) {
            if (! is_array($child)) {
                continue;
            }

            if (array_key_exists('rules', $child) || (array_key_exists('combinator', $child) && ! array_key_exists('field', $child))) {
                if ($this->qbNodeHasMoneyUnitMismatch($child, $fieldMultipliers, $distByKey)) {
                    return true;
                }

                continue;
            }

            $field = $child['field'] ?? null;

            if (! is_string($field) || ! isset($fieldMultipliers[$field])) {
                continue;
            }

            $dist = $distByKey[$field] ?? null;
            $multiplier = (float) $fieldMultipliers[$field];

            if ($dist === null
                || $dist->filterMeta === null
                || $dist->filterMeta['in_cents'] !== true
                || $multiplier !== 100.0
                || ! is_numeric($dist->max)
                || (float) $dist->max <= 0.0) {
                continue;
            }

            $maxLimit = (float) $dist->max * 10.0;
            $val = $child['value'] ?? null;
            $candidates = is_array($val) ? $val : [$val];

            foreach ($candidates as $candidate) {
                if (! is_numeric($candidate)) {
                    continue;
                }

                $num = (float) $candidate;

                if ($num > $maxLimit || ($num * 100.0) > $maxLimit) {
                    return true;
                }
            }
        }

        return false;
    }

    private function sanitizeText(string $text, int $maxLength): string
    {
        $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text);

        if ($cleaned === null) {
            $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text);
        }

        return mb_substr(trim((string) $cleaned), 0, $maxLength);
    }

    /**
     * @param  array<mixed>  $data
     */
    private static function hasPrototypePollutionKeys(array $data): bool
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
}
