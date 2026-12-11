<?php

declare(strict_types=1);

namespace App\Tables;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Models\Order;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Columns\BadgeColumn;
use Tabula\Columns\ColumnSet;
use Tabula\Columns\DateColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\CodeCell;
use Tabula\Components\Cells\EnumCell;
use Tabula\Components\Cells\TruncatedTextCell;
use Tabula\Enums\NullsPosition;
use Tabula\Enums\PaginationMode;
use Tabula\Enums\TransportMode;
use Tabula\Filters\BooleanFilter;
use Tabula\Filters\NumberRangeFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;
use Tabula\Views\PresetView;

/**
 * Showcase table for ColumnSets, Preset/Saved/Locked Views, schema migrations,
 * preference/state drivers, and ShareableSnapshots.
 *
 * @extends AbstractTable<Order>
 */
final class ViewsAndIoOrdersTable extends AbstractTable
{
    public const SESSION_PREFERENCE_DRIVER_KEY = 'tabula_demo.views_io.preference_driver';

    public const SESSION_STATE_DRIVER_KEY = 'tabula_demo.views_io.state_driver';

    public const SESSION_DEFAULT_VIEW_KEY = 'tabula_demo.views_io.default_view';

    /** @var list<string> */
    public const ALLOWED_PREFERENCE_DRIVERS = ['database', 'session', 'client'];

    /** @var list<string> */
    public const ALLOWED_STATE_DRIVERS = ['url', 'session', 'database'];

    /** @var list<string> */
    public const ALLOWED_DEFAULT_VIEWS = ['active_pipeline', 'high_value_usd', 'unshipped_backlog', 'none'];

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

    public function resolvePreferenceDriver(?Request $request = null): string
    {
        return $this->resolveAllowlistedOption(
            $request ?? $this->resolveCurrentRequest(),
            'preference_driver',
            self::SESSION_PREFERENCE_DRIVER_KEY,
            self::ALLOWED_PREFERENCE_DRIVERS,
            'database',
        );
    }

    public function resolveStateDriver(?Request $request = null): string
    {
        return $this->resolveAllowlistedOption(
            $request ?? $this->resolveCurrentRequest(),
            'state_driver',
            self::SESSION_STATE_DRIVER_KEY,
            self::ALLOWED_STATE_DRIVERS,
            'url',
        );
    }

    public function resolveDefaultView(?Request $request = null): string
    {
        return $this->resolveAllowlistedOption(
            $request ?? $this->resolveCurrentRequest(),
            'default_view',
            self::SESSION_DEFAULT_VIEW_KEY,
            self::ALLOWED_DEFAULT_VIEWS,
            'active_pipeline',
        );
    }

    public function defaultView(Request $request): ?string
    {
        $selected = $this->resolveDefaultView($request);

        return $selected === 'none' ? null : "preset:{$selected}";
    }

