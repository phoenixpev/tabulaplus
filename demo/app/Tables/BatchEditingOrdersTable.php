<?php

declare(strict_types=1);

namespace App\Tables;

use App\Enums\OrderStatus;
use App\Models\Order;
use Illuminate\Http\Request;
use Tabula\Columns\BadgeColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\BadgeCell;
use Tabula\Components\Cells\CodeCell;
use Tabula\Components\Cells\EditableDateCell;
use Tabula\Components\Cells\EditableMoneyCell;
use Tabula\Components\Cells\EditableNumberCell;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Components\Cells\SelectCell;
use Tabula\Enums\NullsPosition;
use Tabula\TableConfig;

/**
 * Showcase table for transactional batch cell editing, collaborative edit locking
 * (soft/hard lock modes), row pinning, right-click context menu, and command palette.
 */
final class BatchEditingOrdersTable extends AbstractDemoOrderTable
{
    public const SESSION_HARD_LOCK_KEY = 'tabula_demo.view_modes.hard_lock';

    public function resolveHardLock(?Request $request = null): bool
    {
        $resolvedRequest = $request ?? $this->resolveCurrentRequest();

        if ($resolvedRequest !== null && $resolvedRequest->query->has('hard_lock')) {
            $parsed = filter_var($resolvedRequest->query->get('hard_lock'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

            if ($parsed !== null) {
                if ($resolvedRequest->hasSession()) {
                    $resolvedRequest->session()->put(self::SESSION_HARD_LOCK_KEY, $parsed);
                }

                return $parsed;
            }
        }

        if ($resolvedRequest !== null && $resolvedRequest->hasSession()) {
            $stored = $resolvedRequest->session()->get(self::SESSION_HARD_LOCK_KEY);

            if (is_bool($stored)) {
                return $stored;
            }
        }

        return false;
    }

    public function configure(TableConfig $config): void
    {
        $this->configureBase($config);

        $hardLock = $this->resolveHardLock($this->resolveCurrentRequest());

        $config
            ->inertiaPropName('batchEditingTable')
            ->routeNamePrefix('demo.batch-editing')
            ->urlParamPrefix('batch_edit')
            ->allowBatchCellEditing(enabled: true, transactional: true, maxChangesPerBatch: 100)
            ->lockOnEdit(ttlSeconds: 60, heartbeatSeconds: 20, blockOtherEditors: $hardLock)
            ->allowRowPinning(true)
            ->pinRowWhen(static fn (Order $order): ?string => match (true) {
                ($order->metadata['priority_tier'] ?? null) === 'vip' => 'top',
                $order->status === OrderStatus::Cancelled => 'bottom',
                default => null,
            })
            ->contextMenu(true)
            ->commandPalette(true);
    }

    public function columns(): array
    {
        $canMutate = fn (Request $request): bool => $this->canMutate($request);

        return [
            TextColumn::make('order_number', 'Order #')
                ->sortable()
                ->searchable()
                ->mobilePrimary(true)
                ->component(CodeCell::make()->copyable(true)),

            TextColumn::make('customer_name', 'Customer')
                ->sortable()
                ->searchable()
                ->component(
                    EditableTextCell::make()
                        ->authorize($canMutate)
                        ->rules(['required', 'string', 'max:120'])
                        ->placeholder('Customer name'),
                ),

            BadgeColumn::make('status', 'Status')
                ->sortable()
                ->mobileBadge(true)
                ->component(
                    SelectCell::make()
                        ->options(OrderStatus::class)
                        ->colors([
                            'pending' => 'warning',
                            'processing' => 'info',
                            'completed' => 'success',
                            'cancelled' => 'danger',
                        ])
                        ->authorize($canMutate),
                ),

            $this->orderCategoryColumn(),

            BadgeColumn::make('priority_tier', 'Priority')
                ->jsonPath('metadata->priority_tier')
                ->component(
                    BadgeCell::make()->colors([
                        'vip' => 'warning',
                        'express' => 'info',
                        'standard' => 'neutral',
                    ]),
                ),

            NumberColumn::make('items_count', 'Items')
                ->sortable()
                ->unindexedOk()
                ->alignRight()
                ->component(
                    EditableNumberCell::make()
                        ->min(1)
                        ->max(999)
                        ->authorize($canMutate),
                ),

            MoneyColumn::make('amount_cents', 'Amount')
                ->sortable()
                ->alignRight()
                ->component(
                    EditableMoneyCell::make()
                        ->currencyColumn('currency')
                        ->inCents(true)
                        ->min(0)
                        ->authorize($canMutate),
                ),

            $this->orderOrderedAtColumn()->defaultSort('desc'),

            DateColumn::make('shipped_at', 'Shipped')
                ->sortable()
                ->unindexedOk()
                ->nulls(NullsPosition::Last)
                ->component(
                    EditableDateCell::make()
                        ->withTime(true)
                        ->nullable(true)
                        ->authorize($canMutate),
                ),
        ];
    }

    public function filters(): array
    {
        return $this->orderStatusCategoryFilters();
    }
}
