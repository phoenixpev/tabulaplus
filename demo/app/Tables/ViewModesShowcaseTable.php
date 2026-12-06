<?php

declare(strict_types=1);

namespace App\Tables;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Actions\ClipboardAction;
use Tabula\Actions\FilterByRowAction;
use Tabula\Actions\ForceDeleteAction;
use Tabula\Actions\PrintRowAction;
use Tabula\Actions\RestoreAction;
use Tabula\Actions\TransitionAction;
use Tabula\Charts\ChartSeries;
use Tabula\Columns\BadgeColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\AvatarCell;
use Tabula\Components\Cells\BadgeCell;
use Tabula\Components\Cells\CodeCell;
use Tabula\Components\Cells\EditableDateCell;
use Tabula\Components\Cells\EditableMoneyCell;
use Tabula\Components\Cells\EditableNumberCell;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Components\Cells\EnumCell;
use Tabula\Components\Cells\SelectCell;
use Tabula\Components\ComponentInteractionResult;
use Tabula\Enums\Aggregate;
use Tabula\Enums\ChartType;
use Tabula\Enums\DateBucket;
use Tabula\Enums\MobileLayout;
use Tabula\Enums\NullsPosition;
use Tabula\Enums\PaginationMode;
use Tabula\Enums\TransportMode;
use Tabula\Filters\FilterPreset;
use Tabula\Filters\NumberRangeFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Plugins\SoftDeletesPlugin;
use Tabula\Plugins\TimestampsPlugin;
use Tabula\Search\SearchConfig;
use Tabula\Support\JsonPathSql;
use Tabula\TableConfig;
use Tabula\Views\Modes\CalendarView;
use Tabula\Views\Modes\CustomViewMode;
use Tabula\Views\Modes\GridView;
use Tabula\Views\Modes\KanbanView;
use Tabula\Views\Modes\ListView;
use Tabula\Views\Modes\MapView;
use Tabula\Views\Modes\SplitInboxView;
use Tabula\Views\Modes\TableView;
use Tabula\Views\Modes\TimelineView;

/**
 * Showcase table demonstrating all 9 view modes, charts, batch cell editing, row pinning,
 * edit locks, mobile adaptive layout, print, polling, FilterPresets, SoftDeletes/Timestamps plugins, and ops presets.
 *
 * @extends AbstractTable<Order>
 */
