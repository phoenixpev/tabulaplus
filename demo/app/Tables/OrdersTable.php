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
use Tabula\Columns\BadgeColumn;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\CountColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\EnumCell;
use Tabula\Enums\CountStrategy;
use Tabula\Enums\DatePreset;
use Tabula\Enums\NullsPosition;
use Tabula\Enums\PaginationMode;
use Tabula\Enums\TransportMode;
use Tabula\Filters\BooleanFilter;
use Tabula\Filters\DateRangeFilter;
use Tabula\Filters\HasRelationFilter;
use Tabula\Filters\MultiSelectFilter;
use Tabula\Filters\NumberRangeFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Filters\TrashedFilter;
use Tabula\Query\TableQueryContext;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;

/**
 * M1 flagship Orders showcase table supporting live pagination, count-strategy, and transport switching.
 *
 * @extends AbstractTable<Order>
 */
final class OrdersTable extends AbstractTable
{
    public const SESSION_KEY = 'demo.orders.showcase';

    public const DEFAULT_PAGINATION_MODE = 'offset';

    public const DEFAULT_COUNT_STRATEGY = 'exact';

    public const DEFAULT_TRANSPORT_MODE = 'tanstack-query';

    public const DEFAULT_URL_HISTORY_MODE = 'replace';

    /** @var list<string> */
    public const ALLOWED_PAGINATION_MODES = ['offset', 'simple', 'cursor'];

    /** @var list<string> */
    public const ALLOWED_COUNT_STRATEGIES = ['exact', 'estimated', 'capped', 'cached'];

    /** @var list<string> */
    public const ALLOWED_TRANSPORT_MODES = ['tanstack-query', 'inertia', 'fetch'];

    /** @var list<string> */
    public const ALLOWED_URL_HISTORY_MODES = ['replace', 'push'];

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

    /**
     * Resolve showcase mode overrides with precedence: allowlisted query param -> session -> default.
     *
     * @return array{
     *     pagination_mode: 'offset'|'simple'|'cursor',
     *     count_strategy: 'exact'|'estimated'|'capped'|'cached',
     *     transport_mode: 'tanstack-query'|'inertia'|'fetch',
     *     url_history_mode: 'replace'|'push',
     * }
     */
    public function showcaseOptions(?Request $request = null, bool $includeQuery = true): array
    {
        $resolvedRequest = $request ?? $this->resolveCurrentRequest();
        $sessionValues = $this->readShowcaseSession($resolvedRequest);
        $querySource = $includeQuery ? $resolvedRequest : null;

        /** @var 'offset'|'simple'|'cursor' $paginationMode */
        $paginationMode = $this->resolveAllowlistedOption(
            $querySource,
            $sessionValues,
            'pagination_mode',
            self::ALLOWED_PAGINATION_MODES,
            self::DEFAULT_PAGINATION_MODE,
        );

        /** @var 'exact'|'estimated'|'capped'|'cached' $countStrategy */
        $countStrategy = $this->resolveAllowlistedOption(
            $querySource,
            $sessionValues,
            'count_strategy',
            self::ALLOWED_COUNT_STRATEGIES,
            self::DEFAULT_COUNT_STRATEGY,
        );

        /** @var 'tanstack-query'|'inertia'|'fetch' $transportMode */
        $transportMode = $this->resolveAllowlistedOption(
            $querySource,
            $sessionValues,
            'transport_mode',
            self::ALLOWED_TRANSPORT_MODES,
            self::DEFAULT_TRANSPORT_MODE,
        );

        /** @var 'replace'|'push' $urlHistoryMode */
        $urlHistoryMode = $this->resolveAllowlistedOption(
            $querySource,
            $sessionValues,
            'url_history_mode',
            self::ALLOWED_URL_HISTORY_MODES,
            self::DEFAULT_URL_HISTORY_MODE,
        );

        return [
            'pagination_mode' => $paginationMode,
            'count_strategy' => $countStrategy,
            'transport_mode' => $transportMode,
            'url_history_mode' => $urlHistoryMode,
        ];
    }

