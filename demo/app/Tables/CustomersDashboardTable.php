<?php

declare(strict_types=1);

namespace App\Tables;

use App\Models\Customer;
use App\Models\Team;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Columns\CountColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\TextColumn;
use Tabula\Enums\PaginationMode;
use Tabula\Enums\TransportMode;
use Tabula\Filters\SelectFilter;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;

/**
 * Linked customer directory table paired with InvoicesDashboardTable on /demo/views-and-io.
 *
 * @extends AbstractTable<Customer>
 */
final class CustomersDashboardTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

    /**
     * @return Builder<Customer>
     */
    public function query(): Builder
    {
        return Customer::query()->with(['team']);
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->paginationMode(PaginationMode::Offset)
            ->transport(TransportMode::TanStackQuery)
            ->urlParamPrefix('customers')
            ->inertiaPropName('customersTable')
            ->routeNamePrefix('demo.views-and-io.customers')
            ->allowRowSelection(true, false)
            ->perPageOptions([5, 10, 25])
            ->defaultPerPage(5);
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make()
            ->columns(['name', 'email', 'company'])
            ->placeholder('Search customer name, email, or company...');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('id', 'Customer ID')
                ->sortable()
                ->hiddenByDefault(true),

            TextColumn::make('name', 'Customer')
                ->sortable()
                ->searchable(),

            TextColumn::make('email', 'Email')
                ->sortable()
                ->searchable(),

            TextColumn::make('company', 'Company')
                ->sortable()
                ->searchable(),

            TextColumn::make('country', 'Country')
                ->sortable(),

            TextColumn::make('team_name', 'Team')
                ->attribute('team.name')
                ->with(['team']),

            CountColumn::make('orders_count', 'Orders')
                ->relation('orders')
                ->sortable()
                ->unindexedOk()
                ->alignRight(),

            DateColumn::make('created_at', 'Joined')
                ->sortable()
                ->unindexedOk()
                ->defaultSort('desc')
                ->format('date'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('team_id', 'Team')
                ->options(static fn (): array => Team::query()
                    ->orderBy('name')
                    ->pluck('name', 'id')
                    ->mapWithKeys(static fn (string $name, int|string $id): array => [(string) $id => $name])
                    ->all()),

            SelectFilter::make('country', 'Country')
                ->options(static fn (): array => Customer::query()
                    ->whereNotNull('country')
                    ->distinct()
                    ->orderBy('country')
                    ->pluck('country', 'country')
                    ->all()),
        ];
    }
}
