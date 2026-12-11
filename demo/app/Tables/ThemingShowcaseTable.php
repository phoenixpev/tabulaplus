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
use Tabula\Actions\OpenDetailAction;
use Tabula\Columns\BadgeColumn;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\BadgeCell;
use Tabula\Components\Cells\BooleanCell;
use Tabula\Components\Cells\CodeCell;
use Tabula\Components\Cells\DateCell;
use Tabula\Components\Cells\MoneyCell;
use Tabula\Components\Cells\NumberCell;
use Tabula\Components\Cells\StatusDotCell;
use Tabula\Components\Cells\TextCell;
use Tabula\Components\ExpandableRow;
use Tabula\Components\RowComponent;
use Tabula\Details\DetailStat;
use Tabula\Details\RowDetail;
use Tabula\Enums\DetailPresentation;
use Tabula\Enums\ExpandMode;
use Tabula\Enums\FilterLayout;
use Tabula\Enums\PaginationMode;
use Tabula\Enums\TransportMode;
use Tabula\Filters\BooleanFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Query\TableQueryContext;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;

/**
 * Showcase table powering the /demo/theming Components & Theming lab and primitive composition demo.
 *
 * @extends AbstractTable<Order>
 */
final class ThemingShowcaseTable extends AbstractTable
{
    public const SESSION_KEY = 'tabula_demo.filter_layout';

    public function authorize(Request $request): bool
    {
        return true;
    }

    public function resolveFilterLayout(?Request $request = null): FilterLayout
    {
        $resolvedRequest = $request ?? $this->resolveCurrentRequest();
        $raw = $resolvedRequest?->query('filter_layout');
        $fromQuery = is_string($raw) ? FilterLayout::tryFrom($raw) : null;

        if ($fromQuery !== null) {
            if ($resolvedRequest !== null && $resolvedRequest->hasSession()) {
                $resolvedRequest->session()->put(self::SESSION_KEY, $fromQuery->value);
            }

            return $fromQuery;
        }

        if ($resolvedRequest !== null && $resolvedRequest->hasSession()) {
            $stored = $resolvedRequest->session()->get(self::SESSION_KEY);
            $fromSession = is_string($stored) ? FilterLayout::tryFrom($stored) : null;

            if ($fromSession !== null) {
                return $fromSession;
            }
        }

        return FilterLayout::Toolbar;
    }

