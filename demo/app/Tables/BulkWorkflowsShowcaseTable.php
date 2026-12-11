<?php

declare(strict_types=1);

namespace App\Tables;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Jobs\DemoAuditOrderJob;
use App\Mail\DemoOrderSummaryMail;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\Tag;
use App\Models\User;
use App\Notifications\DemoOrderNotice;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Tabula\Actions\ActionContext;
use Tabula\Actions\ActionField;
use Tabula\Actions\ActionGroup;
use Tabula\Actions\ActionResult;
use Tabula\Actions\ApprovalAction;
use Tabula\Actions\BulkEditAction;
use Tabula\Actions\BulkEditField;
use Tabula\Actions\DeleteAction;
use Tabula\Actions\ExportSelectedAction;
use Tabula\Actions\ForceDeleteAction;
use Tabula\Actions\FunctionAction;
use Tabula\Actions\JobAction;
use Tabula\Actions\MailAction;
use Tabula\Actions\NotificationAction;
use Tabula\Actions\PipelineAction;
use Tabula\Actions\RelationAction;
use Tabula\Actions\RestoreAction;
use Tabula\Actions\SelectionConfig;
use Tabula\Actions\WebhookAction;
use Tabula\Columns\BadgeColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\BadgeCell;
use Tabula\Enums\ExecutionMode;
use Tabula\Enums\NullsPosition;
use Tabula\Exports\ExportConfig;
use Tabula\Filters\SelectFilter;
use Tabula\Filters\TrashedFilter;
use Tabula\Summaries\Sum;
use Tabula\TableConfig;

/**
 * Showcase table demonstrating cohort-locked bulk selection, cross-page selection summaries,
 * queued bulk actions, BulkEdit, ExportSelected, and built-in workflow presets.
 */
final class BulkWorkflowsShowcaseTable extends AbstractDemoOrderTable
{
    public const SESSION_COHORT_KEY = 'tabula_demo.actions.cohort_mode';

    public function resolveCohortMode(?Request $request = null): string
    {
        $resolvedRequest = $request ?? $this->resolveCurrentRequest();
        $raw = $resolvedRequest?->query('cohort');

        if (is_string($raw) && in_array($raw, ['columns', 'closure'], true)) {
            if ($resolvedRequest !== null && $resolvedRequest->hasSession()) {
                $resolvedRequest->session()->put(self::SESSION_COHORT_KEY, $raw);
            }

            return $raw;
        }

        if ($resolvedRequest !== null && $resolvedRequest->hasSession()) {
            $stored = $resolvedRequest->session()->get(self::SESSION_COHORT_KEY);

            if (is_string($stored) && in_array($stored, ['columns', 'closure'], true)) {
                return $stored;
            }
        }

        return 'columns';
    }

    public function configure(TableConfig $config): void
    {
        $this->configureBase($config);

        $request = $this->resolveCurrentRequest();
        $useClosureCohort = $this->resolveCohortMode($request) === 'closure';

        $config
            ->inertiaPropName('bulkWorkflowsTable')
            ->routeNamePrefix('demo.bulk-workflows')
            ->urlParamPrefix('bulk_wf')
            ->selection(static function (SelectionConfig $selection) use ($useClosureCohort): void {
                $selection->selectableWhen(
                    static fn (Order $order): bool => $order->status !== OrderStatus::Cancelled
                        && (($order->metadata['refunded'] ?? false) !== true),
                    'Cancelled or refunded orders cannot be selected.',
                );

                if ($useClosureCohort) {
                    $selection->matchSelectedBy(
                        static fn (Order $order): array => [
                            'currency' => $order->currency,
                            'tier_band' => $order->amount_cents >= 50000 ? 'enterprise' : 'standard',
                        ],
                        'Selected orders must share the same currency and value tier band.',
                    );
                } else {
                    $selection->matchSelectedBy(['status', 'currency'], 'Selected orders must share the same status and currency.');
                }

                $selection
                    ->allowSelectAllMatching(true)
                    ->pinSelectedRows(true);
            })
            ->selectionSummaries([
                'amount_cents' => Sum::make()->groupByCurrency(),
            ]);
    }

