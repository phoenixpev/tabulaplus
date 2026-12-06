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
use Tabula\Enums\PinPosition;
use Tabula\Enums\SearchMode;
use Tabula\Enums\TableDensity;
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
use Tabula\Sorting\SortByRelation;
use Tabula\TableConfig;

/**
 * M1 flagship Orders showcase table supporting live pagination, count-strategy, and transport switching.
 *
 * @extends AbstractTable<Order>
 */
final class OrdersTable extends AbstractTable
{
    public const SESSION_KEY = 'demo.orders.showcase';

    public const DISPLAY_SESSION_KEY = 'demo.orders.showcase_display';

    public const DEFAULT_PAGINATION_MODE = 'offset';

    public const DEFAULT_COUNT_STRATEGY = 'exact';

    public const DEFAULT_TRANSPORT_MODE = 'tanstack-query';

    public const DEFAULT_URL_HISTORY_MODE = 'replace';

    public const DEFAULT_SEARCH_MODE = 'contains';

    public const DEFAULT_DENSITY = 'comfortable';

    public const DEFAULT_THEME = 'default';

    /** @var list<string> */
    public const ALLOWED_PAGINATION_MODES = ['offset', 'simple', 'cursor', 'load_more'];

    /** @var list<string> */
    public const ALLOWED_COUNT_STRATEGIES = ['exact', 'estimated', 'capped', 'cached'];

    /** @var list<string> */
    public const ALLOWED_TRANSPORT_MODES = ['tanstack-query', 'inertia', 'fetch'];

    /** @var list<string> */
    public const ALLOWED_URL_HISTORY_MODES = ['replace', 'push'];

    /** @var list<string> */
    public const ALLOWED_SEARCH_MODES = ['contains', 'starts_with', 'exact'];

    /** @var list<string> */
    public const ALLOWED_DENSITIES = ['compact', 'comfortable', 'spacious'];

