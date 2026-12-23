<?php

declare(strict_types=1);

namespace Tabula\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Container\Container;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use SplQueue;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Enums\ExecutionMode;
use Tabula\Enums\ExportApprovalStatus;
use Tabula\Enums\PaginationMode;
use Tabula\Enums\XlsxMultiSelectMode;
use Tabula\Events\TableExportDownloaded;
use Tabula\Events\TableExportQuotaExceeded;
use Tabula\Events\TableExportRequested;
use Tabula\Exceptions\ExportGovernanceException;
use Tabula\Exceptions\ExportQuotaExceededException;
use Tabula\Exceptions\FxRateUnavailableException;
use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\ExportManager;
use Tabula\Exports\ExportRunner;
use Tabula\Exports\ExportStatusManager;
use Tabula\Exports\Governance\ExportApprovalConfig;
use Tabula\Exports\Governance\ExportApprovalManager;
use Tabula\Exports\Governance\ExportAuditContext;
use Tabula\Exports\Governance\ExportAuditLogger;
use Tabula\Exports\Governance\ExportGovernanceConfig;
use Tabula\Exports\Governance\ExportGovernanceEvaluator;
use Tabula\Exports\Governance\ExportQuotaManager;
use Tabula\Exports\Pdf\PdfBrandConfig;
use Tabula\Http\Concerns\InteractsWithTableRequests;
use Tabula\Jobs\GenerateTableExportJob;
use Tabula\Query\TableExecutionContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Query\TableRequestValidator;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\ActorResolver;
use Tabula\Security\IdempotencyStore;
use Tabula\Security\PolicyResolver;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\Security\UnauthorizedMessageResolver;
use Tabula\Support\ContainerConfig;
use Tabula\TableBuilder;
use Throwable;

/**
 * Handles POST {uri}/export, GET {uri}/export/{exportId}, signed GET {uri}/export/{exportId}/download, and governance approve/reject endpoints.
 */
final class TableExportController
{
    use InteractsWithTableRequests;

    public function __construct(
        private readonly TableRouteRegistry $registry,
        private readonly IdempotencyStore $idempotency,
        private readonly TableRequestValidator $validator,
        private readonly TableQueryEngine $engine,
        private readonly RowKeyEncoderManager $rowKeyEncoders,
        private readonly ActorResolver $actorResolver,
        private readonly ExportManager $exportManager,
        private readonly ExportStatusManager $statusManager,
        private readonly ?ExportGovernanceEvaluator $governance = null,
        private readonly ?ExportQuotaManager $quotaManager = null,
        private readonly ?ExportApprovalManager $approvalManager = null,
        private readonly ?ExportAuditLogger $auditLogger = null,
    ) {}

