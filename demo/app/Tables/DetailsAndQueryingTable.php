<?php

declare(strict_types=1);

namespace App\Tables;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Team;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Tabula\AbstractTable;
use Tabula\Actions\ActionResult;
use Tabula\Actions\EmptyState;
use Tabula\Actions\FunctionAction;
use Tabula\Actions\ModalAction;
use Tabula\Actions\OpenDetailAction;
use Tabula\Actions\TableModalAction;
use Tabula\Actions\ToggleAction;
use Tabula\Columns\BadgeColumn;
use Tabula\Columns\ColumnGroup;
use Tabula\Columns\ComputedColumn;
use Tabula\Columns\CountColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\ExistsColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\SumColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\BadgeCell;
use Tabula\Components\Cells\CodeCell;
use Tabula\Components\Cells\EnumCell;
use Tabula\Components\Cells\MoneyCell;
use Tabula\Components\ExpandableRow;
use Tabula\Components\RowComponent;
use Tabula\Details\DetailStat;
use Tabula\Details\RowDetail;
use Tabula\Enums\DateBucket;
use Tabula\Enums\DatePreset;
use Tabula\Enums\DetailPresentation;
use Tabula\Enums\ExpandMode;
use Tabula\Enums\PaginationMode;
use Tabula\Enums\SummaryScope;
use Tabula\Enums\TransportMode;
use Tabula\Filters\CallbackFilter;
use Tabula\Filters\DateRangeFilter;
use Tabula\Filters\HasRelationFilter;
use Tabula\Filters\MultiSelectFilter;
use Tabula\Filters\NumberRangeFilter;
use Tabula\Filters\QueryBuilderFilter;
use Tabula\Filters\RuleField;
use Tabula\Filters\SelectFilter;
use Tabula\Grouping\RowGroup;
use Tabula\Search\SearchConfig;
use Tabula\Summaries\Average;
use Tabula\Summaries\Count;
use Tabula\Summaries\CustomSummary;
use Tabula\Summaries\Max;
use Tabula\Summaries\Min;
use Tabula\Summaries\Sum;
use Tabula\Support\JsonPathSql;
use Tabula\TableConfig;
use Tabula\Tabs\TableTab;

/**
 * Showcase table for ExpandableRow (inline/slide-over), sub-tables, TableModalAction, tabs, cascading filters,
 * relational/computed columns, multi-level ColumnGroups, QueryBuilderFilter, structured search, grouping, and drag-reorder.
 *
 * @extends AbstractTable<Order>
 */
final class DetailsAndQueryingTable extends AbstractTable
{
    public const SESSION_KEY = 'tabula_demo.detail_presentation';

    public const SESSION_EXPAND_MODE_KEY = 'tabula_demo.details.expand_mode';

    public const SESSION_GROUPED_KEY = 'tabula_demo.details.grouped_default';

    public function authorize(Request $request): bool
    {
        return true;
    }

    /**
     * @return Builder<Order>
     */
    public function query(): Builder
    {
        return Order::query()->with(['team', 'customer', 'tags']);
    }

    public function resolveExpandMode(?Request $request = null): ExpandMode
    {
        $resolvedRequest = $request ?? $this->resolveCurrentRequest();
        $raw = $resolvedRequest?->query('expand_mode');
        $fromQuery = is_string($raw) ? ExpandMode::tryFrom($raw) : null;

        if ($fromQuery !== null) {
            if ($resolvedRequest !== null && $resolvedRequest->hasSession()) {
                $resolvedRequest->session()->put(self::SESSION_EXPAND_MODE_KEY, $fromQuery->value);
            }

            return $fromQuery;
        }

        if ($resolvedRequest !== null && $resolvedRequest->hasSession()) {
            $stored = $resolvedRequest->session()->get(self::SESSION_EXPAND_MODE_KEY);
            $fromSession = is_string($stored) ? ExpandMode::tryFrom($stored) : null;

            if ($fromSession !== null) {
                return $fromSession;
            }
        }

        return ExpandMode::Lazy;
    }