    /** @var list<string> */
    public const ALLOWED_THEMES = ['default', 'minimal'];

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
     *     pagination_mode: 'offset'|'simple'|'cursor'|'load_more',
     *     count_strategy: 'exact'|'estimated'|'capped'|'cached',
     *     transport_mode: 'tanstack-query'|'inertia'|'fetch',
     *     url_history_mode: 'replace'|'push',
     * }
     */
    public function showcaseOptions(?Request $request = null, bool $includeQuery = true): array
    {
        $resolvedRequest = $request ?? $this->resolveCurrentRequest();
        $sessionValues = $this->readShowcaseSession($resolvedRequest, self::SESSION_KEY);
        $querySource = $includeQuery ? $resolvedRequest : null;

        /** @var 'offset'|'simple'|'cursor'|'load_more' $paginationMode */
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

    /**
     * Resolve extended display options (search mode, density, theme, scroll-load, multi-sort) separately from SESSION_KEY.
     *
     * @return array{
     *     search_mode: 'contains'|'starts_with'|'exact',
     *     density: 'compact'|'comfortable'|'spacious',
     *     theme: 'default'|'minimal',
     *     auto_load_on_scroll: bool,
     *     multi_default_sort: bool,
     * }
     */
    public function showcaseDisplayOptions(?Request $request = null, bool $includeQuery = true): array
    {
        $resolvedRequest = $request ?? $this->resolveCurrentRequest();
        $sessionValues = $this->readShowcaseSession($resolvedRequest, self::DISPLAY_SESSION_KEY);
        $querySource = $includeQuery ? $resolvedRequest : null;

        /** @var 'contains'|'starts_with'|'exact' $searchMode */
        $searchMode = $this->resolveAllowlistedOption(
            $querySource,
            $sessionValues,
            'search_mode',
            self::ALLOWED_SEARCH_MODES,
            self::DEFAULT_SEARCH_MODE,
        );

        /** @var 'compact'|'comfortable'|'spacious' $density */
        $density = $this->resolveAllowlistedOption(
            $querySource,
            $sessionValues,
            'density',
            self::ALLOWED_DENSITIES,
            self::DEFAULT_DENSITY,
        );

        /** @var 'default'|'minimal' $theme */
        $theme = $this->resolveAllowlistedOption(
            $querySource,
            $sessionValues,
            'theme',
            self::ALLOWED_THEMES,
            self::DEFAULT_THEME,
        );

        return [
            'search_mode' => $searchMode,
            'density' => $density,
            'theme' => $theme,
            'auto_load_on_scroll' => $this->resolveAllowlistedBool($querySource, $sessionValues, 'auto_load_on_scroll', false),
            'multi_default_sort' => $this->resolveAllowlistedBool($querySource, $sessionValues, 'multi_default_sort', false),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $options = $this->showcaseOptions();
        $display = $this->showcaseDisplayOptions();

        $config
            ->paginationMode(PaginationMode::from($options['pagination_mode']))
            ->autoLoadOnScroll($display['auto_load_on_scroll'])
            ->includeCursorTotal(true)
            ->clampOutOfRangePage(true)
            ->countStrategy(CountStrategy::from($options['count_strategy']), cap: 100, cacheTtl: 60)
            ->transport(TransportMode::from($options['transport_mode']))
            ->paginateAsPages($options['url_history_mode'] === 'push')
            ->defaultDensity(TableDensity::from($display['density']))
            ->theme($display['theme'])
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
        $display = $this->showcaseDisplayOptions();

        return SearchConfig::make()
            ->columns(['order_number', 'customer_name', 'customer_email'])
            ->mode(SearchMode::from($display['search_mode']))
            ->placeholder('Search order #, customer, or email...');
    }

    public function columns(): array
    {
        $mode = $this->resolvePaginationMode();
        $display = $this->showcaseDisplayOptions();
        $isCursorLike = in_array($mode, [PaginationMode::Cursor, PaginationMode::LoadMore], true);

        $statusColumn = BadgeColumn::make('status', 'Status')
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
            );

        if ($display['multi_default_sort']) {
            $statusColumn->defaultSort('desc', priority: 1);
        }

        return [
            TextColumn::make('order_number', 'Order #')
                ->sortable()
                ->searchable()
                ->monospace()
                ->defaultPin(PinPosition::Left)
                ->meta([
                    'theme' => $display['theme'],
                    'auto_load_on_scroll' => $display['auto_load_on_scroll'],
                    'multi_default_sort' => $display['multi_default_sort'],
                ]),

            TextColumn::make('customer_name', 'Customer')
                ->sortable($isCursorLike ? false : SortByRelation::belongsTo('customer', 'name'))
                ->searchable()
                ->description('Primary order contact'),

            $statusColumn,

            TextColumn::make('category', 'Category')
                ->sortable(),

            MoneyColumn::make('amount_cents', 'Amount')
                ->sortable()
                ->alignRight()
                ->currencyColumn('currency')
                ->inCents(true)
                ->unit('FX'),

            // Use a distinct alias so ORDER BY targets the relation count rather than orders.items_count,
            // and disable sorting in cursor/load_more mode to satisfy cursor sort safety.
            CountColumn::make('items_count', 'Items')
                ->relation('items')
                ->attribute('items_line_count')
                ->decimals(0)
                ->suffix(' pcs')
                ->sortable(! $isCursorLike)
                ->unindexedOk(),

            BooleanColumn::make('is_priority', 'Priority')
                ->value(static fn (Order $order): bool => ($order->metadata['priority_tier'] ?? null) === 'vip')
                ->sortable($isCursorLike ? false : static function (Builder $query, string $direction): void {
                    self::applyPrioritySort($query, $direction);
                }),

            DateColumn::make('shipped_at', 'Shipped')
                ->sortable()
                ->nulls(NullsPosition::Last)
                ->coalesce('9999-12-31 23:59:59')
                ->highlightWhenPast('warning', 'Shipped date is in the past')
                ->unindexedOk(),

            DateColumn::make('ordered_at', 'Ordered')
                ->sortable()
                ->defaultSort(
                    $display['multi_default_sort'] ? 'asc' : 'desc',
                    priority: $display['multi_default_sort'] ? 2 : 0,
                ),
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
    private function readShowcaseSession(?Request $request, string $sessionKey): array
    {
        if ($request === null || ! $request->hasSession()) {
            return [];
        }

        $stored = $request->session()->get($sessionKey, []);

        return is_array($stored) ? $stored : [];
    }

    /**
     * @param  array<string, mixed>  $sessionValues
     */
    private function resolveAllowlistedBool(
        ?Request $request,
        array $sessionValues,
        string $key,
        bool $default,
    ): bool {
        if ($request !== null && $request->query->has($key)) {
            $parsedQuery = filter_var($request->query->get($key), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

            if ($parsedQuery !== null) {
                return $parsedQuery;
            }
        }

        if (array_key_exists($key, $sessionValues)) {
            $parsedSession = filter_var($sessionValues[$key], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

            if ($parsedSession !== null) {
                return $parsedSession;
            }
        }

        return $default;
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
