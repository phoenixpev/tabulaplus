<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tabula\AbstractTable;
use Tabula\Ai\DTO\AiDiagnosticBlocker;
use Tabula\Ai\DTO\AiDiagnosticLookupClause;
use Tabula\Ai\DTO\AiDiagnosticRemediation;
use Tabula\Ai\DTO\AiDiagnosticResult;
use Tabula\Ai\DTO\AiTokenUsage;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\Column;
use Tabula\Columns\DateColumn;
use Tabula\Columns\EnumColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Components\Cells\CheckboxCell;
use Tabula\Components\Cells\DateCell;
use Tabula\Components\Cells\EnumCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\Cells\MoneyCell;
use Tabula\Components\Cells\NumberCell;
use Tabula\Components\Cells\ProgressCell;
use Tabula\Components\Cells\TagListCell;
use Tabula\Components\Cells\ToggleCell;
use Tabula\Contracts\DataSource;
use Tabula\DataSources\EloquentDataSource;
use Tabula\Enums\PaginationMode;
use Tabula\Filters\Filter;
use Tabula\Filters\FilterPreset;
use Tabula\Filters\QueryBuilderFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Filters\TrashedFilter;
use Tabula\Query\DateWindowResolver;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Query\TableRequestValidator;
use Tabula\Security\TableGuardrails;
use Tabula\Support\JsonPathSql;
use Tabula\Support\ScalarNormalizer;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\Tabs\TableTab;
use Tabula\Views\Modes\TableViewMode;

/**
 * Deterministic, anti-oracle PHP engine for Mode 1 ("Why Is This Record Missing?") diagnostics.
 */
final class MissingRecordDiagnosticEngine
{
    private const int MAX_ISOLATION_PROBES = 20;

    public function __construct(
        private readonly TableQueryEngine $engine,
        private readonly TableRequestValidator $requestValidator,
        private readonly AiDiagnosticValueRedactor $redactor,
    ) {}

    /**
     * Build zero-PII metadata of allowlisted lookup columns safe to send to DiagnosticsAiDriver.
     *
     * @param  AbstractTable<mixed>  $table
     * @return list<array{key: string, label: string, type: string}>
     */
    public function resolveLookupColumnsSpec(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
    ): array {
        $columns = $this->resolveLookupColumns($table, $config, $aiConfig, $request);
        $specs = [];

        foreach ($columns as $colKey => $column) {
            $specs[] = [
                'key' => $colKey,
                'label' => $column->getLabel(),
                'type' => $this->resolveColumnType($column),
            ];
        }

        return $specs;
    }

