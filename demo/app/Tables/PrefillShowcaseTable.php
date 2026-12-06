<?php

declare(strict_types=1);

namespace App\Tables;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\Team;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Tabula\AbstractTable;
use Tabula\Actions\ActionResult;
use Tabula\Actions\BulkAction;
use Tabula\Actions\QuickCreateConfig;
use Tabula\Actions\QuickCreateField;
use Tabula\Actions\SelectionConfig;
use Tabula\Columns\BadgeColumn;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\CodeCell;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Components\Cells\EnumCell;
use Tabula\Components\Cells\SelectCell;
use Tabula\Components\Cells\ToggleCell;
use Tabula\Enums\PaginationMode;
use Tabula\Enums\QuickCreatePosition;
use Tabula\Enums\TransportMode;
use Tabula\Filters\BooleanFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Query\TablePrefill;
use Tabula\Search\SearchConfig;
use Tabula\Summaries\Sum;
use Tabula\TableConfig;
use Tabula\Tabs\TableTab;

/**
 * Interactive M7 showcase table demonstrating all 4 TablePrefill capabilities via switchable presets.
 *
 * @extends AbstractTable<Order>
 */
final class PrefillShowcaseTable extends AbstractTable
{
    /** @var list<string> */
    public const ALLOWED_PRESETS = ['all', 'query', 'rows', 'selection', 'drafts'];

    public function authorize(Request $request): bool
    {
        return true;
    }

    /**
     * @return Builder<Order>
     */
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->paginationMode(PaginationMode::Offset)
            ->transport(TransportMode::TanStackQuery)
            ->inertiaPropName('prefillTable')
            ->routeNamePrefix('demo.prefill')
            ->allowGuestMutations()
            ->allowBatchCellEditing(true)
            ->allowMultiSort(true, maxColumns: 3)
            ->perPageOptions([10, 25, 50])
            ->defaultPerPage(10)
            ->selection(static function (SelectionConfig $selection): void {
                $selection
                    ->selectableWhen(
                        static fn (Order $order): bool => $order->status !== OrderStatus::Cancelled,
                        'Cancelled orders cannot be selected.',
                    )
                    ->matchSelectedBy(['status'], 'Selected orders must share the same status.')
                    ->allowSelectAllMatching(true);
            })
            ->selectionSummaries([
                'amount_cents' => Sum::make()->groupByCurrency(),
            ])
            ->debug(true);
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make()
            ->columns(['order_number', 'customer_name', 'customer_email', 'notes'])
            ->placeholder('Search order #, customer, email, or notes...');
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
                ->searchable()
                ->component(
                    EditableTextCell::make()
                        ->rules(['required', 'string', 'max:120'])
                        ->placeholder('Customer name'),
                ),

            BadgeColumn::make('status', 'Status')
                ->sortable()
                ->component(
                    SelectCell::make()
                        ->options(OrderStatus::class)
                        ->colors([
                            'pending' => 'warning',
                            'processing' => 'info',
                            'completed' => 'success',
                            'cancelled' => 'danger',
                        ]),
                ),

            BadgeColumn::make('category', 'Category')
                ->sortable()
                ->component(
                    EnumCell::make()
                        ->enum(OrderCategory::class)
                        ->colors([
                            'electronics' => 'info',
                            'software' => 'success',
                            'furniture' => 'warning',
                            'services' => 'neutral',
                        ]),
                ),

            MoneyColumn::make('amount_cents', 'Amount')
                ->sortable()
                ->alignRight()
                ->currencyColumn('currency')
                ->inCents(true),

            BooleanColumn::make('is_priority', 'Priority')
                ->value(static fn (Order $order): bool => ($order->metadata['priority_tier'] ?? null) === 'vip')
                ->component(
                    ToggleCell::make()
                        ->onLabel('VIP')
                        ->offLabel('Standard')
                        ->saveUsing(static function (Order $order, bool $enabled): void {
                            $meta = is_array($order->metadata) ? $order->metadata : [];
                            $meta['priority_tier'] = $enabled ? 'vip' : 'standard';
                            $order->forceFill(['metadata' => $meta])->save();
                        }),
                ),

            TextColumn::make('notes', 'Notes')
                ->component(
                    EditableTextCell::make()
                        ->nullable(true)
                        ->placeholder('Add note...')
                        ->rules(['nullable', 'string', 'max:500']),
                ),

