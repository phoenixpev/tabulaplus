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
use App\Models\Team;
use App\Models\User;
use App\Notifications\DemoOrderNotice;
use Carbon\CarbonImmutable;
use Illuminate\Container\Container;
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
use Tabula\Actions\ApprovalAction;
use Tabula\Actions\BulkEditAction;
use Tabula\Actions\BulkEditField;
use Tabula\Actions\CreateAction;
use Tabula\Actions\DeleteAction;
use Tabula\Actions\DownloadAction;
use Tabula\Actions\DuplicateAction;
use Tabula\Actions\EditAction;
use Tabula\Actions\EmptyState;
use Tabula\Actions\ExportSelectedAction;
use Tabula\Actions\ForceDeleteAction;
use Tabula\Actions\FrontendAction;
use Tabula\Actions\FunctionAction;
use Tabula\Actions\JobAction;
use Tabula\Actions\MailAction;
use Tabula\Actions\ModalAction;
use Tabula\Actions\NotificationAction;
use Tabula\Actions\OpenDetailAction;
use Tabula\Actions\PipelineAction;
use Tabula\Actions\QuickCreateConfig;
use Tabula\Actions\QuickCreateField;
use Tabula\Actions\RelationAction;
use Tabula\Actions\RestoreAction;
use Tabula\Actions\RouteAction;
use Tabula\Actions\SelectionConfig;
use Tabula\Actions\TableModalAction;
use Tabula\Actions\ToggleAction;
use Tabula\Actions\WebhookAction;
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
 * Showcase table demonstrating all 5 core action primitives, built-in workflow presets, cohorts, undo, async bulk jobs, and quick-create.
 *
 * @extends AbstractTable<Order>
 */
final class ActionsShowcaseTable extends AbstractTable
{
    public const SESSION_COHORT_KEY = 'tabula_demo.actions.cohort_mode';

    public const SESSION_QUICK_CREATE_POSITION_KEY = 'tabula_demo.actions.quick_create_position';

    public const SESSION_ROW_ACTIONS_MENU_KEY = 'tabula_demo.actions.row_actions_menu';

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

    public function resolveQuickCreatePosition(?Request $request = null): QuickCreatePosition
    {
        $resolvedRequest = $request ?? $this->resolveCurrentRequest();
        $raw = $resolvedRequest?->query('quick_create_position');
        $fromQuery = is_string($raw) ? QuickCreatePosition::tryFrom($raw) : null;

        if ($fromQuery !== null) {
            if ($resolvedRequest !== null && $resolvedRequest->hasSession()) {
                $resolvedRequest->session()->put(self::SESSION_QUICK_CREATE_POSITION_KEY, $fromQuery->value);
            }

            return $fromQuery;
        }

        if ($resolvedRequest !== null && $resolvedRequest->hasSession()) {
            $stored = $resolvedRequest->session()->get(self::SESSION_QUICK_CREATE_POSITION_KEY);
            $fromSession = is_string($stored) ? QuickCreatePosition::tryFrom($stored) : null;

            if ($fromSession !== null) {
                return $fromSession;
            }
        }

        return QuickCreatePosition::Bottom;
    }

