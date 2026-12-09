<?php

declare(strict_types=1);

namespace Tabula\Exports\Governance;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Enums\ExportApprovalStatus;
use Tabula\Enums\XlsxMultiSelectMode;
use Tabula\Events\TableExportQuotaExceeded;
use Tabula\Events\TableExportRequested;
use Tabula\Exceptions\ExportGovernanceException;
use Tabula\Exceptions\ExportQuotaExceededException;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\ExportRunner;
use Tabula\Exports\ExportStatusManager;
use Tabula\Query\TableExecutionContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Security\ActorResolver;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Throwable;

/**
 * Shared scheduled export governance evaluator, quota reservation guard, and audit/event recorder.
 *
 * @internal
 */
final class ScheduledExportGovernance
{
    public const EMPTY_COLUMNS_VALIDATION = 'validation';

    public const EMPTY_COLUMNS_GOVERNANCE = 'governance';

    public const EMPTY_COLUMNS_RUNTIME = 'runtime';

    /**
     * Evaluate export governance, resolve permitted columns, enforce unattended approval & quota, and guard post-reserve work.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  list<string>  $requestedColumns
     * @param  list<string|int>  $rawIds
     * @param  list<string|int>  $excludedIds
     * @param  (Closure(ScheduledExportGovernanceResult): void)|null  $afterReserve
     */
    public static function evaluateAndReserve(
        AbstractTable $table,
        TableConfig $config,
        ExportConfig $exportConfig,
        TableBuilder $builder,
        TableQueryState $state,
        Request $request,
        string $exportId,
        string $format,
        string $scope,
        array $requestedColumns,
        ?string $reasonNote = null,
        string $emptyColumnsMode = self::EMPTY_COLUMNS_GOVERNANCE,
        ?TableExecutionContext $executionContext = null,
        ?string $preferredTenantScope = null,
        ?string $fallbackTenantScope = null,
        bool $isScheduled = true,
        bool $skipEvaluationWhenPlanPreResolved = false,
        ?ExportRedactionPlan $preResolvedRedactionPlan = null,
        ?ExportAuditContext $existingAuditContext = null,
        array $rawIds = [],
        array $excludedIds = [],
        ?XlsxMultiSelectMode $xlsxLayout = null,
        string $mode = 'scheduled',
        ?string $reasonCode = 'scheduled_export',
        ?Closure $afterReserve = null,
        ?ExportGovernanceEvaluator $evaluator = null,
        ?ExportQuotaManager $quotaManager = null,
        ?TableQueryEngine $engine = null,
        ?ActorResolver $actorResolver = null,
        ?Container $container = null,
    ): ScheduledExportGovernanceResult {
        $container ??= Container::getInstance();
        $evaluator ??= $container->bound(ExportGovernanceEvaluator::class)
            ? $container->make(ExportGovernanceEvaluator::class)
            : new ExportGovernanceEvaluator;
        $quotaManager ??= $container->bound(ExportQuotaManager::class)
            ? $container->make(ExportQuotaManager::class)
            : new ExportQuotaManager;
        $engine ??= $container->bound(TableQueryEngine::class)
            ? $container->make(TableQueryEngine::class)
            : new TableQueryEngine;
        $actorResolver ??= $container->bound(ActorResolver::class)
            ? $container->make(ActorResolver::class)
            : new ActorResolver;

        $governance = $evaluator->resolveConfig($exportConfig, $table);
        $visibleColumns = array_values(array_filter(
            $builder->columns(),
            static fn (Column $c): bool => $c->isVisible($request),
        ));

        $redactionPlan = $preResolvedRedactionPlan;

        if ($redactionPlan === null && $governance !== null) {
            $redactionPlan = $evaluator->resolveRedactionPlan(
                $visibleColumns,
                $requestedColumns,
                $governance,
                $request,
                $builder->columns(),
            );
        }

        $resolvedColumns = ExportRunner::resolveColumns(
            $builder,
            $config,
            $request,
            $requestedColumns !== [] ? $requestedColumns : null,
            $exportConfig,
            strict: false,
            redactionPlan: $redactionPlan,
        );

        if ($resolvedColumns === []) {
            match ($emptyColumnsMode) {
                self::EMPTY_COLUMNS_VALIDATION => throw ValidationException::withMessages([
                    'columns' => ['No exportable columns remain for scheduled export.'],
                ]),
                self::EMPTY_COLUMNS_GOVERNANCE => $governance !== null
                    ? throw new ExportGovernanceException(
                        'No exportable columns remain for scheduled export.',
                        'export_governance_forbidden',
                        403,
                    )
                    : null,
                self::EMPTY_COLUMNS_RUNTIME => $isScheduled
                    ? throw new RuntimeException('No exportable columns remain for scheduled export.')
                    : null,
                default => throw new InvalidArgumentException("Unsupported empty columns mode [{$emptyColumnsMode}]."),
            };
        }

        $columnKeys = array_map(static fn (Column $col): string => $col->getKey(), $resolvedColumns);

        if (($skipEvaluationWhenPlanPreResolved && $preResolvedRedactionPlan !== null) || $governance === null || $redactionPlan === null) {
            $result = new ScheduledExportGovernanceResult(
                governance: $governance,
                redactionPlan: $redactionPlan,
                resolvedColumns: $resolvedColumns,
                columnKeys: $columnKeys,
                auditContext: $existingAuditContext,
                quotaReserved: false,
            );

            if ($afterReserve !== null) {
                $afterReserve($result);
            }

            return $result;
        }

        $queryContext = ExportRunner::buildQueryContext($table, $config, $state, $request, $builder);
        $customDataSource = $table->dataSource();
        $query = null;

        if ($customDataSource !== null) {
            $actualCount = ExportRunner::countDataSourceRows(
                $customDataSource,
                $config,
                $queryContext,
                $scope,
                $rawIds,
                $excludedIds,
            );
        } else {
            $activeChildSheets = strtolower($format) === 'xlsx'
                ? ExportRunner::collectActiveChildSheets(
                    $exportConfig,
                    $resolvedColumns,
                    $request,
                    $xlsxLayout,
                    $redactionPlan,
                    $table,
                    $config,
                    $builder->columns(),
                )
                : [];
            $query = ExportRunner::buildEloquentExportQuery(
                $table,
                $config,
                $queryContext,
                $engine,
                $resolvedColumns,
                $scope,
                $rawIds,
                $excludedIds,
                $activeChildSheets,
                $request,
            );
            $cachedPageModels = null;
            $actualCount = ExportRunner::countRows(
                $query,
                $scope,
                $state->page,
                $state->perPage,
                $cachedPageModels,
                $config->getPaginationMode(),
                preloadPage: false,
            );
        }

        if ($evaluator->requiresApproval($governance, $request, $actualCount, $redactionPlan, $resolvedColumns)) {
            throw new ExportGovernanceException(
                'Scheduled export requires interactive approval and cannot run unattended.',
                'export_approval_required',
                403,
            );
        }

        $actorId = ($request->user() !== null || $executionContext === null)
            ? $actorResolver->resolve($request)
            : $executionContext->actorId;
        $tenantScope = $preferredTenantScope
            ?? $evaluator->resolveTenantScope($request)
            ?? $fallbackTenantScope
            ?? $executionContext?->tenantScope;

        $quotaReserved = false;
        $quotaConfig = $governance->getQuota();

        if ($quotaConfig !== null) {
            $decision = $quotaManager->reserve(
                $exportId,
                $table->name(),
                $actorId,
                $tenantScope,
                $actualCount,
                $quotaConfig,
                $request,
            );

            if (! $decision->allowed) {
                if ($container->bound('events')) {
                    $container->make('events')->dispatch(new TableExportQuotaExceeded(
                        tableClass: $table::class,
                        tableName: $table->name(),
                        actorId: $actorId,
                        tenantScope: $tenantScope,
                        decision: $decision,
                        user: $request->user(),
                        ip: $request->ip(),
                    ));
                }

                throw new ExportQuotaExceededException($decision);
            }

            $quotaReserved = true;
        }

        try {
            $auditContext = $existingAuditContext;

            if ($auditContext === null) {
                $fingerprint = $evaluator->computeFingerprint(
                    table: $table,
                    tenantScope: $tenantScope,
                    format: $format,
                    scope: $scope,
                    columnKeys: $columnKeys,
                    plan: $redactionPlan,
                    state: $state,
                    rawIds: $rawIds,
                    excludedIds: $excludedIds,
                    xlsxLayout: $xlsxLayout,
                );

                $auditContext = $evaluator->buildAuditContext(
                    exportId: $exportId,
                    fingerprint: $fingerprint,
                    table: $table,
                    tenantScope: $tenantScope,
                    actorId: $actorId,
                    request: $request,
                    format: $format,
                    scope: $scope,
                    mode: $mode,
                    rowCount: $actualCount,
                    columnKeys: $columnKeys,
                    plan: $redactionPlan,
                    governance: $governance,
                    state: $state,
                    visibleColumns: $visibleColumns,
                    visibleFilters: $queryContext->visibleFilters,
                    reasonCode: $reasonCode,
                    reasonNote: $reasonNote,
                    approvalStatus: ExportApprovalStatus::NotRequired->value,
                );
            }

            $result = new ScheduledExportGovernanceResult(
                governance: $governance,
                redactionPlan: $redactionPlan,
                resolvedColumns: $resolvedColumns,
                columnKeys: $columnKeys,
                auditContext: $auditContext,
                quotaReserved: $quotaReserved,
                rowCount: $actualCount,
                routeScope: $evaluator->resolveRouteScope($table),
                parentScope: $evaluator->resolveParentScope($table),
                tenantScope: $tenantScope,
                queryContext: $queryContext,
                query: $query,
            );

            if ($afterReserve !== null) {
                $afterReserve($result);
            }

            return $result;
        } catch (Throwable $e) {
            if ($quotaReserved) {
                $quotaManager->release($exportId);
            }

            throw $e;
        }
    }

