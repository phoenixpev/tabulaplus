<?php

declare(strict_types=1);

namespace Tabula\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Container\Container;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tabula\AbstractTable;
use Tabula\Events\FrozenSnapshotDeleted;
use Tabula\Events\FrozenSnapshotSignedOff;
use Tabula\Events\FrozenSnapshotViewed;
use Tabula\Exceptions\FrozenSnapshotConflictException;
use Tabula\Exceptions\FrozenSnapshotIntegrityException;
use Tabula\FrozenSnapshots\DTO\FrozenSnapshotRecord;
use Tabula\FrozenSnapshots\DTO\FrozenSnapshotSignOff;
use Tabula\FrozenSnapshots\DTO\FrozenSnapshotVerificationResult;
use Tabula\FrozenSnapshots\Enums\FrozenSnapshotIntegrityStatus;
use Tabula\FrozenSnapshots\Enums\FrozenSnapshotStatus;
use Tabula\FrozenSnapshots\FrozenSnapshotCaptureService;
use Tabula\FrozenSnapshots\FrozenSnapshotConfig;
use Tabula\FrozenSnapshots\FrozenSnapshotDiffService;
use Tabula\FrozenSnapshots\FrozenSnapshotExporter;
use Tabula\FrozenSnapshots\FrozenSnapshotManager;
use Tabula\FrozenSnapshots\FrozenSnapshotReader;
use Tabula\FrozenSnapshots\FrozenSnapshotSigner;
use Tabula\Http\Concerns\InteractsWithTableRequests;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\ActorResolver;
use Tabula\Security\PolicyResolver;
use Tabula\Security\UnauthorizedMessageResolver;
use Tabula\Support\ContainerConfig;
use Tabula\TableConfig;
use Throwable;

/**
 * REST endpoints for listing, capturing, viewing, polling, signing off, exporting, diffing, and deleting frozen snapshots.
 */
final class TableFrozenSnapshotController
{
    use InteractsWithTableRequests;

    public function __construct(
        private readonly TableRouteRegistry $registry,
        private readonly FrozenSnapshotManager $manager,
        private readonly FrozenSnapshotSigner $signer,
        private readonly FrozenSnapshotCaptureService $captureService,
        private readonly FrozenSnapshotReader $reader,
        private readonly FrozenSnapshotExporter $exporter,
        private readonly FrozenSnapshotDiffService $diffService,
        private readonly ActorResolver $actorResolver,
    ) {}

