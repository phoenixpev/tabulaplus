<?php

declare(strict_types=1);

namespace App\Tables;

use App\Enums\OrderStatus;
use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Columns\BadgeColumn;
use Tabula\Columns\Column;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\CodeCell;
use Tabula\Components\Cells\EnumCell;
use Tabula\Enums\PaginationMode;
use Tabula\Enums\TransportMode;
use Tabula\Search\SearchConfig;
use Tabula\Security\TableGuardrails;
use Tabula\TableConfig;

/**
 * Shared base table encapsulating common Order query scoping, configuration guardrails, and identity columns.
 *
 * @extends AbstractTable<Order>
 */
abstract class AbstractDemoOrderTable extends AbstractTable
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
        return Order::query()->with(['customer', 'team']);
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make()
            ->columns(['order_number', 'customer_name', 'customer_email'])
            ->placeholder('Search order #, customer, or email...');
    }

    public function configure(TableConfig $config): void
    {
        $this->configureBase($config);
    }

    protected function configureBase(TableConfig $config): void
    {
        $config
            ->paginationMode(PaginationMode::Offset)
            ->transport(TransportMode::TanStackQuery)
            ->perPageOptions([10, 25, 50])
            ->defaultPerPage(10)
            ->allowMultiSort(true, maxColumns: 3)
            ->allowGuestMutations()
            ->guardrails(static function (TableGuardrails $guardrails): void {
                $guardrails
                    ->maxFilterCount(10)
                    ->maxSearchTerms(6);
            })
            ->debug(true);
    }

    protected function canMutate(Request $request): bool
    {
        return $request->user()?->role?->canMutate() === true;
    }

    /**
     * @return list<Column<Order>>
     */
    protected function orderIdentityColumns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #')
                ->sortable()
                ->searchable()
                ->mobilePrimary()
                ->component(CodeCell::make()->copyable(true)),

            TextColumn::make('customer_name', 'Customer')
                ->sortable()
                ->searchable(),

            TextColumn::make('team_name', 'Team')
                ->attribute('team.name')
                ->with(['team']),

            BadgeColumn::make('status', 'Status')
                ->sortable()
                ->mobileBadge()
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
        ];
    }
}
