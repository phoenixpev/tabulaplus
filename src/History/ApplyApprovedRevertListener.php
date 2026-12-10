<?php

declare(strict_types=1);

namespace Tabula\History;

use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Approvals\ApprovalStatus;
use Tabula\Events\ApprovalChainCompleted;
use Tabula\History\DTO\ChangeHistoryActor;
use Tabula\TableContext;

/**
 * Executes queued FEAT-36 revert payloads when an associated FEAT-03 approval chain completes as approved.
 */
final class ApplyApprovedRevertListener
{
    public function __construct(
        private readonly ChangeHistoryRevertService $revertService,
    ) {}

    public function handle(ApprovalChainCompleted $event): void
    {
        if ($event->approvalRequest->status !== ApprovalStatus::Approved) {
            return;
        }

        $payload = $event->approvalRequest->meta['tabula_revert'] ?? null;

        if (! is_array($payload) || ! is_string($payload['table_class'] ?? null)) {
            return;
        }

        $tableClass = $payload['table_class'];

        if (! class_exists($tableClass) || ! is_subclass_of($tableClass, AbstractTable::class)) {
            return;
        }

        $container = Container::getInstance();
        $request = ChangeHistoryContext::activeRequest()
            ?? ($container->bound('request') && $container->make('request') instanceof Request
                ? $container->make('request')
                : null);

        $attrTable = $request?->attributes->get('tabula.table');

        /** @var AbstractTable<mixed> $table */
        $table = $attrTable instanceof $tableClass
            ? $attrTable
            : $container->make($tableClass);

        if ($request !== null && $attrTable !== $table) {
            $table = $table->withContext(TableContext::fromRequest($request));
        }

        $config = $table->resolveConfig();
        $history = $config->getChangeHistoryConfig();

        if ($history === null) {
            return;
        }

        $approverActor = $event->finalStep !== null
            ? new ChangeHistoryActor(
                type: $event->finalStep->actorType,
                id: $event->finalStep->actorId,
                label: $event->finalStep->actorLabel ?? 'System',
            )
            : null;

        $this->revertService->executeApprovedRevert(
            table: $table,
            config: $config,
            history: $history,
            model: $event->model,
            payload: $payload,
            approvalRequestId: $event->approvalRequest->id,
            approvalChainKey: $event->approvalRequest->chainKey,
            approverActor: $approverActor,
            request: $request,
        );
    }
}
