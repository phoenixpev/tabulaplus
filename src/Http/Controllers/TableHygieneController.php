<?php

declare(strict_types=1);

namespace Tabula\Http\Controllers;

use BackedEnum;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\Response;
use Tabula\AbstractTable;
use Tabula\Actions\Action;
use Tabula\Actions\ActionGroup;
use Tabula\Actions\MergeRecordsAction;
use Tabula\Columns\Column;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\ComponentInteraction;
use Tabula\Contracts\HygieneStore;
use Tabula\Enums\HygieneSeverity;
use Tabula\Events\DuplicateClusterDismissed;
use Tabula\Exports\ExportValueExtractor;
use Tabula\Http\Concerns\InteractsWithTableRequests;
use Tabula\Hygiene\DuplicateDetectionConfig;
use Tabula\Hygiene\DuplicateDetector;
use Tabula\Hygiene\HygieneIssueData;
use Tabula\Hygiene\HygieneManager;
use Tabula\Hygiene\HygieneScanner;
use Tabula\Hygiene\HygieneSummaryData;
use Tabula\Jobs\ScanTableHygieneJob;
use Tabula\Query\TableExecutionContext;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Routing\TableRouteDefinition;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\ActorResolver;
use Tabula\Security\IdempotencyStore;
use Tabula\Security\PolicyResolver;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\Security\TableGuardrails;
use Tabula\Support\ContainerConfig;
use Tabula\Support\ScalarNormalizer;
use Tabula\TableBuilder;
use Tabula\TableConfig;

/**
 * REST endpoints for inspecting data-hygiene issues, duplicate clusters, running scans, and dismissing duplicates.
 */
final class TableHygieneController
{
    use InteractsWithTableRequests;

    public function __construct(
        private readonly TableRouteRegistry $registry,
        private readonly HygieneManager $manager,
        private readonly DuplicateDetector $duplicateDetector,
        private readonly HygieneScanner $hygieneScanner,
        private readonly RowKeyEncoderManager $rowKeyEncoders,
        private readonly ActorResolver $actorResolver,
        private readonly IdempotencyStore $idempotency,
    ) {}