    public function store(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): Response => $this->handleStoreForTable($table, $request),
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleStoreForTable(AbstractTable $table, Request $request): Response
    {
        $config = $table->resolveConfig();
        $exportConfig = $table->export();

        if (! $exportConfig instanceof ExportConfig) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        if (! PolicyResolver::authorizeExport($exportConfig, $table, $config, $request)) {
            throw UnauthorizedMessageResolver::exception($request, 'export data');
        }

        $builder = TableBuilder::resolve($table, $config, $request);
        $evaluator = $this->resolveGovernanceEvaluator();
        $governance = $evaluator->resolveConfig($exportConfig, $table);

        return $this->idempotency->execute($request, $table->name(), 'export', function () use ($table, $config, $exportConfig, $builder, $request, $evaluator, $governance): Response {
            $allowedFormats = $exportConfig->getFormatKeys();

            $validatedMeta = $request->validate([
                'format' => ['required', 'string', Rule::in($allowedFormats)],
                'scope' => ['nullable', 'string', Rule::in(['filtered', 'selected', 'page'])],
                'columns' => ['nullable', 'array'],
                'columns.*' => ['string', 'max:128'],
                'keys' => ['nullable', 'array'],
                'keys.*' => ['string'],
                'excluded_keys' => ['nullable', 'array'],
                'excluded_keys.*' => ['string'],
                'expected_count' => ['nullable', 'integer', 'min:0'],
                'xlsx_layout' => ['nullable', 'string', Rule::in($exportConfig->getAllowedMultiSelectModeValues())],
                'pdf_paper' => ['nullable', 'string', Rule::in(PdfBrandConfig::PAPERS)],
                'pdf_orientation' => ['nullable', 'string', Rule::in(PdfBrandConfig::ORIENTATIONS)],
                'query' => ['nullable', 'array'],
            ]);

            $format = strtolower((string) $validatedMeta['format']);
            $scope = (string) ($validatedMeta['scope'] ?? 'filtered');
            $requestedLayout = isset($validatedMeta['xlsx_layout']) && is_string($validatedMeta['xlsx_layout']) && $validatedMeta['xlsx_layout'] !== ''
                ? XlsxMultiSelectMode::from($validatedMeta['xlsx_layout'])
                : null;
            $pdfBrand = $format === 'pdf'
                ? ($exportConfig->resolvePdfBrandConfig($request) ?? PdfBrandConfig::fromConfig())
                : null;
            $pdfPaper = null;
            $pdfOrientation = null;

            if ($pdfBrand !== null && $pdfBrand->allowsOrientationSelection()) {
                $pdfPaper = isset($validatedMeta['pdf_paper']) && is_string($validatedMeta['pdf_paper']) && $validatedMeta['pdf_paper'] !== ''
                    ? strtolower(trim($validatedMeta['pdf_paper']))
                    : null;
                $pdfOrientation = isset($validatedMeta['pdf_orientation']) && is_string($validatedMeta['pdf_orientation']) && $validatedMeta['pdf_orientation'] !== ''
                    ? strtolower(trim($validatedMeta['pdf_orientation']))
                    : null;
            }

            if (! $exportConfig->allowsScopeSelection() && $scope !== 'filtered') {
                throw ValidationException::withMessages([
                    'scope' => ['Scope selection is disabled for this export.'],
                ]);
            }

            $requestedColumns = isset($validatedMeta['columns']) && is_array($validatedMeta['columns'])
                ? array_values($validatedMeta['columns'])
                : [];

            $visibleColumns = array_values(array_filter(
                $builder->columns(),
                static fn (Column $c): bool => $c->isVisible($request),
            ));

            $reason = ['code' => null, 'note' => null];
            $redactionPlan = null;

            if ($governance !== null) {
                $reason = $evaluator->validateReason($request, $governance);
                $redactionPlan = $evaluator->resolveRedactionPlan($visibleColumns, $requestedColumns, $governance, $request, $builder->columns());
            }

            $exportColumns = ExportRunner::resolveColumns(
                $builder,
                $config,
                $request,
                $requestedColumns,
                $exportConfig,
                strict: true,
                redactionPlan: $redactionPlan,
            );

            $csvFallbackHeader = $format === 'csv'
                ? ExportRunner::resolveCsvFallbackHeader(
                    $exportConfig,
                    $exportColumns,
                    $request,
                    $requestedLayout,
                    $redactionPlan,
                    $table,
                    $config,
                    $builder->columns(),
                )
                : null;

            $rawIds = [];

            if ($scope === 'selected') {
                $tokens = isset($validatedMeta['keys']) && is_array($validatedMeta['keys']) ? $validatedMeta['keys'] : [];

                if ($tokens === []) {
                    throw ValidationException::withMessages([
                        'keys' => ['At least one row must be selected for selected export.'],
                    ]);
                }

                foreach ($tokens as $token) {
                    try {
                        $rawIds[] = $this->decodeRowKey($table, $config, $request, (string) $token);
                    } catch (InvalidRowKeyException) {
                        return $this->unauthorizedResponse($request, 'access this row');
                    }
                }

                $rawIds = array_values(array_unique($rawIds));
            }

            $excludedIds = [];

            if ($scope === 'filtered' && isset($validatedMeta['excluded_keys']) && is_array($validatedMeta['excluded_keys'])) {
                foreach ($validatedMeta['excluded_keys'] as $token) {
                    try {
                        $excludedIds[] = $this->decodeRowKey($table, $config, $request, (string) $token);
                    } catch (InvalidRowKeyException) {
                        return $this->unauthorizedResponse($request, 'access this row');
                    }
                }

                $excludedIds = array_values(array_unique($excludedIds));
            }

            $queryInput = isset($validatedMeta['query']) && is_array($validatedMeta['query'])
                ? $validatedMeta['query']
                : [];
            $state = $this->validator->validateQueryStateArray($table, $config, $queryInput, $request);
            $queryContext = ExportRunner::buildQueryContext($table, $config, $state, $request, $builder);

            $mode = $exportConfig->getMode();
            $paginationMode = $config->getPaginationMode();
            $preloadPage = $scope === 'page'
                && $paginationMode !== PaginationMode::None
                && (
                    $mode === ExecutionMode::Sync
                    || ($mode === ExecutionMode::Auto && max(1, $state->perPage) <= $exportConfig->getQueueThreshold())
                );

            $customDataSource = $table->dataSource();
            $query = null;
            $cachedPageModels = null;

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
                $activeChildSheets = $format === 'xlsx'
                    ? ExportRunner::collectActiveChildSheets(
                        $exportConfig,
                        $exportColumns,
                        $request,
                        $requestedLayout,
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
                    $this->engine,
                    $exportColumns,
                    $scope,
                    $rawIds,
                    $excludedIds,
                    $activeChildSheets,
                    $request,
                );
                $actualCount = ExportRunner::countRows(
                    $query,
                    $scope,
                    $state->page,
                    $state->perPage,
                    $cachedPageModels,
                    $paginationMode,
                    preloadPage: $preloadPage,
                );
            }

            if ($request->has('expected_count') && $request->input('expected_count') !== null) {
                $expectedCount = (int) $request->input('expected_count');

                if ($expectedCount !== $actualCount) {
                    return response()->json([
                        'message' => trans('tabula::tabula.errors.selection_drift'),
                        'code' => 'selection_drift',
                        'expected_count' => $expectedCount,
                        'actual_count' => $actualCount,
                    ], 409);
                }
            }

            if ($actualCount > $exportConfig->getMaxRows()) {
                throw ValidationException::withMessages([
                    'scope' => ["Export rows ({$actualCount}) exceed maximum allowed ({$exportConfig->getMaxRows()})."],
                ]);
            }

            if ($pdfBrand !== null) {
                $hardMaxPdfRows = ContainerConfig::int('tabula.exports.drivers.pdf.hard_max_rows', 25000, min: 1);
                $pdfMaxRows = min($pdfBrand->getMaxRows(), $hardMaxPdfRows);

                if ($actualCount > $pdfMaxRows) {
                    $message = trans('tabula::tabula.errors.pdf_max_rows_exceeded', [
                        'count' => $actualCount,
                        'max' => $pdfMaxRows,
                    ]);

                    return response()->json([
                        'message' => $message,
                        'code' => 'pdf_max_rows_exceeded',
                        'errors' => [
                            'format' => [$message],
                        ],
                    ], 422);
                }
            }

            $isQueued = $mode === ExecutionMode::Queued
                || ($mode === ExecutionMode::Auto && $actualCount > $exportConfig->getQueueThreshold());

            $exportId = (string) Str::ulid();
            $actorId = $this->actorResolver->resolve($request);
            $filename = $exportConfig->resolveFilename($request, $table->name());
            $metadataHeader = [];
            $watermark = $exportConfig->resolveWatermark($request);
            $password = $exportConfig->resolvePassword($request);
            $sanitizeFormulas = $exportConfig->shouldSanitizeFormulas();
            $columnKeys = array_map(static fn (Column $c): string => $c->getKey(), $exportColumns);
            $formattingContext = $format === 'xlsx'
                ? ExportRunner::buildFormattingContext(
                    $table,
                    $config,
                    $builder,
                    $state,
                    $request,
                    redactionPlan: $redactionPlan,
                    exportColumns: $exportColumns,
                )
                : null;
            $formattingRowBuffer = (! $isQueued && $formattingContext !== null) ? new SplQueue : null;

            $auditContext = null;
            $quotaReserved = false;
            $tenantScope = null;
            $quotaManager = $this->resolveQuotaManager();
            $auditLogger = $this->resolveAuditLogger();

            if ($governance !== null) {
                $tenantScope = $evaluator->resolveTenantScope($request);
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
                        $this->dispatchEvent(new TableExportQuotaExceeded(
                            tableClass: $table::class,
                            tableName: $table->name(),
                            actorId: $actorId,
                            tenantScope: $tenantScope,
                            decision: $decision,
                            user: $request->user(),
                            ip: $request->ip(),
                        ));

                        throw new ExportQuotaExceededException($decision);
                    }

                    $quotaReserved = true;
                }
            }

