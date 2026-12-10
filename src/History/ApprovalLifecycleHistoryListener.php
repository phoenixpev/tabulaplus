<?php

declare(strict_types=1);

namespace Tabula\History;

use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Approvals\ApprovalRequestData;
use Tabula\Events\ApprovalBreakGlassUsed;
use Tabula\Events\ApprovalChainCompleted;
use Tabula\Events\ApprovalStageApproved;
use Tabula\Events\ApprovalStageRejected;
use Tabula\Events\ApprovalStageReturned;
use Tabula\History\DTO\FieldChange;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Support\ContainerConfig;
use Tabula\TableConfig;
use Throwable;

/**
 * Records FEAT-03 multi-stage approval decisions into change history when enabled on the target table.
 */
final class ApprovalLifecycleHistoryListener
{
    public function __construct(
        private readonly ChangeHistoryRecorder $recorder,
    ) {}

    public function onStageApproved(ApprovalStageApproved $event): void
    {
        // Final completion fires ApprovalChainCompleted immediately after this event.
        if ($event->stageCompleted && $event->nextStageKey === null) {
            return;
        }

        $this->recordApprovalEvent(
            model: $event->model,
            approvalRequest: $event->approvalRequest,
            decision: 'approve',
            stageKey: $event->step->stageKey,
            comment: $event->step->comment,
            actorId: $event->step->actorId,
            actorLabel: $event->step->actorLabel,
            statusChanged: false,
        );
    }

    public function onStageRejected(ApprovalStageRejected $event): void
    {
        $this->recordApprovalEvent(
            model: $event->model,
            approvalRequest: $event->approvalRequest,
            decision: 'reject',
            stageKey: $event->step->stageKey,
            comment: $event->step->comment,
            actorId: $event->step->actorId,
            actorLabel: $event->step->actorLabel,
            statusChanged: true,
        );
    }

    public function onStageReturned(ApprovalStageReturned $event): void
    {
        $this->recordApprovalEvent(
            model: $event->model,
            approvalRequest: $event->approvalRequest,
            decision: 'return',
            stageKey: $event->toStageKey,
            comment: $event->step->comment,
            actorId: $event->step->actorId,
            actorLabel: $event->step->actorLabel,
            statusChanged: true,
        );
    }

    public function onBreakGlassUsed(ApprovalBreakGlassUsed $event): void
    {
        if ($event->approvalRequest === null) {
            return;
        }

        $this->recordApprovalEvent(
            model: $event->model,
            approvalRequest: $event->approvalRequest,
            decision: 'break_glass',
            stageKey: $event->stageKey,
            comment: $event->reason,
            actor: $event->actor,
            statusChanged: false,
        );
    }

    public function onChainCompleted(ApprovalChainCompleted $event): void
    {
        // ApplyApprovedRevertListener handles reverts and records the richer revert_field / restore_snapshot entry.
        if (isset($event->approvalRequest->meta['tabula_revert']) && is_array($event->approvalRequest->meta['tabula_revert'])) {
            return;
        }

        $this->recordApprovalEvent(
            model: $event->model,
            approvalRequest: $event->approvalRequest,
            decision: 'completed',
            stageKey: $event->finalStep?->stageKey,
            comment: $event->finalStep?->comment,
            actorId: $event->finalStep?->actorId,
            actorLabel: $event->finalStep?->actorLabel,
            statusChanged: true,
        );
    }