final class ViewModesShowcaseTable extends AbstractTable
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
            ->inertiaPropName('viewModesTable')
            ->routeNamePrefix('demo.view-modes')
            ->allowGuestMutations()
            ->use(
                new SoftDeletesPlugin(trashedFilter: true, rowActions: true, bulkActions: true),
                new TimestampsPlugin(created: true, updated: true, sortable: false, hiddenByDefault: true),
            )
            ->allowBatchCellEditing(enabled: true, transactional: true, maxChangesPerBatch: 100)
            ->allowRowPinning(true)
            ->pinRowWhen(
                static fn (Order $order): ?string => ($order->metadata['priority_tier'] ?? null) === 'vip' ? 'top' : null,
            )
            ->contextMenu(true)
            ->commandPalette(true)
            ->lockOnEdit(ttlSeconds: 60, heartbeatSeconds: 20, blockOtherEditors: false)
            ->mobileLayout(MobileLayout::Auto, breakpoint: 'md')
            ->printable(true, 'Tabula Operations Orders Dispatch', landscape: true)
            ->poll(30)
            ->perPageOptions([10, 25, 50])
            ->defaultPerPage(10);
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make()
            ->columns(['order_number', 'customer_name', 'customer_email'])
            ->placeholder('Search order #, customer, or email...');
    }

    public function columns(): array
    {
        $canMutate = static fn (Request $request): bool => $request->user()?->role?->canMutate() === true;

        return [
            TextColumn::make('order_number', 'Order #')
                ->sortable()
                ->searchable()
                ->mobilePrimary(true)
                ->component(CodeCell::make()->copyable(true)),

            TextColumn::make('customer_avatar', 'Avatar')
                ->attribute('customer_name')
                ->with(['customer'])
                ->component(
                    AvatarCell::make()
                        ->image('customer.avatar_url')
                        ->subtitle('customer_email')
                        ->size('sm'),
                ),

            TextColumn::make('customer_name', 'Customer')
                ->sortable()
                ->searchable()
                ->component(
                    EditableTextCell::make()
                        ->authorize($canMutate)
                        ->rules(['required', 'string', 'max:120'])
                        ->placeholder('Customer name'),
                ),

            TextColumn::make('cover_url', 'Cover URL')
                ->value(static fn (Order $order): string => sprintf(
                    '/images/demo/order-cover-%d.svg',
                    ((max(1, $order->sort_order > 0 ? $order->sort_order : (int) $order->id) - 1) % 6) + 1,
                ))
                ->hiddenByDefault(true),

            NumberColumn::make('latitude', 'Latitude')
                ->attribute('customer.latitude')
                ->with(['customer'])
                ->hiddenByDefault(true),

            NumberColumn::make('longitude', 'Longitude')
                ->attribute('customer.longitude')
                ->with(['customer'])
                ->hiddenByDefault(true),

            BadgeColumn::make('status', 'Status')
                ->sortable()
                ->mobileBadge(true)
                ->component(
                    SelectCell::make()
                        ->options(OrderStatus::class)
                        ->colors([
                            'pending' => 'warning',
                            'processing' => 'info',
                            'completed' => 'success',
                            'cancelled' => 'danger',
                        ])
                        ->authorize($canMutate),
                ),

            TextColumn::make('category', 'Category')
                ->sortable()
                ->component(EnumCell::make()->enum(OrderCategory::class)),

            NumberColumn::make('items_count', 'Items')
                ->sortable()
                ->unindexedOk()
                ->alignRight()
                ->component(
                    EditableNumberCell::make()
                        ->min(1)
                        ->max(999)
                        ->authorize($canMutate),
                ),

            MoneyColumn::make('amount_cents', 'Amount')
                ->sortable()
                ->alignRight()
                ->component(
                    EditableMoneyCell::make()
                        ->currencyColumn('currency')
                        ->inCents(true)
                        ->min(0)
                        ->authorize($canMutate),
                ),

            BadgeColumn::make('priority_tier', 'Priority')
                ->jsonPath('metadata->priority_tier')
                ->component(
                    BadgeCell::make()->colors([
                        'vip' => 'warning',
                        'express' => 'info',
                        'standard' => 'neutral',
                    ]),
                ),

            DateColumn::make('ordered_at', 'Ordered')
                ->sortable()
                ->defaultSort('desc')
                ->format('date'),

            DateColumn::make('shipped_at', 'Shipped')
                ->sortable()
                ->unindexedOk()
                ->nulls(NullsPosition::Last)
                ->component(
                    EditableDateCell::make()
                        ->withTime(true)
                        ->nullable(true)
                        ->authorize($canMutate),
                ),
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

            NumberRangeFilter::make('amount_cents', 'Amount ($)')
                ->multiplier(100),
        ];
    }

    public function viewModes(): array
    {
        $canMutate = static fn (Request $request): bool => $request->user()?->role?->canMutate() === true;

        return [
            TableView::make()->default(),

            ListView::make()
                ->titleColumn('order_number')
                ->subtitleColumn('customer_name')
                ->avatarColumn('customer_avatar')
                ->badgeColumns(['status', 'priority_tier'])
                ->timestampColumn('ordered_at')
                ->metaColumns(['amount_cents', 'items_count']),

            SplitInboxView::make()
                ->listWidth('360px')
                ->titleColumn('order_number')
                ->subtitleColumn('customer_name')
                ->badgeColumns(['status', 'priority_tier'])
                ->timestampColumn('ordered_at'),

            GridView::make()
                ->columns(sm: 1, md: 2, lg: 3)
                ->titleColumn('order_number')
                ->subtitleColumn('customer_name')
                ->badgeColumn('status')
                ->coverColumn('cover_url')
                ->metaColumns(['amount_cents', 'category', 'ordered_at']),

            KanbanView::make()
                ->groupBy('status', OrderStatus::class)
                ->cardTitle('order_number')
                ->cardSubtitle('customer_name')
                ->cardMeta(['amount_cents', 'priority_tier'])
                ->subtotal('amount_cents', Aggregate::Sum)
                ->authorizeMove($canMutate)
                ->onMove(static function (Order $order, string $targetStatus): ComponentInteractionResult {
                    $status = OrderStatus::tryFrom($targetStatus);

                    if ($status === null) {
                        return ComponentInteractionResult::error('Invalid order status.');
                    }

                    $order->forceFill(['status' => $status])->save();
                    $fresh = $order->fresh(['team', 'customer']) ?? $order;

                    return ComponentInteractionResult::updated($fresh)
                        ->message("Moved {$fresh->order_number} to {$status->label()}.");
                }),

            CalendarView::make()
                ->dateColumn('ordered_at')
                ->endDateColumn('shipped_at')
                ->titleColumn('order_number')
                ->toneColumn('status')
                ->defaultGranularity('month')
                ->authorizeReschedule($canMutate)
                ->onReschedule(static function (Order $order, CarbonImmutable $start, ?CarbonImmutable $end = null): ComponentInteractionResult {
                    $updates = ['ordered_at' => $start];

                    if ($end !== null) {
                        $updates['shipped_at'] = $end;
                    }

                    $order->forceFill($updates)->save();
                    $fresh = $order->fresh(['team', 'customer']) ?? $order;

                    return ComponentInteractionResult::updated($fresh)
                        ->message("Rescheduled {$fresh->order_number} to {$start->toDateString()}.");
                }),

            TimelineView::make()
                ->startDateColumn('ordered_at')
                ->endDateColumn('shipped_at')
                ->titleColumn('order_number')
                ->subtitleColumn('customer_name')
                ->toneColumn('status')
                ->groupBucket(DateBucket::Day),

            MapView::make()
                ->latColumn('latitude')
                ->lngColumn('longitude')
                ->titleColumn('customer_name')
                ->subtitleColumn('order_number')
                ->popupDetail(['status', 'amount_cents', 'ordered_at'])
                ->defaultCenter(37.7749, -122.4194, zoom: 2)
                ->filterByViewport(false),

            CustomViewMode::make('invoice-strip', 'Invoice Strip')
                ->component('demo:view-invoice-strip')
                ->icon('receipt-percent')
                ->props([
                    'description' => 'Compact financial summary ribbon for dispatch operations.',
                ]),
        ];
    }

    public function charts(): array
    {
        return [
            ChartSeries::make('status_breakdown', 'Orders by Status')
                ->type(ChartType::Donut)
                ->groupByEnum('status', OrderStatus::class)
                ->aggregate(Aggregate::Count),

            ChartSeries::make('category_revenue', 'Revenue by Category')
                ->type(ChartType::Bar)
                ->groupByEnum('category', OrderCategory::class)
                ->aggregate(Aggregate::Sum, 'amount_cents')
                ->formatAsMoney('USD'),
        ];
    }

    public function filterPresets(): array
    {
        return [
            FilterPreset::make('vip_orders', 'VIP Tier')
                ->icon('star')
                ->badge('VIP')
                ->query(static function (Builder $query): void {
                    $query->where(JsonPathSql::expression($query, 'metadata->priority_tier'), 'vip');
                }),

            FilterPreset::make('unshipped', 'Unshipped')
                ->icon('clock')
                ->query(static function (Builder $query): void {
                    $query->whereNull($query->getModel()->qualifyColumn('shipped_at'));
                }),

            FilterPreset::make('high_value', 'High Value (>= $2.5k)')
                ->icon('banknotes')
                ->query(static function (Builder $query): void {
                    $query->where($query->getModel()->qualifyColumn('amount_cents'), '>=', 250000);
                }),
        ];
    }

    public function rowActions(): array
    {
        $canMutate = static fn (Request $request): bool => $request->user()?->role?->canMutate() === true;
        $canTrashedMutator = static fn (Request $request, ?Order $order = null): bool => $request->user()?->role?->canMutate() === true
            && ($order === null || $order->trashed());
        $isTrashedAdmin = static fn (Request $request, ?Order $order = null): bool => $request->user()?->role === UserRole::Admin
            && ($order === null || $order->trashed());

        return [
            TransitionAction::make('start_processing', 'Start Processing')
                ->column('status')
                ->from([OrderStatus::Pending])
                ->to(OrderStatus::Processing)
                ->note(false, 'transition_note', 'Ops Note', 'notes')
                ->authorize($canMutate),

            TransitionAction::make('mark_completed', 'Mark Completed')
                ->column('status')
                ->from([OrderStatus::Processing])
                ->to(OrderStatus::Completed)
                ->beforeSave(static function (Order $order): void {
                    if ($order->shipped_at === null) {
                        $order->shipped_at = now()->toImmutable();
                    }
                })
                ->authorize($canMutate),

            ClipboardAction::make('copy_order_ref', 'Copy Order Ref')
                ->copyColumn('order_number', 'Order reference copied.')
                ->authorize(true),

            FilterByRowAction::make('same_status_category', 'More Like This')
                ->filterBy(['status', 'category'])
                ->authorize(true),

            PrintRowAction::make('print_packing_slip', 'Print Packing Slip')
                ->printUrl(static fn (Order $order): string => '/demo/view-modes?print_order='.urlencode($order->order_number))
                ->authorize(true),

            RestoreAction::make('restore', 'Restore')
                ->authorize($canTrashedMutator),

            ForceDeleteAction::make('force_delete', 'Force Delete')
                ->authorize($isTrashedAdmin),
        ];
    }

    public function bulkActions(): array
    {
        $canMutate = static fn (Request $request): bool => $request->user()?->role?->canMutate() === true;
        $isAdmin = static fn (Request $request): bool => $request->user()?->role === UserRole::Admin;

        return [
            RestoreAction::make('restore', 'Restore Selected')
                ->authorize($canMutate),

            ForceDeleteAction::make('force_delete', 'Force Delete Selected')
                ->authorize($isAdmin),
        ];
    }
}