            try {
                if ($governance !== null && $redactionPlan !== null) {
                    $needsApproval = $evaluator->requiresApproval($governance, $request, $actualCount, $redactionPlan, $exportColumns);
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
                        xlsxLayout: $requestedLayout,
                    );

                    $auditMode = $needsApproval ? 'pending_approval' : ($isQueued ? 'queued' : 'sync');
                    $approvalStatus = $needsApproval
                        ? ExportApprovalStatus::Pending->value
                        : ExportApprovalStatus::NotRequired->value;

                    $auditContext = $evaluator->buildAuditContext(
                        exportId: $exportId,
                        fingerprint: $fingerprint,
                        table: $table,
                        tenantScope: $tenantScope,
                        actorId: $actorId,
                        request: $request,
                        format: $format,
                        scope: $scope,
                        mode: $auditMode,
                        rowCount: $actualCount,
                        columnKeys: $columnKeys,
                        plan: $redactionPlan,
                        governance: $governance,
                        state: $state,
                        visibleColumns: $visibleColumns,
                        visibleFilters: $queryContext->visibleFilters,
                        reasonCode: $reason['code'],
                        reasonNote: $reason['note'],
                        approvalStatus: $approvalStatus,
                    );

                    if ($exportConfig->hasMetadataHeader()) {
                        $headerFilters = $governance->shouldIncludeAuditFilterSnapshot()
                            ? $auditContext->activeFilters
                            : $evaluator->sanitizeFilters($state->filters, $visibleColumns, $queryContext->visibleFilters);
                        $metadataHeader = $this->buildMetadataHeader($table, $state, $request, $actorId, $headerFilters);
                        $metadataHeader = $this->appendGovernanceMetadataHeader(
                            $metadataHeader,
                            $governance,
                            $reason,
                            $redactionPlan->profileLabel ?? $redactionPlan->profileName,
                            $fingerprint,
                        );
                    }

                    if ($needsApproval) {
                        $approvalConfig = $governance->getApproval();
                        $approvalManager = $this->resolveApprovalManager();

                        $executionContext = TableExecutionContext::capture(
                            table: $table,
                            config: $config,
                            state: $state,
                            request: $request,
                            actorId: $actorId,
                        );

                        $approvalRecord = $approvalManager->createPending(
                            exportId: $exportId,
                            table: $table,
                            tableConfig: $config,
                            approvalConfig: $approvalConfig,
                            governance: $governance,
                            auditContext: $auditContext,
                            request: $request,
                            envelope: [
                                'execution_context' => $executionContext,
                                'redaction_plan' => $redactionPlan,
                                'audit_context' => $auditContext,
                                'scope' => $scope,
                                'column_keys' => $columnKeys,
                                'raw_ids' => $rawIds,
                                'excluded_ids' => $excludedIds,
                                'filename' => $filename,
                                'metadata_header' => $metadataHeader,
                                'watermark' => $watermark,
                                'password' => $password,
                                'sanitize_formulas' => $sanitizeFormulas,
                                'chunk_size' => $exportConfig->getChunkSize(),
                                'queue_connection' => $exportConfig->getQueueConnection(),
                                'queue' => $exportConfig->getQueue(),
                                'xlsx_layout' => $requestedLayout?->value,
                                'formatting_rules' => $formattingContext?->rules ?? [],
                            ],
                        );

                        $canApprove = $approvalConfig->isApproverAuthorized($request)
                            && (! $approvalConfig->disallowsSelfApproval() || $approvalRecord->ownerId !== $actorId);

                        return response()->json([
                            'mode' => 'pending_approval',
                            'export_id' => $exportId,
                            'status' => ExportApprovalStatus::Pending->value,
                            'status_url' => $this->registry->exportStatusUrl($table, $config, $exportId),
                            'poll_interval_ms' => 10000,
                            'fingerprint' => $auditContext->fingerprint,
                            'approval' => [
                                'status' => ExportApprovalStatus::Pending->value,
                                'expires_at' => $approvalRecord->expiresAt->toIso8601ZuluString(),
                                'can_approve' => $canApprove,
                                'approve_url' => $canApprove ? $this->registry->exportApproveUrl($table, $config, $exportId) : null,
                                'reject_url' => $canApprove ? $this->registry->exportRejectUrl($table, $config, $exportId) : null,
                            ],
                        ], 202);
                    }
                } elseif ($exportConfig->hasMetadataHeader()) {
                    $metadataHeader = $this->buildMetadataHeader($table, $state, $request, $actorId);
                }