    /**
     * @return Builder<Order>
     */
    public function query(): Builder
    {
        return Order::query()->with(['customer', 'team']);
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->paginationMode(PaginationMode::Offset)
            ->transport(TransportMode::TanStackQuery)
            ->urlParamPrefix('theming')
            ->inertiaPropName('themingTable')
            ->routeNamePrefix('demo.theming.table')
            ->filterLayout($this->resolveFilterLayout($this->resolveCurrentRequest()))
            ->perPageOptions([6, 10, 25])
            ->defaultPerPage(6)
            ->allowMultiSort(true, maxColumns: 3);
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::auto()
            ->placeholder('Search order #, customer, or category...');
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
                ->component(TextCell::make()),

            BadgeColumn::make('status', 'Status')
                ->sortable()
                ->component(
                    BadgeCell::make()
                        ->colors([
                            OrderStatus::Pending->value => 'warning',
                            OrderStatus::Processing->value => 'info',
                            OrderStatus::Completed->value => 'success',
                            OrderStatus::Cancelled->value => 'danger',
                        ])
                        ->labels(array_column(OrderStatus::options(), 'label', 'value')),
                ),

            BadgeColumn::make('category', 'Category')
                ->sortable()
                ->searchable()
                ->component(
                    StatusDotCell::make()
                        ->colors([
                            OrderCategory::Electronics->value => 'info',
                            OrderCategory::Software->value => 'success',
                            OrderCategory::Furniture->value => 'warning',
                            OrderCategory::Services->value => 'neutral',
                        ])
                        ->labels(array_column(OrderCategory::options(), 'label', 'value'))
                        ->pulse([OrderCategory::Electronics]),
                ),

            MoneyColumn::make('amount_cents', 'Amount')
                ->sortable()
                ->alignRight()
                ->component(
                    MoneyCell::make()
                        ->currencyColumn('currency')
                        ->inCents(true),
                ),

            NumberColumn::make('items_count', 'Items')
                ->sortable()
                ->alignRight()
                ->unindexedOk()
                ->component(
                    NumberCell::make()
                        ->decimals(0)
                        ->suffix(' pcs'),
                ),

            BooleanColumn::make('is_priority', 'Priority')
                ->jsonPath('metadata->priority_tier')
                ->value(static fn (Order $order): bool => ($order->metadata['priority_tier'] ?? null) === 'vip')
                ->sortable(static function (Builder $query, string $direction): void {
                    self::applyPrioritySort($query, $direction);
                })
                ->component(
                    BooleanCell::make()
                        ->trueLabel('VIP')
                        ->falseLabel('Standard'),
                ),

            DateColumn::make('ordered_at', 'Ordered')
                ->sortable()
                ->defaultSort('desc')
                ->component(DateCell::make()->format('date')),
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

    public function rowComponent(): ?RowComponent
    {
        return ExpandableRow::make()
            ->mode(ExpandMode::Lazy)
            ->presentation(DetailPresentation::Inline)
            ->detail(static function (RowDetail $detail, Order $order): void {
                $metadata = is_array($order->metadata) ? $order->metadata : [];
                $isVip = ($metadata['priority_tier'] ?? null) === 'vip';

                $detail
                    ->heading("Order {$order->order_number}")
                    ->stats([
                        DetailStat::make('Amount', sprintf('%s %.2f', $order->currency, $order->amount_cents / 100))
                            ->tone('info'),
                        DetailStat::make('Items', $order->items_count),
                        DetailStat::make('Priority', $isVip ? 'VIP' : 'Standard')
                            ->tone($isVip ? 'warning' : 'neutral'),
                    ])
                    ->keyValue([
                        'Customer' => $order->customer_name,
                        'Email' => $order->customer_email,
                        'Team' => $order->team?->name ?? 'Unassigned',
                        'Category' => $order->category instanceof OrderCategory ? $order->category->label() : (string) $order->category,
                        'Status' => $order->status instanceof OrderStatus ? $order->status->label() : (string) $order->status,
                        'Channel' => (string) ($metadata['channel'] ?? 'web'),
                        'Warehouse' => (string) ($metadata['warehouse'] ?? 'us-east-1'),
                    ], heading: 'Order Summary');
            });
    }

    public function rowActions(): array
    {
        return [
            OpenDetailAction::make('preview', 'Preview')
                ->presentation(DetailPresentation::Inline)
                ->authorize(true),
        ];
    }

    public function transformRow(array $serializedRow, mixed $row, TableQueryContext $context): array
    {
        if ($row instanceof Order) {
            $meta = is_array($serializedRow['meta'] ?? null) ? $serializedRow['meta'] : [];
            $meta['currency'] = $row->currency;
            $meta['customer_email'] = $row->customer_email;
            $serializedRow['meta'] = $meta;
        }

        return $serializedRow;
    }

    /**
     * @param  Builder<Order>  $query
     */
    private static function applyPrioritySort(Builder $query, string $direction): void
    {
        $dirSql = strtolower($direction) === 'desc' ? 'DESC' : 'ASC';
        $driver = $query->getConnection()->getDriverName();
        $qualified = $query->getQuery()->getGrammar()->wrap($query->getModel()->qualifyColumn('metadata'));

        $expression = match ($driver) {
            'pgsql' => "CASE WHEN ({$qualified}->>'priority_tier') = 'vip' THEN 1 ELSE 0 END",
            'mysql', 'mariadb' => "CASE WHEN JSON_UNQUOTE(JSON_EXTRACT({$qualified}, '$.priority_tier')) = 'vip' THEN 1 ELSE 0 END",
            default => "CASE WHEN JSON_EXTRACT({$qualified}, '$.priority_tier') = 'vip' THEN 1 ELSE 0 END",
        };

        $query->orderByRaw("{$expression} {$dirSql}");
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