    public function configure(TableConfig $config): void
    {
        $options = $this->showcaseOptions();

        $config
            ->paginationMode(PaginationMode::from($options['pagination_mode']))
            ->countStrategy(CountStrategy::from($options['count_strategy']), cap: 100, cacheTtl: 60)
            ->transport(TransportMode::from($options['transport_mode']))
            ->paginateAsPages($options['url_history_mode'] === 'push')
            ->allowColumnResizing(true)
            ->allowColumnOrdering(true)
            ->inertiaPropName('ordersTable')
            ->routeNamePrefix('demo.orders')
            ->allowMultiSort(true, maxColumns: 3)
            ->highlightSearch(true)
            ->perPageOptions([10, 25, 50])
            ->defaultPerPage(10)
            ->debug(true);
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make()
            ->columns(['order_number', 'customer_name', 'customer_email'])
            ->placeholder('Search order #, customer, or email...');
    }

    public function columns(): array
    {
        $isCursor = $this->resolvePaginationMode() === PaginationMode::Cursor;

        return [
            TextColumn::make('order_number', 'Order #')
                ->sortable()
                ->searchable()
                ->monospace(),

            TextColumn::make('customer_name', 'Customer')
                ->sortable()
                ->searchable()
                ->description('Primary order contact'),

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
                ->sortable(),

            MoneyColumn::make('amount_cents', 'Amount')
                ->sortable()
                ->alignRight()
                ->currencyColumn('currency')
                ->inCents(true),

            // Use a distinct alias so ORDER BY targets the relation count rather than orders.items_count,
            // and disable sorting in cursor mode to satisfy cursor sort safety.
            CountColumn::make('items_count', 'Items')
                ->relation('items')
                ->attribute('items_line_count')
                ->sortable(! $isCursor)
                ->unindexedOk(),

            BooleanColumn::make('is_priority', 'Priority')
                ->value(static fn (Order $order): bool => ($order->metadata['priority_tier'] ?? null) === 'vip')
                ->sortable($isCursor ? false : static function (Builder $query, string $direction): void {
                    self::applyPrioritySort($query, $direction);
                }),

            DateColumn::make('shipped_at', 'Shipped')
                ->sortable()
                ->nulls(NullsPosition::Last)
                ->coalesce('9999-12-31 23:59:59')
                ->unindexedOk(),

            DateColumn::make('ordered_at', 'Ordered')
                ->sortable()
                ->defaultSort('desc'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status', 'Status')
                ->options(OrderStatus::options()),

            MultiSelectFilter::make('category', 'Category')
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

            DateRangeFilter::make('ordered_at', 'Order Date')
                ->withPresets([
                    DatePreset::Last7Days,
                    DatePreset::Last30Days,
                    DatePreset::ThisMonth,
                    DatePreset::YearToDate,
                ]),

            NumberRangeFilter::make('amount_cents', 'Amount ($)')
                ->multiplier(100),

            TrashedFilter::make('trashed', 'Deleted'),

            HasRelationFilter::make('has_invoices', 'Invoices')
                ->relation('invoices')
                ->allowCount(true),
        ];
    }

    public function transformRow(array $serializedRow, mixed $row, TableQueryContext $context): array
    {
        if ($row instanceof Order) {
            $meta = is_array($serializedRow['meta'] ?? null) ? $serializedRow['meta'] : [];
            $meta['customer_email'] = $row->customer_email;
            $meta['currency'] = $row->currency;
            $meta['team_name'] = $row->team?->name;
            $serializedRow['meta'] = $meta;
        }

        return $serializedRow;
    }

    private function resolvePaginationMode(): PaginationMode
    {
        return PaginationMode::from($this->showcaseOptions()['pagination_mode']);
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

    /**
     * @return array<string, mixed>
     */
    private function readShowcaseSession(?Request $request): array
    {
        if ($request === null || ! $request->hasSession()) {
            return [];
        }

        $stored = $request->session()->get(self::SESSION_KEY, []);

        return is_array($stored) ? $stored : [];
    }

    /**
     * @param  array<string, mixed>  $sessionValues
     * @param  list<string>  $allowed
     */
    private function resolveAllowlistedOption(
        ?Request $request,
        array $sessionValues,
        string $key,
        array $allowed,
        string $default,
    ): string {
        $queryValue = $request?->query($key);

        if (is_string($queryValue) && in_array($queryValue, $allowed, true)) {
            return $queryValue;
        }

        $sessionValue = $sessionValues[$key] ?? null;

        if (is_string($sessionValue) && in_array($sessionValue, $allowed, true)) {
            return $sessionValue;
        }

        return $default;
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