                if (! $isQueued) {
                    $redactionProfile = ($governance !== null && $redactionPlan !== null && $redactionPlan->profileName !== null)
                        ? $governance->getRedactionProfile($redactionPlan->profileName)
                        : null;

                    $prepared = ExportRunner::prepareWorkbookExport(
                        table: $table,
                        config: $config,
                        exportConfig: $exportConfig,
                        queryContext: $queryContext,
                        exportColumns: $exportColumns,
                        request: $request,
                        format: $format,
                        scope: $scope,
                        rawIds: $rawIds,
                        excludedIds: $excludedIds,
                        query: $query,
                        preloadedPageModels: $cachedPageModels,
                        chunkSize: $exportConfig->getChunkSize(),
                        requestedLayout: $requestedLayout,
                        metadataHeader: $metadataHeader,
                        watermark: $watermark,
                        password: $password,
                        sanitizeFormulas: $sanitizeFormulas,
                        redactionPlan: $redactionPlan,
                        redactionProfile: $redactionProfile,
                        formattingContext: $formattingContext,
                        formattingRowBuffer: $formattingRowBuffer,
                        builder: $builder,
                        pdfPaper: $pdfPaper,
                        pdfOrientation: $pdfOrientation,
                    );

                    $spools = $prepared['spools'];

                    try {
                        $driver = $this->exportManager->driver($format, $prepared['driver_options']);
                        $innerResponse = $driver->stream($filename, $prepared['headers'], $prepared['rows']);

                        if ($quotaReserved) {
                            $quotaManager->commit($exportId, $actualCount);
                        }

                        if ($auditContext !== null) {
                            $auditLogger->record($auditContext, null, $governance?->getAuditStore());
                        }

                        $this->dispatchEvent(new TableExportRequested(
                            tableClass: $table::class,
                            tableName: $table->name(),
                            exportId: $exportId,
                            format: $format,
                            scope: $scope,
                            mode: 'sync',
                            user: $request->user(),
                            ip: $request->ip(),
                            audit: $auditContext,
                        ));
                    } catch (Throwable $e) {
                        foreach ($spools as $spool) {
                            $spool->cleanup();
                        }

                        throw $e;
                    }

                    if ($spools === []) {
                        if ($prepared['csv_fallback'] !== null) {
                            $innerResponse->headers->set('X-Tabula-Export-Fallback', $prepared['csv_fallback']);
                        }

                        return $innerResponse;
                    }

                    $wrappedHeaders = $innerResponse->headers->all();

                    if ($prepared['csv_fallback'] !== null) {
                        $wrappedHeaders['X-Tabula-Export-Fallback'] = $prepared['csv_fallback'];
                    }

                    return new StreamedResponse(static function () use ($innerResponse, $spools): void {
                        try {
                            $innerResponse->sendContent();
                        } finally {
                            foreach ($spools as $spool) {
                                $spool->cleanup();
                            }
                        }
                    }, $innerResponse->getStatusCode(), $wrappedHeaders);
                }

