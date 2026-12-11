<?php

declare(strict_types=1);

namespace Tabula\Exports\Governance;

use Carbon\CarbonImmutable;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionNamedType;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tabula\AbstractTable;
use Tabula\Contracts\ExportApprovalStore;
use Tabula\Enums\ExportApprovalStatus;
use Tabula\Events\TableExportApprovalRequested;
use Tabula\Events\TableExportApproved;
use Tabula\Events\TableExportRejected;
use Tabula\Exceptions\ExportApprovalConflictException;
use Tabula\Exceptions\ExportGovernanceException;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\ExportStatusManager;
use Tabula\Jobs\GenerateTableExportJob;
use Tabula\Query\TableExecutionContext;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\ActorResolver;
use Tabula\Security\UnauthorizedMessageResolver;
use Tabula\Support\AbstractDriverManager;
use Tabula\Support\ContainerConfig;
use Tabula\TableConfig;
use Tabula\TabulaManager;
use Throwable;

/**
 * Orchestrates export approval creation, separation-of-duties verification, atomic approve/reject, notifications, and expiration pruning.
 */
final class ExportApprovalManager extends AbstractDriverManager
{
    public function __construct(
        private readonly ExportStatusManager $statusManager,
        private readonly ExportQuotaManager $quotaManager,
        private readonly ExportAuditLogger $auditLogger,
        private readonly ExportGovernanceEvaluator $evaluator,
        private readonly ActorResolver $actorResolver,
        private readonly TableRouteRegistry $routeRegistry,
        ?TabulaManager $tabula = null,
    ) {
        parent::__construct($tabula);
    }

