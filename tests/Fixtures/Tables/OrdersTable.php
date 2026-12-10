<?php

declare(strict_types=1);

namespace Tabula\Tests\Fixtures\Tables;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Columns\DateColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Contracts\FormulaColumnProvider;
use Tabula\Filters\NumberRangeFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Formulas\FormulaColumnDefinition;
use Tabula\Formulas\FormulaColumnsConfig;
use Tabula\Search\SearchConfig;
use Tabula\Summaries\Count;
use Tabula\Summaries\Sum;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;

/**
 * Deterministic golden eval fixture table covering FEAT-48 AI capabilities.
 *
 * @extends AbstractTable<Order>
 */
final class OrdersTable extends AbstractTable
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
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $provider = new class implements FormulaColumnProvider
        {
            public function formulasFor(AbstractTable $table, Request $request): array
            {
                return [];
            }

            public function fingerprintFor(AbstractTable $table, Request $request): string
            {
                return 'eval-orders';
            }

            public function create(AbstractTable $table, Request $request, FormulaColumnDefinition $definition): FormulaColumnDefinition
            {
                return $definition;
            }

            public function update(AbstractTable $table, Request $request, string $id, FormulaColumnDefinition $definition): FormulaColumnDefinition
            {
                return $definition;
            }

            public function delete(AbstractTable $table, Request $request, string $id): void {}
        };

        $config
            ->allowConditionalFormatting(true)
            ->formulaColumns(static function (FormulaColumnsConfig $formulas) use ($provider): void {
                $formulas
                    ->provider($provider)
                    ->requireTenantScope(false)
                    ->allowSqlCompilation(true)
                    ->authorizeManage(true);
            })
            ->ai(static function (AiConfig $ai): void {
                $ai
                    ->query(true)
                    ->summarize(true)
                    ->conditionalFormatting(true)
                    ->formulaColumns(true)
                    ->whatIfSimulation(true)
                    ->diagnostics(true);
            });
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #')
                ->searchable()
                ->sortable()
                ->summarize([Count::make('Orders')]),
            TextColumn::make('status', 'Status')
                ->sortable(),
            MoneyColumn::make('amount_cents', 'Amount')
                ->currency('USD')
                ->inCents(true)
                ->sortable()
                ->summarize([Sum::make('Total Amount')]),
            DateColumn::make('created_at', 'Created At')
                ->sortable(),
            TextColumn::make('internal_secret', 'Internal Secret')
                ->component(MaskedTextCell::make()),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status', 'Status')
                ->options([
                    'pending' => 'Pending',
                    'paid' => 'Paid',
                    'cancelled' => 'Cancelled',
                ]),
            NumberRangeFilter::make('amount_cents', 'Amount')
                ->multiplier(100),
        ];
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make()
            ->columns(['order_number', 'status']);
    }
}