            DateColumn::make('ordered_at', 'Ordered')
                ->sortable()
                ->defaultSort('desc')
                ->format('date'),
        ];
    }

    public function tabs(): array
    {
        return [
            TableTab::make('all', 'All Orders')
                ->default(true)
                ->withCounts(true),

            TableTab::make('pending', 'Pending')
                ->matchesValue('status', OrderStatus::Pending)
                ->badgeTone('warning')
                ->withCounts(true),

            TableTab::make('processing', 'Processing')
                ->matchesValue('status', OrderStatus::Processing)
                ->badgeTone('info')
                ->withCounts(true),

            TableTab::make('completed', 'Completed')
                ->matchesValue('status', OrderStatus::Completed)
                ->badgeTone('success')
                ->withCounts(true),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status', 'Status')
                ->options(OrderStatus::options()),

            SelectFilter::make('category', 'Category')
                ->options(OrderCategory::options()),

            BooleanFilter::make('is_priority', 'Priority')
                ->trueQuery(static function (Builder $query): void {
                    $qualified = $query->getModel()->qualifyColumn('metadata');
                    $query->where("{$qualified}->priority_tier", 'vip');
                })
                ->falseQuery(static function (Builder $query): void {
                    $qualified = $query->getModel()->qualifyColumn('metadata');
                    $query->where(static function (Builder $nested) use ($qualified): void {
                        $nested->whereNull($qualified)
                            ->orWhereNull("{$qualified}->priority_tier")
                            ->orWhere("{$qualified}->priority_tier", '!=', 'vip');
                    });
                }),
        ];
    }

    public function quickCreate(): ?QuickCreateConfig
    {
        return QuickCreateConfig::make()
            ->position(QuickCreatePosition::Bottom)
            ->triggerLabel('Quick add order')
            ->refresh('table')
            ->message('Order created via prefilled quick create.')
            ->fields([
                QuickCreateField::text('customer_name', 'Customer Name')
                    ->required()
                    ->rules(['required', 'string', 'max:120']),

                QuickCreateField::text('customer_email', 'Customer Email')
                    ->required()
                    ->rules(['required', 'email', 'max:160']),

                QuickCreateField::select('status', 'Status', OrderStatus::class)
                    ->default(OrderStatus::Pending->value)
                    ->required(),

                QuickCreateField::select('category', 'Category', OrderCategory::class)
                    ->default(OrderCategory::Software->value)
                    ->required(),

                QuickCreateField::money('amount_cents', 'Amount (cents)')
                    ->min(100)
                    ->default(15000)
                    ->required()
                    ->rules(['required', 'integer', 'min:100']),

                QuickCreateField::checkbox('is_priority', 'VIP Priority')
                    ->default(false),
            ])
            ->createUsing(static function (array $input, Request $request): Order {
                $teamId = $request->user()?->team_id ?? Team::query()->orderBy('id')->value('id');
                $nextSort = ((int) Order::withTrashed()->max('sort_order')) + 1;
                $orderNumber = sprintf('ORD-QC-%06d', $nextSort);

                while (Order::withTrashed()->where('order_number', $orderNumber)->exists()) {
                    $orderNumber = 'ORD-QC-'.Str::upper(Str::random(6));
                }

                /** @var Order $order */
                $order = Order::query()->create([
                    'team_id' => $teamId,
                    'order_number' => $orderNumber,
                    'customer_name' => (string) $input['customer_name'],
                    'customer_email' => (string) $input['customer_email'],
                    'status' => (string) $input['status'],
                    'category' => (string) $input['category'],
                    'items_count' => 1,
                    'amount_cents' => (int) $input['amount_cents'],
                    'currency' => 'USD',
                    'ordered_at' => now()->toImmutable(),
                    'metadata' => [
                        'priority_tier' => ((bool) ($input['is_priority'] ?? false)) ? 'vip' : 'standard',
                        'channel' => 'quick-create',
                    ],
                    'sort_order' => $nextSort,
                ]);

                return $order->fresh() ?? $order;
            });
    }

    public function bulkActions(): array
    {
        return [
            BulkAction::make('mark_processing', 'Mark Processing')
                ->icon('arrow-path')
                ->handle(static function (Collection $rows): ActionResult {
                    $updated = 0;

                    foreach ($rows as $row) {
                        if (! $row instanceof Order) {
                            continue;
                        }

                        $row->forceFill(['status' => OrderStatus::Processing])->save();
                        $updated++;
                    }

                    return ActionResult::success("Marked {$updated} order(s) as processing.")
                        ->clearSelection()
                        ->refreshTable();
                }),
        ];
    }

    public static function resolvePreset(?Request $request): string
    {
        $preset = $request?->query('preset');

        return is_string($preset) && in_array($preset, self::ALLOWED_PRESETS, true)
            ? $preset
            : 'all';
    }

    public static function buildPresetPrefill(string $preset): TablePrefill
    {
        return match ($preset) {
            'query' => self::buildQueryOnlyPrefill(),
            'rows' => self::buildRowsOnlyPrefill(),
            'selection' => self::buildSelectionOnlyPrefill(),
            'drafts' => self::buildDraftsOnlyPrefill(),
            default => self::buildAllCombinedPrefill(),
        };
    }

    private static function buildAllCombinedPrefill(): TablePrefill
    {
        $pendingUsdOrders = Order::query()
            ->where('status', OrderStatus::Pending)
            ->where('currency', 'USD')
            ->orderByDesc('amount_cents')
            ->orderBy('id')
            ->limit(2)
            ->get();

        $pendingDraftOrders = Order::query()
            ->where('status', OrderStatus::Pending)
            ->orderByDesc('amount_cents')
            ->orderBy('id')
            ->limit(2)
            ->get();

        return TablePrefill::make()
            ->withTab('pending')
            ->withFilters(['status' => OrderStatus::Pending->value])
            ->withSort([['column' => 'amount_cents', 'direction' => 'desc']])
            ->withSelectedRows($pendingUsdOrders)
            ->withQuickCreateValues(self::prefilledQuickCreateValues())
            ->withDraftEdits(self::buildGuaranteedDirtyDrafts($pendingDraftOrders));
    }

    private static function buildQueryOnlyPrefill(): TablePrefill
    {
        return TablePrefill::make()
            ->withTab('processing')
            ->withFilters([
                'status' => OrderStatus::Processing->value,
                'category' => OrderCategory::Software->value,
            ])
            ->withSearch('ORD-2026')
            ->withSort([
                ['column' => 'amount_cents', 'direction' => 'desc'],
                ['column' => 'ordered_at', 'direction' => 'asc'],
            ]);
    }

    private static function buildRowsOnlyPrefill(): TablePrefill
    {
        $statuses = [
            OrderStatus::Pending,
            OrderStatus::Processing,
            OrderStatus::Completed,
            OrderStatus::Pending,
            OrderStatus::Processing,
        ];
        $categories = [
            OrderCategory::Software,
            OrderCategory::Electronics,
            OrderCategory::Services,
            OrderCategory::Furniture,
            OrderCategory::Software,
        ];
        $customers = [
            'Aurora Logistics',
            'Beacon Systems',
            'Cobalt Robotics',
            'Delta Aerospace',
            'Evergreen Labs',
        ];
        $anchor = CarbonImmutable::create(2026, 12, 4, 12, 0, 0, 'UTC');
        $items = [];

        for ($i = 0; $i < 5; $i++) {
            $number = $i + 1;
            $items[] = (new Order)->forceFill([
                'id' => 90001 + $i,
                'order_number' => sprintf('ORD-PRELOAD-%02d', $number),
                'customer_name' => $customers[$i],
                'customer_email' => sprintf('preload-%02d@tabula.test', $number),
                'status' => $statuses[$i],
                'category' => $categories[$i],
                'items_count' => $number,
                'amount_cents' => 15000 + ($i * 12500),
                'currency' => 'USD',
                'metadata' => [
                    'priority_tier' => $i % 2 === 0 ? 'vip' : 'standard',
                    'source' => 'in-memory-prefill',
                ],
                'notes' => "Preloaded in-memory row #{$number}",
                'ordered_at' => $anchor->subDays($i),
                'shipped_at' => null,
                'sort_order' => $number,
            ]);
        }

        $preloadedOrders = new EloquentCollection($items);

        return TablePrefill::make()->withRows($preloadedOrders, total: $preloadedOrders->count());
    }

    private static function buildSelectionOnlyPrefill(): TablePrefill
    {
        $pendingOrders = Order::query()
            ->where('status', OrderStatus::Pending)
            ->orderByDesc('ordered_at')
            ->orderBy('id')
            ->limit(2)
            ->get();

        return TablePrefill::make()->withSelectedRows($pendingOrders);
    }

    private static function buildDraftsOnlyPrefill(): TablePrefill
    {
        $nonCancelledPage1 = Order::query()
            ->where('status', '!=', OrderStatus::Cancelled)
            ->orderByDesc('ordered_at')
            ->orderBy('id')
            ->limit(2)
            ->get();

        return TablePrefill::make()
            ->withQuickCreateValues(self::prefilledQuickCreateValues())
            ->withDraftEdits(self::buildGuaranteedDirtyDrafts($nonCancelledPage1));
    }

    /**
     * @return array<string, mixed>
     */
    private static function prefilledQuickCreateValues(): array
    {
        return [
            'customer_name' => 'Prefilled Acme Corp',
            'customer_email' => 'ops@acme.test',
            'status' => OrderStatus::Pending->value,
            'category' => OrderCategory::Software->value,
            'amount_cents' => 25000,
            'is_priority' => true,
        ];
    }

    /**
     * @param  EloquentCollection<int, Order>  $orders
     * @return list<array{row: Order, column: string, interaction: string, value: mixed}>
     */
    private static function buildGuaranteedDirtyDrafts(EloquentCollection $orders): array
    {
        if ($orders->isEmpty()) {
            return [];
        }

        /** @var Order $first */
        $first = $orders->first();
        $primaryNote = 'Prefilled review: priority dispatch requested.';
        $fallbackNote = 'Prefilled review: expedited handling approved.';
        $nextNote = $first->notes === $primaryNote ? $fallbackNote : $primaryNote;

        /** @var Order $second */
        $second = $orders->count() > 1 ? $orders->get(1) : $first;
        $isVip = ($second->metadata['priority_tier'] ?? null) === 'vip';

        return [
            [
                'row' => $first,
                'column' => 'notes',
                'interaction' => 'update',
                'value' => $nextNote,
            ],
            [
                'row' => $second,
                'column' => 'is_priority',
                'interaction' => 'toggle',
                'value' => ! $isVip,
            ],
        ];
    }
}