    public function store(?string $driver = null): ExportApprovalStore
    {
        $driverName = $driver ?? ContainerConfig::string('tabula.exports.governance.approval_store', 'cache');
        $tabula = $this->resolveTabulaManager();

        $custom = $this->resolveCustomExtension(
            $tabula->exportApprovalStoreExtensions(),
            $driverName,
            ExportApprovalStore::class,
            'export approval store',
        );

        if ($custom !== null) {
            return $custom;
        }

        return match ($driverName) {
            'cache' => new CacheExportApprovalStore(
                cacheStore: ContainerConfig::nullableString('tabula.exports.governance.approval_cache_store'),
            ),
            'database' => new DatabaseExportApprovalStore(
                connection: ContainerConfig::nullableString('tabula.exports.governance.approval_database_connection'),
                table: ContainerConfig::string('tabula.exports.governance.approval_table', 'tabula_export_approvals'),
            ),
            default => throw new InvalidArgumentException("Unsupported export approval store [{$driverName}]."),
        };
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $envelope
     */
    public function createPending(
        string $exportId,
        AbstractTable $table,
        TableConfig $tableConfig,
        ExportApprovalConfig $approvalConfig,
        ExportGovernanceConfig $governance,
        ExportAuditContext $auditContext,
        Request $request,
        array $envelope,
    ): ExportApprovalRecord {
        $ttlMinutes = $approvalConfig->resolveTtlMinutes();
        $now = CarbonImmutable::now('UTC');
        $expiresAt = $now->addMinutes($ttlMinutes);
        $graceTtlMinutes = $ttlMinutes + max(60, $this->statusManager->ttlMinutes());
        $graceExpiresAt = $now->addMinutes($graceTtlMinutes);

        $routeScope = $this->evaluator->resolveRouteScope($table);
        $parentScope = $this->evaluator->resolveParentScope($table);

        $record = new ExportApprovalRecord(
            exportId: $exportId,
            tableClass: $table::class,
            tableName: $table->name(),
            tenantScope: $auditContext->tenantScope,
            ownerId: $auditContext->actorId,
            status: ExportApprovalStatus::Pending,
            rowCount: $auditContext->rowCount,
            format: $auditContext->format,
            reasonCode: $auditContext->reasonCode,
            reasonNote: $auditContext->reasonNote,
            expiresAt: $expiresAt,
            envelope: $envelope,
            routeNamePrefix: $tableConfig->getRouteNamePrefix(),
            routeScope: $routeScope,
            parentScope: $parentScope,
        );

        $this->store()->put($record);

        $this->statusManager->put($exportId, [
            'export_id' => $exportId,
            'table_class' => $table::class,
            'table_name' => $table->name(),
            'route_scope' => $routeScope,
            'parent_scope' => $parentScope,
            'owner_id' => $auditContext->actorId,
            'tenant_scope' => $auditContext->tenantScope,
            'fingerprint' => $auditContext->fingerprint,
            'audit' => $auditContext->toArray(),
            'status' => ExportApprovalStatus::Pending->value,
            'format' => $auditContext->format,
            'processed_rows' => 0,
            'total_rows' => $auditContext->rowCount,
            'download_url' => null,
            'error' => null,
            'expires_at' => $graceExpiresAt->toIso8601ZuluString(),
            'approval' => [
                'status' => ExportApprovalStatus::Pending->value,
                'expires_at' => $expiresAt->toIso8601ZuluString(),
            ],
        ], $graceTtlMinutes);

        $this->auditLogger->record($auditContext, ExportApprovalStatus::Pending->value, $governance->getAuditStore());

        $approveUrl = $this->routeRegistry->exportApproveUrl($table, $tableConfig, $exportId);
        $rejectUrl = $this->routeRegistry->exportRejectUrl($table, $tableConfig, $exportId);

        $this->dispatchEvent(new TableExportApprovalRequested(
            tableClass: $table::class,
            tableName: $table->name(),
            exportId: $exportId,
            audit: $auditContext,
            expiresAt: $expiresAt->toIso8601ZuluString(),
            approveUrl: $approveUrl,
            rejectUrl: $rejectUrl,
            requester: $request->user(),
        ));

        $this->sendApproverNotifications($approvalConfig, $request, $record, $auditContext, $approveUrl, $rejectUrl);

        return $record;
    }

    /**
     * @param  AbstractTable<mixed>|null  $expectedTable
     */
    public function approve(
        string $exportId,
        Request $approverRequest,
        ?string $note = null,
        ?AbstractTable $expectedTable = null,
    ): ExportApprovalRecord {
        $record = $this->loadAuthorizedApprovalTarget($exportId, $approverRequest, $expectedTable, $table, $approvalConfig, $governance);
        $approverActorId = $this->actorResolver->resolve($approverRequest);

        if ($approvalConfig->disallowsSelfApproval() && $approverActorId === $record->ownerId) {
            throw new ExportGovernanceException(
                trans('tabula::tabula.errors.export_self_approval_forbidden'),
                'export_self_approval_forbidden',
                403,
            );
        }

        if ($record->status !== ExportApprovalStatus::Pending || $record->isExpired()) {
            if ($record->status === ExportApprovalStatus::Pending && $record->isExpired()) {
                $this->markExpired($exportId, $governance->getAuditStore());
            }

            throw new ExportApprovalConflictException;
        }

        $transitioned = $this->store()->transition($exportId, ExportApprovalStatus::Approved, $approverActorId, $note);

        if ($transitioned === null) {
            $latest = $this->store()->get($exportId);

            if ($latest !== null && $latest->status === ExportApprovalStatus::Pending && $latest->isExpired()) {
                $this->markExpired($exportId, $governance->getAuditStore());
            }

            throw new ExportApprovalConflictException;
        }

        $decidedAtIso = ($transitioned->decidedAt ?? CarbonImmutable::now('UTC'))->toIso8601ZuluString();

        $envelope = $transitioned->envelope;
        /** @var TableExecutionContext $executionContext */
        $executionContext = $envelope['execution_context'];
        /** @var ExportRedactionPlan|null $redactionPlan */
        $redactionPlan = $envelope['redaction_plan'] ?? null;
        /** @var ExportAuditContext|null $baseAudit */
        $baseAudit = $envelope['audit_context'] ?? null;

        $auditContext = ($baseAudit ?? ExportAuditContext::fromArray([]))->withApprovalDecision(
            approvalStatus: ExportApprovalStatus::Approved->value,
            approvedBy: $approverActorId,
            approvedAt: $decidedAtIso,
        );

        $this->statusManager->update($exportId, [
            'status' => 'pending',
            'audit' => $auditContext->toArray(),
            'approval' => [
                'status' => ExportApprovalStatus::Approved->value,
                'expires_at' => $transitioned->expiresAt->toIso8601ZuluString(),
                'decided_at' => $decidedAtIso,
            ],
        ]);

        $this->auditLogger->updateStatus($exportId, [
            'status' => 'pending',
            'approval_status' => ExportApprovalStatus::Approved->value,
            'approved_by' => $approverActorId,
            'approved_at' => $decidedAtIso,
        ], $governance->getAuditStore());

        $this->dispatchEvent(new TableExportApproved(
            tableClass: $transitioned->tableClass,
            tableName: $transitioned->tableName,
            exportId: $exportId,
            audit: $auditContext,
            approver: $approverRequest->user(),
            note: $note,
        ));

        $job = new GenerateTableExportJob(
            exportId: $exportId,
            executionContext: $executionContext,
            format: $transitioned->format,
            scope: (string) ($envelope['scope'] ?? 'filtered'),
            columnKeys: is_array($envelope['column_keys'] ?? null) ? $envelope['column_keys'] : [],
            rawIds: is_array($envelope['raw_ids'] ?? null) ? $envelope['raw_ids'] : [],
            excludedIds: is_array($envelope['excluded_ids'] ?? null) ? $envelope['excluded_ids'] : [],
            filename: (string) ($envelope['filename'] ?? 'export'),
            metadataHeader: is_array($envelope['metadata_header'] ?? null) ? $envelope['metadata_header'] : [],
            watermark: is_string($envelope['watermark'] ?? null) ? $envelope['watermark'] : null,
            password: is_string($envelope['password'] ?? null) ? $envelope['password'] : null,
            sanitizeFormulas: (bool) ($envelope['sanitize_formulas'] ?? true),
            chunkSize: (int) ($envelope['chunk_size'] ?? 1000),
            redactionPlan: $redactionPlan,
            auditContext: $auditContext,
            xlsxLayout: is_string($envelope['xlsx_layout'] ?? null) ? $envelope['xlsx_layout'] : null,
            formattingRules: is_array($envelope['formatting_rules'] ?? null) ? $envelope['formatting_rules'] : [],
        );

        if (is_string($envelope['queue_connection'] ?? null) && $envelope['queue_connection'] !== '') {
            $job->onConnection($envelope['queue_connection']);
        }

        if (is_string($envelope['queue'] ?? null) && $envelope['queue'] !== '') {
            $job->onQueue($envelope['queue']);
        }

        dispatch($job);

        $this->sendRequesterNotification($approvalConfig, $transitioned, $auditContext, $executionContext, $note);

        return $transitioned;
    }

    /**
     * @param  AbstractTable<mixed>|null  $expectedTable
     */
    public function reject(
        string $exportId,
        Request $approverRequest,
        ?string $reason = null,
        ?AbstractTable $expectedTable = null,
    ): ExportApprovalRecord {
        $record = $this->loadAuthorizedApprovalTarget($exportId, $approverRequest, $expectedTable, $table, $approvalConfig, $governance);

        $normalizedReason = $reason !== null && trim($reason) !== '' ? trim($reason) : null;

        if ($approvalConfig->requiresRejectionReason() && $normalizedReason === null) {
            throw ValidationException::withMessages([
                'reason' => ['A rejection reason is required.'],
            ]);
        }

        $approverActorId = $this->actorResolver->resolve($approverRequest);

        if ($approvalConfig->disallowsSelfApproval() && $approverActorId === $record->ownerId) {
            throw new ExportGovernanceException(
                trans('tabula::tabula.errors.export_self_approval_forbidden'),
                'export_self_approval_forbidden',
                403,
            );
        }

        if ($record->status !== ExportApprovalStatus::Pending || $record->isExpired()) {
            if ($record->status === ExportApprovalStatus::Pending && $record->isExpired()) {
                $this->markExpired($exportId, $governance->getAuditStore());
            }

            throw new ExportApprovalConflictException;
        }

        $transitioned = $this->store()->transition($exportId, ExportApprovalStatus::Rejected, $approverActorId, $normalizedReason);

        if ($transitioned === null) {
            $latest = $this->store()->get($exportId);

            if ($latest !== null && $latest->status === ExportApprovalStatus::Pending && $latest->isExpired()) {
                $this->markExpired($exportId, $governance->getAuditStore());
            }

            throw new ExportApprovalConflictException;
        }

        $this->quotaManager->release($exportId);

        $decidedAtIso = ($transitioned->decidedAt ?? CarbonImmutable::now('UTC'))->toIso8601ZuluString();
        $envelope = $transitioned->envelope;
        /** @var ExportAuditContext|null $baseAudit */
        $baseAudit = $envelope['audit_context'] ?? null;

        $auditContext = ($baseAudit ?? ExportAuditContext::fromArray([]))->withApprovalDecision(
            approvalStatus: ExportApprovalStatus::Rejected->value,
            approvedBy: $approverActorId,
            approvedAt: $decidedAtIso,
            rejectionReason: $normalizedReason,
        );

        $this->statusManager->update($exportId, [
            'status' => ExportApprovalStatus::Rejected->value,
            'audit' => $auditContext->toArray(),
            'approval' => [
                'status' => ExportApprovalStatus::Rejected->value,
                'expires_at' => $transitioned->expiresAt->toIso8601ZuluString(),
                'decided_at' => $decidedAtIso,
                'rejection_reason' => $normalizedReason,
            ],
        ]);

        $this->auditLogger->updateStatus($exportId, [
            'status' => ExportApprovalStatus::Rejected->value,
            'approval_status' => ExportApprovalStatus::Rejected->value,
            'approved_by' => $approverActorId,
            'approved_at' => $decidedAtIso,
            'rejection_reason' => $normalizedReason,
        ], $governance->getAuditStore());

        $this->dispatchEvent(new TableExportRejected(
            tableClass: $transitioned->tableClass,
            tableName: $transitioned->tableName,
            exportId: $exportId,
            audit: $auditContext,
            approver: $approverRequest->user(),
            reason: $normalizedReason,
        ));

        $executionContext = ($envelope['execution_context'] ?? null) instanceof TableExecutionContext
            ? $envelope['execution_context']
            : null;
        $this->sendRequesterNotification($approvalConfig, $transitioned, $auditContext, $executionContext, $normalizedReason);

        return $transitioned;
    }

    public function syncStatusIfExpired(string $exportId, ?string $auditStore = null): ?ExportApprovalRecord
    {
        $record = $this->store()->get($exportId);

        if ($record === null) {
            return null;
        }

        if ($record->status === ExportApprovalStatus::Pending && $record->isExpired()) {
            return $this->markExpired($exportId, $auditStore) ?? $record;
        }

        return $record;
    }

    public function markExpired(string $exportId, ?string $auditStore = null): ?ExportApprovalRecord
    {
        $transitioned = $this->store()->transition($exportId, ExportApprovalStatus::Expired, 'system');

        if ($transitioned === null) {
            return null;
        }

        $this->quotaManager->release($exportId);

        $decidedAtIso = ($transitioned->decidedAt ?? CarbonImmutable::now('UTC'))->toIso8601ZuluString();

        $this->statusManager->update($exportId, [
            'status' => ExportApprovalStatus::Expired->value,
            'approval' => [
                'status' => ExportApprovalStatus::Expired->value,
                'expires_at' => $transitioned->expiresAt->toIso8601ZuluString(),
                'decided_at' => $decidedAtIso,
            ],
        ]);

        $this->auditLogger->updateStatus($exportId, [
            'status' => ExportApprovalStatus::Expired->value,
            'approval_status' => ExportApprovalStatus::Expired->value,
        ], $auditStore);

        return $transitioned;
    }

    public function pruneExpired(): int
    {
        $expiredCount = 0;

        foreach (['cache', 'database'] as $driver) {
            try {
                $store = $this->store($driver);

                if (method_exists($store, 'overduePendingIds')) {
                    /** @var list<string> $overdueIds */
                    $overdueIds = $store->overduePendingIds();

                    foreach ($overdueIds as $exportId) {
                        $transitioned = $store->transition($exportId, ExportApprovalStatus::Expired, 'system');

                        if ($transitioned !== null) {
                            $this->quotaManager->release($exportId);
                            $decidedAtIso = ($transitioned->decidedAt ?? CarbonImmutable::now('UTC'))->toIso8601ZuluString();

                            $this->statusManager->update($exportId, [
                                'status' => ExportApprovalStatus::Expired->value,
                                'approval' => [
                                    'status' => ExportApprovalStatus::Expired->value,
                                    'expires_at' => $transitioned->expiresAt->toIso8601ZuluString(),
                                    'decided_at' => $decidedAtIso,
                                ],
                            ]);

                            $envelope = $transitioned->envelope;
                            $auditStore = null;

                            if (($envelope['audit_context'] ?? null) instanceof ExportAuditContext) {
                                $auditStore = $envelope['audit_context']->auditStore;
                            }

                            $this->auditLogger->updateStatus($exportId, [
                                'status' => ExportApprovalStatus::Expired->value,
                                'approval_status' => ExportApprovalStatus::Expired->value,
                            ], $auditStore);

                            $expiredCount++;
                        }
                    }
                }

                $expiredCount += $store->pruneExpired();
            } catch (Throwable) {
                // Optional database table or store may not exist.
            }
        }

        $configured = ContainerConfig::string('tabula.exports.governance.approval_store', 'cache');

        if (! in_array($configured, ['cache', 'database'], true)) {
            try {
                $expiredCount += $this->store($configured)->pruneExpired();
            } catch (Throwable) {
                // Ignore custom driver failures during pruning.
            }
        }

        return $expiredCount;
    }

    /**
     * @param  AbstractTable<mixed>|null  $expectedTable
     * @param  AbstractTable<mixed>|null  $resolvedTable
     */
    private function loadAuthorizedApprovalTarget(
        string $exportId,
        Request $approverRequest,
        ?AbstractTable $expectedTable,
        ?AbstractTable &$resolvedTable,
        ?ExportApprovalConfig &$approvalConfig,
        ?ExportGovernanceConfig &$governance,
    ): ExportApprovalRecord {
        if ($expectedTable !== null) {
            $exportConfig = $expectedTable->export();

            if (! $exportConfig instanceof ExportConfig) {
                throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
            }

            $governance = $this->evaluator->resolveConfig($exportConfig, $expectedTable);
            $approvalConfig = $governance?->getApproval();

            if ($governance === null || $approvalConfig === null) {
                throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
            }

            if (! $approvalConfig->isApproverAuthorized($approverRequest)) {
                throw new ExportGovernanceException(
                    UnauthorizedMessageResolver::resolve($approverRequest, 'manage export approvals'),
                    'export_governance_forbidden',
                    403,
                );
            }
        }

        $record = $this->store()->get($exportId);

        if ($record === null) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        if ($expectedTable !== null) {
            if (! $this->evaluator->matchesApprovalScope($record, $expectedTable, $approverRequest)) {
                throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
            }
        } else {
            $currentTenantScope = $this->evaluator->resolveTenantScope($approverRequest);

            if ($record->tenantScope !== $currentTenantScope) {
                throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
            }
        }

        if ($expectedTable === null) {
            /** @var AbstractTable<mixed> $table */
            $table = Container::getInstance()->make($record->tableClass);

            if ($record->routeNamePrefix !== null) {
                $table = $table->forRoutePrefix($record->routeNamePrefix);
            }

            $exportConfig = $table->export();

            if (! $exportConfig instanceof ExportConfig) {
                throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
            }

            $governance = $this->evaluator->resolveConfig($exportConfig, $table);
            $approvalConfig = $governance?->getApproval();

            if ($governance === null || $approvalConfig === null) {
                throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
            }

            if (! $approvalConfig->isApproverAuthorized($approverRequest)) {
                throw new ExportGovernanceException(
                    UnauthorizedMessageResolver::resolve($approverRequest, 'manage export approvals'),
                    'export_governance_forbidden',
                    403,
                );
            }

            $resolvedTable = $table;
        } else {
            $resolvedTable = $expectedTable;
        }

        return $record;
    }

    private function sendApproverNotifications(
        ExportApprovalConfig $approvalConfig,
        Request $request,
        ExportApprovalRecord $record,
        ExportAuditContext $auditContext,
        ?string $approveUrl,
        ?string $rejectUrl,
    ): void {
        $resolver = $approvalConfig->getApproverResolver();
        $notificationClass = $approvalConfig->getApproverNotificationClass();

        if ($resolver === null || $notificationClass === null || $notificationClass === '' || ! class_exists($notificationClass)) {
            return;
        }

        $approvers = $resolver($request, $record);

        if ($approvers === null || $approvers === []) {
            return;
        }

        $notification = $this->instantiateNotification(
            $notificationClass,
            $record,
            $auditContext,
            $approveUrl,
            $rejectUrl,
        );

        if ($notification !== null) {
            Notification::send($approvers, $notification);
        }
    }

    private function sendRequesterNotification(
        ExportApprovalConfig $approvalConfig,
        ExportApprovalRecord $record,
        ExportAuditContext $auditContext,
        ?TableExecutionContext $executionContext,
        ?string $decisionNote = null,
    ): void {
        $notificationClass = $approvalConfig->getRequesterNotificationClass();

        if ($notificationClass === null || $notificationClass === '' || ! class_exists($notificationClass)) {
            return;
        }

        $notification = $this->instantiateNotification(
            $notificationClass,
            $record,
            $auditContext,
            null,
            null,
            $decisionNote,
        );

        if ($notification === null) {
            return;
        }

        $requester = null;

        if (
            $executionContext !== null
            && $executionContext->userId !== null
            && $executionContext->userClass !== null
            && is_subclass_of($executionContext->userClass, Model::class)
        ) {
            $requester = ($executionContext->userClass)::find($executionContext->userId);
        }

        if ($requester !== null && method_exists($requester, 'notify')) {
            Notification::send($requester, $notification);

            return;
        }

        if (is_string($auditContext->actorIdentifier) && filter_var($auditContext->actorIdentifier, FILTER_VALIDATE_EMAIL) !== false) {
            Notification::route('mail', $auditContext->actorIdentifier)->notify($notification);
        }
    }

    private function instantiateNotification(
        string $notificationClass,
        ExportApprovalRecord $record,
        ExportAuditContext $audit,
        ?string $approveUrl,
        ?string $rejectUrl,
        ?string $decisionNote = null,
    ): ?object {
        $ref = new ReflectionClass($notificationClass);
        $constructor = $ref->getConstructor();

        if ($constructor === null) {
            return $ref->newInstance();
        }

        $args = [];

        foreach ($constructor->getParameters() as $param) {
            $name = $param->getName();
            $type = $param->getType();
            $typeName = $type instanceof ReflectionNamedType ? $type->getName() : null;

            if ($typeName === ExportApprovalRecord::class || in_array($name, ['record', 'approval', 'approvalRecord'], true)) {
                $args[$name] = $record;
            } elseif ($typeName === ExportAuditContext::class || in_array($name, ['audit', 'auditContext'], true)) {
                $args[$name] = $audit;
            } elseif ($name === 'exportId') {
                $args[$name] = $record->exportId;
            } elseif ($name === 'approveUrl') {
                $args[$name] = $approveUrl;
            } elseif ($name === 'rejectUrl') {
                $args[$name] = $rejectUrl;
            } elseif (in_array($name, ['note', 'reason', 'decisionNote'], true)) {
                $args[$name] = $decisionNote;
            } elseif ($name === 'status') {
                $args[$name] = $record->status->value;
            }
        }

        return Container::getInstance()->make($notificationClass, $args);
    }

    private function dispatchEvent(object $event): void
    {
        $container = Container::getInstance();

        if ($container->bound('events')) {
            $container->make('events')->dispatch($event);
        }
    }
}