    public function index(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleIndexForTable($table, $request),
        );
    }

    public function store(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleStoreForTable($table, $request),
        );
    }

    public function show(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleShowForTable($table, $request),
        );
    }

    public function status(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleStatusForTable($table, $request),
        );
    }

    public function signOff(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleSignOffForTable($table, $request),
        );
    }

    public function export(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): Response => $this->handleExportForTable($table, $request),
        );
    }

    public function diff(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleDiffForTable($table, $request),
        );
    }

    public function destroy(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized(
            $request,
            fn (AbstractTable $table): JsonResponse => $this->handleDestroyForTable($table, $request),
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleIndexForTable(AbstractTable $table, Request $request): JsonResponse
    {
        [$config, $frozenConfig] = $this->resolveEnabledConfig($table);

        if (! PolicyResolver::authorizeViewFrozenSnapshot($frozenConfig, $table, $config, $request)) {
            throw UnauthorizedMessageResolver::exception($request, 'view frozen snapshots');
        }

        $validated = $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'status' => ['nullable', 'string', Rule::in(array_column(FrozenSnapshotStatus::cases(), 'value'))],
            'search' => ['nullable', 'string', 'max:200'],
        ]);

        $page = max(1, (int) ($validated['page'] ?? 1));
        $perPage = max(1, min(100, (int) ($validated['per_page'] ?? 20)));
        $tenantScope = $this->manager->resolveTenantScope($request);
        $scopeFingerprint = $this->manager->resolveScopeFingerprint($table);

        $store = $this->manager->store($frozenConfig->getStoreDriver());
        $list = $store->list(
            tableName: $table->name(),
            tenantScope: $tenantScope,
            filters: [
                'status' => $validated['status'] ?? null,
                'search' => $validated['search'] ?? null,
                'scope_fingerprint' => $scopeFingerprint,
            ],
            page: $page,
            perPage: $perPage,
        );

        $actorId = $this->actorResolver->resolve($request);
        $baseCanSignOff = PolicyResolver::authorizeSignOffFrozenSnapshot($frozenConfig, $table, $config, $request);
        $baseCanDelete = PolicyResolver::authorizeDeleteFrozenSnapshot($frozenConfig, $table, $config, $request);
        $now = CarbonImmutable::now('UTC');

        $data = [];

        foreach ($list->items as $record) {
            [$canSignOff, $canDelete] = $this->resolveRecordPermissions(
                $table,
                $config,
                $frozenConfig,
                $record,
                $request,
                $actorId,
                $baseCanSignOff,
                $baseCanDelete,
            );
            $data[] = $record->toSummaryArray($canSignOff, $canDelete, includeQueryState: false, now: $now);
        }

        return response()->json([
            'data' => $data,
            'meta' => $list->toMetaArray(),
        ]);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleStoreForTable(AbstractTable $table, Request $request): JsonResponse
    {
        [$config, $frozenConfig] = $this->resolveEnabledConfig($table);

        if (! PolicyResolver::authorizeCreateFrozenSnapshot($frozenConfig, $table, $config, $request)) {
            throw UnauthorizedMessageResolver::exception($request, 'create frozen snapshots');
        }

        $validated = $request->validate([
            'period_label' => $frozenConfig->requiresPeriodLabel()
                ? ['required', 'string', 'max:160']
                : ['nullable', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:2000'],
            'retention_days' => ['nullable', 'integer', 'min:0'],
            'state' => ['nullable', 'array'],
        ]);

        $result = $this->captureService->capture($table, $config, $frozenConfig, $request, $validated);

        if ($result['queued']) {
            $snapshot = $result['snapshot'];
            $statusUrl = $this->registry->frozenSnapshotStatusUrl($table, $config, $snapshot->id);

            return response()->json([
                'snapshot_id' => $snapshot->id,
                'status' => $snapshot->status->value,
                'status_url' => $statusUrl,
                'poll_interval_ms' => 1500,
            ], 202);
        }

        $snapshot = $result['snapshot'];
        $actorId = $this->actorResolver->resolve($request);
        $baseCanSignOff = PolicyResolver::authorizeSignOffFrozenSnapshot($frozenConfig, $table, $config, $request);
        $baseCanDelete = PolicyResolver::authorizeDeleteFrozenSnapshot($frozenConfig, $table, $config, $request);
        [$canSignOff, $canDelete] = $this->resolveRecordPermissions(
            $table,
            $config,
            $frozenConfig,
            $snapshot,
            $request,
            $actorId,
            $baseCanSignOff,
            $baseCanDelete,
        );

        return response()->json([
            'snapshot' => $snapshot->toSummaryArray($canSignOff, $canDelete),
            'integrity' => $result['integrity']->toArray(),
        ], 201);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleShowForTable(AbstractTable $table, Request $request): JsonResponse
    {
        [$config, $frozenConfig] = $this->resolveEnabledConfig($table);

        if (! PolicyResolver::authorizeViewFrozenSnapshot($frozenConfig, $table, $config, $request)) {
            throw UnauthorizedMessageResolver::exception($request, 'view frozen snapshots');
        }

        $record = $this->findScopedSnapshot($table, $frozenConfig, $request);

        if (! PolicyResolver::authorizeViewFrozenSnapshot($frozenConfig, $table, $config, $request, $record)) {
            throw UnauthorizedMessageResolver::exception($request, 'view frozen snapshots');
        }

        $validated = $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
            'search' => ['nullable', 'string', 'max:200'],
            'sort' => ['nullable'],
        ]);

        $actorId = $this->actorResolver->resolve($request);
        $baseCanSignOff = PolicyResolver::authorizeSignOffFrozenSnapshot($frozenConfig, $table, $config, $request);
        $baseCanDelete = PolicyResolver::authorizeDeleteFrozenSnapshot($frozenConfig, $table, $config, $request);
        [$canSignOff, $canDelete] = $this->resolveRecordPermissions(
            $table,
            $config,
            $frozenConfig,
            $record,
            $request,
            $actorId,
            $baseCanSignOff,
            $baseCanDelete,
        );

        $payload = $this->reader->read(
            table: $table,
            config: $config,
            frozenConfig: $frozenConfig,
            record: $record,
            request: $request,
            query: $validated,
            canSignOff: $canSignOff,
            canDelete: $canDelete,
        );

        $this->dispatchEvent(new FrozenSnapshotViewed(
            tableName: $record->tableName,
            snapshotId: $record->id,
            tenantScope: $record->tenantScope,
            actorId: $actorId,
            integrityStatus: (string) ($payload['integrity']['status'] ?? 'unverifiable'),
        ));

        return response()->json($payload);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleStatusForTable(AbstractTable $table, Request $request): JsonResponse
    {
        [$config, $frozenConfig] = $this->resolveEnabledConfig($table);

        if (! PolicyResolver::authorizeViewFrozenSnapshot($frozenConfig, $table, $config, $request)) {
            throw UnauthorizedMessageResolver::exception($request, 'view frozen snapshots');
        }

        $record = $this->findScopedSnapshot($table, $frozenConfig, $request);

        if (! PolicyResolver::authorizeViewFrozenSnapshot($frozenConfig, $table, $config, $request, $record)) {
            throw UnauthorizedMessageResolver::exception($request, 'view frozen snapshots');
        }

        $summary = null;

        if ($record->status->isReadyForRead()) {
            $actorId = $this->actorResolver->resolve($request);
            $baseCanSignOff = PolicyResolver::authorizeSignOffFrozenSnapshot($frozenConfig, $table, $config, $request);
            $baseCanDelete = PolicyResolver::authorizeDeleteFrozenSnapshot($frozenConfig, $table, $config, $request);
            [$canSignOff, $canDelete] = $this->resolveRecordPermissions(
                $table,
                $config,
                $frozenConfig,
                $record,
                $request,
                $actorId,
                $baseCanSignOff,
                $baseCanDelete,
            );
            $summary = $record->toSummaryArray($canSignOff, $canDelete);
        }

        return response()->json([
            'snapshot_id' => $record->id,
            'status' => $record->status->value,
            'row_count' => $record->rowCount,
            'error_message' => $record->errorMessage,
            'snapshot' => $summary,
        ]);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleSignOffForTable(AbstractTable $table, Request $request): JsonResponse
    {
        [$config, $frozenConfig] = $this->resolveEnabledConfig($table);

        if (! PolicyResolver::authorizeSignOffFrozenSnapshot($frozenConfig, $table, $config, $request)) {
            throw UnauthorizedMessageResolver::exception($request, 'sign off frozen snapshots');
        }

        $record = $this->findScopedSnapshot($table, $frozenConfig, $request);

        if (! PolicyResolver::authorizeSignOffFrozenSnapshot($frozenConfig, $table, $config, $request, $record)) {
            throw UnauthorizedMessageResolver::exception($request, 'sign off frozen snapshots');
        }

        if (! $record->status->isSignable()) {
            throw FrozenSnapshotConflictException::notReady($record->status);
        }

        if ($record->status === FrozenSnapshotStatus::SignedOff && ! $frozenConfig->allowsAdditionalSignOffs()) {
            throw FrozenSnapshotConflictException::signOffClosed();
        }

        $allowedRoles = $frozenConfig->getAllowedSignOffRolesForQuorum();
        $requireRole = $frozenConfig->requiresDistinctSignOffRoles() && $allowedRoles !== [];
        $roleRules = ['string', 'max:64'];

        if ($allowedRoles !== []) {
            $roleRules[] = Rule::in($allowedRoles);
        }

        $validated = $request->validate([
            'sign_off_role' => array_merge([$requireRole ? 'required' : 'nullable'], $roleRules),
            'attestation_note' => $frozenConfig->requiresAttestationNote()
                ? ['required', 'string', 'max:2000']
                : ['nullable', 'string', 'max:2000'],
            'break_glass' => ['nullable', 'boolean'],
            'break_glass_reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $blobs = $this->manager->blobsForConfig($frozenConfig);
        $integrity = $this->signer->verify($record, $blobs, verifyRowStream: true, request: $request);

        if ($integrity->status !== FrozenSnapshotIntegrityStatus::Verified) {
            throw FrozenSnapshotIntegrityException::fromVerification($integrity);
        }

        $actorId = $this->actorResolver->resolve($request);
        $signOffRole = is_string($validated['sign_off_role'] ?? null) && trim($validated['sign_off_role']) !== ''
            ? trim($validated['sign_off_role'])
            : null;
        $rawNote = $validated['attestation_note'] ?? null;
        $attestationNote = is_string($rawNote) && trim($rawNote) !== '' ? trim($rawNote) : null;

        $user = $request->user();
        $signerType = $user instanceof Model ? $user->getMorphClass() : ($user !== null ? $user::class : null);
        $signerName = $this->resolveSignerName($user, $actorId);
        $expectedScopeFp = $this->manager->resolveScopeFingerprint($table);

        /** @var FrozenSnapshotVerificationResult $resolvedIntegrity */
        $resolvedIntegrity = $integrity;
        /** @var FrozenSnapshotSignOff|null $recordedSignOff */
        $recordedSignOff = null;

        $buildAndValidateSignOff = function (FrozenSnapshotRecord $lockedRecord) use (
            $table,
            $config,
            $frozenConfig,
            $request,
            $blobs,
            $actorId,
            $signOffRole,
            $attestationNote,
            $signerType,
            $signerName,
            $validated,
            $expectedScopeFp,
            &$resolvedIntegrity,
            &$recordedSignOff,
        ): array {
            if ($lockedRecord->scopeFingerprint !== $expectedScopeFp) {
                throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
            }

            if (! PolicyResolver::authorizeSignOffFrozenSnapshot($frozenConfig, $table, $config, $request, $lockedRecord)) {
                throw UnauthorizedMessageResolver::exception($request, 'sign off frozen snapshots');
            }

            if (! $lockedRecord->status->isSignable()) {
                throw FrozenSnapshotConflictException::notReady($lockedRecord->status);
            }

            if ($lockedRecord->status === FrozenSnapshotStatus::SignedOff && ! $frozenConfig->allowsAdditionalSignOffs()) {
                throw FrozenSnapshotConflictException::signOffClosed();
            }

            $lockedIntegrity = $this->signer->verify($lockedRecord, $blobs, verifyRowStream: true, request: $request);

            if ($lockedIntegrity->status !== FrozenSnapshotIntegrityStatus::Verified) {
                throw FrozenSnapshotIntegrityException::fromVerification($lockedIntegrity);
            }

            foreach ($lockedRecord->signOffs as $existingSignOff) {
                if ($existingSignOff->signerId === $actorId) {
                    throw FrozenSnapshotConflictException::duplicateSignOff();
                }

                if ($frozenConfig->requiresDistinctSignOffRoles() && $signOffRole !== null && $existingSignOff->signOffRole === $signOffRole) {
                    throw FrozenSnapshotConflictException::duplicateSignOffRole($signOffRole);
                }
            }

            $this->enforceMakerCheckerOnSignOff($lockedRecord, $frozenConfig, $request, $actorId, $validated);

            $previousSignature = $lockedRecord->signOffs !== []
                ? $lockedRecord->signOffs[count($lockedRecord->signOffs) - 1]->attestationSignature
                : null;

            $signOff = $this->signer->signAttestation(
                record: $lockedRecord,
                signOffId: (string) Str::ulid(),
                signerId: $actorId,
                signerType: $signerType,
                signerName: $signerName,
                signOffRole: $signOffRole,
                attestationNote: $attestationNote,
                signedAt: CarbonImmutable::now('UTC')->startOfSecond(),
                previousSignature: $previousSignature,
            );

            $resolvedIntegrity = $lockedIntegrity;
            $recordedSignOff = $signOff;

            return [
                'sign_off' => $signOff,
                'distinct_roles' => $frozenConfig->requiresDistinctSignOffRoles(),
                'allow_additional_sign_offs' => $frozenConfig->allowsAdditionalSignOffs(),
            ];
        };

        $store = $this->manager->store($frozenConfig->getStoreDriver());

        if (method_exists($store, 'recordSignOff')) {
            $updated = $store->recordSignOff(
                id: $record->id,
                tableName: $record->tableName,
                tenantScope: $record->tenantScope,
                callback: $buildAndValidateSignOff,
            );

            if (! $updated instanceof FrozenSnapshotRecord) {
                throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
            }
        } else {
            $built = $buildAndValidateSignOff($record);
            $signOff = $built['sign_off'];
            $newCount = count($record->signOffs) + 1;
            $nextStatus = $newCount >= $record->requiredSignOffs
                ? FrozenSnapshotStatus::SignedOff
                : FrozenSnapshotStatus::PartiallySigned;

            $updated = $store->appendSignOff(
                id: $record->id,
                tableName: $record->tableName,
                tenantScope: $record->tenantScope,
                signOff: $signOff,
                nextStatus: $nextStatus,
            );
        }

        $hook = $frozenConfig->getSignOffApprovalHook();

        if ($hook !== null && $recordedSignOff instanceof FrozenSnapshotSignOff) {
            $hook($updated, $recordedSignOff, $request);
        }

        $this->dispatchEvent(new FrozenSnapshotSignedOff(
            tableName: $updated->tableName,
            snapshotId: $updated->id,
            periodLabel: $updated->periodLabel,
            tenantScope: $updated->tenantScope,
            signerId: $actorId,
            signOffRole: $signOffRole,
            status: $updated->status->value,
            signOffCount: count($updated->signOffs),
            requiredSignOffs: $updated->requiredSignOffs,
        ));

        $baseCanDelete = PolicyResolver::authorizeDeleteFrozenSnapshot($frozenConfig, $table, $config, $request);
        [$canSignOff, $canDelete] = $this->resolveRecordPermissions(
            $table,
            $config,
            $frozenConfig,
            $updated,
            $request,
            $actorId,
            true,
            $baseCanDelete,
        );

        return response()->json([
            'snapshot' => $updated->toSummaryArray($canSignOff, $canDelete),
            'integrity' => $resolvedIntegrity->toArray(),
        ]);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleExportForTable(AbstractTable $table, Request $request): Response
    {
        [$config, $frozenConfig] = $this->resolveEnabledConfig($table);

        if (! $frozenConfig->allowsExport()) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        if (! PolicyResolver::authorizeViewFrozenSnapshot($frozenConfig, $table, $config, $request)) {
            throw UnauthorizedMessageResolver::exception($request, 'view frozen snapshots');
        }

        $record = $this->findScopedSnapshot($table, $frozenConfig, $request);

        if (! PolicyResolver::authorizeViewFrozenSnapshot($frozenConfig, $table, $config, $request, $record)) {
            throw UnauthorizedMessageResolver::exception($request, 'view frozen snapshots');
        }

        $validated = $request->validate([
            'format' => ['required', 'string', Rule::in($frozenConfig->getExportFormats())],
        ]);

        return $this->exporter->export(
            table: $table,
            config: $config,
            frozenConfig: $frozenConfig,
            record: $record,
            request: $request,
            format: (string) $validated['format'],
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleDiffForTable(AbstractTable $table, Request $request): JsonResponse
    {
        [$config, $frozenConfig] = $this->resolveEnabledConfig($table);

        if (! $frozenConfig->allowsLiveDiff()) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        if (! PolicyResolver::authorizeViewFrozenSnapshot($frozenConfig, $table, $config, $request)) {
            throw UnauthorizedMessageResolver::exception($request, 'view frozen snapshots');
        }

        $record = $this->findScopedSnapshot($table, $frozenConfig, $request);

        if (! PolicyResolver::authorizeViewFrozenSnapshot($frozenConfig, $table, $config, $request, $record)) {
            throw UnauthorizedMessageResolver::exception($request, 'view frozen snapshots');
        }

        $validated = $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
            'filter' => ['nullable', 'string', Rule::in(['all', 'modified', 'added', 'removed'])],
        ]);

        $diff = $this->diffService->diff($table, $config, $frozenConfig, $record, $request, $validated);

        return response()->json($diff->toArray());
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleDestroyForTable(AbstractTable $table, Request $request): JsonResponse
    {
        [$config, $frozenConfig] = $this->resolveEnabledConfig($table);

        if (! PolicyResolver::authorizeDeleteFrozenSnapshot($frozenConfig, $table, $config, $request)) {
            throw UnauthorizedMessageResolver::exception($request, 'delete frozen snapshots');
        }

        $record = $this->findScopedSnapshot($table, $frozenConfig, $request);

        if (! PolicyResolver::authorizeDeleteFrozenSnapshot($frozenConfig, $table, $config, $request, $record)) {
            throw UnauthorizedMessageResolver::exception($request, 'delete frozen snapshots');
        }

        $store = $this->manager->store($frozenConfig->getStoreDriver());
        $deleted = $store->delete($record->id, $table->name(), $record->tenantScope);

        if ($deleted) {
            try {
                $this->manager->blobsForConfig($frozenConfig)->delete($record->storagePath);
            } catch (Throwable) {
            }

            $this->dispatchEvent(new FrozenSnapshotDeleted(
                tableName: $record->tableName,
                snapshotId: $record->id,
                tenantScope: $record->tenantScope,
                actorId: $this->actorResolver->resolve($request),
            ));
        }

        return response()->json([
            'deleted' => $deleted,
            'id' => $record->id,
        ]);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array{0: TableConfig, 1: FrozenSnapshotConfig}
     */
    private function resolveEnabledConfig(AbstractTable $table): array
    {
        $config = $table->resolveConfig();
        $frozenConfig = $config->getFrozenSnapshotConfig();

        if ($frozenConfig === null || ! $frozenConfig->isEnabled()) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        return [$config, $frozenConfig];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function findScopedSnapshot(
        AbstractTable $table,
        FrozenSnapshotConfig $frozenConfig,
        Request $request,
    ): FrozenSnapshotRecord {
        $snapshotId = (string) ($request->route('snapshotId') ?? '');

        if ($snapshotId === '') {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        $tenantScope = $this->manager->resolveTenantScope($request);
        $store = $this->manager->store($frozenConfig->getStoreDriver());
        $record = $store->find($snapshotId, $table->name(), $tenantScope);
        $expectedScopeFp = $this->manager->resolveScopeFingerprint($table);

        if ($record === null || $record->scopeFingerprint !== $expectedScopeFp) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        return $record;
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function enforceMakerCheckerOnSignOff(
        FrozenSnapshotRecord $record,
        FrozenSnapshotConfig $frozenConfig,
        Request $request,
        string $actorId,
        array $validated,
    ): void {
        $guard = $frozenConfig->getMakerChecker();

        if ($guard !== null) {
            $subject = [
                'id' => $record->id,
                'created_by' => $record->createdById,
                'created_by_type' => $record->createdByType,
                'created_by_actor_id' => $record->createdByActorId,
                'snapshot' => $record,
            ];
            $extraMakers = [];

            if ($record->createdById !== null) {
                $extraMakers[] = [
                    'column' => 'created_by',
                    'id' => $record->createdById,
                    'type' => $record->createdByType,
                ];
            }

            $mcResult = $guard->evaluate($request, $subject, $extraMakers);

            if (! $mcResult->allowed) {
                if (! $mcResult->canBreakGlass) {
                    throw FrozenSnapshotConflictException::makerCheckerViolation($mcResult->reason);
                }

                try {
                    $guard->enforceOrConsumeBreakGlass([
                        'break_glass' => $validated['break_glass'] ?? false,
                        'break_glass_reason' => $validated['break_glass_reason'] ?? null,
                    ], $mcResult);
                } catch (ValidationException $e) {
                    throw $e;
                } catch (Throwable) {
                    throw FrozenSnapshotConflictException::makerCheckerViolation($mcResult->reason);
                }

                return;
            }
        }

        if ($frozenConfig->disallowsCreatorSignOff() && $this->isCreator($record, $request, $actorId)) {
            throw FrozenSnapshotConflictException::makerCheckerViolation();
        }
    }

    private function isCreator(FrozenSnapshotRecord $record, Request $request, string $actorId): bool
    {
        $user = $request->user();

        if ($record->createdById !== null && $user !== null) {
            $authId = $user->getAuthIdentifier();

            if (is_scalar($authId) && (string) $authId === $record->createdById) {
                if ($record->createdByType === null) {
                    return true;
                }

                $userType = $user instanceof Model ? $user->getMorphClass() : $user::class;

                if ($userType === $record->createdByType) {
                    return true;
                }
            }
        }

        return $record->createdByActorId !== null && hash_equals($record->createdByActorId, $actorId);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array{0: bool, 1: bool}
     */
    private function resolveRecordPermissions(
        AbstractTable $table,
        TableConfig $config,
        FrozenSnapshotConfig $frozenConfig,
        FrozenSnapshotRecord $record,
        Request $request,
        string $actorId,
        bool $baseCanSignOff,
        bool $baseCanDelete,
    ): array {
        $canDelete = $baseCanDelete
            && ! $record->isLocked()
            && PolicyResolver::authorizeDeleteFrozenSnapshot($frozenConfig, $table, $config, $request, $record);

        $canSignOff = $baseCanSignOff && $record->status->isSignable();

        if ($canSignOff && $record->status === FrozenSnapshotStatus::SignedOff && ! $frozenConfig->allowsAdditionalSignOffs()) {
            $canSignOff = false;
        }

        if ($canSignOff) {
            foreach ($record->signOffs as $existing) {
                if ($existing->signerId === $actorId) {
                    $canSignOff = false;

                    break;
                }
            }
        }

        if ($canSignOff && $frozenConfig->disallowsCreatorSignOff() && $this->isCreator($record, $request, $actorId)) {
            $canSignOff = false;
        }

        if ($canSignOff && $frozenConfig->getMakerChecker() !== null) {
            $guard = $frozenConfig->getMakerChecker();
            $mcResult = $guard->evaluate($request, [
                'id' => $record->id,
                'created_by' => $record->createdById,
                'created_by_type' => $record->createdByType,
                'created_by_actor_id' => $record->createdByActorId,
                'snapshot' => $record,
            ]);

            if (! $mcResult->allowed && ! $mcResult->canBreakGlass) {
                $canSignOff = false;
            }
        }

        if ($canSignOff) {
            $canSignOff = PolicyResolver::authorizeSignOffFrozenSnapshot($frozenConfig, $table, $config, $request, $record);
        }

        return [$canSignOff, $canDelete];
    }

    private function resolveSignerName(mixed $user, string $fallbackActorId): string
    {
        if ($user !== null) {
            foreach (['name', 'full_name', 'email'] as $attr) {
                $val = data_get($user, $attr);

                if (is_string($val) && trim($val) !== '') {
                    return mb_substr(trim($val), 0, 160);
                }
            }
        }

        return $fallbackActorId;
    }

    private function dispatchEvent(object $event): void
    {
        if (! ContainerConfig::bool('tabula.observability.events', true)) {
            return;
        }

        $container = Container::getInstance();

        if ($container->bound('events')) {
            try {
                $container->make('events')->dispatch($event);
            } catch (Throwable) {
            }
        }
    }
}
