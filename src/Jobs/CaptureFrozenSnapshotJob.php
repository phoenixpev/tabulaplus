<?php

declare(strict_types=1);

namespace Tabula\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Container\Container;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Validation\ValidationException;
use Tabula\Events\FrozenSnapshotCaptureFailed;
use Tabula\Exceptions\FrozenSnapshotConflictException;
use Tabula\Exceptions\FrozenSnapshotLimitException;
use Tabula\FrozenSnapshots\Enums\FrozenSnapshotStatus;
use Tabula\FrozenSnapshots\FrozenSnapshotCaptureService;
use Tabula\FrozenSnapshots\FrozenSnapshotManager;
use Tabula\Query\TableExecutionContext;
use Tabula\Security\PolicyResolver;
use Tabula\Security\UnauthorizedMessageResolver;
use Throwable;

/**
 * Queued frozen snapshot capture job rehydrating table/tenancy context cleanly without mutating global Auth.
 */
final class CaptureFrozenSnapshotJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public function __construct(
        public readonly string $snapshotId,
        public readonly string $tableName,
        public readonly ?string $tenantScope,
        public readonly TableExecutionContext $executionContext,
        public readonly ?string $storeDriver = null,
        public readonly ?string $blobDriver = null,
    ) {}

    public function handle(
        FrozenSnapshotManager $manager,
        FrozenSnapshotCaptureService $captureService,
    ): void {
        $store = null;
        $blobs = null;
        $record = null;
        $periodLabel = '';
        $claimedOwnership = false;

        try {
            ['table' => $table, 'request' => $request, 'state' => $state, 'config' => $config] = $this->executionContext->rehydrate();

            $frozenConfig = $config->getFrozenSnapshotConfig();

            if ($frozenConfig === null || ! $frozenConfig->isEnabled()) {
                return;
            }

            $store = $manager->store($this->storeDriver ?? $frozenConfig->getStoreDriver());
            $blobs = $manager->blobs($this->blobDriver ?? $frozenConfig->getBlobDriver(), $frozenConfig->getDisk());

            $record = $store->find($this->snapshotId, $this->tableName, $this->tenantScope);

            if ($record === null || $record->status !== FrozenSnapshotStatus::Pending) {
                return;
            }

            $periodLabel = $record->periodLabel;

            if ($request->attributes->get('tabula.missing_serialized_models') === true) {
                throw UnauthorizedMessageResolver::exception($request, 'create frozen snapshots');
            }

            if ($this->executionContext->userId !== null && $request->user() === null) {
                throw UnauthorizedMessageResolver::exception($request, 'create frozen snapshots');
            }

            if (
                ! PolicyResolver::authorizeTable($table, $config, $request)
                || ! PolicyResolver::authorizeCreateFrozenSnapshot($frozenConfig, $table, $config, $request)
            ) {
                throw UnauthorizedMessageResolver::exception($request, 'create frozen snapshots');
            }

            $claimedOwnership = $store->markCapturing($record->id, $record->tableName, $record->tenantScope);

            if (! $claimedOwnership) {
                return;
            }

            $captureService->executeCaptureForRecord(
                table: $table,
                config: $config,
                frozenConfig: $frozenConfig,
                state: $state,
                request: $request,
                record: $record,
                store: $store,
                blobs: $blobs,
                persistAsNew: false,
            );
        } catch (Throwable $e) {
            $safeMessage = ($e instanceof FrozenSnapshotLimitException || $e instanceof ValidationException)
                ? $e->getMessage()
                : 'Frozen snapshot capture failed.';

            if ($claimedOwnership && $blobs !== null && $record !== null && ! ($e instanceof FrozenSnapshotConflictException)) {
                try {
                    $blobs->delete($record->storagePath);
                } catch (Throwable) {
                }
            }

            $markedFailed = false;

            if ($store !== null) {
                try {
                    $markedFailed = $store->markFailed($this->snapshotId, $this->tableName, $this->tenantScope, $safeMessage);
                } catch (Throwable) {
                }
            }

            $container = Container::getInstance();

            if ($markedFailed && $container->bound('events')) {
                try {
                    $container->make('events')->dispatch(new FrozenSnapshotCaptureFailed(
                        tableName: $this->tableName,
                        snapshotId: $this->snapshotId,
                        periodLabel: $periodLabel,
                        tenantScope: $this->tenantScope,
                        actorId: $this->executionContext->actorId,
                        errorMessage: $safeMessage,
                    ));
                } catch (Throwable) {
                }
            }
        } finally {
            $this->executionContext->finalizeTenancy();
        }
    }
}
