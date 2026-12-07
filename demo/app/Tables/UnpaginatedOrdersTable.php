<?php

declare(strict_types=1);

namespace App\Tables;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Actions\ClipboardAction;
use Tabula\Actions\FilterByRowAction;
use Tabula\Actions\SelectionConfig;
use Tabula\Columns\BadgeColumn;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\BadgeCell;
use Tabula\Components\Cells\SelectCell;
use Tabula\Components\Cells\ToggleCell;
use Tabula\Components\ComponentInteractionResult;
use Tabula\Enums\PinPosition;
use Tabula\Enums\TransportMode;
use Tabula\Filters\BooleanFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;

/**
 * M12 showcase table demonstrating PaginationMode::None (all matching rows loaded with zero LIMIT/OFFSET).
 *
 * @extends AbstractTable<Order>
 */
final class UnpaginatedOrdersTable extends AbstractTable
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
            ->withoutPagination()
            ->topScrollbar(true)
            ->maxHeight('540px')
            ->transport(TransportMode::TanStackQuery)
            ->urlParamPrefix('unpag')
            ->routeNamePrefix('demo.unpaginated.orders')
            ->inertiaPropName('unpaginatedTable')
            ->allowGuestMutations()
            ->allowColumnVisibility(true)
            ->allowColumnOrdering(true)
            ->allowColumnPinning(true)
            ->allowColumnResizing(true)
            ->allowMultiSort(true, maxColumns: 3)
            ->allowRowSelection(true, allowSelectAllMatching: false)
            ->selection(static fn (SelectionConfig $selection): SelectionConfig => $selection->allowSelectAllMatching(false))
            ->allowClipboardCopy(true)
            ->contextMenu(true)
            ->debug(true);
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::auto()
            ->placeholder('Search order #, customer, or email...');
    }

    public function columns(): array
    {
        $canMutate = static fn (Request $request): bool => $request->user()?->role?->canMutate() === true;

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

            TextColumn::make('customer_email', 'Email')
                ->width('210px')
                ->sortable()
                ->searchable()
                ->pinnable(),

            TextColumn::make('team_name', 'Team')
                ->width('145px')
                ->attribute('team.name')
                ->pinnable(),

            BadgeColumn::make('category', 'Category')
                ->width('135px')
                ->sortable()
                ->pinnable()
                ->component(
                    BadgeCell::make()
                        ->labels(array_column(OrderCategory::options(), 'label', 'value'))
                        ->colors([
                            'electronics' => 'info',
                            'software' => 'success',
                            'furniture' => 'warning',
                            'services' => 'neutral',
                        ]),
                ),

            BooleanColumn::make('is_priority', 'Priority')
                ->width('120px')
                ->value(static fn (Order $order): bool => ($order->metadata['priority_tier'] ?? null) === 'vip')
                ->sortable(static function (Builder $query, string $direction): void {
                    self::applyPrioritySort($query, $direction);
                })
                ->pinnable()
                ->component(
                    ToggleCell::make()
                        ->onLabel('VIP')
                        ->offLabel('Standard')
                        ->authorize($canMutate)
                        ->saveUsing(static function (Order $order, bool $enabled): ComponentInteractionResult {
                            $metadata = is_array($order->metadata) ? $order->metadata : [];
                            $metadata['priority_tier'] = $enabled ? 'vip' : 'standard';
                            $order->forceFill(['metadata' => $metadata])->save();

                            $fresh = $order->fresh(['team', 'customer']) ?? $order;

                            return ComponentInteractionResult::updated($fresh)
                                ->message($enabled
                                    ? "Marked {$order->order_number} as VIP priority."
                                    : "Set {$order->order_number} to Standard priority.");
                        }),
                ),

            NumberColumn::make('items_count', 'Items')
                ->width('105px')
                ->decimals(0)
                ->suffix(' pcs')
                ->alignRight()
                ->sortable()
                ->unindexedOk()
                ->pinnable(),

            MoneyColumn::make('amount_cents', 'Amount')
                ->width('135px')
                ->currencyColumn('currency')
                ->inCents(true)
                ->alignRight()
                ->sortable()
                ->pinnable(),

            TextColumn::make('channel', 'Channel')
                ->width('115px')
                ->jsonPath('metadata->channel')
                ->pinnable(),

            DateColumn::make('ordered_at', 'Ordered')
                ->width('185px')
                ->sortable()
                ->defaultSort('desc')
                ->format('datetime')
                ->pinnable(),

            TextColumn::make('notes', 'Notes')
                ->width('260px')
                ->pinnable(),

            BadgeColumn::make('status', 'Status')
                ->width('150px')
                ->sortable()
                ->pinnable()
                ->defaultPin(PinPosition::Right)
                ->component(
                    SelectCell::make()
                        ->options(OrderStatus::class)
                        ->colors([
                            'pending' => 'warning',
                            'processing' => 'info',
                            'completed' => 'success',
                            'cancelled' => 'danger',
                        ])
                        ->authorize($canMutate)
                        ->saveUsing(static function (Order $order, mixed $value): ComponentInteractionResult {
                            $statusValue = $value instanceof OrderStatus ? $value->value : (string) $value;
                            $order->forceFill(['status' => $statusValue])->save();

                            $fresh = $order->fresh(['team', 'customer']) ?? $order;

                            return ComponentInteractionResult::updated($fresh)
                                ->message("Updated {$order->order_number} status.");
                        }),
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
}
