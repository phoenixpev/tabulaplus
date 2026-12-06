<?php

declare(strict_types=1);

namespace App\Tables;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Models\Order;
use App\Models\Team;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tabula\AbstractTable;
use Tabula\Actions\ActionContext;
use Tabula\Actions\ActionField;
use Tabula\Actions\ActionGroup;
use Tabula\Actions\ActionResult;
use Tabula\Actions\BulkEditAction;
use Tabula\Actions\BulkEditField;
use Tabula\Actions\CreateAction;
use Tabula\Actions\DeleteAction;
use Tabula\Actions\DownloadAction;
use Tabula\Actions\DuplicateAction;
use Tabula\Actions\EditAction;
use Tabula\Actions\ExportSelectedAction;
use Tabula\Actions\ForceDeleteAction;
use Tabula\Actions\FrontendAction;
use Tabula\Actions\FunctionAction;
use Tabula\Actions\ModalAction;
use Tabula\Actions\OpenDetailAction;
use Tabula\Actions\QuickCreateConfig;
use Tabula\Actions\QuickCreateField;
use Tabula\Actions\RestoreAction;
use Tabula\Actions\RouteAction;
use Tabula\Actions\SelectionConfig;
use Tabula\Actions\TableModalAction;
use Tabula\Actions\ToggleAction;
use Tabula\Columns\BadgeColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\BadgeCell;
use Tabula\Components\Cells\CodeCell;
use Tabula\Components\Cells\EnumCell;
use Tabula\Components\ExpandableRow;
use Tabula\Components\RowComponent;
use Tabula\Details\DetailStat;
use Tabula\Details\RowDetail;
use Tabula\Enums\DetailPresentation;
use Tabula\Enums\ExecutionMode;
use Tabula\Enums\ExpandMode;
use Tabula\Enums\NullsPosition;
use Tabula\Enums\PaginationMode;
use Tabula\Enums\QuickCreatePosition;
use Tabula\Enums\RouteDispatch;
use Tabula\Enums\TransportMode;
use Tabula\Exports\Drivers\CsvExportDriver;
use Tabula\Exports\ExportConfig;
use Tabula\Filters\SelectFilter;
use Tabula\Filters\TrashedFilter;
use Tabula\Search\SearchConfig;
use Tabula\Summaries\Sum;
use Tabula\TableConfig;

/**
 * Showcase table demonstrating all 5 core action primitives, built-in presets, cohorts, undo, async bulk jobs, and quick-create.
 *
 * @extends AbstractTable<Order>
 */