    public function columns(): array
    {
        return [
            ...$this->orderIdentityColumns(),
            $this->orderCategoryColumn(),
            BadgeColumn::make('priority_tier', 'Priority')
                ->jsonPath('metadata->priority_tier')
                ->component(
                    BadgeCell::make()->colors([
                        'vip' => 'warning',
                        'express' => 'info',
                        'standard' => 'neutral',
                    ]),
                ),
            $this->orderAmountColumn(),
            TextColumn::make('currency', 'Currency')
                ->sortable(),
            DateColumn::make('shipped_at', 'Shipped')
                ->sortable()
                ->unindexedOk()
                ->nulls(NullsPosition::Last)
                ->format('date'),
            $this->orderOrderedAtColumn()->defaultSort('desc'),
            DateColumn::make('deleted_at', 'Deleted At')
                ->hiddenByDefault(true)
                ->format('datetime'),
        ];
    }

    public function filters(): array
    {
        return [
            ...$this->orderStatusCategoryFilters(),
            SelectFilter::make('currency', 'Currency')
                ->options([
                    'USD' => 'USD',
                    'EUR' => 'EUR',
                    'JPY' => 'JPY',
                    'KWD' => 'KWD',
                ]),
            TrashedFilter::make('trashed', 'Lifecycle'),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->filename('tabula-bulk-workflows-orders')
            ->authorize(true);
    }

    public function bulkActions(): array
    {
        $canMutate = fn (Request $request): bool => $this->canMutate($request);
        $isAdmin = static fn (Request $request): bool => $request->user()?->role === UserRole::Admin;

        return [
            BulkEditAction::make('bulk_edit', 'Bulk Edit')
                ->authorize($canMutate)
                ->fields([
                    BulkEditField::select('status', 'Status', OrderStatus::class)
                        ->required(),

                    BulkEditField::select('category', 'Category', OrderCategory::class)
                        ->required(),

                    BulkEditField::text('notes', 'Notes')
                        ->nullable()
                        ->rules(['string', 'max:500']),
                ]),

            FunctionAction::make('bulk_expedite', 'Expedite Cohort')
                ->mode(ExecutionMode::Auto)
                ->queueThreshold(25)
                ->authorize($canMutate)
                ->fields([
                    ActionField::text('courier', 'Courier Service')
                        ->default('FedEx Priority')
                        ->required()
                        ->rules(['required', 'string', 'max:64']),
                ])
                ->handle(static function (Collection $rows, array $input, Request $request, ActionContext $context): ActionResult {
                    $courier = (string) ($input['courier'] ?? 'FedEx Priority');
                    $snapshots = [];

                    foreach ($rows as $row) {
                        if (! $row instanceof Order) {
                            continue;
                        }

                        $metadata = is_array($row->metadata) ? $row->metadata : [];
                        $snapshots[] = [
                            'row_key' => $context->encodeRowKey($row),
                            'previous_tier' => $metadata['priority_tier'] ?? null,
                            'previous_courier' => $metadata['courier'] ?? null,
                        ];

                        $metadata['priority_tier'] = 'express';
                        $metadata['courier'] = $courier;
                        $row->forceFill(['metadata' => $metadata])->save();
                    }

                    return ActionResult::success("Expedited {$rows->count()} order(s) via {$courier}.")
                        ->clearSelection()
                        ->refreshTable()
                        ->undoable('Revert Expedite', 60, 'revert_expedite', [
                            'items' => $snapshots,
                        ]);
                })
                ->undo('revert_expedite', static function (array $payload, Request $request, ActionContext $context): ActionResult {
                    /** @var list<array{row_key?: string, previous_tier?: mixed, previous_courier?: mixed}> $items */
                    $items = is_array($payload['items'] ?? null) ? $payload['items'] : [];
                    $restoredCount = 0;

                    foreach ($items as $entry) {
                        $rowKey = is_string($entry['row_key'] ?? null) ? $entry['row_key'] : '';

                        if ($rowKey === '') {
                            continue;
                        }

                        /** @var Order $order */
                        $order = $context->resolveRowOrFail($rowKey, withTrashed: true);
                        $metadata = is_array($order->metadata) ? $order->metadata : [];

                        if ($entry['previous_tier'] !== null) {
                            $metadata['priority_tier'] = $entry['previous_tier'];
                        } else {
                            unset($metadata['priority_tier']);
                        }

                        if ($entry['previous_courier'] !== null) {
                            $metadata['courier'] = $entry['previous_courier'];
                        } else {
                            unset($metadata['courier']);
                        }

                        $order->forceFill(['metadata' => $metadata])->save();
                        $restoredCount++;
                    }

                    return ActionResult::success("Reverted expedite flags on {$restoredCount} order(s).")
                        ->refreshTable();
                }),

            ExportSelectedAction::make('export_selected', 'Export Selected')
                ->format('csv'),

            DeleteAction::make('bulk_delete', 'Delete Selected')
                ->undoable(true, 30)
                ->authorize($canMutate),

            RestoreAction::make('bulk_restore', 'Restore Selected')
                ->authorize($canMutate),

            ForceDeleteAction::make('bulk_force_delete', 'Force Delete Selected')
                ->authorize($isAdmin),

            FunctionAction::make('bulk_queued_audit', 'Queue Audit Sweep')
                ->icon('queue-list')
                ->mode(ExecutionMode::Queued)
                ->confirm(
                    'Queue Audit Sweep?',
                    'Dispatch a background batch sweep creating audit logs for every selected order.',
                    confirmLabel: 'Queue Sweep',
                )
                ->authorize($canMutate)
                ->handle(static function (Collection $rows, array $input, Request $request): ActionResult {
                    $actorName = $request->user()?->name ?? 'System';
                    $recorded = 0;

                    foreach ($rows as $row) {
                        if (! $row instanceof Order) {
                            continue;
                        }

                        AuditLog::query()->create([
                            'order_id' => $row->id,
                            'user_id' => $request->user()?->id,
                            'event' => 'bulk.queued_audit',
                            'actor_name' => $actorName,
                            'description' => "Queued sweep logged for {$row->order_number}.",
                            'context' => ['order_number' => $row->order_number],
                            'created_at' => now(),
                        ]);
                        $recorded++;
                    }

                    return ActionResult::success("Recorded queued audit logs for {$recorded} order(s).")
                        ->clearSelection()
                        ->refreshTable();
                }),

            ActionGroup::make('workflow', 'Workflow', [
                ApprovalAction::make('approve_orders', 'Approve / Reject Orders')
                    ->column('status')
                    ->from([OrderStatus::Pending, OrderStatus::Processing])
                    ->approveTo(OrderStatus::Completed)
                    ->rejectTo(OrderStatus::Cancelled)
                    ->reasonColumn('notes')
                    ->audit(static function (Order $order, string $decision, ?string $reason, Request $request): void {
                        AuditLog::query()->create([
                            'order_id' => $order->id,
                            'user_id' => $request->user()?->id,
                            'event' => "order.{$decision}",
                            'actor_name' => $request->user()?->name ?? 'System',
                            'description' => $reason !== null && $reason !== ''
                                ? "Approval {$decision}: {$reason}"
                                : "Approval {$decision}.",
                            'context' => [
                                'order_number' => $order->order_number,
                                'decision' => $decision,
                            ],
                            'created_at' => now(),
                        ]);
                    })
                    ->notify(
                        static fn (Order $order, string $decision, ?string $reason): DemoOrderNotice => new DemoOrderNotice(
                            $order,
                            $reason !== null && $reason !== ''
                                ? "Order {$decision}: {$reason}"
                                : "Order {$decision}.",
                        ),
                        static fn (Order $order, Request $request): ?User => $request->user()
                            ?? User::query()->where('email', 'admin@tabula.test')->first(),
                    )
                    ->authorize($canMutate),

                RelationAction::make('sync_tags', 'Sync Order Tags')
                    ->relation('tags')
                    ->sync()
                    ->options(static fn (): array => Tag::query()
                        ->orderBy('name')
                        ->get(['id', 'name'])
                        ->map(static fn (Tag $tag): array => [
                            'value' => (string) $tag->id,
                            'label' => $tag->name,
                        ])
                        ->all())
                    ->confirm(
                        'Sync Order Tags?',
                        'Replace the attached tags on every selected order.',
                        confirmLabel: 'Sync Tags',
                    )
                    ->authorize($canMutate),

                PipelineAction::make('fulfill_pipeline', 'Fulfill & Audit Pipeline')
                    ->eligibleWhen(
                        static fn (Order $order): bool => in_array($order->status, [OrderStatus::Pending, OrderStatus::Processing], true),
                        'Only pending or processing orders can run the fulfillment pipeline.',
                    )
                    ->confirm(
                        'Run Fulfillment Pipeline?',
                        'Complete eligible orders, stamp shipped_at, and record audit logs atomically.',
                        confirmLabel: 'Run Pipeline',
                        cancelLabel: 'Cancel',
                    )
                    ->authorize($canMutate)
                    ->fields([
                        ActionField::text('pipeline_note', 'Pipeline Note')
                            ->default('Fulfilled via multi-step pipeline')
                            ->nullable()
                            ->rules(['nullable', 'string', 'max:255']),
                    ])
                    ->steps([
                        static function (mixed $target): void {
                            $orders = $target instanceof Collection ? $target : new Collection([$target]);

                            foreach ($orders as $order) {
                                if (! $order instanceof Order) {
                                    continue;
                                }

                                $order->forceFill([
                                    'status' => OrderStatus::Completed,
                                    'shipped_at' => $order->shipped_at ?? now()->toImmutable(),
                                ])->save();
                            }
                        },
                        static function (mixed $target, array $input, Request $request): void {
                            $orders = $target instanceof Collection ? $target : new Collection([$target]);
                            $note = is_string($input['pipeline_note'] ?? null) && trim($input['pipeline_note']) !== ''
                                ? trim($input['pipeline_note'])
                                : 'Fulfilled via multi-step pipeline';

                            foreach ($orders as $order) {
                                if (! $order instanceof Order) {
                                    continue;
                                }

                                AuditLog::query()->create([
                                    'order_id' => $order->id,
                                    'user_id' => $request->user()?->id,
                                    'event' => 'pipeline.fulfilled',
                                    'actor_name' => $request->user()?->name ?? 'System',
                                    'description' => $note,
                                    'context' => ['order_number' => $order->order_number],
                                    'created_at' => now(),
                                ]);
                            }
                        },
                    ]),

                JobAction::make('dispatch_audit_job', 'Queue Audit Job')
                    ->authorize($canMutate)
                    ->fields([
                        ActionField::text('audit_note', 'Audit Note')
                            ->default('Scheduled order audit check')
                            ->nullable()
                            ->rules(['nullable', 'string', 'max:255']),
                    ])
                    ->job(
                        DemoAuditOrderJob::class,
                        static fn (Order $order, array $input, Request $request): array => [
                            $order->id,
                            $request->user()?->name ?? 'System',
                            is_string($input['audit_note'] ?? null) && trim($input['audit_note']) !== ''
                                ? trim($input['audit_note'])
                                : 'Scheduled order audit check',
                        ],
                    ),

                MailAction::make('send_order_summary', 'Email Order Summary')
                    ->authorize($canMutate)
                    ->fields([
                        ActionField::text('summary_note', 'Summary Note')
                            ->nullable()
                            ->rules(['nullable', 'string', 'max:255']),
                    ])
                    ->to('customer_email')
                    ->mailable(static fn (Order $order, array $input): DemoOrderSummaryMail => new DemoOrderSummaryMail(
                        $order,
                        is_string($input['summary_note'] ?? null) ? trim($input['summary_note']) : '',
                    )),

                NotificationAction::make('notify_order_owner', 'Send Order Notice')
                    ->authorize($canMutate)
                    ->fields([
                        ActionField::text('notice_message', 'Notice Message')
                            ->default('Order flagged for review')
                            ->nullable()
                            ->rules(['nullable', 'string', 'max:255']),
                    ])
                    ->to(static fn (Order $order, Request $request): ?User => $request->user()
                        ?? User::query()->where('email', 'admin@tabula.test')->first())
                    ->notification(static fn (Order $order, array $input): DemoOrderNotice => new DemoOrderNotice(
                        $order,
                        is_string($input['notice_message'] ?? null) && trim($input['notice_message']) !== ''
                            ? trim($input['notice_message'])
                            : 'Order flagged for review',
                    )),

                WebhookAction::make('dispatch_webhook', 'Dispatch Webhook')
                    ->authorize($isAdmin)
                    ->confirm(
                        'Dispatch Outbound Webhook?',
                        'Send an HMAC-signed JSON payload to https://example.test/webhooks/tabula-orders.',
                        confirmLabel: 'Dispatch',
                        cancelLabel: 'Cancel',
                    )
                    ->url('https://example.test/webhooks/tabula-orders')
                    ->secret('demo-webhook-signing-secret')
                    ->timeout(5),
            ])->icon('bolt')->authorize(true),
        ];
    }
}