    private function recordApprovalEvent(
        Model $model,
        ApprovalRequestData $approvalRequest,
        string $decision,
        ?string $stageKey,
        ?string $comment,
        ?string $actorId = null,
        ?string $actorLabel = null,
        mixed $actor = null,
        bool $statusChanged = false,
    ): void {
        $request = $this->resolveCurrentRequest();
        $resolved = $this->resolveTableAndHistoryConfig($model, $approvalRequest, $request);

        if ($resolved === null) {
            return;
        }

        [$tableName, $historyConfig, $statusColumn] = $resolved;

        if (! $historyConfig->shouldRecordTabulaWrites()) {
            return;
        }

        $changes = [];
        $recordedFields = [];

        if ($statusChanged) {
            $attr = $statusColumn ?? 'status';
            $previous = method_exists($model, 'getPrevious') ? $model->getPrevious() : [];

            if ($model->wasChanged($attr)) {
                $oldVal = null;

                if (array_key_exists($attr, $previous)) {
                    if ($model->hasCast($attr)) {
                        $prevModel = $model->newInstance();
                        $prevModel->setRawAttributes($previous, true);
                        $oldVal = $prevModel->getAttribute($attr);
                    } else {
                        $oldVal = $previous[$attr];
                    }
                }

                $newVal = $model->getAttribute($attr);
                $change = $this->recorder->buildFieldChange($attr, null, $oldVal, $newVal, $historyConfig);

                if ($change instanceof FieldChange) {
                    $changes[] = $change;
                    $recordedFields[] = $attr;
                }
            }
        }

        $meta = [
            'decision' => $decision,
            'stage_key' => $stageKey,
            'approval_status' => $approvalRequest->status->value,
        ];

        if ($approvalRequest->externalReferenceUrl !== null) {
            $meta['external_reference_url'] = $approvalRequest->externalReferenceUrl;
        }

        $resolvedActor = $actor;

        if ($resolvedActor === null && $actorId !== null) {
            $resolvedActor = $request?->user();
        }

        $entry = $this->recorder->recordDirectChanges(
            tableName: $tableName,
            model: $model,
            event: 'approval',
            changes: $changes,
            request: $request,
            historyConfig: $historyConfig,
            meta: $meta,
            reason: $comment,
            approvalRequestId: $approvalRequest->id,
            approvalChainKey: $approvalRequest->chainKey,
            explicitActor: $resolvedActor,
            explicitActorLabel: $actorLabel,
        );

        if ($entry !== null) {
            ChangeHistoryContext::markApprovalRecorded(
                request: $request,
                subjectType: $model->getMorphClass(),
                subjectId: (string) $model->getKey(),
                approvalRequestId: $approvalRequest->id,
                approvalChainKey: $approvalRequest->chainKey,
                fields: $recordedFields,
                revertApplied: false,
                entryId: $entry->id,
            );
        }
    }

    /**
     * @return array{0: string, 1: ChangeHistoryConfig, 2: ?string}|null
     */
    private function resolveTableAndHistoryConfig(
        Model $model,
        ApprovalRequestData $approvalRequest,
        ?Request $request,
    ): ?array {
        $attrTable = $request?->attributes->get('tabula.table');
        $attrConfig = $request?->attributes->get('tabula.config');

        if ($attrTable instanceof AbstractTable && $attrConfig instanceof TableConfig) {
            $hc = $attrConfig->getChangeHistoryConfig();

            if ($hc !== null) {
                return [$attrTable->name(), $hc, $this->findChainStatusColumn($attrTable, $hc, $approvalRequest->chainKey)];
            }

            return null;
        }

        $container = Container::getInstance();

        if ($container->bound(TableRouteRegistry::class)) {
            /** @var TableRouteRegistry $registry */
            $registry = $container->make(TableRouteRegistry::class);

            foreach ($registry->allTableClasses() as $tableClass) {
                try {
                    /** @var AbstractTable<mixed> $table */
                    $table = $container->make($tableClass);

                    if ($table->query()->getModel()::class === $model::class) {
                        $config = $table->resolveConfig();
                        $hc = $config->getChangeHistoryConfig();

                        if ($hc !== null) {
                            return [$table->name(), $hc, $this->findChainStatusColumn($table, $hc, $approvalRequest->chainKey)];
                        }
                    }
                } catch (Throwable) {
                    continue;
                }
            }
        }

        if (ContainerConfig::bool('tabula.change_history.enabled', false)
            && strtolower(trim(ContainerConfig::string('tabula.change_history.driver', 'null'))) !== 'null'
        ) {
            return ['*', ChangeHistoryConfig::fromContainerConfig(), 'status'];
        }

        return null;
    }

    private function findChainStatusColumn(AbstractTable $table, ChangeHistoryConfig $historyConfig, string $chainKey): ?string
    {
        $revertChain = $historyConfig->getRevertApprovalChain();

        if ($revertChain !== null && $revertChain->getKey() === $chainKey) {
            return $revertChain->getStatusColumn();
        }

        foreach ($table->approvalChains() as $chain) {
            if ($chain->getKey() === $chainKey) {
                return $chain->getStatusColumn();
            }
        }

        return 'status';
    }

    private function resolveCurrentRequest(): ?Request
    {
        $active = ChangeHistoryContext::activeRequest();

        if ($active !== null) {
            return $active;
        }

        $container = Container::getInstance();

        if ($container->bound('request')) {
            $req = $container->make('request');

            return $req instanceof Request ? $req : null;
        }

        return null;
    }
}
