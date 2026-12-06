<?php

declare(strict_types=1);

namespace App\Tables;

use App\Enums\InvoiceStatus;
use App\Models\Customer;
use App\Models\Invoice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Columns\BadgeColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\CodeCell;
use Tabula\Components\Cells\EnumCell;
use Tabula\Enums\NullsPosition;
use Tabula\Enums\PaginationMode;
use Tabula\Enums\TransportMode;
use Tabula\Filters\SelectFilter;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;

/**
 * Linked invoices table driven by selected customer cohort and federated search on /demo/views-and-io.
 *
 * @extends AbstractTable<Invoice>
 */
final class InvoicesDashboardTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

    /**
     * @return Builder<Invoice>
     */
    public function query(): Builder
    {
        return Invoice::query()->with(['customer', 'order']);
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->paginationMode(PaginationMode::Offset)
            ->transport(TransportMode::TanStackQuery)
            ->urlParamPrefix('invoices')
            ->inertiaPropName('invoicesTable')
            ->routeNamePrefix('demo.views-and-io.invoices')
            ->perPageOptions([5, 10, 25])
            ->defaultPerPage(5);
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make()
            ->columns(['invoice_number', 'customer.name', 'order.order_number'])
            ->placeholder('Search invoice #, customer, or order #...');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('invoice_number', 'Invoice #')
                ->sortable()
                ->searchable()
                ->component(CodeCell::make()->copyable(true)),

            TextColumn::make('customer_name', 'Customer')
                ->attribute('customer.name')
                ->with(['customer']),

            TextColumn::make('order_number', 'Order #')
                ->attribute('order.order_number')
                ->with(['order'])
                ->component(CodeCell::make()->copyable(true)),

            BadgeColumn::make('status', 'Status')
                ->sortable()
                ->component(
                    EnumCell::make()
                        ->enum(InvoiceStatus::class)
                        ->colors([
                            'draft' => 'neutral',
                            'issued' => 'info',
                            'paid' => 'success',
                            'overdue' => 'danger',
                            'void' => 'muted',
                        ]),
                ),

            MoneyColumn::make('amount_cents', 'Amount')
                ->sortable()
                ->unindexedOk()
                ->alignRight()
                ->currencyColumn('currency')
                ->inCents(true),

            DateColumn::make('issued_at', 'Issued')
                ->sortable()
                ->defaultSort('desc')
                ->format('date'),

            DateColumn::make('due_at', 'Due')
                ->sortable()
                ->format('date'),

            DateColumn::make('paid_at', 'Paid')
                ->sortable()
                ->unindexedOk()
                ->nulls(NullsPosition::Last)
                ->format('date'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('customer_id', 'Customer')
                ->searchable()
                ->asyncOptions(
                    static fn (): Builder => Customer::query()->orderBy('name'),
                    valueKey: 'id',
                    labelKey: 'name',
                ),

            SelectFilter::make('status', 'Status')
                ->options(InvoiceStatus::options()),
        ];
    }
}