final class ActionsShowcaseTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

    /**
     * @return Builder<Order>
     */
    public function query(): Builder
    {
        return Order::query()->with(['team', 'customer']);
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->paginationMode(PaginationMode::Offset)
            ->transport(TransportMode::TanStackQuery)
            ->inertiaPropName('actionsTable')
            ->routeNamePrefix('demo.actions')
            ->allowGuestMutations()
            ->perPageOptions([10, 25, 50])
            ->defaultPerPage(10)
            ->selection(static function (SelectionConfig $selection): void {
                $selection
                    ->selectableWhen(
                        static fn (Order $order): bool => $order->status !== OrderStatus::Cancelled
                            && (($order->metadata['refunded'] ?? false) !== true),
                        'Cancelled or refunded orders cannot be selected.',
                    )
                    ->matchSelectedBy(['status', 'currency'], 'Selected orders must share the same status and currency.')
                    ->allowSelectAllMatching(true)
                    ->pinSelectedRows(true);
            })
            ->selectionSummaries([
                'amount_cents' => Sum::make()->groupByCurrency(),
            ]);
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make()
            ->columns(['order_number', 'customer_name', 'customer_email'])
            ->placeholder('Search order #, customer, or email...');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #')
                ->sortable()
                ->searchable()
                ->component(CodeCell::make()->copyable(true)),

            TextColumn::make('customer_name', 'Customer')
                ->sortable()
                ->searchable(),

            BadgeColumn::make('status', 'Status')
                ->sortable()
                ->component(
                    EnumCell::make()
                        ->enum(OrderStatus::class)
                        ->colors([
                            'pending' => 'warning',
                            'processing' => 'info',
                            'completed' => 'success',
                            'cancelled' => 'danger',
                        ]),
                ),

            TextColumn::make('category', 'Category')
                ->sortable()
                ->component(EnumCell::make()->enum(OrderCategory::class)),

            BadgeColumn::make('priority_tier', 'Priority')
                ->jsonPath('metadata->priority_tier')
                ->component(
                    BadgeCell::make()->colors([
                        'vip' => 'warning',
                        'express' => 'info',
                        'standard' => 'neutral',
                    ]),
                ),

            MoneyColumn::make('amount_cents', 'Amount')
                ->sortable()
                ->alignRight()
                ->currencyColumn('currency')
                ->inCents(true),

            TextColumn::make('currency', 'Currency')
                ->sortable(),

            DateColumn::make('shipped_at', 'Shipped')
                ->sortable()
                ->unindexedOk()
                ->nulls(NullsPosition::Last)
                ->format('date'),

            DateColumn::make('ordered_at', 'Ordered')
                ->sortable()
                ->defaultSort('desc')
                ->format('date'),

            DateColumn::make('deleted_at', 'Deleted At')
                ->hiddenByDefault(true)
                ->format('datetime'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status', 'Status')
                ->options(OrderStatus::options()),

            SelectFilter::make('category', 'Category')
                ->options(OrderCategory::options()),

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

    public function quickCreate(): ?QuickCreateConfig
    {
        $canMutate = static fn (Request $request): bool => $request->user()?->role?->canMutate() === true;

        return QuickCreateConfig::make()
            ->position(QuickCreatePosition::Bottom)
            ->triggerLabel('Quick add order')
            ->authorize($canMutate)
            ->refresh('table')
            ->message('Quick order created.')
            ->fields([
                QuickCreateField::text('order_number', 'Order #')
                    ->placeholder('ORD-2026-9999')
                    ->required()
                    ->rules(['required', 'string', 'max:32', 'unique:orders,order_number']),

                QuickCreateField::text('customer_name', 'Customer')
                    ->required()
                    ->rules(['required', 'string', 'max:120']),

                QuickCreateField::text('customer_email', 'Email')
                    ->required()
                    ->rules(['required', 'email', 'max:190']),

                QuickCreateField::select('category', 'Category', OrderCategory::class)
                    ->default(OrderCategory::Software->value)
                    ->required(),

                QuickCreateField::number('items_count', 'Items')
                    ->default(1)
                    ->min(1)
                    ->max(500)
                    ->required()
                    ->rules(['required', 'integer', 'min:1', 'max:500']),

                QuickCreateField::money('amount_cents', 'Amount (cents)')
                    ->default(15000)
                    ->min(100)
                    ->required()
                    ->rules(['required', 'integer', 'min:100']),
            ])
            ->createUsing(static function (array $input, Request $request): Order {
                $teamId = $request->user()?->team_id ?? Team::query()->orderBy('id')->value('id');
                $nextSort = ((int) Order::withTrashed()->max('sort_order')) + 1;

                /** @var Order $order */
                $order = Order::query()->create([
                    'team_id' => $teamId,
                    'order_number' => (string) $input['order_number'],
                    'customer_name' => (string) $input['customer_name'],
                    'customer_email' => (string) $input['customer_email'],
                    'category' => (string) $input['category'],
                    'status' => OrderStatus::Pending,
                    'items_count' => (int) $input['items_count'],
                    'amount_cents' => (int) $input['amount_cents'],
                    'currency' => 'USD',
                    'ordered_at' => now()->toImmutable(),
                    'metadata' => [
                        'priority_tier' => 'standard',
                        'channel' => 'quick-create',
                    ],
                    'sort_order' => $nextSort,
                ]);

                return $order->fresh(['team', 'customer']) ?? $order;
            });
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv'])
            ->filename('actions-orders')
            ->authorize(true);
    }

    public function rowComponent(): ?RowComponent
    {
        return ExpandableRow::make()
            ->mode(ExpandMode::Lazy)
            ->presentation(DetailPresentation::SlideOver)
            ->drawerWidth('xl')
            ->detail(static function (RowDetail $detail, Order $order): void {
                $metadata = is_array($order->metadata) ? $order->metadata : [];

                $detail
                    ->heading("Order {$order->order_number}")
                    ->stats([
                        DetailStat::make('Amount', sprintf('%s %.2f', $order->currency, $order->amount_cents / 100))
                            ->tone('info'),
                        DetailStat::make('Items', $order->items_count),
                        DetailStat::make('Status', $order->status->label()),
                    ])
                    ->keyValue([
                        'Order #' => $order->order_number,
                        'Customer' => $order->customer_name,
                        'Email' => $order->customer_email,
                        'Team' => $order->team?->name ?? 'Unassigned',
                        'Priority Tier' => (string) ($metadata['priority_tier'] ?? 'standard'),
                        'Fulfillment Type' => (string) ($metadata['fulfillment_type'] ?? 'standard'),
                        'Courier Tracking' => (string) ($metadata['courier_tracking'] ?? 'N/A'),
                    ], heading: 'Order Summary');
            });
    }

    public function headerActions(): array
    {
        $canMutate = static fn (Request $request): bool => $request->user()?->role?->canMutate() === true;

        return [
            CreateAction::make('create', 'New Order')
                ->authorize($canMutate)
                ->fields([
                    ActionField::text('order_number', 'Order #')
                        ->required()
                        ->rules(['required', 'string', 'max:32', 'unique:orders,order_number']),

                    ActionField::text('customer_name', 'Customer Name')
                        ->required()
                        ->rules(['required', 'string', 'max:120']),

                    ActionField::text('customer_email', 'Customer Email')
                        ->required()
                        ->rules(['required', 'email', 'max:190']),

                    ActionField::select('category', 'Category', OrderCategory::class)
                        ->default(OrderCategory::Software->value)
                        ->required(),

                    ActionField::number('items_count', 'Items Count')
                        ->default(2)
                        ->min(1)
                        ->max(500)
                        ->required()
                        ->rules(['required', 'integer', 'min:1', 'max:500']),

                    ActionField::number('amount_cents', 'Amount (cents)')
                        ->default(25000)
                        ->min(100)
                        ->required()
                        ->rules(['required', 'integer', 'min:100']),

                    ActionField::select('fulfillment_type', 'Fulfillment Type', [
                        'standard' => 'Standard Shipping',
                        'express' => 'Express Courier',
                        'pickup' => 'Warehouse Pickup',
                    ])->default('standard')->required(),

                    ActionField::text('courier_tracking', 'Courier Tracking #')
                        ->placeholder('TRK-2026-0001')
                        ->visibleWhen('fulfillment_type', 'express')
                        ->requiredWhen('fulfillment_type', 'express')
                        ->rules(['string', 'max:64']),

                    ActionField::textarea('notes', 'Dispatch Notes')
                        ->visibleWhen('fulfillment_type', '!=', 'pickup')
                        ->nullable()
                        ->rules(['string', 'max:500']),
                ])
                ->createUsing(static function (array $input, Request $request): Order {
                    $teamId = $request->user()?->team_id ?? Team::query()->orderBy('id')->value('id');
                    $nextSort = ((int) Order::withTrashed()->max('sort_order')) + 1;
                    $fulfillmentType = (string) ($input['fulfillment_type'] ?? 'standard');

                    $metadata = [
                        'priority_tier' => $fulfillmentType === 'express' ? 'express' : 'standard',
                        'channel' => 'create-modal',
                        'fulfillment_type' => $fulfillmentType,
                    ];

                    if ($fulfillmentType === 'express' && isset($input['courier_tracking'])) {
                        $metadata['courier_tracking'] = (string) $input['courier_tracking'];
                    }

                    return Order::query()->create([
                        'team_id' => $teamId,
                        'order_number' => (string) $input['order_number'],
                        'customer_name' => (string) $input['customer_name'],
                        'customer_email' => (string) $input['customer_email'],
                        'category' => (string) $input['category'],
                        'status' => OrderStatus::Pending,
                        'items_count' => (int) $input['items_count'],
                        'amount_cents' => (int) $input['amount_cents'],
                        'currency' => 'USD',
                        'ordered_at' => now()->toImmutable(),
                        'notes' => isset($input['notes']) ? (string) $input['notes'] : null,
                        'metadata' => $metadata,
                        'sort_order' => $nextSort,
                    ]);
                }),

            DownloadAction::make('download_manifest', 'Download Manifest')
                ->icon('arrow-down-tray')
                ->authorize(true)
                ->download(static function (): StreamedResponse {
                    $orders = Order::query()
                        ->orderByDesc('ordered_at')
                        ->limit(25)
                        ->get(['order_number', 'customer_name', 'status', 'amount_cents', 'currency']);

                    return response()->streamDownload(static function () use ($orders): void {
                        $out = fopen('php://output', 'wb');
                        if ($out === false) {
                            return;
                        }

                        $headers = array_map(
                            static fn (string $header): string => CsvExportDriver::sanitizeFormula($header),
                            ['order_number', 'customer_name', 'status', 'amount_cents', 'currency'],
                        );
                        fputcsv($out, $headers, ',', '"', '');
                        foreach ($orders as $order) {
                            fputcsv($out, [
                                CsvExportDriver::sanitizeFormula($order->order_number),
                                CsvExportDriver::sanitizeFormula($order->customer_name),
                                CsvExportDriver::sanitizeFormula($order->status->value),
                                CsvExportDriver::sanitizeFormula((string) $order->amount_cents),
                                CsvExportDriver::sanitizeFormula($order->currency),
                            ], ',', '"', '');
                        }
                        fclose($out);
                    }, 'orders-manifest.csv', [
                        'Content-Type' => 'text/csv; charset=UTF-8',
                    ]);
                }),

            TableModalAction::make('all_audit_logs', 'Audit Log Feed')
                ->icon('clipboard-document-list')
                ->table(OrderAuditLogsTable::class)
                ->authorize(true),

            FrontendAction::make('open_playground_guide', 'Selection Guide')
                ->icon('sparkles')
                ->frontend('demo:actions-guide', [
                    'max_batch_sync' => 25,
                    'cohort_keys' => ['status', 'currency'],
                ])
                ->authorize(true),
        ];
    }

    public function rowActions(): array
    {
        $canMutate = static fn (Request $request): bool => $request->user()?->role?->canMutate() === true;
        $canNotTrashedMutator = static fn (Request $request, ?Order $order = null): bool => $request->user()?->role?->canMutate() === true
            && ($order === null || ! $order->trashed());
        $canTrashedMutator = static fn (Request $request, ?Order $order = null): bool => $request->user()?->role?->canMutate() === true
            && ($order === null || $order->trashed());
        $isTrashedAdmin = static fn (Request $request, ?Order $order = null): bool => $request->user()?->role === UserRole::Admin
            && ($order === null || $order->trashed());

        return [
            FunctionAction::make('mark_vip', 'Flag Tier')
                ->icon('flag')
                ->authorize($canMutate)
                ->fields([
                    ActionField::select('priority_tier', 'Priority Tier', [
                        'standard' => 'Standard',
                        'express' => 'Express',
                        'vip' => 'VIP',
                    ])->default('vip')->required(),

                    ActionField::text('escalation_reason', 'Escalation Reason')
                        ->placeholder('Explain VIP escalation...')
                        ->visibleWhen('priority_tier', 'vip')
                        ->requiredWhen('priority_tier', 'vip')
                        ->rules(['string', 'max:255']),
                ])
                ->handle(static function (Order $order, array $input, Request $request, ActionContext $context): ActionResult {
                    $metadata = is_array($order->metadata) ? $order->metadata : [];
                    $previousTier = (string) ($metadata['priority_tier'] ?? 'standard');
                    $previousReason = $metadata['escalation_reason'] ?? null;
                    $newTier = (string) ($input['priority_tier'] ?? 'vip');

                    $metadata['priority_tier'] = $newTier;

                    if ($newTier === 'vip' && isset($input['escalation_reason'])) {
                        $metadata['escalation_reason'] = (string) $input['escalation_reason'];
                    } else {
                        unset($metadata['escalation_reason']);
                    }

                    $order->forceFill(['metadata' => $metadata])->save();
                    $fresh = $order->fresh(['team', 'customer']) ?? $order;

                    return ActionResult::success("Updated {$fresh->order_number} tier to {$newTier}.")
                        ->refreshRow($fresh)
                        ->undoable('Revert Tier', 60, 'revert_priority_tier', [
                            'row_key' => $context->encodeRowKey($fresh),
                            'previous_tier' => $previousTier,
                            'previous_reason' => $previousReason,
                        ]);
                })
                ->undo('revert_priority_tier', static function (array $payload, Request $request, ActionContext $context): ActionResult {
                    $rowKey = (string) ($payload['row_key'] ?? '');
                    /** @var Order $order */
                    $order = $context->resolveRowOrFail($rowKey, withTrashed: true);

                    $metadata = is_array($order->metadata) ? $order->metadata : [];
                    $metadata['priority_tier'] = (string) ($payload['previous_tier'] ?? 'standard');

                    if (is_string($payload['previous_reason'] ?? null) && $payload['previous_reason'] !== '') {
                        $metadata['escalation_reason'] = $payload['previous_reason'];
                    } else {
                        unset($metadata['escalation_reason']);
                    }

                    $order->forceFill(['metadata' => $metadata])->save();
                    $fresh = $order->fresh(['team', 'customer']) ?? $order;

                    return ActionResult::success("Reverted tier on {$fresh->order_number}.")
                        ->refreshRow($fresh);
                }),

            OpenDetailAction::make('open_detail', 'Open Drawer')
                ->presentation(DetailPresentation::SlideOver)
                ->authorize(true),

            EditAction::make('edit', 'Edit')
                ->fields([
                    ActionField::text('customer_name', 'Customer Name')
                        ->required()
                        ->rules(['required', 'string', 'max:120']),

                    ActionField::select('status', 'Status', OrderStatus::class)
                        ->required(),

                    ActionField::number('amount_cents', 'Amount (cents)')
                        ->min(0)
                        ->required()
                        ->rules(['required', 'integer', 'min:0']),

                    ActionField::textarea('notes', 'Notes')
                        ->nullable()
                        ->rules(['string', 'max:500']),
                ])
                ->authorize($canMutate),

            ActionGroup::ellipsis('more', [
                RouteAction::make('view_team_portal', 'Team Portal')
                    ->icon('arrow-top-right-on-square')
                    ->route('demo.teams.orders.page', static fn (Order $order): array => [
                        'team' => $order->team?->slug ?? 'north-america',
                    ])
                    ->dispatch(RouteDispatch::Inertia)
                    ->authorize(true),

                FrontendAction::make('copy_order_number', 'Copy Order #')
                    ->icon('clipboard')
                    ->copy(static fn (Order $order): string => $order->order_number, 'Order # copied.')
                    ->authorize(true),

                ModalAction::make('inspect_order_json', 'Inspect Payload')
                    ->icon('code-bracket')
                    ->modal(
                        component: 'demo:order-payload-modal',
                        presentation: DetailPresentation::Modal,
                        props: static fn (Order $order): array => [
                            'order_number' => $order->order_number,
                            'status' => $order->status->value,
                        ],
                        lazyProps: static fn (Order $order): array => [
                            'payload' => [
                                'id' => $order->id,
                                'order_number' => $order->order_number,
                                'customer_name' => $order->customer_name,
                                'customer_email' => $order->customer_email,
                                'status' => $order->status->value,
                                'category' => $order->category->value,
                                'amount_cents' => $order->amount_cents,
                                'currency' => $order->currency,
                                'metadata' => $order->metadata ?? [],
                                'shipped_at' => $order->shipped_at?->toIso8601String(),
                            ],
                        ],
                    )
                    ->authorize(true),

                DownloadAction::make('download_receipt', 'Download Receipt')
                    ->icon('document-arrow-down')
                    ->download(static function (Order $order): StreamedResponse {
                        $filename = sprintf('receipt-%s.txt', Str::slug($order->order_number));

                        return response()->streamDownload(static function () use ($order): void {
                            echo "Tabula Receipt\n";
                            echo "Order: {$order->order_number}\n";
                            echo "Customer: {$order->customer_name} ({$order->customer_email})\n";
                            echo "Status: {$order->status->label()}\n";
                            echo sprintf("Amount: %s %.2f\n", $order->currency, $order->amount_cents / 100);
                        }, $filename, [
                            'Content-Type' => 'text/plain; charset=UTF-8',
                        ]);
                    })
                    ->authorize(true),

                TableModalAction::make('order_audit_logs', 'Order Audit Logs')
                    ->icon('clock')
                    ->table(OrderAuditLogsTable::class)
                    ->authorize(true),

                ToggleAction::make('toggle_shipped', 'Mark Shipped')
                    ->attribute('shipped_at')
                    ->asTimestamp(true)
                    ->trueLabel('Mark Unshipped')
                    ->falseLabel('Mark Shipped')
                    ->authorize($canMutate),

                DuplicateAction::make('duplicate', 'Duplicate')
                    ->except(['order_number', 'sort_order', 'deleted_at'])
                    ->beforeSave(static function (Order $replica, Order $original): void {
                        $replica->order_number = substr($original->order_number, 0, 20).'-C'.Str::upper(Str::random(4));
                        $replica->shipped_at = null;
                        $replica->sort_order = ((int) Order::withTrashed()->max('sort_order')) + 1;
                    })
                    ->authorize($canMutate),

                DeleteAction::make('delete', 'Delete')
                    ->undoable(true, 30)
                    ->authorize($canNotTrashedMutator),

                RestoreAction::make('restore', 'Restore')
                    ->authorize($canTrashedMutator),

                ForceDeleteAction::make('force_delete', 'Force Delete')
                    ->authorize($isTrashedAdmin),
            ])->authorize(true),
        ];
    }

    public function bulkActions(): array
    {
        $canMutate = static fn (Request $request): bool => $request->user()?->role?->canMutate() === true;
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
        ];
    }
}
