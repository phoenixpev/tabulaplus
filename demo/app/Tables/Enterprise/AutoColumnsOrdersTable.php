<?php

declare(strict_types=1);

namespace App\Tables\Enterprise;

use App\Enums\OrderStatus;
use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Columns\AutoColumns;
use Tabula\Enums\BroadcastMode;
use Tabula\Enums\PaginationMode;
use Tabula\Enums\TableDensity;
use Tabula\Enums\TransportMode;
use Tabula\Filters\SelectFilter;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;

/**
 * Embedded compact Orders table deriving columns automatically via AutoColumns::from(Order::class) with realtime broadcast config.
 *
 * @extends AbstractTable<Order>
 */
final class AutoColumnsOrdersTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->paginationMode(PaginationMode::Offset)
            ->transport(TransportMode::TanStackQuery)
            ->urlParamPrefix('ent_auto')
            ->inertiaPropName('autoColumnsTable')
            ->routeNamePrefix('demo.enterprise.auto-columns')
            ->listen('orders.demo', ['OrderUpdated'], BroadcastMode::Banner)
            ->defaultDensity(TableDensity::Compact)
            ->perPageOptions([10, 25, 50])
            ->defaultPerPage(10);
    }

    /**
     * @return Builder<Order>
     */
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return AutoColumns::from(Order::class)
            ->except(['id', 'team_id', 'customer_id', 'metadata', 'notes', 'documents', 'deleted_at', 'updated_at'])
            ->sortable(['order_number', 'amount_cents', 'ordered_at'])
            ->searchable(['order_number', 'customer_name'])
            ->toArray();
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status', 'Status')
                ->options(OrderStatus::class),
        ];
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::auto()
            ->placeholder('Search auto-derived orders...');
    }
}