                $ttlMinutes = $this->statusManager->ttlMinutes();
                $statusRecord = [
                    'export_id' => $exportId,
                    'table_name' => $table->name(),
                    'owner_id' => $actorId,
                    'status' => 'pending',
                    'format' => $format,
                    'processed_rows' => 0,
                    'total_rows' => $actualCount,
                    'download_url' => null,
                    'error' => null,
                    'expires_at' => CarbonImmutable::now()->addMinutes($ttlMinutes)->toIso8601String(),
                ];

                if ($auditContext !== null) {
                    $statusRecord['table_class'] = $table::class;
                    $statusRecord['route_scope'] = $evaluator->resolveRouteScope($table);
                    $statusRecord['parent_scope'] = $evaluator->resolveParentScope($table);
                    $statusRecord['tenant_scope'] = $auditContext->tenantScope;
                    $statusRecord['fingerprint'] = $auditContext->fingerprint;
                    $statusRecord['audit'] = $auditContext->toArray();
                }

                $this->statusManager->put($exportId, $statusRecord, $ttlMinutes);

                if ($auditContext !== null) {
                    $auditLogger->record($auditContext, null, $governance?->getAuditStore());
                }

                $this->dispatchEvent(new TableExportRequested(
                    tableClass: $table::class,
                    tableName: $table->name(),
                    exportId: $exportId,
                    format: $format,
                    scope: $scope,
                    mode: 'queued',
                    user: $request->user(),
                    ip: $request->ip(),
                    audit: $auditContext,
                ));

                $executionContext = TableExecutionContext::capture(
                    table: $table,
                    config: $config,
                    state: $state,
                    request: $request,
                    actorId: $actorId,
                );

                $job = new GenerateTableExportJob(
                    exportId: $exportId,
                    executionContext: $executionContext,
                    format: $format,
                    scope: $scope,
                    columnKeys: $columnKeys,
                    rawIds: $rawIds,
                    excludedIds: $excludedIds,
                    filename: $filename,
                    metadataHeader: $metadataHeader,
                    watermark: $watermark,
                    password: $password,
                    sanitizeFormulas: $sanitizeFormulas,
                    chunkSize: $exportConfig->getChunkSize(),
                    redactionPlan: $redactionPlan,
                    auditContext: $auditContext,
                    xlsxLayout: $requestedLayout?->value,
                    formattingRules: $formattingContext?->rules ?? [],
                    pdfPaper: $pdfPaper,
                    pdfOrientation: $pdfOrientation,
                );

                if ($exportConfig->getQueueConnection() !== null) {
                    $job->onConnection($exportConfig->getQueueConnection());
                }

                if ($exportConfig->getQueue() !== null) {
                    $job->onQueue($exportConfig->getQueue());
                }

                dispatch($job);

                $responsePayload = [
                    'mode' => 'queued',
                    'export_id' => $exportId,
                    'status' => 'pending',
                    'status_url' => $this->registry->exportStatusUrl($table, $config, $exportId),
                    'poll_interval_ms' => 2000,
                ];

