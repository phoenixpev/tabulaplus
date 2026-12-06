<?php

declare(strict_types=1);

namespace App\Tables;

use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Columns\ComputedColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\CodeCell;
use Tabula\Components\Cells\EditableNumberCell;
use Tabula\Components\Cells\MoneyCell;
use Tabula\Enums\PaginationMode;
use Tabula\Enums\TransportMode;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;

/**
 * Nested scoped sub-table for Order line items, resolved via parent context and tb_sc_* scope tokens.
 *
 * @extends AbstractTable<OrderItem>
 */
final class OrderLineItemsTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

    /**
     * @return Builder<OrderItem>
     */
    public function query(): Builder
    {
        $query = OrderItem::query()->with(['order', 'product']);
        $parent = $this->context()->parent('order');

        if ($parent instanceof Order) {
            $query->where('order_id', $parent->id);
        }

        return $query;
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->paginationMode(PaginationMode::Offset)
            ->transport(TransportMode::Fetch)
            ->inertiaPropName('orderLineItemsTable')
            ->routeNamePrefix('demo.details-and-querying.line-items')
            ->allowGuestMutations()
            ->perPageOptions([5, 10, 25])
            ->defaultPerPage(5);
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make()
            ->columns(['sku', 'name'])
            ->placeholder('Search line item SKU or product...');
    }

    public function columns(): array
    {
        $canMutate = static fn (Request $request): bool => $request->user()?->role?->canMutate() === true;

        return [
            TextColumn::make('sku', 'SKU')
                ->sortable()
                ->searchable()
                ->component(CodeCell::make()->copyable(true)),

            TextColumn::make('name', 'Product')
                ->sortable()
                ->unindexedOk()
                ->searchable(),

            NumberColumn::make('quantity', 'Qty')
                ->sortable()
                ->unindexedOk()
                ->alignRight()
                ->component(
                    EditableNumberCell::make()
                        ->min(1)
                        ->max(99)
                        ->authorize($canMutate),
                ),

            MoneyColumn::make('unit_price_cents', 'Unit Price')
                ->sortable()
                ->unindexedOk()
                ->alignRight()
                ->currencyColumn('currency')
                ->inCents(true),

            ComputedColumn::make('line_total_cents', 'Line Total')
                ->value(static fn (OrderItem $item): int => $item->quantity * $item->unit_price_cents)
                ->alignRight()
                ->component(
                    MoneyCell::make()
                        ->currencyColumn('currency')
                        ->inCents(true),
                ),

            TextColumn::make('product_tier', 'Tier')
                ->attribute('product.sku')
                ->with(['product'])
                ->value(static fn (OrderItem $item): string => (string) ($item->product?->attributes['tier'] ?? 'standard')),
        ];
    }
}