    public function index(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleIndexForTable($table, $request),
        );
    }

    public function scan(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table, TableRouteDefinition $definition): JsonResponse => $this->handleScanForTable(
                $table,
                $request,
                $definition,
            ),
        );
    }

    public function scanStatus(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleScanStatusForTable($table, $request),
        );
    }

    public function dismissDuplicate(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleDismissDuplicateForTable($table, $request),
        );
    }

    public function restoreDuplicate(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleRestoreDuplicateForTable($table, $request),
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleIndexForTable(AbstractTable $table, Request $request): JsonResponse
    {
        $config = $table->resolveConfig();
        $hygieneConfig = $table->dataHygiene();
        $dupConfig = $table->duplicateDetection();

        if ($hygieneConfig === null && $dupConfig === null) {
            return $this->notFoundResponse();
        }

        $validated = $request->validate([
            'tab' => ['nullable', 'string', Rule::in(['all', 'issues', 'duplicates'])],
            'severity' => ['nullable', 'string', Rule::in(['info', 'warning', 'error'])],
            'rule' => ['nullable', 'string', 'max:128'],
            'include_dismissed' => ['nullable', Rule::in([true, false, 1, 0, '1', '0', 'true', 'false'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $tab = (string) ($validated['tab'] ?? 'all');
        $canViewIssues = $hygieneConfig !== null && PolicyResolver::authorizeHygiene($table, $config, $request, 'issues');
        $canViewDuplicates = $dupConfig !== null && PolicyResolver::authorizeHygiene($table, $config, $request, 'duplicates');

        if (! $canViewIssues && ! $canViewDuplicates) {
            return $this->unauthorizedResponse($request, 'view data hygiene');
        }

        if ($tab === 'issues' && ! $canViewIssues) {
            return $this->unauthorizedResponse($request, 'view data hygiene issues');
        }

        if ($tab === 'duplicates' && ! $canViewDuplicates) {
            return $this->unauthorizedResponse($request, 'view duplicate candidates');
        }

        $severity = isset($validated['severity']) && is_string($validated['severity'])
            ? HygieneSeverity::from($validated['severity'])
            : null;
        $ruleFilter = isset($validated['rule']) && is_string($validated['rule']) && trim($validated['rule']) !== ''
            ? trim($validated['rule'])
            : null;
        $rawIncludeDismissed = $validated['include_dismissed'] ?? false;
        $includeDismissed = is_bool($rawIncludeDismissed)
            ? $rawIncludeDismissed
            : in_array(strtolower((string) $rawIncludeDismissed), ['1', 'true'], true);
        $page = max(1, (int) ($validated['page'] ?? 1));
        $perPage = max(1, min(50, (int) ($validated['per_page'] ?? 20)));

        $tenantScope = $this->manager->resolveTenantScope($request);
        $store = $this->manager->store();
        $summary = $store->getSummary($table->name(), $tenantScope) ?? HygieneSummaryData::empty();
        $builder = TableBuilder::resolve($table, $config, $request);
        $visibleColumns = array_values(array_filter(
            $builder->columns(),
            static fn (Column $col): bool => $col->isVisible($request),
        ));
        $columnsByKey = $this->indexColumns($visibleColumns);
        $actionsByKey = $this->indexActions($builder);
        $sensitiveTargets = HygieneScanner::resolveSensitiveTargets($builder);
        $hasRowAuth = $this->hasRowLevelAuthorization($table, $config);
        $rulesByKey = [];

        if ($canViewIssues && $hygieneConfig !== null) {
            foreach ($hygieneConfig->getRules() as $rule) {
                $rulesByKey[$rule->getKey()] = $rule;
            }
        }

        $issuesPage = [
            'data' => [],
            'current_page' => $page,
            'per_page' => $perPage,
            'total' => 0,
            'has_more' => false,
        ];
        $issueItems = [];
        $rawIssuesList = [];
        $allIssuesForCounts = null;
        $maxAuthScanIssues = $hygieneConfig !== null
            ? max(50, min($hygieneConfig->getMaxScanRows() * 4, 5000))
            : 0;

        if ($canViewIssues && $hygieneConfig !== null) {
            if ($hasRowAuth) {
                $allIssuesForCounts = $this->fetchBoundedStoreIssues(
                    $store,
                    $table->name(),
                    $tenantScope,
                    $maxAuthScanIssues,
                );
            } elseif ($tab !== 'duplicates') {
                $rawIssues = $store->listIssues($table->name(), $tenantScope, $severity, $ruleFilter, $page, $perPage);
                $rawIssuesList = $rawIssues['data'];
                $issuesPage['current_page'] = $rawIssues['current_page'];
                $issuesPage['per_page'] = $rawIssues['per_page'];
                $issuesPage['total'] = $rawIssues['total'];
                $issuesPage['has_more'] = $rawIssues['has_more'];
            }
        }

        $rawClusters = [];

        if ($canViewDuplicates && $dupConfig !== null) {
            $rawClusters = $store->listClusters(
                $table->name(),
                $tenantScope,
                $tab !== 'issues' ? $includeDismissed : false,
                $dupConfig->getMaxClusters(),
            );
        }

        // Batch-load live authorized rows for issues and clusters to enforce zero cross-tenant/policy leakage.
        $allRowIds = [];

        foreach ($allIssuesForCounts ?? $rawIssuesList as $issue) {
            $allRowIds[$issue->rowId] = true;
        }

        foreach ($rawClusters as $cluster) {
            foreach ($cluster->rowIds as $rowId) {
                $allRowIds[$rowId] = true;
            }
        }

        $authorizedRows = $this->loadAuthorizedRowsById(
            $table,
            $config,
            $request,
            array_map('strval', array_keys($allRowIds)),
            'hygiene',
        );

        $droppedIssueRow = false;

        foreach ($rawIssuesList as $issue) {
            if (! isset($authorizedRows[$issue->rowId])) {
                $droppedIssueRow = true;

                break;
            }
        }

        $droppedClusterRow = false;

        foreach ($rawClusters as $cluster) {
            foreach ($cluster->rowIds as $rowId) {
                if (! isset($authorizedRows[$rowId])) {
                    $droppedClusterRow = true;

                    break 2;
                }
            }
        }

        $deriveAuthorizedIssueCounts = $canViewIssues
            && $hygieneConfig !== null
            && ($hasRowAuth || $droppedIssueRow || $droppedClusterRow);

        if ($deriveAuthorizedIssueCounts && $allIssuesForCounts === null) {
            $allIssuesForCounts = $this->fetchBoundedStoreIssues(
                $store,
                $table->name(),
                $tenantScope,
                $maxAuthScanIssues,
            );
            $missingRowIds = [];

            foreach ($allIssuesForCounts as $issue) {
                if (! isset($allRowIds[$issue->rowId])) {
                    $missingRowIds[$issue->rowId] = true;
                    $allRowIds[$issue->rowId] = true;
                }
            }

            if ($missingRowIds !== []) {
                $authorizedRows += $this->loadAuthorizedRowsById(
                    $table,
                    $config,
                    $request,
                    array_map('strval', array_keys($missingRowIds)),
                    'hygiene',
                );
            }
        }

        $effectiveRuleCounts = $summary->ruleCounts;
        $authorizedIssuesCount = $summary->issuesCount;
        $authorizedErrorsCount = $summary->errorsCount;
        $authorizedWarningsCount = $summary->warningsCount;
        $authorizedInfoCount = $summary->infoCount;

        if ($deriveAuthorizedIssueCounts && $allIssuesForCounts !== null) {
            $effectiveRuleCounts = [];
            $authorizedErrorsCount = 0;
            $authorizedWarningsCount = 0;
            $authorizedInfoCount = 0;
            $filteredAuthorizedIssues = [];

            foreach ($allIssuesForCounts as $issue) {
                if (! isset($authorizedRows[$issue->rowId])) {
                    continue;
                }

                match ($issue->severity) {
                    HygieneSeverity::Error => $authorizedErrorsCount++,
                    HygieneSeverity::Warning => $authorizedWarningsCount++,
                    HygieneSeverity::Info => $authorizedInfoCount++,
                };
                $effectiveRuleCounts[$issue->ruleKey] = ($effectiveRuleCounts[$issue->ruleKey] ?? 0) + 1;

                if ($tab === 'duplicates') {
                    continue;
                }

                if ($severity !== null && $issue->severity !== $severity) {
                    continue;
                }

                if ($ruleFilter !== null && $issue->ruleKey !== $ruleFilter) {
                    continue;
                }

                $filteredAuthorizedIssues[] = $issue;
            }

            $authorizedIssuesCount = $authorizedErrorsCount + $authorizedWarningsCount + $authorizedInfoCount;

            if ($tab !== 'duplicates') {
                $totalAuthorized = count($filteredAuthorizedIssues);
                $offset = ($page - 1) * $perPage;
                $rawIssuesList = array_slice($filteredAuthorizedIssues, $offset, $perPage);
                $issuesPage['current_page'] = $page;
                $issuesPage['per_page'] = $perPage;
                $issuesPage['total'] = $totalAuthorized;
                $issuesPage['has_more'] = ($offset + count($rawIssuesList)) < $totalAuthorized;
            }
        }

        $rulesSummary = [];

        if ($canViewIssues && $hygieneConfig !== null) {
            foreach ($hygieneConfig->getRules() as $rule) {
                $ruleSchema = $rule->toSchema();

                if (HygieneScanner::ruleTargetsSensitive($rule, $sensitiveTargets)) {
                    $ruleSchema['column'] = null;
                    $ruleSchema['label'] = 'Protected field check';
                }

                $rulesSummary[] = [
                    ...$ruleSchema,
                    'issue_count' => $effectiveRuleCounts[$rule->getKey()] ?? 0,
                ];
            }
        }

        $encoder = $this->rowKeyEncoders->encoder($config->getRowKeyEncoder());
        $tableScope = $this->rowKeyEncoders->tableScope($table);
        $routeScope = $this->rowKeyEncoders->routeScope($table);
        $actorScope = $this->rowKeyEncoders->actorScope($request);
        $versionCol = $config->getVersionColumn();

        foreach ($rawIssuesList as $issue) {
            $row = $authorizedRows[$issue->rowId] ?? null;

            if ($row === null) {
                continue;
            }

            $rule = $rulesByKey[$issue->ruleKey] ?? null;
            $isSensitiveIssue = ($issue->columnKey !== null && (
                isset($sensitiveTargets['keys'][$issue->columnKey])
                || TableQueryEngine::matchesSensitiveTarget($issue->columnKey, $sensitiveTargets['attributes'])
            )) || ($rule !== null && HygieneScanner::ruleTargetsSensitive($rule, $sensitiveTargets));
            $fixActionKey = null;
            $candidateActionKey = $isSensitiveIssue ? null : $rule?->getFixActionKey();

            if ($candidateActionKey !== null && isset($actionsByKey[$candidateActionKey])) {
                $candidateAction = $actionsByKey[$candidateActionKey];

                if (PolicyResolver::authorizeAction($candidateAction, $table, $config, $request, $row)) {
                    $fixActionKey = $candidateActionKey;
                }
            }

            $fixInlineColumn = null;
            $candidateInline = $isSensitiveIssue ? null : $rule?->getFixInlineColumn();

            if ($candidateInline !== null && isset($columnsByKey[$candidateInline])) {
                $inlineCol = $columnsByKey[$candidateInline];

                if (! $inlineCol->isSensitive()
                    && ! ($inlineCol->getComponent() instanceof MaskedTextCell)
                    && ! isset($sensitiveTargets['keys'][$candidateInline])
                ) {
                    foreach ($inlineCol->getComponent()->interactions() as $interaction) {
                        if ($interaction instanceof ComponentInteraction
                            && PolicyResolver::authorizeInteraction($interaction, $table, $config, $request, $row, $inlineCol)
                        ) {
                            $fixInlineColumn = $candidateInline;

                            break;
                        }
                    }
                }
            }

            $issueItems[] = [
                'row_key' => $encoder->encode($issue->rowId, $tableScope, $routeScope, $actorScope),
                'row_version' => $this->resolveRowVersion($versionCol, $row),
                'display_label' => $this->resolveDisplayLabel($row, $issue->rowId, $visibleColumns, $dupConfig),
                'rule_key' => $issue->ruleKey,
                'rule_label' => $isSensitiveIssue ? 'Protected field check' : ($rule?->getLabel() ?? $issue->ruleKey),
                'severity' => $issue->severity->value,
                'column' => $isSensitiveIssue ? null : $issue->columnKey,
                'message' => $isSensitiveIssue ? 'A protected field has a data-hygiene issue.' : $issue->message,
                'fix_action' => $fixActionKey,
                'fix_inline_column' => $fixInlineColumn,
            ];
        }

        $issuesPage['data'] = $issueItems;

        $clusterItems = [];
        $visibleOpenClusterCount = 0;
        $visibleOpenRowIds = [];

        if ($canViewDuplicates && $dupConfig !== null) {
            $safePreviewKeys = $tab !== 'issues'
                ? $this->resolveSafePreviewColumnKeys($dupConfig, $visibleColumns)
                : [];
            $mergeAction = $tab !== 'issues'
                ? $this->resolveMergeAction($dupConfig, $builder)
                : null;
            $schemaCanMerge = $mergeAction !== null
                && PolicyResolver::authorizeActionForSchema($mergeAction, $table, $config, $request);

            foreach ($rawClusters as $cluster) {
                $authorizedMemberIds = [];

                foreach ($cluster->rowIds as $rowId) {
                    if (isset($authorizedRows[$rowId])) {
                        $authorizedMemberIds[] = $rowId;
                    }
                }

                // Oracle prevention: never expose or count a cluster with fewer than 2 live-authorized rows.
                if (count($authorizedMemberIds) < MergeRecordsAction::MIN_ALLOWED_ROWS) {
                    continue;
                }

                if (! $cluster->isDismissed()) {
                    $visibleOpenClusterCount++;

                    foreach ($authorizedMemberIds as $rowId) {
                        $visibleOpenRowIds[$rowId] = true;
                    }
                }

                if ($tab === 'issues') {
                    continue;
                }

                $members = [];
                $memberRows = [];

                foreach ($authorizedMemberIds as $rowId) {
                    $row = $authorizedRows[$rowId];
                    $preview = [];

                    foreach ($safePreviewKeys as $colKey) {
                        $col = $columnsByKey[$colKey] ?? null;

                        if ($col === null
                            || $col->isSensitive()
                            || $col->getComponent() instanceof MaskedTextCell
                            || isset($sensitiveTargets['keys'][$colKey])
                        ) {
                            continue;
                        }

                        $preview[$colKey] = $this->normalizePreviewValue($col->extractValue($row));
                    }

                    $members[] = [
                        '_key' => $encoder->encode($rowId, $tableScope, $routeScope, $actorScope),
                        '_version' => $this->resolveRowVersion($versionCol, $row),
                        'display_label' => $this->resolveDisplayLabel($row, $rowId, $visibleColumns, $dupConfig),
                        'preview' => $preview,
                    ];
                    $memberRows[] = $row;
                }

                $canMerge = $schemaCanMerge && ! $cluster->isDismissed();

                if ($canMerge && $mergeAction !== null && PolicyResolver::hasRowScopedActionPolicy($mergeAction, $table, $config, $request)) {
                    foreach ($memberRows as $memberRow) {
                        if (! PolicyResolver::authorizeAction($mergeAction, $table, $config, $request, $memberRow)) {
                            $canMerge = false;

                            break;
                        }
                    }
                }

                $clusterItems[] = [
                    'cluster_key' => $cluster->clusterKey,
                    'score' => round($cluster->score, 4),
                    'matched_rules' => $cluster->matchedRules,
                    'dismissed' => $cluster->isDismissed(),
                    'dismissed_at' => $cluster->dismissedAt?->utc()->toIso8601String(),
                    'can_merge' => $canMerge,
                    'merge_action_key' => $mergeAction?->getKey(),
                    'members' => $members,
                ];
            }
        }

        // Prevent cross-user existence oracles through global summary counts.
        $summaryPayload = $summary->toPayload();

        if (! $canViewIssues) {
            $summaryPayload['issues_count'] = 0;
            $summaryPayload['errors_count'] = 0;
            $summaryPayload['warnings_count'] = 0;
            $summaryPayload['info_count'] = 0;
        } elseif ($deriveAuthorizedIssueCounts) {
            $summaryPayload['issues_count'] = $authorizedIssuesCount;
            $summaryPayload['errors_count'] = $authorizedErrorsCount;
            $summaryPayload['warnings_count'] = $authorizedWarningsCount;
            $summaryPayload['info_count'] = $authorizedInfoCount;
            $summaryPayload['scanned_rows'] = 0;
        }

        if (! $canViewDuplicates) {
            $summaryPayload['duplicate_clusters_count'] = 0;
            $summaryPayload['duplicate_rows_count'] = 0;
        } else {
            $summaryPayload['duplicate_clusters_count'] = $visibleOpenClusterCount;
            $summaryPayload['duplicate_rows_count'] = count($visibleOpenRowIds);
        }

        return response()->json([
            'ok' => true,
            'summary' => $summaryPayload,
            'rules' => $rulesSummary,
            'issues' => $issuesPage,
            'clusters' => $clusterItems,
        ]);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleScanForTable(
        AbstractTable $table,
        Request $request,
        ?TableRouteDefinition $definition = null,
    ): JsonResponse {
        $config = $table->resolveConfig();
        $hygieneConfig = $table->dataHygiene();
        $dupConfig = $table->duplicateDetection();

        if ($hygieneConfig === null && $dupConfig === null) {
            return $this->notFoundResponse();
        }

        /** @var JsonResponse */
        return $this->idempotency->execute($request, $table->name(), 'hygiene.scan', function () use ($table, $config, $hygieneConfig, $dupConfig, $request): JsonResponse {
            $validated = $request->validate([
                'scope' => ['nullable', 'string', Rule::in(['all', 'issues', 'duplicates'])],
            ]);

            $scope = (string) ($validated['scope'] ?? 'all');

            if ($scope === 'issues' && $hygieneConfig === null) {
                return $this->notFoundResponse();
            }

            if ($scope === 'duplicates' && $dupConfig === null) {
                return $this->notFoundResponse();
            }

            if (! PolicyResolver::authorizeHygieneScan($table, $config, $request, $scope)) {
                return $this->unauthorizedResponse($request, 'run a data hygiene scan');
            }

            $store = $this->manager->store();

            if (! $store->isServerBacked()) {
                return response()->json([
                    'message' => 'Data hygiene storage is disabled.',
                    'code' => 'hygiene_store_disabled',
                ], 422);
            }

            $tenantScope = $this->manager->resolveTenantScope($request);
            $mode = strtolower(ContainerConfig::string('tabula.hygiene.mode', 'auto'));
            $syncThreshold = max(1, ContainerConfig::int('tabula.hygiene.sync_row_threshold', 1000, 1));
            $estimatedRows = $this->estimateRowCount($table, $config, $request, $syncThreshold);
            $shouldQueue = $mode === 'queued' || ($mode === 'auto' && $estimatedRows > $syncThreshold);

            if ($shouldQueue) {
                $scanId = (string) Str::ulid();
                $actorId = $this->actorResolver->resolve($request);
                $statusTtl = max(5, ContainerConfig::int('tabula.hygiene.scan_status_ttl_minutes', 60, 5));

                $store->putScanStatus($scanId, [
                    'scan_id' => $scanId,
                    'table_name' => $table->name(),
                    'tenant_scope' => $tenantScope,
                    'owner_id' => $actorId,
                    'status' => 'queued',
                    'processed_rows' => 0,
                    'total_rows' => $estimatedRows,
                    'summary' => null,
                    'error' => null,
                ], $statusTtl);

                $executionContext = TableExecutionContext::capture(
                    table: $table,
                    config: $config,
                    state: new TableQueryState(timezone: $config->resolveTimezone($request)),
                    request: $request,
                    actorId: $actorId,
                );

                $job = new ScanTableHygieneJob(
                    scanId: $scanId,
                    tableName: $table->name(),
                    tenantScope: $tenantScope,
                    scope: $scope,
                    executionContext: $executionContext,
                    ownerId: $actorId,
                    tableClass: $table::class,
                );

                $queueConn = ContainerConfig::nullableString('tabula.hygiene.queue.connection');
                $queueName = ContainerConfig::nullableString('tabula.hygiene.queue.queue');

                if ($queueConn !== null) {
                    $job->onConnection($queueConn);
                }

                if ($queueName !== null) {
                    $job->onQueue($queueName);
                }

                Bus::dispatch($job);

                return response()->json([
                    'ok' => true,
                    'mode' => 'queued',
                    'scan_id' => $scanId,
                    'status_url' => $this->buildScanStatusUrl($table, $config, $scanId),
                ], 202);
            }

            $result = ScanTableHygieneJob::executeScan(
                table: $table,
                config: $config,
                request: $request,
                store: $store,
                duplicateDetector: $this->duplicateDetector,
                hygieneScanner: $this->hygieneScanner,
                scope: $scope,
                tenantScope: $tenantScope,
            );

            return response()->json([
                'ok' => true,
                'mode' => 'sync',
                'summary' => $result['summary']->toPayload(),
            ]);
        });
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleScanStatusForTable(AbstractTable $table, Request $request): JsonResponse
    {
        $config = $table->resolveConfig();

        if ($table->dataHygiene() === null && $table->duplicateDetection() === null) {
            return $this->notFoundResponse();
        }

        if (! PolicyResolver::authorizeHygiene($table, $config, $request)) {
            return $this->unauthorizedResponse($request, 'view data hygiene scan status');
        }

        $scanId = (string) $request->route('scanId', '');

        if ($scanId === '') {
            return $this->notFoundResponse();
        }

        $tenantScope = $this->manager->resolveTenantScope($request);
        $status = $this->manager->store()->getScanStatus($scanId);

        if ($status === null
            || ($status['table_name'] ?? null) !== $table->name()
            || ($status['tenant_scope'] ?? null) !== $tenantScope
        ) {
            return $this->notFoundResponse();
        }

        $actorId = $this->actorResolver->resolve($request);

        if (($status['owner_id'] ?? null) !== $actorId) {
            return $this->unauthorizedResponse($request, 'view this data hygiene scan');
        }

        return response()->json([
            'scan_id' => (string) ($status['scan_id'] ?? $scanId),
            'status' => (string) ($status['status'] ?? 'queued'),
            'processed_rows' => max(0, (int) ($status['processed_rows'] ?? 0)),
            'total_rows' => max(0, (int) ($status['total_rows'] ?? 0)),
            'summary' => is_array($status['summary'] ?? null) ? $status['summary'] : null,
            'error' => is_string($status['error'] ?? null) ? $status['error'] : null,
        ]);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleDismissDuplicateForTable(AbstractTable $table, Request $request): JsonResponse
    {
        $config = $table->resolveConfig();

        if ($table->duplicateDetection() === null) {
            return $this->notFoundResponse();
        }

        /** @var JsonResponse */
        return $this->idempotency->execute($request, $table->name(), 'hygiene.duplicates.dismiss', function () use ($table, $config, $request): JsonResponse {
            if (! PolicyResolver::authorizeDuplicateDismiss($table, $config, $request)) {
                return $this->unauthorizedResponse($request, 'dismiss duplicate candidates');
            }

            $clusterKey = (string) $request->route('clusterKey', '');

            if (preg_match('/^[a-f0-9]{64}$/', $clusterKey) !== 1) {
                return $this->notFoundResponse();
            }

            $validated = $request->validate([
                'reason' => ['nullable', 'string', 'max:255'],
            ]);

            $tenantScope = $this->manager->resolveTenantScope($request);
            $store = $this->manager->store();
            $cluster = $store->findCluster($table->name(), $tenantScope, $clusterKey);

            if ($cluster === null) {
                return $this->notFoundResponse();
            }

            // Oracle-free guard: require at least 2 live-authorized rows before acknowledging or dismissing.
            $visibleRows = $this->loadAuthorizedRowsById($table, $config, $request, $cluster->rowIds, 'hygiene');

            if (count($visibleRows) < MergeRecordsAction::MIN_ALLOWED_ROWS) {
                return $this->notFoundResponse();
            }

            $actorId = $this->actorResolver->resolve($request);
            $reason = isset($validated['reason']) && is_string($validated['reason']) && trim($validated['reason']) !== ''
                ? trim($validated['reason'])
                : null;
            $now = CarbonImmutable::now('UTC');

            $updated = $store->dismissCluster($table->name(), $tenantScope, $clusterKey, $actorId, $reason, $now);

            if ($updated === null) {
                return $this->notFoundResponse();
            }

            if (ContainerConfig::bool('tabula.observability.events', true)) {
                $this->dispatchEvent(new DuplicateClusterDismissed(
                    tableClass: $table::class,
                    tableName: $table->name(),
                    clusterKey: $clusterKey,
                    tenantScope: $tenantScope,
                    actorId: $actorId,
                    reason: $reason,
                ));
            }

            return response()->json([
                'ok' => true,
                'cluster_key' => $clusterKey,
                'dismissed' => true,
                'dismissed_at' => $updated->dismissedAt?->utc()->toIso8601String() ?? $now->toIso8601String(),
            ]);
        });
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleRestoreDuplicateForTable(AbstractTable $table, Request $request): JsonResponse
    {
        $config = $table->resolveConfig();

        if ($table->duplicateDetection() === null) {
            return $this->notFoundResponse();
        }

        /** @var JsonResponse */
        return $this->idempotency->execute($request, $table->name(), 'hygiene.duplicates.restore', function () use ($table, $config, $request): JsonResponse {
            if (! PolicyResolver::authorizeDuplicateDismiss($table, $config, $request)) {
                return $this->unauthorizedResponse($request, 'restore duplicate candidates');
            }

            $clusterKey = (string) $request->route('clusterKey', '');

            if (preg_match('/^[a-f0-9]{64}$/', $clusterKey) !== 1) {
                return $this->notFoundResponse();
            }

            $tenantScope = $this->manager->resolveTenantScope($request);
            $store = $this->manager->store();
            $cluster = $store->findCluster($table->name(), $tenantScope, $clusterKey);

            if ($cluster === null) {
                return $this->notFoundResponse();
            }

            $visibleRows = $this->loadAuthorizedRowsById($table, $config, $request, $cluster->rowIds, 'hygiene');

            if (count($visibleRows) < MergeRecordsAction::MIN_ALLOWED_ROWS) {
                return $this->notFoundResponse();
            }

            $restored = $store->restoreCluster($table->name(), $tenantScope, $clusterKey);

            if ($restored === null) {
                return $this->notFoundResponse();
            }

            return response()->json([
                'ok' => true,
                'cluster_key' => $clusterKey,
                'dismissed' => false,
            ]);
        });
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<string>  $rowIds
     * @return array<string, mixed>
     */
    private function loadAuthorizedRowsById(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        array $rowIds,
        string $endpoint,
    ): array {
        if ($rowIds === []) {
            return [];
        }

        $rowKeyName = $config->getRowKey();
        $dataSource = $table->dataSource();
        $resolved = [];

        if ($dataSource !== null) {
            foreach (array_unique($rowIds) as $rowId) {
                $row = $this->findAuthorizedTableRow($table, $config, $request, $rowId, $endpoint);

                if ($row !== null) {
                    $resolved[(string) $rowId] = $row;
                }
            }

            return $resolved;
        }

        $query = $table->query();
        TableQueryEngine::applyReadConnectionToBuilder($query, $config, $request, $table);
        $context = new TableQueryContext(
            table: $table,
            config: $config,
            state: new TableQueryState(
                now: CarbonImmutable::now('UTC')->toIso8601ZuluString(),
                timezone: $config->resolveTimezone($request),
            ),
            request: $request,
            visibleColumns: [],
            visibleFilters: [],
            endpoint: $endpoint,
        );
        $table->beforeQuery($query, $context);
        $qualifiedKey = $query->getModel()->qualifyColumn($rowKeyName);

        foreach (array_chunk(array_values(array_unique($rowIds)), 500) as $chunk) {
            $rows = (clone $query)->whereIn($qualifiedKey, $chunk)->get();

            if ($rows->isEmpty()) {
                continue;
            }

            try {
                $table->authorizeMany($rows, $request);

                foreach ($rows as $row) {
                    $key = ScalarNormalizer::toNullableString(data_get($row, $rowKeyName), allowBool: false);

                    if ($key !== null && $key !== '') {
                        $resolved[$key] = $row;
                    }
                }
            } catch (AuthorizationException) {
                foreach ($rows as $row) {
                    try {
                        $table->authorizeMany(new Collection([$row]), $request);
                        $key = ScalarNormalizer::toNullableString(data_get($row, $rowKeyName), allowBool: false);

                        if ($key !== null && $key !== '') {
                            $resolved[$key] = $row;
                        }
                    } catch (AuthorizationException) {
                        // Row excluded by live authorization.
                    }
                }
            }
        }

        return $resolved;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function estimateRowCount(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        int $syncThreshold,
    ): int {
        $customDataSource = $table->dataSource();

        if ($customDataSource !== null) {
            return 0;
        }

        $query = $table->query();
        TableQueryEngine::applyReadConnectionToBuilder($query, $config, $request, $table);
        $context = new TableQueryContext(
            table: $table,
            config: $config,
            state: new TableQueryState(
                now: CarbonImmutable::now('UTC')->toIso8601ZuluString(),
                timezone: $config->resolveTimezone($request),
            ),
            request: $request,
            visibleColumns: [],
            visibleFilters: [],
            endpoint: 'hygiene',
        );
        $table->beforeQuery($query, $context);

        $maxScanRows = max(
            $table->dataHygiene()?->getMaxScanRows() ?? 0,
            $table->duplicateDetection()?->getMaxScanRows() ?? 0,
        );
        $bound = max($syncThreshold, $maxScanRows) + 1;
        $connection = $query->getConnection();
        $guardrails = TableGuardrails::make()->maxExecutionMs(
            ContainerConfig::int('tabula.hygiene.max_execution_ms', 3000, 1),
        );

        /** @var int */
        return $guardrails->runWithTimeout(
            $connection,
            static function () use ($query, $bound, $connection): int {
                $limited = (clone $query)->toBase()->limit($bound);

                return (int) $connection->query()->fromSub($limited, 'tabula_hygiene_count')->count();
            },
            $table->name(),
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function hasRowLevelAuthorization(AbstractTable $table, TableConfig $config): bool
    {
        if ($config->usesPolicy() || $table->dataSource() !== null) {
            return true;
        }

        $class = $table::class;

        return (new ReflectionMethod($class, 'authorizeMany'))->getDeclaringClass()->getName() !== AbstractTable::class
            || (new ReflectionMethod($class, 'beforeQuery'))->getDeclaringClass()->getName() !== AbstractTable::class;
    }

    /**
     * @return list<HygieneIssueData>
     */
    private function fetchBoundedStoreIssues(
        HygieneStore $store,
        string $tableName,
        ?string $tenantScope,
        int $maxIssues,
    ): array {
        $collected = [];
        $scanPage = 1;

        while (count($collected) < $maxIssues) {
            $batch = $store->listIssues($tableName, $tenantScope, null, null, $scanPage, 50);

            foreach ($batch['data'] as $issue) {
                $collected[] = $issue;

                if (count($collected) >= $maxIssues) {
                    break;
                }
            }

            if (! $batch['has_more'] || $batch['data'] === []) {
                break;
            }

            $scanPage++;
        }

        return $collected;
    }

    /**
     * @param  list<Column<mixed>>  $visibleColumns
     * @return list<string>
     */
    private function resolveSafePreviewColumnKeys(DuplicateDetectionConfig $dupConfig, array $visibleColumns): array
    {
        $configured = $dupConfig->getPreviewColumns();
        $candidates = $configured;

        if ($candidates === []) {
            foreach ($visibleColumns as $col) {
                if ($col->isSensitive() || $col->getComponent() instanceof MaskedTextCell) {
                    continue;
                }

                $candidates[] = $col->getKey();

                if (count($candidates) >= 4) {
                    break;
                }
            }
        }

        $sanitized = $this->duplicateDetector->sanitizePreviewColumns($candidates, $visibleColumns);
        $visibleMap = $this->indexColumns($visibleColumns);
        $safe = [];

        foreach ($sanitized as $colKey) {
            $col = $visibleMap[$colKey] ?? null;

            if ($col === null || $col->isSensitive() || $col->getComponent() instanceof MaskedTextCell) {
                continue;
            }

            $safe[] = $colKey;
        }

        return $safe;
    }

    private function resolveMergeAction(DuplicateDetectionConfig $dupConfig, TableBuilder $builder): ?MergeRecordsAction
    {
        $targetKey = $dupConfig->getMergeActionKey();

        foreach (ActionGroup::flatten($builder->bulkActions()) as $action) {
            if (! $action instanceof MergeRecordsAction) {
                continue;
            }

            if ($targetKey === null || $action->getKey() === $targetKey) {
                return $action;
            }
        }

        return null;
    }

    /**
     * @param  list<Column<mixed>>  $visibleColumns
     */
    private function resolveDisplayLabel(
        mixed $row,
        string $rowId,
        array $visibleColumns,
        ?DuplicateDetectionConfig $dupConfig,
    ): string {
        $resolver = $dupConfig?->getDisplayLabelResolver();

        if ($resolver !== null) {
            $label = $resolver($row);

            if (is_string($label) && trim($label) !== '') {
                return trim($label);
            }
        }

        foreach ($visibleColumns as $col) {
            if ($col->isSensitive() || $col->getComponent() instanceof MaskedTextCell) {
                continue;
            }

            $val = ScalarNormalizer::toNullableString($col->extractValue($row), allowBool: false);

            if ($val !== null && trim($val) !== '') {
                return trim($val);
            }
        }

        return "#{$rowId}";
    }

    private function normalizePreviewValue(mixed $value): mixed
    {
        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->utc()->toIso8601String();
        }

        if (is_scalar($value) || $value === null) {
            return $value;
        }

        if (is_array($value)) {
            $out = [];

            foreach ($value as $k => $v) {
                $out[$k] = $this->normalizePreviewValue($v);
            }

            return $out;
        }

        return ScalarNormalizer::toNullableString($value, allowBool: true);
    }

    private function resolveRowVersion(?string $versionColumn, mixed $row): ?string
    {
        if ($versionColumn === null || $versionColumn === '') {
            return null;
        }

        $raw = ExportValueExtractor::extract($row, $versionColumn);

        if ($raw instanceof DateTimeInterface) {
            return CarbonImmutable::instance($raw)->utc()->toIso8601String();
        }

        return ScalarNormalizer::toNullableString($raw, allowBool: false);
    }

    /**
     * @param  list<Column<mixed>>  $columns
     * @return array<string, Column<mixed>>
     */
    private function indexColumns(array $columns): array
    {
        $indexed = [];

        foreach ($columns as $col) {
            $indexed[$col->getKey()] = $col;
        }

        return $indexed;
    }

    /**
     * @return array<string, Action<mixed>>
     */
    private function indexActions(TableBuilder $builder): array
    {
        $indexed = [];

        foreach (array_merge(
            ActionGroup::flatten($builder->rowActions()),
            ActionGroup::flatten($builder->bulkActions()),
        ) as $action) {
            $indexed[$action->getKey()] = $action;
        }

        return $indexed;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function buildScanStatusUrl(
        AbstractTable $table,
        TableConfig $config,
        string $scanId,
    ): string {
        $url = $this->registry->hygieneScanStatusUrl($table, $config, $scanId);

        if ($url !== null && $url !== '') {
            return $url;
        }

        return url("/hygiene/scan/{$scanId}");
    }
}
