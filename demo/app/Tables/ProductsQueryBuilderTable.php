<?php

declare(strict_types=1);

namespace App\Tables;

use App\Enums\OrderCategory;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tabula\AbstractTable;
use Tabula\Columns\BadgeColumn;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\BadgeCell;
use Tabula\Components\Cells\CodeCell;
use Tabula\Components\Cells\EnumCell;
use Tabula\Contracts\DataSource;
use Tabula\DataSources\QueryBuilderDataSource;
use Tabula\Enums\PaginationMode;
use Tabula\Enums\TransportMode;
use Tabula\Filters\BooleanFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;

/**
 * QueryBuilderDataSource showcase table hydrated via deferred Inertia prop on /demo/view-modes.
 *
 * @extends AbstractTable<object>
 */
final class ProductsQueryBuilderTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

    /**
     * @return DataSource<object>
     */
    public function dataSource(): DataSource
    {
        return QueryBuilderDataSource::make(
            static fn (): QueryBuilder => DB::table('products'),
            'id',
        );
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->paginationMode(PaginationMode::Offset)
            ->transport(TransportMode::TanStackQuery)
            ->urlParamPrefix('pqb')
            ->inertiaPropName('queryBuilderProductsTable')
            ->routeNamePrefix('demo.view-modes.products-query-builder')
            ->perPageOptions([5, 10, 20])
            ->defaultPerPage(5);
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make()
            ->columns(['sku', 'name', 'category'])
            ->placeholder('Search query-builder products...');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('sku', 'SKU')
                ->sortable()
                ->searchable()
                ->component(CodeCell::make()->copyable(true)),

            TextColumn::make('name', 'Product Name')
                ->sortable()
                ->searchable(),

            TextColumn::make('category', 'Category')
                ->sortable()
                ->component(EnumCell::make()->enum(OrderCategory::class)),

            MoneyColumn::make('unit_price_cents', 'Unit Price')
                ->sortable()
                ->alignRight()
                ->currencyColumn('currency')
                ->inCents(true),

            NumberColumn::make('stock_qty', 'Stock')
                ->sortable()
                ->alignRight(),

            BooleanColumn::make('is_active', 'Active')
                ->sortable(),

            BadgeColumn::make('tier', 'Tier')
                ->jsonPath('attributes->tier')
                ->value(static function (object $row): string {
                    $raw = $row->attributes ?? null;
                    $decoded = is_string($raw) ? json_decode($raw, true) : (is_array($raw) ? $raw : []);

                    return is_array($decoded) ? (string) ($decoded['tier'] ?? 'core') : 'core';
                })
                ->component(
                    BadgeCell::make()->colors([
                        'enterprise' => 'warning',
                        'pro' => 'info',
                        'core' => 'neutral',
                    ]),
                ),

            NumberColumn::make('sort_order', 'Order')
                ->sortable()
                ->defaultSort('asc')
                ->alignRight(),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('category', 'Category')
                ->options(OrderCategory::options()),

            BooleanFilter::make('is_active', 'Active'),
        ];
    }
}