    public function schemaVersion(): int
    {
        return 2;
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    public function migrateSavedState(array $state, int $fromVersion): array
    {
        if ($fromVersion >= 2) {
            return $state;
        }

        $aliases = [
            'order_no' => 'order_number',
            'customer' => 'customer_name',
            'total_cents' => 'amount_cents',
        ];

        $remapList = static function (mixed $items) use ($aliases): mixed {
            if (! is_array($items)) {
                return $items;
            }

            return array_values(array_map(
                static fn (mixed $item): mixed => is_string($item) ? ($aliases[$item] ?? $item) : $item,
                $items,
            ));
        };

        $remapMap = static function (mixed $map) use ($aliases): mixed {
            if (! is_array($map)) {
                return $map;
            }

            $remapped = [];

            foreach ($map as $key => $value) {
                $targetKey = is_string($key) ? ($aliases[$key] ?? $key) : $key;

                if (! array_key_exists($targetKey, $remapped)) {
                    $remapped[$targetKey] = $value;
                }
            }

            return $remapped;
        };

        if (isset($state['filters'])) {
            $state['filters'] = $remapMap($state['filters']);
        }

        if (isset($state['sort']) && is_array($state['sort'])) {
            $state['sort'] = array_values(array_map(static function (mixed $clause) use ($aliases): mixed {
                if (! is_array($clause) || ! is_string($clause['column'] ?? null)) {
                    return $clause;
                }

                $clause['column'] = $aliases[$clause['column']] ?? $clause['column'];

                return $clause;
            }, $state['sort']));
        }

        if (isset($state['columns']) && is_array($state['columns'])) {
            foreach (['visible', 'order'] as $listKey) {
                if (isset($state['columns'][$listKey])) {
                    $state['columns'][$listKey] = $remapList($state['columns'][$listKey]);
                }
            }

            if (isset($state['columns']['widths'])) {
                $state['columns']['widths'] = $remapMap($state['columns']['widths']);
            }

            if (isset($state['columns']['pinned']) && is_array($state['columns']['pinned'])) {
                foreach (['left', 'right'] as $side) {
                    if (isset($state['columns']['pinned'][$side])) {
                        $state['columns']['pinned'][$side] = $remapList($state['columns']['pinned'][$side]);
                    }
                }
            }
        }

        return $state;
    }

    public function configure(TableConfig $config): void
    {
        $request = $this->resolveCurrentRequest();

        $config
            ->paginationMode(PaginationMode::Offset)
            ->transport(TransportMode::TanStackQuery)
            ->urlParamPrefix('orders')
            ->inertiaPropName('viewsOrdersTable')
            ->routeNamePrefix('demo.saved-views')
            ->allowGuestMutations()
            ->allowSavedViews(enabled: true, allowShared: true)
            ->preferenceDriver($this->resolvePreferenceDriver($request))
            ->stateDriver($this->resolveStateDriver($request))
            ->manageLockedViews(static fn (Request $req): bool => $req->user()?->role === UserRole::Admin)
            ->shareableSnapshots(enabled: true, ttlDays: 30)
            ->allowColumnResizing(true)
            ->allowColumnOrdering(true)
            ->perPageOptions([10, 25, 50])
            ->defaultPerPage(10);
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make()
            ->columns(['order_number', 'customer_name', 'customer_email', 'notes'])
            ->placeholder('Search orders by #, customer, or notes...');
    }

    public function columnSets(): array
    {
        return [
            ColumnSet::make('operations', 'Operations', [
                'order_number',
                'customer_name',
                'status',
                'category',
                'items_count',
                'ordered_at',
            ]),

            ColumnSet::make('finance', 'Finance', [
                'order_number',
                'customer_name',
                'status',
                'amount_cents',
                'currency',
                'ordered_at',
            ]),

            ColumnSet::make('fulfillment', 'Fulfillment', [
                'order_number',
                'customer_name',
                'items_count',
                'shipped_at',
                'ordered_at',
                'notes',
            ]),
        ];
    }

    public function presetViews(): array
    {
        $selectedDefaultView = $this->resolveDefaultView();

        return [
            PresetView::make('active_pipeline', 'Active Pipeline')
                ->group('Team Workflows')
                ->filters(['status' => OrderStatus::Processing->value])
                ->sort([['column' => 'ordered_at', 'direction' => 'desc']])
                ->visibleColumns([
                    'order_number',
                    'customer_name',
                    'status',
                    'category',
                    'items_count',
                    'amount_cents',
                    'currency',
                    'ordered_at',
                ])
                ->columnOrder([
                    'order_number',
                    'status',
                    'customer_name',
                    'category',
                    'items_count',
                    'amount_cents',
                    'currency',
                    'ordered_at',
                ])
                ->widths([
                    'order_number' => 150,
                    'customer_name' => 220,
                    'amount_cents' => 140,
                ])
                ->pinned(true)
                ->default($selectedDefaultView === 'active_pipeline'),

            PresetView::make('high_value_usd', 'High-Value USD')
                ->group('Finance')
                ->filters([
                    'currency' => 'USD',
                    'amount_cents' => ['min' => 1000],
                ])
                ->sort([['column' => 'amount_cents', 'direction' => 'desc']])
                ->visibleColumns([
                    'order_number',
                    'customer_name',
                    'amount_cents',
                    'currency',
                    'status',
                    'ordered_at',
                ])
                ->columnOrder([
                    'order_number',
                    'amount_cents',
                    'currency',
                    'customer_name',
                    'status',
                    'ordered_at',
                ])
                ->widths([
                    'amount_cents' => 160,
                    'customer_name' => 240,
                ]),

            PresetView::make('unshipped_backlog', 'Unshipped Backlog')
                ->group('Fulfillment')
                ->filters(['is_shipped' => 'false'])
                ->sort([['column' => 'ordered_at', 'direction' => 'asc']])
                ->visibleColumns([
                    'order_number',
                    'customer_name',
                    'status',
                    'items_count',
                    'shipped_at',
                    'ordered_at',
                    'notes',
                ])
                ->columnOrder([
                    'order_number',
                    'ordered_at',
                    'customer_name',
                    'items_count',
                    'status',
                    'shipped_at',
                    'notes',
                ])
                ->widths([
                    'order_number' => 150,
                    'notes' => 260,
                ]),
        ];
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

            NumberColumn::make('items_count', 'Items')
                ->sortable()
                ->unindexedOk()
                ->alignRight(),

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

            TextColumn::make('notes', 'Notes')
                ->sortable()
                ->unindexedOk()
                ->component(TruncatedTextCell::make()->maxLength(36)->expandable(true)),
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

            BooleanFilter::make('is_shipped', 'Shipped')
                ->trueQuery(static function (Builder $query): void {
                    $query->whereNotNull($query->getModel()->qualifyColumn('shipped_at'));
                })
                ->falseQuery(static function (Builder $query): void {
                    $query->whereNull($query->getModel()->qualifyColumn('shipped_at'));
                }),

            NumberRangeFilter::make('amount_cents', 'Amount ($)')
                ->multiplier(100),
        ];
    }

    /**
     * @param  list<string>  $allowed
     */
    private function resolveAllowlistedOption(
        ?Request $request,
        string $queryKey,
        string $sessionKey,
        array $allowed,
        string $default,
    ): string {
        $fromQuery = $request?->query($queryKey);

        if (is_string($fromQuery) && in_array($fromQuery, $allowed, true)) {
            if ($request !== null && $request->hasSession()) {
                $request->session()->put($sessionKey, $fromQuery);
            }

            return $fromQuery;
        }

        if ($request !== null && $request->hasSession()) {
            $stored = $request->session()->get($sessionKey);

            if (is_string($stored) && in_array($stored, $allowed, true)) {
                return $stored;
            }
        }

        return $default;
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
