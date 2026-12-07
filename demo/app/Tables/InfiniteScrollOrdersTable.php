<?php

declare(strict_types=1);

namespace App\Tables;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use App\Models\Order;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Actions\ClipboardAction;
use Tabula\Actions\FilterByRowAction;
use Tabula\Columns\BadgeColumn;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\EnumCell;
use Tabula\Enums\NullsPosition;
use Tabula\Enums\PaginationMode;
use Tabula\Enums\PinPosition;
use Tabula\Enums\TransportMode;
use Tabula\Filters\SelectFilter;
use Tabula\Query\TableQueryContext;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;

/**
 * M11 showcase table demonstrating LoadMore infinite scroll, zero-jump skeletons, top scrollbar, and multi-column pinning.
 *
 * @extends AbstractTable<Order>
 */
final class InfiniteScrollOrdersTable extends AbstractTable
{
    public const int MAX_DELAY_MS = 1500;

    public function authorize(Request $request): bool
    {
        return true;
    }

    /**
     * Resolve optional simulated fetch latency from `?delay_ms=...`, clamped strictly to 0..1500 ms.
     */
    public static function resolveDelayMs(Request $request): int
    {
        $raw = $request->query('delay_ms');

        if (! is_int($raw) && ! is_string($raw)) {
            return 0;
        }

        $parsed = filter_var($raw, FILTER_VALIDATE_INT);

        if ($parsed === false) {
            return 0;
        }

        return max(0, min(self::MAX_DELAY_MS, $parsed));
    }

    public function configure(TableConfig $config): void
    {
        $request = $this->resolveCurrentRequest();
        $prefix = $request !== null
            && $request->routeIs('demo.infinite-scroll.orders.*')
            && ! $request->query->has('inf')
            && is_array($request->query('inf_def'))
            ? 'inf_def'
            : 'inf';

        $config
            ->paginationMode(PaginationMode::LoadMore)
            ->autoLoadOnScroll(true)
            ->topScrollbar(true)
            ->maxHeight('460px')
            ->perPageOptions([15, 25, 50])
            ->defaultPerPage(15)
            ->includeCursorTotal(true)
            ->transport(TransportMode::TanStackQuery)
            ->urlParamPrefix($prefix)
            ->routeNamePrefix('demo.infinite-scroll.orders')
            ->inertiaPropName('infiniteTable')
            ->allowColumnVisibility(true)
            ->allowColumnOrdering(true)
            ->allowColumnPinning(true)
            ->allowColumnResizing(true)
            ->contextMenu(true)
            ->debug(true);
    }

    /**
     * @return Builder<Order>
     */
    public function query(): Builder
    {
        return Order::query()->with(['team', 'customer']);
    }

    /**
     * @param  Builder<Order>  $query
     */
    public function beforeQuery(Builder $query, TableQueryContext $context): void
    {
        $delayMs = self::resolveDelayMs($context->request);

        if ($delayMs > 0 && ! app()->runningUnitTests()) {
            usleep($delayMs * 1000);
        }
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::auto()
            ->placeholder('Search order # or customer...');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #')
                ->width('150px')
                ->sortable()
                ->searchable()
                ->monospace()
                ->pinnable()
                ->defaultPin(PinPosition::Left),

            TextColumn::make('customer_name', 'Customer')
                ->width('180px')
                ->sortable()
                ->searchable()
                ->pinnable()
                ->defaultPin(PinPosition::Left),

            TextColumn::make('team_name', 'Team')
                ->width('150px')
                ->attribute('team.name')
                ->pinnable(),

            BadgeColumn::make('category', 'Category')
                ->width('140px')
                ->sortable()
                ->pinnable()
                ->component(
                    EnumCell::make()
                        ->enum(OrderCategory::class)
                        ->colors([
                            OrderCategory::Electronics->value => 'info',
                            OrderCategory::Software->value => 'success',
                            OrderCategory::Furniture->value => 'warning',
                            OrderCategory::Services->value => 'neutral',
                        ]),
                ),

            NumberColumn::make('items_count', 'Items')
                ->width('110px')
                ->decimals(0)
                ->suffix(' pcs')
                ->alignRight()
                ->sortable()
                ->unindexedOk()
                ->pinnable(),

            BooleanColumn::make('is_priority', 'Priority')
                ->width('115px')
                ->value(static fn (Order $order): bool => ($order->metadata['priority_tier'] ?? null) === 'vip')
                ->pinnable(),

            TextColumn::make('currency', 'Currency')
                ->width('110px')
                ->monospace()
                ->sortable()
                ->pinnable(),

            TextColumn::make('channel', 'Channel')
                ->width('120px')
                ->jsonPath('metadata->channel')
                ->pinnable(),

            TextColumn::make('region', 'Region')
                ->width('150px')
                ->attribute('team.region')
                ->pinnable(),

            DateColumn::make('ordered_at', 'Ordered')
                ->width('185px')
                ->sortable()
                ->defaultSort('desc')
                ->format('datetime')
                ->pinnable(),

            DateColumn::make('shipped_at', 'Shipped')
                ->width('185px')
                ->sortable()
                ->nulls(NullsPosition::Last)
                ->coalesce('9999-12-31 23:59:59')
                ->unindexedOk()
                ->format('datetime')
                ->pinnable(),

            TextColumn::make('notes', 'Notes')
                ->width('260px')
                ->pinnable(),

            MoneyColumn::make('amount_cents', 'Amount')
                ->width('130px')
                ->currencyColumn('currency')
                ->inCents(true)
                ->alignRight()
                ->sortable()
                ->pinnable()
                ->defaultPin(PinPosition::Right),

            BadgeColumn::make('status', 'Status')
                ->width('135px')
                ->sortable()
                ->pinnable()
                ->defaultPin(PinPosition::Right)
                ->component(
                    EnumCell::make()
                        ->enum(OrderStatus::class)
                        ->colors([
                            OrderStatus::Pending->value => 'warning',
                            OrderStatus::Processing->value => 'info',
                            OrderStatus::Completed->value => 'success',
                            OrderStatus::Cancelled->value => 'danger',
                        ]),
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
        ];
    }

    public function rowActions(): array
    {
        return [
            ClipboardAction::make('copy_order_ref', 'Copy Ref')
                ->copyColumn('order_number', 'Order reference copied.')
                ->authorize(true),

            FilterByRowAction::make('more_like_this', 'More Like This')
                ->filterBy(['status', 'category'])
                ->authorize(true),
        ];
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
