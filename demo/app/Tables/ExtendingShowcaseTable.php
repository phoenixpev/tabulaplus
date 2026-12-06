<?php

declare(strict_types=1);

namespace App\Tables;

use App\Enums\OrderStatus;
use App\Models\Team;
use App\Tables\Actions\BulkReassignTeamAction;
use App\Tables\Actions\EscalateOrderAction;
use App\Tables\Columns\OrderMarginColumn;
use App\Tables\Columns\SlaDeadlineColumn;
use App\Tables\Components\PriorityRatingCell;
use App\Tables\Components\QuantityStepperCell;
use App\Tables\Filters\SlaHealthFilter;
use App\Tables\Views\CompactLedgerView;
use Illuminate\Http\Request;
use Tabula\Columns\DateColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Enums\NullsPosition;
use Tabula\Filters\SelectFilter;
use Tabula\TableConfig;
use Tabula\Views\Modes\TableView;

/**
 * M8 Extending Tabula showcase combining custom AbstractTable, Column, MoneyColumn, CellComponent,
 * Filter, RowAction, BulkAction, and TableViewMode subclasses.
 */
final class ExtendingShowcaseTable extends AbstractDemoOrderTable
{
    public function configure(TableConfig $config): void
    {
        $this->configureBase($config);

        $config
            ->inertiaPropName('extendingTable')
            ->routeNamePrefix('demo.extending')
            ->allowRowSelection(true, allowSelectAllMatching: true)
            ->allowClipboardCopy(true);
    }

    public function columns(): array
    {
        $canMutate = fn (Request $request): bool => $this->canMutate($request);

        return [
            ...$this->orderIdentityColumns(),

            SlaDeadlineColumn::make('sla_deadline', 'SLA Status')
                ->targetDays(3)
                ->warnWithinHours(24),

            OrderMarginColumn::make('amount_cents', 'Amount & Margin')
                ->marginPercent(28.0)
                ->highlightAboveCents(50000),

            NumberColumn::make('items_count', 'Qty Stepper')
                ->sortable()
                ->unindexedOk()
                ->component(
                    QuantityStepperCell::make()
                        ->min(1)
                        ->max(999)
                        ->authorize($canMutate),
                ),

            NumberColumn::make('priority_rating', 'Priority Rating')
                ->jsonPath('metadata->priority_rating')
                ->sortable()
                ->nulls(NullsPosition::Last)
                ->unindexedOk()
                ->component(
                    PriorityRatingCell::make()
                        ->maxStars(5)
                        ->authorize($canMutate),
                ),

            DateColumn::make('ordered_at', 'Ordered')
                ->sortable()
                ->defaultSort('desc')
                ->format('date'),
        ];
    }

    public function filters(): array
    {
        return [
            SlaHealthFilter::make('sla_health', 'SLA Health')
                ->targetDays(3)
                ->warnWithinHours(24),

            SelectFilter::make('status', 'Status')
                ->options(OrderStatus::options()),

            SelectFilter::make('team_id', 'Team')
                ->options(static fn (): array => Team::query()
                    ->orderBy('name')
                    ->pluck('name', 'id')
                    ->mapWithKeys(static fn (string $name, int|string $id): array => [(string) $id => $name])
                    ->all()),
        ];
    }

    public function viewModes(): array
    {
        return [
            TableView::make()->default(),
            CompactLedgerView::make()
                ->highlightBreached()
                ->showMargin(),
        ];
    }

    public function rowActions(): array
    {
        return [
            EscalateOrderAction::make(),
        ];
    }

    public function bulkActions(): array
    {
        return [
            BulkReassignTeamAction::make(),
        ];
    }
}
