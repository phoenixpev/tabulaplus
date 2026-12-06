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
use Tabula\Actions\SelectionConfig;
use Tabula\Columns\BadgeColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\EnumCell;
use Tabula\Enums\PaginationMode;
use Tabula\Enums\TransportMode;
use Tabula\Filters\SelectFilter;
use Tabula\Query\TableQueryContext;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;

/**
 * Showcase table demonstrating Tabula's separate-page pagination (`paginateAsPages(true)` / `urlHistoryMode('push')`),
 * where each paginated page acts as a standalone browser history entry across Inertia and TanStack Query transports.
 *
 * @extends AbstractTable<Order>
 */
final class PaginatedPagesOrdersTable extends AbstractTable
{
    public const SESSION_KEY = 'demo.paginated_pages.mode';

    public const DEFAULT_URL_HISTORY_MODE = 'push';

    public const DEFAULT_TRANSPORT = 'inertia';

    /** @var list<string> */
    public const ALLOWED_URL_HISTORY_MODES = ['push', 'replace'];

    /** @var list<string> */
    public const ALLOWED_TRANSPORTS = ['inertia', 'tanstack-query'];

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
     *     url_history_mode: 'push'|'replace',
     *     transport: 'inertia'|'tanstack-query',
     * }
     */
    public function showcaseMode(?Request $request = null, bool $includeQuery = true): array
    {
        $resolvedRequest = $request ?? $this->resolveCurrentRequest();
        $sessionValues = $this->readShowcaseSession($resolvedRequest);
        $querySource = $includeQuery ? $resolvedRequest : null;

        /** @var 'push'|'replace' $urlHistoryMode */
        $urlHistoryMode = $this->resolveAllowlistedOption(
            $querySource,
            $sessionValues,
            'url_history_mode',
            self::ALLOWED_URL_HISTORY_MODES,
            self::DEFAULT_URL_HISTORY_MODE,
        );

        /** @var 'inertia'|'tanstack-query' $transport */
        $transport = $this->resolveAllowlistedOption(
            $querySource,
            $sessionValues,
            'transport',
            self::ALLOWED_TRANSPORTS,
            self::DEFAULT_TRANSPORT,
        );

        return [
            'url_history_mode' => $urlHistoryMode,
            'transport' => $transport,
        ];
    }

    public function configure(TableConfig $config): void
    {
        $mode = $this->showcaseMode();

        $config
            ->paginationMode(PaginationMode::Offset)
            ->paginateAsPages($mode['url_history_mode'] === 'push')
            ->transport($mode['transport'] === 'inertia' ? TransportMode::Inertia : TransportMode::TanStackQuery)
            ->inertiaPropName('paginatedPagesTable')
            ->routeNamePrefix('demo.paginated-pages')
            ->defaultPerPage(10)
            ->perPageOptions([5, 10, 25])
            ->allowRowPinning(true)
            ->selection(static function (SelectionConfig $selection): void {
                $selection->pinSelectedRows(true);
            })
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
        return [
            TextColumn::make('order_number', 'Order #')
                ->sortable()
                ->searchable()
                ->monospace(),

            TextColumn::make('customer_name', 'Customer')
                ->sortable()
                ->searchable(),

            TextColumn::make('team_name', 'Team')
                ->attribute('team.name')
                ->with(['team']),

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

            MoneyColumn::make('amount_cents', 'Amount')
                ->sortable()
                ->alignRight()
                ->currencyColumn('currency')
                ->inCents(true),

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
        ];
    }

    public function transformRow(array $serializedRow, mixed $row, TableQueryContext $context): array
    {
        if ($row instanceof Order) {
            $meta = is_array($serializedRow['meta'] ?? null) ? $serializedRow['meta'] : [];
            $meta['customer_email'] = $row->customer_email;
            $meta['currency'] = $row->currency;
            $serializedRow['meta'] = $meta;
        }

        return $serializedRow;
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
}
