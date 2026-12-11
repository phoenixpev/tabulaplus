<?php

declare(strict_types=1);

namespace App\Tables;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Team;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Tabula\Actions\EmptyState;
use Tabula\Columns\BadgeColumn;
use Tabula\Columns\ColumnGroup;
use Tabula\Columns\ComputedColumn;
use Tabula\Columns\CountColumn;
use Tabula\Columns\ExistsColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\SumColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\BadgeCell;
use Tabula\Components\Cells\CodeCell;
use Tabula\Components\Cells\EnumCell;
use Tabula\Components\Cells\MoneyCell;
use Tabula\Enums\DateBucket;
use Tabula\Enums\DatePreset;
use Tabula\Enums\SummaryScope;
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
use Tabula\Security\TableGuardrails;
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
 * Showcase table for querying, relational/computed aggregates, TableTabs, nested ColumnGroups,
 * dual-scope summaries, 11 filter types (including QueryBuilderFilter & cascading SelectFilter),
 * row grouping, rowTone, and drag-and-drop row reordering.
 */
final class QueryingShowcaseTable extends AbstractDemoOrderTable
{
    public const SESSION_GROUPED_KEY = 'tabula_demo.querying.grouped_default';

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

    public function configure(TableConfig $config): void
    {
        $this->configureBase($config);

        $canMutate = fn (Request $req): bool => $this->canMutate($req);

        $config
            ->inertiaPropName('queryingTable')
            ->routeNamePrefix('demo.querying')
            ->urlParamPrefix('querying')
            ->reorderable('sort_order', authorize: $canMutate)
            ->guardrails(static function (TableGuardrails $guardrails): void {
                $guardrails
                    ->maxFilterCount(12)
                    ->maxSearchTerms(6);
            });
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

                $this->orderOrderedAtColumn(),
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

    public function emptyState(): ?EmptyState
    {
        return EmptyState::make()
            ->heading('No matching operational orders')
            ->description('Try adjusting your structured search query, tab selection, or rule-builder predicates.')
            ->filteredHeading('No orders match the current query')
            ->filteredDescription('Clear one or more active filters or switch back to the All Orders tab.')
            ->icon('magnifying-glass');
    }
}