                if ($auditContext !== null) {
                    $responsePayload['fingerprint'] = $auditContext->fingerprint;
                }

                $queuedResponse = response()->json($responsePayload, 202);

                if ($csvFallbackHeader !== null) {
                    $queuedResponse->header('X-Tabula-Export-Fallback', $csvFallbackHeader);
                }

                return $queuedResponse;
            } catch (FxRateUnavailableException $e) {
                if ($quotaReserved) {
                    $quotaManager->release($exportId);
                }

                return $e->render($request);
            } catch (Throwable $e) {
                if ($quotaReserved) {
                    $quotaManager->release($exportId);
                }

                throw $e;
            }
        });
    }

    public function status(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleStatusForTable($table, $request),
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleStatusForTable(AbstractTable $table, Request $request): JsonResponse
    {
        $exportId = (string) $request->route('exportId', '');
        $config = $table->resolveConfig();
        $exportConfig = $table->export();

        if (! $exportConfig instanceof ExportConfig) {
            return $this->notFoundResponse();
        }

        if (! PolicyResolver::authorizeExport($exportConfig, $table, $config, $request)) {
            return $this->unauthorizedResponse($request, 'export data');
        }

        $record = $this->statusManager->get($exportId);

        if ($record === null || ($record['table_name'] ?? null) !== $table->name()) {
            return $this->notFoundResponse();
        }

        if (array_key_exists('table_class', $record) && $record['table_class'] !== $table::class) {
            return $this->notFoundResponse();
        }

        $evaluator = $this->resolveGovernanceEvaluator();
        $governance = $evaluator->resolveConfig($exportConfig, $table);

        if ($governance !== null) {
            if (! $evaluator->matchesStatusScope($record, $table)) {
                return $this->notFoundResponse();
            }

            if (($record['tenant_scope'] ?? null) !== $evaluator->resolveTenantScope($request)) {
                return $this->notFoundResponse();
            }

            if ($governance->getApproval() !== null && ! array_key_exists('table_class', $record)) {
                $approvalRecord = $this->resolveApprovalManager()->store()->get($exportId);

                if ($approvalRecord !== null && ! $evaluator->matchesApprovalScope($approvalRecord, $table, $request)) {
                    return $this->notFoundResponse();
                }
            }

            if (($record['status'] ?? null) === ExportApprovalStatus::Pending->value) {
                $this->resolveApprovalManager()->syncStatusIfExpired($exportId, $governance->getAuditStore());
                $refreshed = $this->statusManager->get($exportId);

                if ($refreshed !== null) {
                    $record = $refreshed;
                }
            }
        }

        $actorId = $this->actorResolver->resolve($request);
        $isOwner = ($record['owner_id'] ?? null) === $actorId;
        $approvalConfig = $governance?->getApproval();
        $hasApprovalMeta = is_array($record['approval'] ?? null)
            || in_array((string) ($record['status'] ?? ''), [
                ExportApprovalStatus::Pending->value,
                ExportApprovalStatus::Rejected->value,
                ExportApprovalStatus::Expired->value,
            ], true);
        $isApprover = $approvalConfig !== null && $hasApprovalMeta && $approvalConfig->isApproverAuthorized($request);

        if (! $isOwner && ! $isApprover) {
            return $this->unauthorizedResponse($request, 'export data');
        }

        $payload = [
            'export_id' => $record['export_id'],
            'status' => $record['status'],
            'processed_rows' => (int) ($record['processed_rows'] ?? 0),
            'total_rows' => $record['total_rows'] ?? null,
            'download_url' => $isOwner ? ($record['download_url'] ?? null) : null,
            'error' => $record['error'] ?? null,
        ];

        if (isset($record['fingerprint']) && is_string($record['fingerprint'])) {
            $payload['fingerprint'] = $record['fingerprint'];
        }

        if (is_array($record['approval'] ?? null)) {
            $approvalMeta = $record['approval'];
            $approvalStatus = (string) ($approvalMeta['status'] ?? $record['status']);
            $canApprove = $approvalConfig !== null
                && $approvalStatus === ExportApprovalStatus::Pending->value
                && $approvalConfig->isApproverAuthorized($request)
                && (! $approvalConfig->disallowsSelfApproval() || ! $isOwner);

            $approvalMeta['can_approve'] = $canApprove;
            $approvalMeta['approve_url'] = $canApprove ? $this->registry->exportApproveUrl($table, $config, $exportId) : null;
            $approvalMeta['reject_url'] = $canApprove ? $this->registry->exportRejectUrl($table, $config, $exportId) : null;
            $payload['approval'] = $approvalMeta;
        }

        return response()->json($payload);
    }

    public function download(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): Response => $this->handleDownloadForTable($table, $request),
            checkContract: false,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleDownloadForTable(AbstractTable $table, Request $request): Response
    {
        $exportId = (string) $request->route('exportId', '');
        $config = $table->resolveConfig();

        if (! URL::hasValidSignature($request, absolute: false) && ! URL::hasValidSignature($request, absolute: true)) {
            return $this->unauthorizedResponse($request, 'export data');
        }

        $exportConfig = $table->export();

        if (! $exportConfig instanceof ExportConfig) {
            return $this->notFoundResponse();
        }

        if (! PolicyResolver::authorizeExport($exportConfig, $table, $config, $request)) {
            return $this->unauthorizedResponse($request, 'export data');
        }

        $record = $this->statusManager->get($exportId);

        if ($record === null || ($record['table_name'] ?? null) !== $table->name()) {
            return $this->notFoundResponse();
        }

        if (array_key_exists('table_class', $record) && $record['table_class'] !== $table::class) {
            return $this->notFoundResponse();
        }

        $evaluator = $this->resolveGovernanceEvaluator();
        $governance = $evaluator->resolveConfig($exportConfig, $table);

        if ($governance !== null && (
            ! $evaluator->matchesStatusScope($record, $table)
            || ($record['tenant_scope'] ?? null) !== $evaluator->resolveTenantScope($request)
        )) {
            return $this->notFoundResponse();
        }

        $actorId = $this->actorResolver->resolve($request);

        if (($record['owner_id'] ?? null) !== $actorId) {
            return $this->unauthorizedResponse($request, 'export data');
        }

        if (($record['status'] ?? null) !== 'completed') {
            return $this->unauthorizedResponse($request, 'export data');
        }

        $disk = $record['disk'] ?? null;
        $path = $record['path'] ?? null;
        $filename = is_string($record['filename'] ?? null) ? $record['filename'] : "export-{$exportId}.csv";

        if (! is_string($disk) || $disk === '' || ! is_string($path) || $path === '' || ! Storage::disk($disk)->exists($path)) {
            return $this->notFoundResponse();
        }

        $auditContext = is_array($record['audit'] ?? null)
            ? ExportAuditContext::fromArray($record['audit'])
            : null;

        $this->dispatchEvent(new TableExportDownloaded(
            tableClass: $table::class,
            exportId: $exportId,
            user: $request->user(),
            ip: $request->ip(),
            format: (string) ($record['format'] ?? 'csv'),
            rowCount: (int) ($record['total_rows'] ?? $record['processed_rows'] ?? 0),
            audit: $auditContext,
        ));

        if ($governance !== null) {
            $this->resolveAuditLogger()->recordDownload($exportId, $actorId, $request->ip(), $governance->getAuditStore());
        }

        return Storage::disk($disk)->download($path, $filename);
    }

    public function approve(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleApproveForTable($table, $request),
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleApproveForTable(AbstractTable $table, Request $request): JsonResponse
    {
        $exportId = (string) $request->route('exportId', '');
        $approvalConfig = $this->assertApprovalDecisionPreconditions($table, $request, $exportId);

        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $note = isset($validated['note']) && is_string($validated['note']) && trim($validated['note']) !== ''
            ? trim($validated['note'])
            : null;

        $record = $this->resolveApprovalManager()->approve($exportId, $request, $note, $table);

        return response()->json([
            'ok' => true,
            'export_id' => $record->exportId,
            'status' => 'pending',
            'approval' => [
                'status' => ExportApprovalStatus::Approved->value,
                'decided_at' => $record->decidedAt?->toIso8601ZuluString(),
            ],
        ]);
    }

    public function reject(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleRejectForTable($table, $request),
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleRejectForTable(AbstractTable $table, Request $request): JsonResponse
    {
        $exportId = (string) $request->route('exportId', '');
        $approvalConfig = $this->assertApprovalDecisionPreconditions($table, $request, $exportId);

        $validated = $request->validate([
            'reason' => [$approvalConfig->requiresRejectionReason() ? 'required' : 'nullable', 'string', 'max:500'],
        ]);

        $reason = isset($validated['reason']) && is_string($validated['reason']) && trim($validated['reason']) !== ''
            ? trim($validated['reason'])
            : null;

        $record = $this->resolveApprovalManager()->reject($exportId, $request, $reason, $table);

        return response()->json([
            'ok' => true,
            'export_id' => $record->exportId,
            'status' => ExportApprovalStatus::Rejected->value,
            'approval' => [
                'status' => ExportApprovalStatus::Rejected->value,
                'decided_at' => $record->decidedAt?->toIso8601ZuluString(),
                'rejection_reason' => $record->decisionNote,
            ],
        ]);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function assertApprovalDecisionPreconditions(
        AbstractTable $table,
        Request $request,
        string $exportId,
    ): ExportApprovalConfig {
        $exportConfig = $table->export();

        if (! $exportConfig instanceof ExportConfig) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        $evaluator = $this->resolveGovernanceEvaluator();
        $governance = $evaluator->resolveConfig($exportConfig, $table);
        $approvalConfig = $governance?->getApproval();

        if ($governance === null || $approvalConfig === null) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        if (! $approvalConfig->isApproverAuthorized($request)) {
            throw new ExportGovernanceException(
                UnauthorizedMessageResolver::resolve($request, 'manage export approvals'),
                'export_governance_forbidden',
                403,
            );
        }

        $record = $this->resolveApprovalManager()->store()->get($exportId);

        if ($record === null || ! $evaluator->matchesApprovalScope($record, $table, $request)) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        return $approvalConfig;
    }

    /**
     * @param  list<list<scalar|null>>  $metadataHeader
     * @param  array{code: ?string, note: ?string}  $reason
     * @return list<list<scalar|null>>
     */
    private function appendGovernanceMetadataHeader(
        array $metadataHeader,
        ExportGovernanceConfig $governance,
        array $reason,
        ?string $profileLabel,
        string $fingerprint,
    ): array {
        $reasonConfig = $governance->getReason();

        if ($reasonConfig !== null && $reasonConfig->shouldIncludeInMetadataHeader()) {
            $parts = array_values(array_filter([$reason['code'], $reason['note']], static fn (?string $v): bool => $v !== null && $v !== ''));

            if ($parts !== []) {
                $metadataHeader[] = ['Reason', implode(' — ', $parts)];
            }
        }

        if ($profileLabel !== null && $profileLabel !== '') {
            $metadataHeader[] = ['Redaction Profile', $profileLabel];
        }

        $metadataHeader[] = ['Export Fingerprint', $fingerprint];

        return $metadataHeader;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>|null  $sanitizedFilters
     * @return list<list<scalar|null>>
     */
    private function buildMetadataHeader(
        AbstractTable $table,
        TableQueryState $state,
        Request $request,
        string $actorId,
        ?array $sanitizedFilters = null,
    ): array {
        $user = $request->user();
        $exportedBy = $user !== null
            ? (string) ($user->email ?? $user->name ?? $actorId)
            : $actorId;

        $activeFilters = [];

        if ($sanitizedFilters !== null) {
            $activeFilters = $sanitizedFilters;
        } else {
            foreach ($state->filters as $key => $value) {
                if ($value !== null && $value !== '' && $value !== []) {
                    $activeFilters[$key] = $value;
                }
            }
        }

        if ($state->search !== '') {
            $activeFilters['search'] = $state->search;
        }

        if ($state->tab !== null) {
            $activeFilters['tab'] = $state->tab;
        }

        $filterSummary = $activeFilters === []
            ? 'None'
            : json_encode($activeFilters, JSON_THROW_ON_ERROR);

        return [
            ['Report', Str::headline($table->name())],
            ['Exported By', $exportedBy],
            ['Exported At (UTC)', CarbonImmutable::now('UTC')->toIso8601ZuluString()],
            ['Filters', $filterSummary],
        ];
    }

    private function resolveGovernanceEvaluator(): ExportGovernanceEvaluator
    {
        if ($this->governance !== null) {
            return $this->governance;
        }

        $container = Container::getInstance();

        return $container->bound(ExportGovernanceEvaluator::class)
            ? $container->make(ExportGovernanceEvaluator::class)
            : new ExportGovernanceEvaluator;
    }

    private function resolveQuotaManager(): ExportQuotaManager
    {
        if ($this->quotaManager !== null) {
            return $this->quotaManager;
        }

        $container = Container::getInstance();

        return $container->bound(ExportQuotaManager::class)
            ? $container->make(ExportQuotaManager::class)
            : new ExportQuotaManager;
    }

    private function resolveApprovalManager(): ExportApprovalManager
    {
        if ($this->approvalManager !== null) {
            return $this->approvalManager;
        }

        $container = Container::getInstance();

        return $container->make(ExportApprovalManager::class);
    }

    private function resolveAuditLogger(): ExportAuditLogger
    {
        if ($this->auditLogger !== null) {
            return $this->auditLogger;
        }

        $container = Container::getInstance();

        return $container->bound(ExportAuditLogger::class)
            ? $container->make(ExportAuditLogger::class)
            : new ExportAuditLogger;
    }
}