    /**
     * Execute Mode 1 anti-oracle missing-record diagnosis cleanly within guardrails and redaction boundaries.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $rawState
     * @param  list<array<string, mixed>>  $rawLookup
     */
    public function diagnose(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
        array $rawState,
        array $rawLookup,
        bool $usedAi = false,
        bool $cached = false,
        ?AiTokenUsage $usage = null,
    ): AiDiagnosticResult {
        $redactor = $this->redactor->forTable($table, $config, $aiConfig, $request);
        $allowedColumns = $this->resolveLookupColumns($table, $config, $aiConfig, $request, $redactor);
        $clauses = $this->validateLookupClauses($rawLookup, $allowedColumns);

        if ($clauses === []) {
            return $this->makeResult(
                status: 'lookup_unresolved',
                headline: trans('tabula::tabula.ai.diagnostics_lookup_unresolved_headline'),
                summary: trans('tabula::tabula.ai.diagnostics_lookup_unresolved_summary'),
                resolvedLookup: [],
                matchedCount: 0,
                usedAi: $usedAi,
                cached: $cached,
                usage: $usage,
            );
        }

        $builder = TableBuilder::resolve($table, $config, $request);
        $visibleColumns = array_values(array_filter(
            $builder->columns(),
            static fn (Column $c): bool => $c->isVisible($request),
        ));
        $visibleFilters = array_values(array_filter(
            $builder->filters(),
            static fn (Filter $f): bool => $f->isVisible($request),
        ));

        $activeState = $this->requestValidator->validateQueryStateArray($table, $config, $rawState, $request);
        $emptyState = new TableQueryState(
            now: $activeState->now,
            timezone: $activeState->timezone !== '' ? $activeState->timezone : $config->resolveTimezone($request),
        );
        $emptyContext = new TableQueryContext(
            table: $table,
            config: $config,
            state: $emptyState,
            request: $request,
            visibleColumns: $visibleColumns,
            visibleFilters: $visibleFilters,
            endpoint: 'ai_diagnose',
        );
        $activeContext = new TableQueryContext(
            table: $table,
            config: $config,
            state: $activeState,
            request: $request,
            visibleColumns: $visibleColumns,
            visibleFilters: $visibleFilters,
            endpoint: 'ai_diagnose',
        );

        $customDataSource = $table->dataSource();
        $isEloquent = $customDataSource === null || $customDataSource instanceof EloquentDataSource;

        if (! $isEloquent) {
            return $this->diagnoseDataSource(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                request: $request,
                builder: $builder,
                dataSource: $customDataSource,
                redactor: $redactor,
                allowedColumns: $allowedColumns,
                clauses: $clauses,
                emptyContext: $emptyContext,
                activeContext: $activeContext,
                usedAi: $usedAi,
                cached: $cached,
                usage: $usage,
            );
        }

        $rawConnectionQuery = $table->query();
        TableQueryEngine::applyReadConnectionToBuilder($rawConnectionQuery, $config, $request, $table);
        $probeConnection = $rawConnectionQuery->getConnection();
        $guardrails = $this->resolveEffectiveGuardrails($config, $aiConfig);

        return $guardrails->runWithTimeout(
            $probeConnection,
            fn (): AiDiagnosticResult => $this->diagnoseEloquent(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                request: $request,
                builder: $builder,
                redactor: $redactor,
                allowedColumns: $allowedColumns,
                clauses: $clauses,
                emptyContext: $emptyContext,
                activeContext: $activeContext,
                usedAi: $usedAi,
                cached: $cached,
                usage: $usage,
            ),
            $table::class,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, Column<mixed>>  $allowedColumns
     * @param  list<AiDiagnosticLookupClause>  $clauses
     */
    private function diagnoseEloquent(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
        TableBuilder $builder,
        AiDiagnosticValueRedactor $redactor,
        array $allowedColumns,
        array $clauses,
        TableQueryContext $emptyContext,
        TableQueryContext $activeContext,
        bool $usedAi,
        bool $cached,
        ?AiTokenUsage $usage,
    ): AiDiagnosticResult {
        $maxMatches = $aiConfig->getDiagnosticsMaxMatches();
        $authorizedTrashedFilter = $this->findAuthorizedTrashedFilter($builder, $aiConfig, $request);

        $baseProbe = $this->newScopedBaseQuery($table, $config, $emptyContext);
        $this->applyLookupClauses($baseProbe, $clauses, $allowedColumns, $emptyContext);
        $matchedRows = (clone $baseProbe)->limit($maxMatches + 1)->get();
        $matchedViaTrashed = false;

        if ($matchedRows->isEmpty() && $authorizedTrashedFilter !== null && $baseProbe->hasMacro('withTrashed')) {
            $trashedProbe = $table->query();
            $trashedProbe->withTrashed();
            TableQueryEngine::applyReadConnectionToBuilder($trashedProbe, $config, $request, $table);
            $table->beforeQuery($trashedProbe, $emptyContext);
            $this->applyLookupClauses($trashedProbe, $clauses, $allowedColumns, $emptyContext);
            $trashedRows = (clone $trashedProbe)->limit($maxMatches + 1)->get();

            if ($trashedRows->isNotEmpty()) {
                $matchedRows = $trashedRows;
                $matchedViaTrashed = true;
            }
        }

        if ($matchedRows->isEmpty()) {
            return $this->makeOpaqueNotFoundResult($clauses, $usedAi, $cached, $usage);
        }

        if (! $this->passesTableAuthorizeMany($table, $matchedRows, $request)) {
            return $this->makeOpaqueNotFoundResult($clauses, $usedAi, $cached, $usage);
        }

        if ($matchedRows->count() > $maxMatches) {
            return $this->makeAmbiguousResult($clauses, $maxMatches, $usedAi, $cached, $usage);
        }

        $rowKeyName = $config->getRowKey();
        $matchedIds = [];

        foreach ($matchedRows as $row) {
            $id = data_get($row, $rowKeyName);

            if ($id !== null && $id !== '') {
                $matchedIds[] = $id;
            }
        }

        if ($matchedIds === []) {
            return $this->makeOpaqueNotFoundResult($clauses, $usedAi, $cached, $usage);
        }

        $primaryMatch = $matchedRows->first();
        $qualifiedKey = $baseProbe->getModel()->qualifyColumn($rowKeyName);

        $probeRunner = function (TableQueryContext $probeContext, bool $allowTrashedForIsolation) use ($request, $matchedIds, $qualifiedKey, $authorizedTrashedFilter): bool {
            if ($allowTrashedForIsolation && $authorizedTrashedFilter !== null) {
                $trashedKey = $authorizedTrashedFilter->getKey();
                $filters = $probeContext->state->filters;

                if (! array_key_exists($trashedKey, $filters)) {
                    $filters[$trashedKey] = 'with';
                    $probeContext = new TableQueryContext(
                        table: $probeContext->table,
                        config: $probeContext->config,
                        state: $this->cloneStateWith($probeContext->state, filters: $filters),
                        request: $request,
                        visibleColumns: $probeContext->visibleColumns,
                        visibleFilters: $probeContext->visibleFilters,
                        endpoint: 'ai_diagnose',
                    );
                }
            }

            $query = $this->engine->buildScopedQuery($probeContext, forListing: false, applyTab: true);
            $activeMode = TableQueryEngine::resolveActiveViewMode($probeContext);

            if ($activeMode !== null && $activeMode->isDatePaginated()) {
                DateWindowResolver::applyRangeToQuery($query, $probeContext, $activeMode);
            }

            return (clone $query)->whereIn($qualifiedKey, $matchedIds)->exists();
        };

        // Check active query directly first (including active view mode date window if date-paginated).
        if ($probeRunner($activeContext, allowTrashedForIsolation: false)) {
            $totalVisible = null;
            $activeMode = TableQueryEngine::resolveActiveViewMode($activeContext);

            if ($activeMode === null || ! $activeMode->isDatePaginated()) {
                $activeQuery = $this->engine->buildScopedQuery($activeContext, forListing: false, applyTab: true);
                $totalVisible = (clone $activeQuery)->limit(10001)->count();
            }

            return $this->buildAlreadyVisibleResult(
                table: $table,
                config: $config,
                request: $request,
                activeContext: $activeContext,
                clauses: $clauses,
                matchedCount: $matchedRows->count(),
                totalVisible: $totalVisible,
                usedAi: $usedAi,
                cached: $cached,
                usage: $usage,
            );
        }

        return $this->runIsolationAndBuildResult(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            request: $request,
            builder: $builder,
            redactor: $redactor,
            clauses: $clauses,
            emptyContext: $emptyContext,
            activeContext: $activeContext,
            primaryMatch: $primaryMatch,
            matchedCount: $matchedRows->count(),
            matchedViaTrashed: $matchedViaTrashed,
            authorizedTrashedFilter: $authorizedTrashedFilter,
            probeRunner: $probeRunner,
            usedAi: $usedAi,
            cached: $cached,
            usage: $usage,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  DataSource<mixed>  $dataSource
     * @param  array<string, Column<mixed>>  $allowedColumns
     * @param  list<AiDiagnosticLookupClause>  $clauses
     */
    private function diagnoseDataSource(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
        TableBuilder $builder,
        DataSource $dataSource,
        AiDiagnosticValueRedactor $redactor,
        array $allowedColumns,
        array $clauses,
        TableQueryContext $emptyContext,
        TableQueryContext $activeContext,
        bool $usedAi,
        bool $cached,
        ?AiTokenUsage $usage,
    ): AiDiagnosticResult {
        $maxMatches = $aiConfig->getDiagnosticsMaxMatches();
        $matchedRows = [];
        $rowKeyName = $config->getRowKey();

        foreach ($dataSource->cursor($emptyContext) as $row) {
            if ($this->rowMatchesLookupInMemory($row, $clauses, $allowedColumns)) {
                $matchedRows[] = $row;

                if (count($matchedRows) > $maxMatches) {
                    break;
                }
            }
        }

        if ($matchedRows === []) {
            return $this->makeOpaqueNotFoundResult($clauses, $usedAi, $cached, $usage);
        }

        if (! $this->passesTableAuthorizeMany($table, new Collection($matchedRows), $request)) {
            return $this->makeOpaqueNotFoundResult($clauses, $usedAi, $cached, $usage);
        }

        if (count($matchedRows) > $maxMatches) {
            return $this->makeAmbiguousResult($clauses, $maxMatches, $usedAi, $cached, $usage);
        }

        $matchedKeyMap = [];

        foreach ($matchedRows as $idx => $row) {
            $id = data_get($row, $rowKeyName);
            $matchedKeyMap[$id !== null && $id !== '' ? (string) $id : '__idx_'.$idx] = true;
        }

        $primaryMatch = $matchedRows[0];

        $probeRunner = function (TableQueryContext $probeContext, bool $allowTrashedForIsolation) use ($dataSource, $matchedKeyMap, $rowKeyName): bool {
            $index = 0;

            foreach ($dataSource->cursor($probeContext) as $candidate) {
                $id = data_get($candidate, $rowKeyName);
                $k = $id !== null && $id !== '' ? (string) $id : '__idx_'.$index;
                $index++;

                if (isset($matchedKeyMap[$k])) {
                    return true;
                }
            }

            return false;
        };

        $activeVisible = $probeRunner($activeContext, allowTrashedForIsolation: false);

        if ($activeVisible) {
            return $this->buildAlreadyVisibleResult(
                table: $table,
                config: $config,
                request: $request,
                activeContext: $activeContext,
                clauses: $clauses,
                matchedCount: count($matchedRows),
                totalVisible: null,
                usedAi: $usedAi,
                cached: $cached,
                usage: $usage,
            );
        }

        return $this->runIsolationAndBuildResult(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            request: $request,
            builder: $builder,
            redactor: $redactor,
            clauses: $clauses,
            emptyContext: $emptyContext,
            activeContext: $activeContext,
            primaryMatch: $primaryMatch,
            matchedCount: count($matchedRows),
            matchedViaTrashed: false,
            authorizedTrashedFilter: null,
            probeRunner: $probeRunner,
            usedAi: $usedAi,
            cached: $cached,
            usage: $usage,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<AiDiagnosticLookupClause>  $clauses
     * @param  Closure(TableQueryContext, bool): bool  $probeRunner
     */
    private function runIsolationAndBuildResult(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
        TableBuilder $builder,
        AiDiagnosticValueRedactor $redactor,
        array $clauses,
        TableQueryContext $emptyContext,
        TableQueryContext $activeContext,
        mixed $primaryMatch,
        int $matchedCount,
        bool $matchedViaTrashed,
        ?TrashedFilter $authorizedTrashedFilter,
        Closure $probeRunner,
        bool $usedAi,
        bool $cached,
        ?AiTokenUsage $usage,
    ): AiDiagnosticResult {
        $activeState = $activeContext->state;
        $emptyState = $emptyContext->state;
        $probeBudget = self::MAX_ISOLATION_PROBES;

        $blockers = [];
        $individualPatches = [];
        $combinedFiltersDelta = [];
        $combinedTab = $activeState->tab;
        $clearSearch = false;
        $clearPresets = [];
        $clearDateWindow = false;
        $excludedFilterKeys = array_flip($aiConfig->getExcludedFilters());

        $makeContext = static fn (TableQueryState $st): TableQueryContext => new TableQueryContext(
            table: $table,
            config: $config,
            state: $st,
            request: $request,
            visibleColumns: $emptyContext->visibleColumns,
            visibleFilters: $emptyContext->visibleFilters,
            endpoint: 'ai_diagnose',
        );

        // 1. Soft-deleted blocker (only reachable when TrashedFilter is visible & non-excluded).
        if ($matchedViaTrashed && $authorizedTrashedFilter !== null) {
            $trashedKey = $authorizedTrashedFilter->getKey();
            $patchDelta = ['filters' => [$trashedKey => 'with']];
            $combinedFiltersDelta[$trashedKey] = 'with';

            $blocker = new AiDiagnosticBlocker(
                id: 'blk_trashed_'.$trashedKey,
                category: 'trashed',
                severity: 'blocking',
                title: 'Record is soft-deleted',
                reason: 'This record is in the trash, and the active Trash filter hides soft-deleted records.',
                remediationHint: 'Include trashed records to make it visible.',
                targetKey: $trashedKey,
                expectedValue: null,
                actualValue: null,
                redacted: false,
            );
            $blockers[] = $blocker;
            $individualPatches[] = [
                'id' => 'rem_trashed_'.$trashedKey,
                'label' => 'Include trashed records',
                'patch' => $patchDelta,
                'apply' => ['filters' => [$trashedKey => 'with']],
            ];
        }

        // 2. Active tab blocker.
        if ($activeState->tab !== null && $activeState->tab !== '' && $probeBudget > 0) {
            $probeBudget--;
            $tabProbeState = $this->cloneStateWith($emptyState, tab: $activeState->tab);

            if (! $probeRunner($makeContext($tabProbeState), $matchedViaTrashed)) {
                $activeTabObj = null;

                foreach ($builder->tabs() as $tabObj) {
                    if ($tabObj->getKey() === $activeState->tab && $tabObj->isAuthorized($request)) {
                        $activeTabObj = $tabObj;

                        break;
                    }
                }

                $suggestedTab = $this->findSuggestedTab($builder, $request, $emptyState, $makeContext, $probeRunner, $matchedViaTrashed, $activeState->tab);
                $tabLabel = $activeTabObj?->getLabel() ?? $activeState->tab;
                $suggestedTabLabel = $this->findTabLabel($builder, $request, $suggestedTab);

                $actualFormatted = ['value' => null, 'redacted' => false];

                if ($activeTabObj !== null && $activeTabObj->getMatchColumn() !== null) {
                    $colName = $activeTabObj->getMatchColumn();
                    $mappedCol = $redactor->findVisibleColumn($colName);
                    $actualFormatted = $redactor->formatValueForColumn($primaryMatch, $mappedCol, $colName);
                }

                $reason = $actualFormatted['value'] !== null && ! $actualFormatted['redacted']
                    ? "Excluded by active tab '{$tabLabel}' (record has '{$actualFormatted['value']}')."
                    : "Excluded by active tab '{$tabLabel}'.";

                $hint = $suggestedTabLabel !== null
                    ? "Switch to the '{$suggestedTabLabel}' tab."
                    : 'Clear the active tab filter.';

                $combinedTab = $suggestedTab;

                $blockers[] = new AiDiagnosticBlocker(
                    id: 'blk_tab_'.$activeState->tab,
                    category: 'tab',
                    severity: 'blocking',
                    title: "Active tab: {$tabLabel}",
                    reason: $redactor->sanitizeMessage($reason, 240),
                    remediationHint: $redactor->sanitizeMessage($hint, 160),
                    targetKey: $activeState->tab,
                    expectedValue: $redactor->sanitizeMessage($tabLabel, 80),
                    actualValue: $actualFormatted['value'],
                    redacted: $actualFormatted['redacted'],
                    meta: ['suggested_tab' => $suggestedTab],
                );
                $individualPatches[] = [
                    'id' => 'rem_tab_'.$activeState->tab,
                    'label' => $suggestedTabLabel !== null ? "Switch to {$suggestedTabLabel} tab" : 'Clear active tab',
                    'patch' => ['tab' => $suggestedTab],
                    'apply' => ['tab' => $suggestedTab],
                ];
            }
        }

        // 3. Global search blocker.
        if (trim($activeState->search) !== '' && $probeBudget > 0) {
            $probeBudget--;
            $searchProbeState = $this->cloneStateWith($emptyState, search: $activeState->search);

            if (! $probeRunner($makeContext($searchProbeState), $matchedViaTrashed)) {
                $clearSearch = true;
                $safeExpectedSearch = $redactor->sanitizeMessage($activeState->search, 80);

                $blockers[] = new AiDiagnosticBlocker(
                    id: 'blk_search',
                    category: 'search',
                    severity: 'blocking',
                    title: "Global search: \"{$safeExpectedSearch}\"",
                    reason: "Excluded by global search term \"{$safeExpectedSearch}\".",
                    remediationHint: 'Clear the global search input.',
                    targetKey: 'search',
                    expectedValue: $safeExpectedSearch,
                    actualValue: null,
                    redacted: false,
                );
                $individualPatches[] = [
                    'id' => 'rem_search',
                    'label' => 'Clear search query',
                    'patch' => ['search' => ''],
                    'apply' => ['search' => ''],
                ];
            }
        }

        // 4. Individual visible filters (with top-level AND QueryBuilderFilter rule drilldown).
        $visibleFiltersByKey = [];

        foreach ($emptyContext->visibleFilters as $filter) {
            $visibleFiltersByKey[$filter->getKey()] = $filter;
        }

        foreach ($activeState->filters as $filterKey => $filterValue) {
            $filter = $visibleFiltersByKey[$filterKey] ?? null;

            if ($filter === null || $filterValue === null || $filterValue === '' || $filterValue === []) {
                continue;
            }

            if ($authorizedTrashedFilter !== null && $filter->getKey() === $authorizedTrashedFilter->getKey() && $matchedViaTrashed) {
                continue;
            }

            if ($probeBudget <= 0) {
                break;
            }

            $probeBudget--;
            $filterProbeState = $this->cloneStateWith($emptyState, filters: [$filterKey => $filterValue]);

            if ($probeRunner($makeContext($filterProbeState), $matchedViaTrashed)) {
                continue;
            }

            // Drill down into QueryBuilderFilter leaf rules for top-level AND groups up to 10 rules.
            if ($filter instanceof QueryBuilderFilter
                && is_array($filterValue)
                && strtolower((string) ($filterValue['combinator'] ?? '')) === 'and'
                && is_array($filterValue['rules'] ?? null)
                && count($filterValue['rules']) > 0
                && count($filterValue['rules']) <= 10
                && $probeBudget >= count($filterValue['rules'])
            ) {
                $rules = array_values($filterValue['rules']);
                $failingIndices = [];
                $survivingRules = [];
                $fieldsByKey = [];

                foreach ($filter->getFields() as $rf) {
                    $fieldsByKey[$rf->getKey()] = $rf;
                }

                foreach ($rules as $idx => $childRule) {
                    if (! is_array($childRule)) {
                        $survivingRules[] = $childRule;

                        continue;
                    }

                    $probeBudget--;
                    $ruleProbe = $this->cloneStateWith($emptyState, filters: [
                        $filterKey => [
                            'combinator' => 'and',
                            'rules' => [$childRule],
                        ],
                    ]);

                    if ($probeRunner($makeContext($ruleProbe), $matchedViaTrashed)) {
                        $survivingRules[] = $childRule;
                    } else {
                        $failingIndices[] = $idx;
                    }
                }

                if ($failingIndices !== []) {
                    $remainingValue = $survivingRules === []
                        ? null
                        : ['combinator' => 'and', 'rules' => $survivingRules];
                    $combinedFiltersDelta[$filterKey] = $remainingValue;

                    foreach ($failingIndices as $fIdx) {
                        $failedRule = is_array($rules[$fIdx] ?? null) ? $rules[$fIdx] : [];
                        $fieldKey = is_string($failedRule['field'] ?? null) ? $failedRule['field'] : $filterKey;
                        $op = is_string($failedRule['operator'] ?? null) ? $failedRule['operator'] : 'matches';
                        $ruleField = $fieldsByKey[$fieldKey] ?? null;
                        $fieldLabel = $ruleField?->getLabel() ?? Str::headline($fieldKey);
                        $expectedStr = $this->formatRuleExpectedValue($op, $failedRule['value'] ?? null, $redactor);

                        $targetAttr = $ruleField?->getColumn() ?? $fieldKey;
                        $mappedCol = $redactor->findVisibleColumn($targetAttr) ?? $redactor->findVisibleColumn($fieldKey);
                        $actualFormatted = $redactor->formatValueForColumn($primaryMatch, $mappedCol, $targetAttr);

                        $reasonText = $actualFormatted['value'] !== null && ! $actualFormatted['redacted']
                            ? "Excluded by query rule {$fieldLabel} {$op} {$expectedStr} (record has {$actualFormatted['value']})."
                            : "Excluded by query rule {$fieldLabel} {$op} {$expectedStr}.";

                        $rulesMinusThis = [];
                        foreach ($rules as $idx2 => $r2) {
                            if ($idx2 !== $fIdx) {
                                $rulesMinusThis[] = $r2;
                            }
                        }

                        $singlePatchVal = $rulesMinusThis === []
                            ? null
                            : ['combinator' => 'and', 'rules' => $rulesMinusThis];

                        $blockers[] = new AiDiagnosticBlocker(
                            id: "blk_qb_{$filterKey}_{$fIdx}",
                            category: 'query_builder_rule',
                            severity: 'blocking',
                            title: "Query rule: {$fieldLabel} {$op} {$expectedStr}",
                            reason: $redactor->sanitizeMessage($reasonText, 240),
                            remediationHint: "Remove the {$fieldLabel} rule from {$filter->getLabel()}.",
                            targetKey: $fieldKey,
                            expectedValue: $expectedStr,
                            actualValue: $actualFormatted['value'],
                            redacted: $actualFormatted['redacted'],
                            meta: [
                                'filter_key' => $filterKey,
                                'rule_index' => $fIdx,
                                'operator' => $op,
                            ],
                        );
                        $individualPatches[] = [
                            'id' => "rem_qb_{$filterKey}_{$fIdx}",
                            'label' => "Remove {$fieldLabel} rule",
                            'patch' => ['filters' => [$filterKey => $singlePatchVal]],
                            'apply' => ['filters' => [$filterKey => $singlePatchVal]],
                        ];
                    }

                    continue;
                }
            }

            // Standard filter blocker (or group-level QueryBuilderFilter fallback).
            $isFilterExcluded = isset($excludedFilterKeys[$filterKey]);
            $filterLabel = $filter->getLabel();
            $expectedVal = $this->formatFilterExpectedValue($filter, $filterValue, $redactor);

            if ($filter instanceof TrashedFilter && $filterValue === 'only') {
                $actualFormatted = ['value' => 'active', 'redacted' => false];
                $reason = "Excluded by {$filterLabel} = Only Trashed (record is active).";
            } else {
                if ($isFilterExcluded) {
                    $actualFormatted = ['value' => null, 'redacted' => true];
                } else {
                    $colAttr = $filter->getColumn();
                    $mappedCol = $redactor->findVisibleColumn($colAttr) ?? $redactor->findVisibleColumn($filterKey);
                    $actualFormatted = $redactor->formatValueForColumn($primaryMatch, $mappedCol, $colAttr);
                }

                $reason = $actualFormatted['value'] !== null
                    ? "Excluded by active filter {$filterLabel} = {$expectedVal} (record has {$actualFormatted['value']})."
                    : "Excluded by active filter {$filterLabel} = {$expectedVal}.";
            }

            $combinedFiltersDelta[$filterKey] = null;

            $blockers[] = new AiDiagnosticBlocker(
                id: 'blk_filter_'.$filterKey,
                category: 'filter',
                severity: 'blocking',
                title: "Active filter: {$filterLabel} = {$expectedVal}",
                reason: $redactor->sanitizeMessage($reason, 240),
                remediationHint: "Clear the {$filterLabel} filter.",
                targetKey: $filterKey,
                expectedValue: $expectedVal,
                actualValue: $actualFormatted['value'],
                redacted: $actualFormatted['redacted'],
            );
            $individualPatches[] = [
                'id' => 'rem_filter_'.$filterKey,
                'label' => "Clear {$filterLabel} filter",
                'patch' => ['filters' => [$filterKey => null]],
                'apply' => ['filters' => [$filterKey => null]],
            ];
        }

        // 5. Active filter presets.
        if ($activeState->filterPresets !== []) {
            $presetsByKey = [];

            foreach ($builder->filterPresets() as $preset) {
                if ($preset instanceof FilterPreset && $preset->isAuthorized($request)) {
                    $presetsByKey[$preset->getKey()] = $preset;
                }
            }

            foreach ($activeState->filterPresets as $presetKey) {
                $preset = $presetsByKey[$presetKey] ?? null;

                if ($preset === null || $probeBudget <= 0) {
                    continue;
                }

                $probeBudget--;
                $presetProbe = $this->cloneStateWith($emptyState, filterPresets: [$presetKey]);

                if (! $probeRunner($makeContext($presetProbe), $matchedViaTrashed)) {
                    $clearPresets[] = $presetKey;
                    $presetLabel = $preset->getLabel();
                    $remaining = array_values(array_diff($activeState->filterPresets, [$presetKey]));

                    $blockers[] = new AiDiagnosticBlocker(
                        id: 'blk_preset_'.$presetKey,
                        category: 'filter_preset',
                        severity: 'blocking',
                        title: "Filter preset: {$presetLabel}",
                        reason: "Excluded by active filter preset '{$presetLabel}'.",
                        remediationHint: "Disable the '{$presetLabel}' preset.",
                        targetKey: $presetKey,
                        expectedValue: $redactor->sanitizeMessage($presetLabel, 80),
                        actualValue: null,
                        redacted: false,
                    );
                    $individualPatches[] = [
                        'id' => 'rem_preset_'.$presetKey,
                        'label' => "Remove {$presetLabel} preset",
                        'patch' => ['filter_presets' => $remaining],
                        'apply' => ['filter_presets' => $remaining],
                    ];
                }
            }
        }

        // 6. Active date-paginated view window (CalendarView / TimelineView).
        $activeMode = TableQueryEngine::resolveActiveViewMode($activeContext);

        if ($activeMode !== null && $activeMode->isDatePaginated() && $probeBudget > 0) {
            $probeBudget--;
            $dateProbeState = $this->cloneStateWith(
                $emptyState,
                mode: $activeState->mode,
                dateStart: $activeState->dateStart,
                dateEnd: $activeState->dateEnd,
                datePeriod: $activeState->datePeriod,
            );

            if (! $probeRunner($makeContext($dateProbeState), $matchedViaTrashed)) {
                $clearDateWindow = true;
                $meta = DateWindowResolver::resolveMeta($activeContext, $activeMode);
                $dateCol = $meta['date_column'];
                $mappedCol = $redactor->findVisibleColumn($dateCol);
                $actualFormatted = $redactor->formatValueForColumn($primaryMatch, $mappedCol, $dateCol);
                $windowLabel = $meta['label'];

                $modeConfig = TableViewMode::resolveModeConfig($builder, $request);
                $canSwitchToTable = in_array('table', $modeConfig['allowed'], true);
                $datePatch = $canSwitchToTable
                    ? ['mode' => 'table', 'date_start' => null, 'date_end' => null, 'date_period' => null]
                    : ['date_start' => null, 'date_end' => null, 'date_period' => null];

                $reason = $actualFormatted['value'] !== null
                    ? "Excluded by active date window '{$windowLabel}' (record date is {$actualFormatted['value']})."
                    : "Excluded by active date window '{$windowLabel}'.";

                $blockers[] = new AiDiagnosticBlocker(
                    id: 'blk_date_window',
                    category: 'date_window',
                    severity: 'blocking',
                    title: "Active date window: {$windowLabel}",
                    reason: $redactor->sanitizeMessage($reason, 240),
                    remediationHint: $canSwitchToTable ? 'Switch to table view to show all dates.' : 'Clear the date window bounds.',
                    targetKey: $activeMode->key(),
                    expectedValue: $redactor->sanitizeMessage($windowLabel, 80),
                    actualValue: $actualFormatted['value'],
                    redacted: $actualFormatted['redacted'],
                    meta: ['date_column' => $dateCol, 'start' => $meta['start'], 'end' => $meta['end']],
                );
                $individualPatches[] = [
                    'id' => 'rem_date_window',
                    'label' => $canSwitchToTable ? 'Switch to table view' : 'Clear date window',
                    'patch' => $datePatch,
                    'apply' => $datePatch,
                ];
            }
        }

        // Combined fallback if an interactive beforeQuery / OR combination blocked without single-clause failures.
        if ($blockers === []) {
            $suggestedTab = $this->findSuggestedTab($builder, $request, $emptyState, $makeContext, $probeRunner, $matchedViaTrashed, $activeState->tab);
            $fallbackPatch = [
                'search' => '',
                'filters' => array_fill_keys(array_keys($activeState->filters), null),
                'filter_presets' => [],
                'tab' => $suggestedTab,
            ];

            if ($matchedViaTrashed && $authorizedTrashedFilter !== null) {
                $fallbackPatch['filters'][$authorizedTrashedFilter->getKey()] = 'with';
            }

            $blockers[] = new AiDiagnosticBlocker(
                id: 'blk_combined_filters',
                category: 'combined_filters',
                severity: 'blocking',
                title: 'Combined active view constraints',
                reason: 'A combination of active search, filters, presets, or tabs hides this record.',
                remediationHint: 'Reset active view constraints to reveal matching records.',
            );

            $validatedCombined = $this->validatePatchState($table, $config, $activeState, $fallbackPatch, $request);
            $verified = $validatedCombined !== null && $probeRunner($makeContext($validatedCombined), $matchedViaTrashed);

            return $this->makeResult(
                status: 'blocked',
                headline: $this->buildBlockedHeadline($clauses, count($blockers)),
                summary: $this->buildBlockedSummary($matchedCount, $blockers),
                resolvedLookup: $clauses,
                matchedCount: $matchedCount,
                blockers: $blockers,
                remediations: $validatedCombined !== null ? [
                    new AiDiagnosticRemediation(
                        id: 'rem_reset_all',
                        kind: 'query_patch',
                        label: 'Reset active view constraints',
                        primary: true,
                        verified: $verified,
                        queryPatch: $fallbackPatch,
                        validatedState: $validatedCombined,
                    ),
                ] : [],
                usedAi: $usedAi,
                cached: $cached,
                usage: $usage,
            );
        }

        // Build validated individual & combined remediations.
        $remediations = [];
        $combinedPatch = [];

        if ($combinedTab !== $activeState->tab) {
            $combinedPatch['tab'] = $combinedTab;
        }

        if ($clearSearch) {
            $combinedPatch['search'] = '';
        }

        if ($combinedFiltersDelta !== []) {
            $combinedPatch['filters'] = $combinedFiltersDelta;
        }

        if ($clearPresets !== []) {
            $combinedPatch['filter_presets'] = array_values(array_diff($activeState->filterPresets, $clearPresets));
        }

        if ($clearDateWindow) {
            $modeConfig = TableViewMode::resolveModeConfig($builder, $request);

            if (in_array('table', $modeConfig['allowed'], true)) {
                $combinedPatch['mode'] = 'table';
            }

            $combinedPatch['date_start'] = null;
            $combinedPatch['date_end'] = null;
            $combinedPatch['date_period'] = null;
        }

        if (count($individualPatches) > 1 && $combinedPatch !== []) {
            $validatedCombined = $this->validatePatchState($table, $config, $activeState, $combinedPatch, $request);

            if ($validatedCombined !== null) {
                $combinedVerified = $probeRunner($makeContext($validatedCombined), $matchedViaTrashed);
                $blockerCount = count($blockers);

                $remediations[] = new AiDiagnosticRemediation(
                    id: 'rem_clear_all',
                    kind: 'query_patch',
                    label: "Clear all {$blockerCount} blocking constraints",
                    primary: true,
                    verified: $combinedVerified,
                    queryPatch: $combinedPatch,
                    validatedState: $validatedCombined,
                );
            }
        }

        $isSingleBlocker = count($individualPatches) === 1;

        foreach ($individualPatches as $entry) {
            $validatedState = $this->validatePatchState($table, $config, $activeState, $entry['apply'], $request);

            if ($validatedState === null) {
                continue;
            }

            $verified = $isSingleBlocker
                ? $probeRunner($makeContext($validatedState), $matchedViaTrashed)
                : false;

            $remediations[] = new AiDiagnosticRemediation(
                id: $entry['id'],
                kind: 'query_patch',
                label: $entry['label'],
                primary: $isSingleBlocker && $remediations === [],
                verified: $verified,
                queryPatch: $entry['patch'],
                validatedState: $validatedState,
            );
        }

        return $this->makeResult(
            status: 'blocked',
            headline: $this->buildBlockedHeadline($clauses, count($blockers)),
            summary: $this->buildBlockedSummary($matchedCount, $blockers),
            resolvedLookup: $clauses,
            matchedCount: $matchedCount,
            blockers: $blockers,
            remediations: $remediations,
            usedAi: $usedAi,
            cached: $cached,
            usage: $usage,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<AiDiagnosticLookupClause>  $clauses
     */
    private function buildAlreadyVisibleResult(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        TableQueryContext $activeContext,
        array $clauses,
        int $matchedCount,
        ?int $totalVisible,
        bool $usedAi,
        bool $cached,
        ?AiTokenUsage $usage,
    ): AiDiagnosticResult {
        $primaryClause = $clauses[0];
        $remediations = [];

        if ($table->search() !== null && trim($activeContext->state->search) !== $primaryClause->value) {
            $isolatePatch = ['search' => $primaryClause->value];
            $validatedState = $this->validatePatchState($table, $config, $activeContext->state, $isolatePatch, $request);

            if ($validatedState !== null) {
                $remediations[] = new AiDiagnosticRemediation(
                    id: 'rem_isolate_visible',
                    kind: 'query_patch',
                    label: "Isolate '{$primaryClause->value}' on page 1",
                    primary: true,
                    verified: true,
                    queryPatch: $isolatePatch,
                    validatedState: $validatedState,
                );
            }
        }

        $pageHint = $totalVisible !== null && $totalVisible > $activeContext->state->perPage
            ? ' It may appear on a later page under your current sort order.'
            : '';

        return $this->makeResult(
            status: 'already_visible',
            headline: 'This record already matches your current filters.',
            summary: "Found {$matchedCount} matching record(s) in your active view.{$pageHint}",
            resolvedLookup: $clauses,
            matchedCount: $matchedCount,
            remediations: $remediations,
            usedAi: $usedAi,
            cached: $cached,
            usage: $usage,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array<string, Column<mixed>>
     */
    private function resolveLookupColumns(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
        ?AiDiagnosticValueRedactor $redactor = null,
    ): array {
        $builder = TableBuilder::resolve($table, $config, $request);
        $redactor ??= $this->redactor->forTable($table, $config, $aiConfig, $request);
        $excludedColumns = array_flip($aiConfig->getExcludedColumns());
        $targets = TableQueryEngine::resolveSensitiveColumnTargets($builder);
        $sensitiveKeys = $targets['keys'];
        $sensitiveAttributes = $targets['attributes'];

        $customDataSource = $table->dataSource();
        $isEloquent = $customDataSource === null || $customDataSource instanceof EloquentDataSource;

        $columns = [];

        foreach ($builder->columns() as $column) {
            if (! $column->isVisible($request) || ! $column->isSearchable()) {
                continue;
            }

            if ($column->getComponent() instanceof MaskedTextCell) {
                continue;
            }

            $colKey = $column->getKey();
            $colAttr = $column->getAttribute();

            if (isset($sensitiveKeys[$colKey])
                || isset($excludedColumns[$colKey])
                || isset($excludedColumns[$colAttr])
                || TableQueryEngine::matchesSensitiveTarget($colAttr, $sensitiveAttributes)
                || $redactor->isSensitiveTarget($colKey)
                || $redactor->isSensitiveTarget($colAttr)
                || $redactor->isJsonOrAttrSensitive($column)) {
                continue;
            }

            if ($isEloquent
                && $column->getSearchCallback() === null
                && ! $column->hasJsonPath()
                && ($column->getValueResolver() !== null || $column->isSubqueryAlias() || $column->isRelationAggregate())
            ) {
                continue;
            }

            $columns[$colKey] = $column;
        }

        return $columns;
    }

    /**
     * @param  list<array<string, mixed>>  $rawLookup
     * @param  array<string, Column<mixed>>  $allowedColumns
     * @return list<AiDiagnosticLookupClause>
     */
    private function validateLookupClauses(array $rawLookup, array $allowedColumns): array
    {
        $valid = [];

        foreach ($rawLookup as $clause) {
            if (! is_array($clause)) {
                continue;
            }

            $col = is_string($clause['column'] ?? null) ? trim($clause['column']) : '';
            $op = is_string($clause['operator'] ?? null) ? strtolower(trim($clause['operator'])) : '';
            $rawVal = $clause['value'] ?? null;

            if (! is_scalar($rawVal) || $col === '' || ! isset($allowedColumns[$col])) {
                continue;
            }

            if (! in_array($op, ['eq', 'contains', 'starts_with'], true)) {
                continue;
            }

            $cleanedVal = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $rawVal));

            if ($cleanedVal === '' || mb_strlen($cleanedVal, 'UTF-8') > 120) {
                continue;
            }

            if (in_array($op, ['contains', 'starts_with'], true) && mb_strlen($cleanedVal, 'UTF-8') < 2) {
                continue;
            }

            $valid[] = new AiDiagnosticLookupClause(
                column: $col,
                operator: $op,
                value: $cleanedVal,
            );

            if (count($valid) >= 3) {
                break;
            }
        }

        return $valid;
    }

    /**
     * @param  Builder<Model>  $query
     * @param  list<AiDiagnosticLookupClause>  $clauses
     * @param  array<string, Column<mixed>>  $allowedColumns
     */
    private function applyLookupClauses(
        Builder $query,
        array $clauses,
        array $allowedColumns,
        TableQueryContext $context,
    ): void {
        foreach ($clauses as $clause) {
            $column = $allowedColumns[$clause->column];
            $searchCallback = $column->getSearchCallback();

            if ($searchCallback !== null) {
                $query->where(static function (Builder $sub) use ($searchCallback, $clause, $context): void {
                    $searchCallback($sub, $clause->value, $context);
                });

                continue;
            }

            if ($column->hasJsonPath()) {
                $expr = JsonPathSql::extract($query, (string) $column->getJsonPath());
                $this->applyExpressionPredicate($query, $expr, $clause->operator, $clause->value, isNumericColumn: $column instanceof NumberColumn);

                continue;
            }

            $attr = $column->getAttribute();

            if (str_contains($attr, '.')) {
                $pos = (int) strrpos($attr, '.');
                $relation = substr($attr, 0, $pos);
                $field = substr($attr, $pos + 1);

                $query->whereHas($relation, function (Builder $relQuery) use ($field, $clause, $column): void {
                    $qualified = $relQuery->getModel()->qualifyColumn($field);
                    $wrapped = $relQuery->getQuery()->getGrammar()->wrap($qualified);
                    $this->applyExpressionPredicate($relQuery, $wrapped, $clause->operator, $clause->value, isNumericColumn: $column instanceof NumberColumn);
                });

                continue;
            }

            $qualified = $query->getModel()->qualifyColumn($attr);
            $isNumericTarget = $column instanceof NumberColumn || ($attr === $context->config->getRowKey() && is_numeric($clause->value));

            if ($clause->operator === 'eq' && $isNumericTarget && is_numeric($clause->value)) {
                $query->where($qualified, '=', str_contains($clause->value, '.') ? (float) $clause->value : (int) $clause->value);

                continue;
            }

            $wrapped = $query->getQuery()->getGrammar()->wrap($qualified);
            $this->applyExpressionPredicate($query, $wrapped, $clause->operator, $clause->value, isNumericColumn: $isNumericTarget);
        }
    }

    /**
     * @param  Builder<Model>  $query
     */
    private function applyExpressionPredicate(
        Builder $query,
        string $wrappedExpression,
        string $operator,
        string $value,
        bool $isNumericColumn = false,
    ): void {
        $driver = $query->getConnection()->getDriverName();
        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);

        if ($operator === 'eq') {
            if ($driver === 'pgsql') {
                $castExpr = $isNumericColumn ? "CAST({$wrappedExpression} AS TEXT)" : $wrappedExpression;
                $query->whereRaw("LOWER({$castExpr}) = ?", [mb_strtolower($value, 'UTF-8')]);

                return;
            }

            $query->whereRaw("LOWER({$wrappedExpression}) = ?", [mb_strtolower($value, 'UTF-8')]);

            return;
        }

        $pattern = $operator === 'starts_with' ? "{$escaped}%" : "%{$escaped}%";

        if ($driver === 'pgsql') {
            $castExpr = $isNumericColumn ? "CAST({$wrappedExpression} AS TEXT)" : $wrappedExpression;
            $query->whereRaw("{$castExpr} ILIKE ? ESCAPE '\\'", [$pattern]);

            return;
        }

        $query->whereRaw("LOWER({$wrappedExpression}) LIKE ? ESCAPE '\\'", [mb_strtolower($pattern, 'UTF-8')]);
    }

    /**
     * @param  list<AiDiagnosticLookupClause>  $clauses
     * @param  array<string, Column<mixed>>  $allowedColumns
     */
    private function rowMatchesLookupInMemory(mixed $row, array $clauses, array $allowedColumns): bool
    {
        foreach ($clauses as $clause) {
            $column = $allowedColumns[$clause->column];
            $raw = ScalarNormalizer::enumValue($column->extractValue($row));

            if ($raw === null) {
                return false;
            }

            $actual = ScalarNormalizer::toString($raw);

            if ($actual === '') {
                return false;
            }

            $needle = mb_strtolower($clause->value, 'UTF-8');
            $haystack = mb_strtolower($actual, 'UTF-8');

            $matches = match ($clause->operator) {
                'eq' => $haystack === $needle,
                'starts_with' => str_starts_with($haystack, $needle),
                'contains' => str_contains($haystack, $needle),
                default => false,
            };

            if (! $matches) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  Collection<int, mixed>  $matchedRows
     */
    private function passesTableAuthorizeMany(AbstractTable $table, Collection $matchedRows, Request $request): bool
    {
        if ($matchedRows->isEmpty()) {
            return true;
        }

        try {
            $table->authorizeMany($matchedRows, $request);

            return true;
        } catch (AuthorizationException) {
            return false;
        }
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return Builder<Model>
     */
    private function newScopedBaseQuery(AbstractTable $table, TableConfig $config, TableQueryContext $emptyContext): Builder
    {
        $query = $table->query();
        TableQueryEngine::applyReadConnectionToBuilder($query, $config, $emptyContext->request, $table);
        $table->beforeQuery($query, $emptyContext);

        return $query;
    }

    private function findAuthorizedTrashedFilter(TableBuilder $builder, AiConfig $aiConfig, Request $request): ?TrashedFilter
    {
        $excludedFilters = array_flip($aiConfig->getExcludedFilters());

        foreach ($builder->filters() as $filter) {
            if ($filter instanceof TrashedFilter
                && $filter->isVisible($request)
                && ! isset($excludedFilters[$filter->getKey()])) {
                return $filter;
            }
        }

        return null;
    }

    private function resolveEffectiveGuardrails(TableConfig $config, AiConfig $aiConfig): TableGuardrails
    {
        $guardrails = $config->resolveGuardrails();
        $guardMs = $guardrails->getMaxExecutionMs();
        $diagMs = $aiConfig->getDiagnosticsMaxExecutionMs();

        $effectiveMs = $guardMs !== null
            ? ($diagMs !== null ? min($guardMs, $diagMs) : $guardMs)
            : $diagMs;

        if ($effectiveMs === $guardMs) {
            return $guardrails;
        }

        return (clone $guardrails)->maxExecutionMs($effectiveMs);
    }

    /**
     * @param  Closure(TableQueryState): TableQueryContext  $makeContext
     * @param  Closure(TableQueryContext, bool): bool  $probeRunner
     */
    private function findSuggestedTab(
        TableBuilder $builder,
        Request $request,
        TableQueryState $emptyState,
        Closure $makeContext,
        Closure $probeRunner,
        bool $matchedViaTrashed,
        ?string $activeTabKey,
    ): ?string {
        $authorizedTabs = array_values(array_filter(
            $builder->tabs(),
            static fn (TableTab $tab): bool => $tab->isAuthorized($request),
        ));

        if ($authorizedTabs === []) {
            return null;
        }

        $defaultTab = null;

        foreach ($authorizedTabs as $tab) {
            if ($tab->isDefault()) {
                $defaultTab = $tab;

                break;
            }
        }

        if ($defaultTab !== null && $defaultTab->getKey() !== $activeTabKey) {
            $state = $this->cloneStateWith($emptyState, tab: $defaultTab->getKey());

            if ($probeRunner($makeContext($state), $matchedViaTrashed)) {
                return $defaultTab->getKey();
            }
        }

        foreach ($authorizedTabs as $tab) {
            if ($tab->getKey() === $activeTabKey) {
                continue;
            }

            $state = $this->cloneStateWith($emptyState, tab: $tab->getKey());

            if ($probeRunner($makeContext($state), $matchedViaTrashed)) {
                return $tab->getKey();
            }
        }

        return $defaultTab === null ? null : $defaultTab->getKey();
    }

    private function findTabLabel(TableBuilder $builder, Request $request, ?string $tabKey): ?string
    {
        if ($tabKey === null) {
            return null;
        }

        foreach ($builder->tabs() as $tab) {
            if ($tab->getKey() === $tabKey && $tab->isAuthorized($request)) {
                return $tab->getLabel();
            }
        }

        return $tabKey;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $patchDelta
     */
    private function validatePatchState(
        AbstractTable $table,
        TableConfig $config,
        TableQueryState $activeState,
        array $patchDelta,
        Request $request,
    ): ?TableQueryState {
        $candidate = $activeState->toArray();
        $candidate['page'] = 1;
        $candidate['cursor'] = null;

        $builder = TableBuilder::resolve($table, $config, $request);

        foreach ($patchDelta as $key => $val) {
            if ($key === 'filters' && is_array($val)) {
                $filters = is_array($candidate['filters'] ?? null) ? $candidate['filters'] : [];

                foreach ($val as $fKey => $fVal) {
                    // Keep cleared filter keys explicitly as null so TableRequestValidator::resolveFiltersState()
                    // does not re-apply Filter::getDefault() when validating the remediated state.
                    $filters[$fKey] = $fVal;
                }

                $candidate['filters'] = $this->clearDependentCascadingFilters($builder, $request, $filters, $val);

                continue;
            }

            $candidate[$key] = $val;
        }

        if ($config->getPaginationMode() !== PaginationMode::None && ! array_key_exists('per_page', $patchDelta)) {
            $allowedPerPage = TableViewMode::resolveAllowedPerPageOptions(
                $builder,
                $config,
                $request,
                $candidate['mode'] ?? null,
                $candidate['tab'] ?? null,
            );

            if (
                array_key_exists('per_page', $candidate)
                && $candidate['per_page'] !== null
                && ! in_array((int) $candidate['per_page'], $allowedPerPage, true)
            ) {
                unset($candidate['per_page']);
            }
        }

        try {
            return $this->requestValidator->validateQueryStateArray(
                $table,
                (clone $config)->strictApiValidation(true),
                $candidate,
                $request,
            );
        } catch (ValidationException) {
            return null;
        }
    }

    /**
     * Clear dependent cascading child filters to null when a parent filter is cleared or modified.
     *
     * @param  array<string, mixed>  $filters
     * @param  array<string, mixed>  $patchedFilters
     * @return array<string, mixed>
     */
    private function clearDependentCascadingFilters(
        TableBuilder $builder,
        Request $request,
        array $filters,
        array $patchedFilters,
    ): array {
        $visibleFilters = [];

        foreach ($builder->filters() as $filter) {
            if ($filter->isVisible($request)) {
                $visibleFilters[$filter->getKey()] = $filter;
            }
        }

        do {
            $changed = false;

            foreach ($visibleFilters as $childKey => $filter) {
                $parentKey = $filter->getDependsOn();

                if ($parentKey === null || array_key_exists($childKey, $patchedFilters)) {
                    continue;
                }

                if (! array_key_exists($childKey, $filters) || $this->isEmptyFilterValue($filters[$childKey])) {
                    continue;
                }

                $parentValue = $filters[$parentKey] ?? null;
                $parentWasCleared = $this->isEmptyFilterValue($parentValue);
                $parentWasPatched = array_key_exists($parentKey, $patchedFilters);

                if (
                    ($parentWasCleared && ($filter->isDisabledWhenParentEmpty() || ($parentWasPatched && $filter->shouldClearOnParentChange())))
                    || ($parentWasPatched && $filter->shouldClearOnParentChange())
                ) {
                    $filters[$childKey] = null;
                    $changed = true;
                }
            }
        } while ($changed);

        return $filters;
    }

    private function isEmptyFilterValue(mixed $value): bool
    {
        return $value === null || $value === '' || $value === [];
    }

    /**
     * @param  array<string, mixed>|null  $filters
     * @param  list<string>|null  $filterPresets
     */
    private function cloneStateWith(
        TableQueryState $base,
        ?string $search = null,
        ?array $filters = null,
        ?string $tab = '__keep__',
        ?array $filterPresets = null,
        ?string $mode = null,
        ?string $dateStart = '__keep__',
        ?string $dateEnd = '__keep__',
        ?string $datePeriod = '__keep__',
    ): TableQueryState {
        return new TableQueryState(
            page: 1,
            cursor: null,
            perPage: $base->perPage,
            sort: $base->sort,
            search: $search ?? $base->search,
            filters: $filters ?? $base->filters,
            tab: $tab === '__keep__' ? $base->tab : $tab,
            filterPresets: $filterPresets ?? $base->filterPresets,
            groupBy: $base->groupBy,
            view: $base->view,
            mode: $mode ?? $base->mode,
            now: $base->now,
            timezone: $base->timezone,
            dateStart: $dateStart === '__keep__' ? $base->dateStart : $dateStart,
            dateEnd: $dateEnd === '__keep__' ? $base->dateEnd : $dateEnd,
            datePeriod: $datePeriod === '__keep__' ? $base->datePeriod : $datePeriod,
        );
    }

    /**
     * @param  Filter<Model>  $filter
     */
    private function formatFilterExpectedValue(Filter $filter, mixed $value, AiDiagnosticValueRedactor $redactor): string
    {
        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }

        if ($filter instanceof SelectFilter && ! is_array($value)) {
            return $redactor->sanitizeMessage((string) $value, 80);
        }

        if (is_array($value)) {
            if (array_key_exists('min', $value) || array_key_exists('max', $value)) {
                $min = $value['min'] ?? '*';
                $max = $value['max'] ?? '*';

                return $redactor->sanitizeMessage("{$min} .. {$max}", 80);
            }

            if (isset($value['preset']) && is_string($value['preset'])) {
                return $redactor->sanitizeMessage($value['preset'], 80);
            }

            if (array_key_exists('from', $value) || array_key_exists('to', $value)) {
                $from = $value['from'] ?? '*';
                $to = $value['to'] ?? '*';

                return $redactor->sanitizeMessage("{$from} .. {$to}", 80);
            }

            $parts = [];

            foreach ($value as $item) {
                if (is_scalar($item)) {
                    $parts[] = (string) $item;
                }
            }

            if ($parts !== []) {
                return $redactor->sanitizeMessage(implode(', ', $parts), 80);
            }
        }

        return $redactor->sanitizeMessage(ScalarNormalizer::toString($value), 80);
    }

    private function formatRuleExpectedValue(string $operator, mixed $value, AiDiagnosticValueRedactor $redactor): string
    {
        if ($value === null) {
            return $operator;
        }

        if (is_array($value)) {
            $parts = array_values(array_filter(array_map(
                static fn (mixed $v): string => is_scalar($v) ? (string) $v : '',
                $value,
            )));

            return $redactor->sanitizeMessage(implode(' .. ', $parts), 80);
        }

        return $redactor->sanitizeMessage(ScalarNormalizer::toString($value), 80);
    }

    /**
     * @param  Column<mixed>  $column
     */
    private function resolveColumnType(Column $column): string
    {
        $component = $column->getComponent();

        return match (true) {
            $column instanceof BooleanColumn || $component instanceof ToggleCell || $component instanceof CheckboxCell => 'boolean',
            $column instanceof MoneyColumn || $component instanceof MoneyCell => 'money',
            $column instanceof NumberColumn || $component instanceof NumberCell || $component instanceof ProgressCell => 'number',
            $column instanceof DateColumn || $component instanceof DateCell => 'date',
            $column instanceof EnumColumn || $component instanceof EnumCell => 'enum',
            $component instanceof TagListCell => 'tags',
            default => 'string',
        };
    }

    /**
     * @param  list<AiDiagnosticLookupClause>  $clauses
     */
    private function makeOpaqueNotFoundResult(
        array $clauses,
        bool $usedAi,
        bool $cached,
        ?AiTokenUsage $usage,
    ): AiDiagnosticResult {
        return $this->makeResult(
            status: 'not_found_in_scope',
            headline: trans('tabula::tabula.ai.diagnostics_not_found_headline'),
            summary: trans('tabula::tabula.ai.diagnostics_not_found_summary'),
            resolvedLookup: $clauses,
            matchedCount: 0,
            usedAi: $usedAi,
            cached: $cached,
            usage: $usage,
        );
    }

    /**
     * @param  list<AiDiagnosticLookupClause>  $clauses
     */
    private function makeAmbiguousResult(
        array $clauses,
        int $maxMatches,
        bool $usedAi,
        bool $cached,
        ?AiTokenUsage $usage,
    ): AiDiagnosticResult {
        return $this->makeResult(
            status: 'ambiguous_lookup',
            headline: trans('tabula::tabula.ai.diagnostics_ambiguous_headline'),
            summary: trans('tabula::tabula.ai.diagnostics_ambiguous_summary', ['max' => $maxMatches]),
            resolvedLookup: $clauses,
            matchedCount: $maxMatches + 1,
            usedAi: $usedAi,
            cached: $cached,
            usage: $usage,
        );
    }

    /**
     * @param  list<AiDiagnosticLookupClause>  $clauses
     */
    private function buildBlockedHeadline(array $clauses, int $blockerCount): string
    {
        $primary = $clauses[0]->value;

        return $blockerCount === 1
            ? "Record '{$primary}' is excluded by 1 active view constraint."
            : "Record '{$primary}' is excluded by {$blockerCount} active view constraints.";
    }

    /**
     * @param  list<AiDiagnosticBlocker>  $blockers
     */
    private function buildBlockedSummary(int $matchedCount, array $blockers): string
    {
        $titles = array_slice(array_map(static fn (AiDiagnosticBlocker $b): string => $b->title, $blockers), 0, 3);

        return sprintf(
            'Found %d matching record(s) in your accessible view. Blocked by: %s.',
            $matchedCount,
            implode('; ', $titles),
        );
    }

    /**
     * @param  list<AiDiagnosticLookupClause>  $resolvedLookup
     * @param  list<AiDiagnosticBlocker>  $blockers
     * @param  list<AiDiagnosticRemediation>  $remediations
     */
    private function makeResult(
        string $status,
        string $headline,
        string $summary,
        array $resolvedLookup,
        int $matchedCount,
        array $blockers = [],
        array $remediations = [],
        bool $usedAi = false,
        bool $cached = false,
        ?AiTokenUsage $usage = null,
    ): AiDiagnosticResult {
        return new AiDiagnosticResult(
            diagnosticId: Str::uuid7()->toString(),
            mode: 'missing_record',
            status: $status,
            headline: $headline,
            summary: $summary,
            resolvedLookup: $resolvedLookup,
            resolvedAction: null,
            matchedCount: $matchedCount,
            blockers: $blockers,
            remediations: $remediations,
            rowDiagnostics: [],
            usedAi: $usedAi,
            cached: $cached,
            generatedAt: CarbonImmutable::now('UTC')->toIso8601ZuluString(),
            usage: $usage,
        );
    }
}