    /**
     * Persist the initial pending export status record with optional governance metadata.
     */
    public static function writePendingStatus(
        ExportStatusManager $statusManager,
        string $exportId,
        string $tableName,
        string $ownerId,
        string $format,
        ?ScheduledExportGovernanceResult $gov = null,
    ): void {
        $ttlMinutes = $statusManager->ttlMinutes();
        $auditContext = $gov?->auditContext;

        $statusRecord = [
            'export_id' => $exportId,
            'table_name' => $tableName,
            'owner_id' => $ownerId,
            'status' => 'pending',
            'format' => $format,
            'processed_rows' => 0,
            'total_rows' => $gov?->rowCount,
            'download_url' => null,
            'error' => null,
            'expires_at' => CarbonImmutable::now()->addMinutes($ttlMinutes)->toIso8601String(),
        ];

        if ($auditContext !== null) {
            $statusRecord['table_class'] = $auditContext->tableClass;
            $statusRecord['route_scope'] = $gov?->routeScope;
            $statusRecord['parent_scope'] = $gov?->parentScope;
            $statusRecord['tenant_scope'] = $auditContext->tenantScope;
            $statusRecord['fingerprint'] = $auditContext->fingerprint;
            $statusRecord['audit'] = $auditContext->toArray();
        }

        $statusManager->put($exportId, $statusRecord, $ttlMinutes);
    }

    /**
     * Record the initial audit entry (when an audit context exists) and dispatch TableExportRequested.
     *
     * @param  AbstractTable<mixed>  $table
     */
    public static function recordAuditAndRequestedEvent(
        AbstractTable $table,
        string $exportId,
        string $format,
        string $scope,
        Request $request,
        ?ExportAuditContext $auditContext,
        ?ExportGovernanceConfig $governance,
        string $mode = 'scheduled',
        ?ExportAuditLogger $auditLogger = null,
        ?Container $container = null,
    ): void {
        if ($auditContext === null) {
            return;
        }

        $container ??= Container::getInstance();
        $auditLogger ??= $container->bound(ExportAuditLogger::class)
            ? $container->make(ExportAuditLogger::class)
            : new ExportAuditLogger;

        $auditLogger->record($auditContext, null, $governance?->getAuditStore());

        if ($container->bound('events')) {
            $container->make('events')->dispatch(new TableExportRequested(
                tableClass: $table::class,
                tableName: $table->name(),
                exportId: $exportId,
                format: $format,
                scope: $scope,
                mode: $mode,
                user: $request->user(),
                ip: $request->ip(),
                audit: $auditContext,
            ));
        }
    }
}