    public function resolveRowActionsMenu(?Request $request = null): bool
    {
        $resolvedRequest = $request ?? $this->resolveCurrentRequest();

        if ($resolvedRequest !== null && $resolvedRequest->query->has('row_actions_menu')) {
            $parsed = filter_var($resolvedRequest->query->get('row_actions_menu'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

            if ($parsed !== null) {
                if ($resolvedRequest->hasSession()) {
                    $resolvedRequest->session()->put(self::SESSION_ROW_ACTIONS_MENU_KEY, $parsed);
                }

                return $parsed;
            }
        }

        if ($resolvedRequest !== null && $resolvedRequest->hasSession()) {
            $stored = $resolvedRequest->session()->get(self::SESSION_ROW_ACTIONS_MENU_KEY);

            if (is_bool($stored)) {
                return $stored;
            }
        }

        return false;
    }

    public function configure(TableConfig $config): void
    {
        $request = $this->resolveCurrentRequest();
        $useClosureCohort = $this->resolveCohortMode($request) === 'closure';
        $useRowActionsMenu = $this->resolveRowActionsMenu($request);

        $config
            ->paginationMode(PaginationMode::Offset)
            ->transport(TransportMode::TanStackQuery)
            ->inertiaPropName('actionsTable')
            ->routeNamePrefix('demo.actions')
            ->allowGuestMutations()
            ->rowActionsMenu($useRowActionsMenu, 'Row Actions', 'button')
            ->perPageOptions([10, 25, 50])
            ->defaultPerPage(10)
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

    public function emptyState(): ?EmptyState
    {
        $canMutate = static fn (Request $request): bool => $request->user()?->role?->canMutate() === true;

        return EmptyState::make()
            ->heading('No orders found')
            ->description('Create a sample order or clear active filters to inspect row and workflow actions.')
            ->icon('inbox')
            ->filteredHeading('No orders match your active filters')
            ->filteredDescription('Reset active filters or create a matching sample order.')
            ->action(
                FunctionAction::make('create_sample_order', 'Create Sample Order')
                    ->icon('plus')
                    ->confirm('Create Sample Order?', 'Insert a sample pending USD order so actions can be tested immediately.')
                    ->authorize($canMutate)
                    ->handle(static function (mixed $target, array $input, Request $request): ActionResult {
                        $order = self::createOrderRecord([
                            'order_number' => 'ORD-SMPL-'.Str::upper(Str::random(5)),
                            'customer_name' => 'Sample Demo Client',
                            'customer_email' => 'sample@tabula.test',
                            'category' => OrderCategory::Software->value,
                            'items_count' => 2,
                            'amount_cents' => 25000,
                        ], $request, 'empty-state');

                        return ActionResult::success("Created sample order {$order->order_number}.")
                            ->refreshTable();
                    }),
            );
    }

    public function quickCreate(): ?QuickCreateConfig
    {
        $canMutate = static fn (Request $request): bool => $request->user()?->role?->canMutate() === true;
        $position = $this->resolveQuickCreatePosition();

        return QuickCreateConfig::make()
            ->position($position)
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

                QuickCreateField::date('ordered_at', 'Order Date')
                    ->nullable(),

                QuickCreateField::textarea('notes', 'Quick Notes')
                    ->nullable()
                    ->rules(['nullable', 'string', 'max:500']),
            ])
            ->createUsing(static fn (array $input, Request $request): Order => self::createOrderRecord(
                $input,
                $request,
                'quick-create',
            ));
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

                    ActionField::date('shipped_at', 'Scheduled Ship Date')
                        ->nullable(),

                    ActionField::checkbox('vip_flag', 'VIP Priority Flag')
                        ->default(false),

                    ActionField::select('service_tier', 'Service Tier')
                        ->optionsMap('fulfillment_type', [
                            'standard' => [
                                'economy' => 'Economy Ground',
                                'insured' => 'Insured Ground',
                            ],
                            'express' => [
                                'overnight' => 'Overnight Air',
                                'same_day' => 'Same-Day Courier',
                            ],
                            'pickup' => [
                                'desk' => 'Front Desk',
                                'locker' => 'Smart Locker',
                            ],
                        ])
                        ->nullable(),
                ])
                ->createUsing(static function (array $input, Request $request): Order {
                    return self::createOrderRecord($input, $request, 'create-modal');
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

    /**
     * @param  array<string, mixed>  $input
     */
    private static function createOrderRecord(array $input, Request $request, string $channel): Order
    {
        $teamId = $request->user()?->team_id ?? Team::query()->orderBy('id')->value('id');
        $nextSort = ((int) Order::withTrashed()->max('sort_order')) + 1;
        $fulfillmentType = (string) ($input['fulfillment_type'] ?? 'standard');
        $isVipFlag = filter_var($input['vip_flag'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $metadata = [
            'priority_tier' => $isVipFlag ? 'vip' : ($fulfillmentType === 'express' ? 'express' : 'standard'),
            'channel' => $channel,
        ];

        if (isset($input['fulfillment_type'])) {
            $metadata['fulfillment_type'] = $fulfillmentType;
        }

        if ($fulfillmentType === 'express' && isset($input['courier_tracking'])) {
            $metadata['courier_tracking'] = (string) $input['courier_tracking'];
        }

        if (isset($input['service_tier']) && is_string($input['service_tier']) && $input['service_tier'] !== '') {
            $metadata['service_tier'] = $input['service_tier'];
        }

        $orderedAt = isset($input['ordered_at']) && is_string($input['ordered_at']) && $input['ordered_at'] !== ''
            ? CarbonImmutable::parse($input['ordered_at'])->utc()
            : now()->toImmutable();

        $shippedAt = isset($input['shipped_at']) && is_string($input['shipped_at']) && $input['shipped_at'] !== ''
            ? CarbonImmutable::parse($input['shipped_at'])->utc()
            : null;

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
            'ordered_at' => $orderedAt,
            'shipped_at' => $shippedAt,
            'notes' => isset($input['notes']) && is_string($input['notes']) ? $input['notes'] : null,
            'metadata' => $metadata,
            'sort_order' => $nextSort,
        ]);

        return $order->fresh(['team', 'customer']) ?? $order;
    }

    private function resolveCurrentRequest(): ?Request
    {
        $container = Container::getInstance();

        if (! $container->bound('request')) {
            return null;
        }

        $request = $container->make('request');

        return $request instanceof Request ? $request : null;
    }
}