    public function resolveGroupedDefault(?Request $request = null): bool
    {
        $resolvedRequest = $request ?? $this->resolveCurrentRequest();

        if ($resolvedRequest !== null && $resolvedRequest->query->has('grouped')) {
            $parsed = filter_var($resolvedRequest->query->get('grouped'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

            if ($parsed !== null) {
                if ($resolvedRequest->hasSession()) {
                    $resolvedRequest->session()->put(self::SESSION_GROUPED_KEY, $parsed);
                }

                return $parsed;
            }
        }

        if ($resolvedRequest !== null && $resolvedRequest->hasSession()) {
            $stored = $resolvedRequest->session()->get(self::SESSION_GROUPED_KEY);

            if (is_bool($stored)) {
                return $stored;
            }
        }

        return false;
    }

    public function resolvePresentation(?Request $request = null): DetailPresentation
    {
        $resolvedRequest = $request ?? $this->resolveCurrentRequest();
        $fromQuery = $this->parseAllowedPresentation($resolvedRequest?->query('presentation'));

        if ($fromQuery !== null) {
            if ($resolvedRequest !== null && $resolvedRequest->hasSession()) {
                $resolvedRequest->session()->put(self::SESSION_KEY, $fromQuery->value);
            }

            return $fromQuery;
        }

        if ($resolvedRequest !== null && $resolvedRequest->hasSession()) {
            $fromSession = $this->parseAllowedPresentation($resolvedRequest->session()->get(self::SESSION_KEY));

            if ($fromSession !== null) {
                return $fromSession;
            }
        }

        return DetailPresentation::Inline;
    }

    private function parseAllowedPresentation(mixed $value): ?DetailPresentation
    {
        return match ($value) {
            DetailPresentation::Inline->value => DetailPresentation::Inline,
            DetailPresentation::SlideOver->value => DetailPresentation::SlideOver,
            default => null,
        };
    }

    public function configure(TableConfig $config): void
    {
        $canMutate = static fn (Request $req): bool => $req->user()?->role?->canMutate() === true;

        $config
            ->paginationMode(PaginationMode::Offset)
            ->transport(TransportMode::TanStackQuery)
            ->inertiaPropName('detailsTable')
            ->routeNamePrefix('demo.details-and-querying')
            ->allowGuestMutations()
            ->reorderable('sort_order', authorize: $canMutate)
            ->perPageOptions([10, 25, 50])
            ->defaultPerPage(10);
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make()
            ->columns(['order_number', 'customer_name', 'customer_email', 'notes'])
            ->structured(true)
            ->placeholder('Structured search (e.g. status:completed @vip)...');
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

            TableTab::make('cancelled', 'Cancelled')
                ->matchesValue('status', OrderStatus::Cancelled)
                ->badgeTone('danger')
                ->withCounts(true),

            TableTab::make('high_value', 'High Value')
                ->query(static fn (Builder $query): Builder => $query->where('amount_cents', '>=', 250000))
                ->columns(['order_number', 'customer_name', 'status', 'amount_cents', 'ordered_at'])
                ->sort('amount_cents', 'desc')
                ->badgeTone('warning')
                ->withCounts(true),
        ];
    }

    public function columns(): array
    {
        return [
            ColumnGroup::make('identity', 'Order & Routing', [
                NumberColumn::make('sort_order', '#')
                    ->sortable()
                    ->defaultSort('asc')
                    ->alignRight()
                    ->width('64px'),

                TextColumn::make('order_number', 'Order #')
                    ->sortable()
                    ->searchable()
                    ->summarize(Count::make('Orders'))
                    ->component(CodeCell::make()->copyable(true)),

                ColumnGroup::make('party', 'Customer & Team', [
                    TextColumn::make('customer_name', 'Customer')
                        ->sortable()
                        ->searchable(),

                    TextColumn::make('team_name', 'Team')
                        ->attribute('team.name')
                        ->with(['team']),
                ]),
            ]),

            ColumnGroup::make('financials', 'Revenue & Quantities', [
                MoneyColumn::make('amount_cents', 'Amount')
                    ->sortable()
                    ->searchable()
                    ->alignRight()
                    ->currencyColumn('currency')
                    ->inCents(true)
                    ->highlightWhen('>=', 250000, 'warning', 'High-value order review')
                    ->summarize([
                        Sum::make('Filtered Total')->groupByCurrency(),
                        Average::make('Average')->scope(SummaryScope::Both),
                        Min::make('Minimum')->scope(SummaryScope::Both),
                        Max::make('Maximum')->scope(SummaryScope::Both),
                        CustomSummary::make(
                            'vip_share',
                            'VIP Share %',
                            static function (Builder|Collection $source): string {
                                if ($source instanceof Builder) {
                                    $total = (clone $source)->count();

                                    if ($total === 0) {
                                        return '0.0%';
                                    }

                                    $vipCount = (clone $source)
                                        ->where(JsonPathSql::expression($source, 'metadata->priority_tier'), '=', 'vip')
                                        ->count();

                                    return sprintf('%.1f%%', ($vipCount / $total) * 100);
                                }

                                $total = $source->count();

                                if ($total === 0) {
                                    return '0.0%';
                                }

                                $vipCount = $source->filter(
                                    static fn (mixed $row): bool => $row instanceof Order
                                        && ($row->metadata['priority_tier'] ?? null) === 'vip',
                                )->count();

                                return sprintf('%.1f%%', ($vipCount / $total) * 100);
                            },
                        )->scope(SummaryScope::Both),
                    ]),

                NumberColumn::make('items_count', 'Items')
                    ->sortable()
                    ->unindexedOk()
                    ->alignRight(),

                ComputedColumn::make('avg_item_value_cents', 'Avg / Item')
                    ->dependsOn(['amount_cents', 'items_count'])
                    ->selectRaw('CASE WHEN orders.items_count > 0 THEN CAST(orders.amount_cents / orders.items_count AS INTEGER) ELSE 0 END as avg_item_value_cents')
                    ->value(static fn (Order $order): int => (int) ($order->getAttribute('avg_item_value_cents') ?? ($order->items_count > 0 ? intdiv($order->amount_cents, $order->items_count) : 0)))
                    ->alignRight()
                    ->component(
                        MoneyCell::make()
                            ->currencyColumn('currency')
                            ->inCents(true),
                    ),
            ]),

            ColumnGroup::make('lifecycle_relations', 'Status & Relations', [
                BadgeColumn::make('status', 'Status')
                    ->sortable()
                    ->searchable()
                    ->component(
                        EnumCell::make()
                            ->enum(OrderStatus::class)
                            ->colors([
                                'pending' => 'warning',
                                'processing' => 'info',
                                'completed' => 'success',
                                'cancelled' => 'danger',
                            ]),
                    )
                    ->cellTone(static fn (Order $order): ?string => match ($order->status) {
                        OrderStatus::Cancelled => 'danger',
                        OrderStatus::Completed => 'success',
                        default => null,
                    })
                    ->cellTooltip(static fn (Order $order): string => $order->shipped_at !== null
                        ? 'Shipped '.$order->shipped_at->toDateString()
                        : 'Awaiting shipment'),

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

                CountColumn::make('line_items_count', 'Line Items')
                    ->relation('items')
                    ->sortable()
                    ->unindexedOk()
                    ->alignRight(),

                SumColumn::make('invoiced_total_cents', 'Invoiced Total')
                    ->relation('invoices', 'amount_cents')
                    ->money('USD', true, 'currency')
                    ->sortable()
                    ->unindexedOk()
                    ->alignRight(),

                ExistsColumn::make('has_invoices', 'Invoiced?')
                    ->relation('invoices')
                    ->sortable()
                    ->unindexedOk(),

                DateColumn::make('ordered_at', 'Ordered')
                    ->sortable()
                    ->format('date'),
            ]),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('team_id', 'Team')
                ->options(static fn (): array => Team::query()
                    ->orderBy('name')
                    ->pluck('name', 'id')
                    ->mapWithKeys(static fn (string $name, int|string $id): array => [(string) $id => $name])
                    ->all()),

            SelectFilter::make('customer_id', 'Customer')
                ->searchable()
                ->dependsOn('team_id', static function (Builder $query, mixed $teamId): void {
                    $query->where('team_id', $teamId);
                })
                ->disabledWhenParentEmpty(true)
                ->clearOnParentChange(true)
                ->asyncOptions(
                    static fn (): Builder => Customer::query()->orderBy('name'),
                    valueKey: 'id',
                    labelKey: 'name',
                ),

            HasRelationFilter::make('tags', 'Tags')
                ->relation('tags')
                ->constraint(static function (Builder $tagQuery): void {
                    $tagQuery->whereNotNull($tagQuery->getModel()->qualifyColumn('slug'));
                })
                ->allowCount(true),

            HasRelationFilter::make('invoices', 'Invoices')
                ->relation('invoices')
                ->allowCount(true),

            SelectFilter::make('channel', 'Channel')
                ->jsonPath('metadata->channel')
                ->options([
                    'web' => 'Web',
                    'api' => 'API',
                    'sales' => 'Sales',
                    'partner' => 'Partner',
                ]),

            SelectFilter::make('currency', 'Currency')
                ->optionsFromQuery('currency', 'currency')
                ->searchable(),

            MultiSelectFilter::make('category', 'Category')
                ->searchable()
                ->options(OrderCategory::options()),

            DateRangeFilter::make('shipped_at', 'Shipped Date')
                ->whereDate(true)
                ->withPresets(DatePreset::cases()),

            NumberRangeFilter::make('amount_cents', 'Amount (0–50k cents)')
                ->min(0)
                ->max(50000)
                ->step(5),

            CallbackFilter::make('min_line_items', 'Min Line Items')
                ->inputType('number')
                ->placeholder('e.g. 3')
                ->rules(['nullable', 'integer', 'min:0', 'max:50'])
                ->query(static function (Builder $query, mixed $value): void {
                    if (is_numeric($value)) {
                        $query->has('items', '>=', max(0, (int) $value));
                    }
                }),

            QueryBuilderFilter::make('advanced_rules', 'Rule Builder')
                ->maxDepth(2)
                ->maxRules(10)
                ->fields([
                    RuleField::text('order_number', 'Order #'),
                    RuleField::text('customer_name', 'Customer'),
                    RuleField::enum('status', 'Status', OrderStatus::class),
                    RuleField::enum('category', 'Category', OrderCategory::class),
                    RuleField::number('amount_cents', 'Amount (cents)'),
                    RuleField::number('items_count', 'Items Count'),
                    RuleField::date('ordered_at', 'Order Date'),
                    RuleField::enum('priority_tier', 'Priority Tier', [
                        'standard' => 'Standard',
                        'express' => 'Express',
                        'vip' => 'VIP',
                    ])->jsonPath('metadata->priority_tier'),
                ]),
        ];
    }

    public function groupByOptions(): array
    {
        $defaultGrouped = $this->resolveGroupedDefault();

        return [
            RowGroup::make('status', 'Status')
                ->enum(OrderStatus::class)
                ->default($defaultGrouped),

            RowGroup::make('category', 'Category')
                ->enum(OrderCategory::class),

            RowGroup::make('priority_tier', 'Priority Tier')
                ->jsonPath('metadata->priority_tier'),

            RowGroup::date('ordered_at', 'Order Month', DateBucket::Month, key: 'ordered_month')
                ->direction('desc'),
        ];
    }

    public function rowComponent(): ?RowComponent
    {
        $canMutate = static fn (Request $request): bool => $request->user()?->role?->canMutate() === true;
        $request = $this->resolveCurrentRequest();

        return ExpandableRow::make()
            ->mode($this->resolveExpandMode($request))
            ->presentation($this->resolvePresentation($request))
            ->drawerWidth('xl')
            ->allowMultiple(true)
            ->detail(static function (RowDetail $detail, Order $order) use ($canMutate): void {
                $metadata = is_array($order->metadata) ? $order->metadata : [];

                $detail
                    ->heading("Order {$order->order_number}")
                    ->stats([
                        DetailStat::make('Amount', sprintf('%s %.2f', $order->currency, $order->amount_cents / 100))
                            ->tone('info'),
                        DetailStat::make('Items', $order->items_count),
                        DetailStat::make('Tag Count', $order->tags->count()),
                    ])
                    ->tabs([
                        'overview' => static function (RowDetail $tab) use ($order, $metadata): void {
                            $tab->keyValue([
                                'Customer' => $order->customer_name,
                                'Email' => $order->customer_email,
                                'Team' => $order->team?->name ?? 'Unassigned',
                                'Priority Tier' => (string) ($metadata['priority_tier'] ?? 'standard'),
                                'Channel' => (string) ($metadata['channel'] ?? 'web'),
                                'Warehouse' => (string) ($metadata['warehouse'] ?? 'us-east-1'),
                                'Notes' => $order->notes ?? '—',
                            ], heading: 'Fulfillment Metadata');
                        },
                        'line_items' => static function (RowDetail $tab): void {
                            $tab->subTable('items', OrderLineItemsTable::class, heading: 'Order Line Items');
                        },
                        'audit_notes' => static function (RowDetail $tab) use ($order): void {
                            $tab->keyValue([
                                'Status' => $order->status->label(),
                                'Ordered At' => $order->ordered_at?->toIso8601String() ?? '—',
                                'Shipped At' => $order->shipped_at?->toIso8601String() ?? 'Unshipped',
                                'Service Tier' => (string) ($order->metadata['service_tier'] ?? 'standard'),
                            ], heading: 'Timeline & Fulfillment');
                        },
                    ])
                    ->actions([
                        FunctionAction::make('mark_vip_tier', 'Promote to VIP')
                            ->icon('sparkles')
                            ->authorize($canMutate)
                            ->handle(static function (Order $target): ActionResult {
                                $meta = is_array($target->metadata) ? $target->metadata : [];
                                $meta['priority_tier'] = 'vip';
                                $target->forceFill(['metadata' => $meta])->save();

                                return ActionResult::success("Promoted {$target->order_number} to VIP.")
                                    ->refreshRow($target->fresh(['team', 'customer', 'tags']) ?? $target);
                            }),

                        ToggleAction::make('detail_toggle_shipped', 'Toggle Shipped')
                            ->attribute('shipped_at')
                            ->asTimestamp(true)
                            ->trueLabel('Mark Unshipped')
                            ->falseLabel('Mark Shipped')
                            ->authorize($canMutate),

                        ModalAction::make('inspect_detail_json', 'JSON Snapshot')
                            ->icon('code-bracket')
                            ->modal(
                                component: 'demo:order-payload-modal',
                                presentation: DetailPresentation::Modal,
                                props: static fn (Order $target): array => [
                                    'order_number' => $target->order_number,
                                    'status' => $target->status->value,
                                ],
                                lazyProps: static fn (Order $target): array => [
                                    'payload' => [
                                        'order_number' => $target->order_number,
                                        'amount_cents' => $target->amount_cents,
                                        'currency' => $target->currency,
                                        'metadata' => $target->metadata ?? [],
                                    ],
                                ],
                            )
                            ->authorize(true),
                    ]);
            });
    }

    public function rowActions(): array
    {
        return [
            OpenDetailAction::make('open_detail', 'Inspect Details')
                ->presentation($this->resolvePresentation($this->resolveCurrentRequest()))
                ->authorize(true),

            TableModalAction::make('order_audit_logs', 'Audit Trail')
                ->icon('clock')
                ->table(OrderAuditLogsTable::class, presentation: DetailPresentation::Modal)
                ->authorize(true),
        ];
    }

    public function rowTone(mixed $row): ?string
    {
        if (! $row instanceof Order) {
            return null;
        }

        if ($row->status === OrderStatus::Cancelled) {
            return 'danger';
        }

        if (($row->metadata['priority_tier'] ?? null) === 'vip') {
            return 'warning';
        }

        return $row->status === OrderStatus::Completed ? 'success' : null;
    }

    public function rowUrl(mixed $row, Request $request): ?string
    {
        if ($row instanceof Order && $row->team instanceof Team) {
            return route('demo.teams.orders.page', ['team' => $row->team->slug], false);
        }

        return null;
    }

    public function emptyState(): ?EmptyState
    {
        return EmptyState::make()
            ->heading('No matching operational orders')
            ->description('Try adjusting your structured search query, tab selection, or rule-builder predicates.')
            ->filteredHeading('No orders match the current query')
            ->filteredDescription('Clear one or more active filters or switch back to the All Orders tab.')
            ->icon('magnifying-glass');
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
