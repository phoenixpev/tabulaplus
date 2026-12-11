<?php

declare(strict_types=1);

namespace App\Tables;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Tables\Components\QuantityStepperCell;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Tabula\Columns\BadgeColumn;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\ActionButtonCell;
use Tabula\Components\Cells\CheckboxCell;
use Tabula\Components\Cells\CodeCell;
use Tabula\Components\Cells\EditableDateCell;
use Tabula\Components\Cells\EditableMoneyCell;
use Tabula\Components\Cells\EditableNumberCell;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\Cells\SelectCell;
use Tabula\Components\Cells\ToggleCell;
use Tabula\Components\ComponentInteraction;
use Tabula\Components\ComponentInteractionResult;
use Tabula\Components\CustomCell;
use Tabula\Enums\ActionVariant;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;

/**
 * Showcase table for interactive inline editing cells, custom component extensions,
 * undoable editable saves, and audited PII MaskedTextCell reveals.
 */
final class InlineEditingCatalogTable extends AbstractDemoOrderTable
{
    /**
     * @return Builder<Order>
     */
    public function query(): Builder
    {
        return Order::query()->with(['customer', 'team', 'tags']);
    }

    public function configure(TableConfig $config): void
    {
        $this->configureBase($config);

        $config
            ->inertiaPropName('inlineEditingTable')
            ->routeNamePrefix('demo.inline-editing')
            ->urlParamPrefix('inline_edit');
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make()
            ->columns(['order_number', 'customer_name', 'customer_email', 'notes'])
            ->placeholder('Search order #, customer, email, or notes...');
    }

    public function columns(): array
    {
        $canMutate = fn (Request $request): bool => $this->canMutate($request);

        return [
            TextColumn::make('order_number', 'Order #')
                ->sortable()
                ->searchable()
                ->defaultSort('asc')
                ->component(CodeCell::make()->copyable(true)),

            NumberColumn::make('items_count', 'Qty Stepper')
                ->sortable()
                ->unindexedOk()
                ->component(
                    QuantityStepperCell::make()
                        ->min(1)
                        ->max(999)
                        ->authorize($canMutate)
                        ->saveUsing(static function (Order $order, int $next): void {
                            $order->forceFill(['items_count' => $next])->save();
                        }),
                ),

            TextColumn::make('tax_id', 'Customer Tax ID')
                ->attribute('customer.tax_id')
                ->with(['customer'])
                ->component(
                    MaskedTextCell::make()
                        ->monospace(true)
                        ->revealable(
                            authorize: $canMutate,
                            autoHideSeconds: 15,
                            auditEvent: true,
                        ),
                ),

            TextColumn::make('channel_pill', 'Channel')
                ->jsonPath('metadata->channel')
                ->component(
                    CustomCell::for('demo:channel-pill')
                        ->props([
                            'tones' => [
                                'web' => 'info',
                                'api' => 'success',
                                'sales' => 'warning',
                                'partner' => 'neutral',
                            ],
                        ])
                        ->interaction('cycle_channel', static function (ComponentInteraction $interaction) use ($canMutate): void {
                            $channels = ['web', 'api', 'sales', 'partner'];

                            $interaction
                                ->authorize($canMutate)
                                ->rules(['value' => ['nullable', 'string', Rule::in($channels)]])
                                ->handle(static function (Order $order, array $payload) use ($channels): ComponentInteractionResult {
                                    $meta = is_array($order->metadata) ? $order->metadata : [];
                                    $requested = $payload['value'] ?? null;

                                    if (is_string($requested) && in_array($requested, $channels, true)) {
                                        $next = $requested;
                                    } else {
                                        $current = is_string($meta['channel'] ?? null) ? $meta['channel'] : 'web';
                                        $currentIndex = array_search($current, $channels, true);
                                        $next = $channels[$currentIndex === false ? 0 : ($currentIndex + 1) % count($channels)];
                                    }

                                    $meta['channel'] = $next;
                                    $order->forceFill(['metadata' => $meta])->save();
                                    $fresh = $order->fresh(['customer', 'team', 'tags']) ?? $order;

                                    return ComponentInteractionResult::updated($fresh)
                                        ->message("Channel switched to {$next}.")
                                        ->meta(['channel' => $next]);
                                });
                        }),
                ),

            TextColumn::make('customer_name', 'Edit Name')
                ->sortable()
                ->component(
                    EditableTextCell::make()
                        ->multiline(true)
                        ->authorize($canMutate)
                        ->rules(['required', 'string', 'max:120'])
                        ->placeholder('Customer name'),
                ),

            TextColumn::make('customer_company', 'Customer Company')
                ->attribute('customer.company')
                ->with(['customer'])
                ->component(
                    EditableTextCell::make()
                        ->allowRelationSave()
                        ->authorize($canMutate)
                        ->rules(['required', 'string', 'max:120'])
                        ->messages([
                            'required' => 'Company name is required for billing.',
                            'max' => 'Company name may not exceed 120 characters.',
                        ])
                        ->placeholder('Company name'),
                ),

            NumberColumn::make('items_count_edit', 'Edit Qty')
                ->attribute('items_count')
                ->component(
                    EditableNumberCell::make()
                        ->min(1)
                        ->max(999)
                        ->step(5)
                        ->messages([
                            'min' => 'Order quantity must be at least 1 unit.',
                            'max' => 'Order quantity cannot exceed 999 units.',
                        ])
                        ->authorize($canMutate),
                ),

            MoneyColumn::make('amount_cents', 'Edit Amount')
                ->sortable()
                ->alignRight()
                ->component(
                    EditableMoneyCell::make()
                        ->currencyColumn('currency')
                        ->inCents(true)
                        ->min(0)
                        ->confirm('Update Amount?', 'Confirm updating the order total.')
                        ->saveUsing(static function (Order $order, int|float|null $next): ComponentInteractionResult {
                            $previous = $order->amount_cents;
                            $order->forceFill(['amount_cents' => (int) ($next ?? 0)])->save();
                            $fresh = $order->fresh(['customer', 'team', 'tags']) ?? $order;

                            return ComponentInteractionResult::updated($fresh)
                                ->message("Updated {$fresh->order_number} amount.")
                                ->undoable(
                                    label: 'Revert amount update',
                                    ttlSeconds: 30,
                                    handler: 'revert_amount',
                                    payload: [
                                        'order_id' => $fresh->id,
                                        'previous_amount_cents' => $previous,
                                    ],
                                );
                        })
                        ->undo('revert_amount', static function (array $payload): ComponentInteractionResult {
                            $orderId = isset($payload['order_id']) && is_numeric($payload['order_id'])
                                ? (int) $payload['order_id']
                                : 0;
                            $order = Order::query()->with(['customer', 'team', 'tags'])->findOrFail($orderId);
                            $previous = isset($payload['previous_amount_cents']) && is_numeric($payload['previous_amount_cents'])
                                ? (int) $payload['previous_amount_cents']
                                : 0;
                            $order->forceFill(['amount_cents' => $previous])->save();
                            $fresh = $order->fresh(['customer', 'team', 'tags']) ?? $order;

                            return ComponentInteractionResult::updated($fresh)
                                ->message("Reverted {$fresh->order_number} amount.");
                        })
                        ->authorize($canMutate),
                ),

            DateColumn::make('shipped_at', 'Edit Shipped')
                ->sortable()
                ->unindexedOk()
                ->component(
                    EditableDateCell::make()
                        ->withTime(true)
                        ->minDate('2020-01-01')
                        ->maxDate('2035-12-31')
                        ->nullable(true)
                        ->authorize($canMutate),
                ),

            BooleanColumn::make('vip_toggle', 'VIP Toggle')
                ->value(static fn (Order $order): bool => ($order->metadata['priority_tier'] ?? null) === 'vip')
                ->component(
                    ToggleCell::make()
                        ->onLabel('VIP')
                        ->offLabel('Standard')
                        ->authorize($canMutate)
                        ->saveUsing(static function (Order $order, bool $enabled): void {
                            $meta = is_array($order->metadata) ? $order->metadata : [];
                            $meta['priority_tier'] = $enabled ? 'vip' : 'standard';
                            $order->forceFill(['metadata' => $meta])->save();
                        }),
                ),

            BooleanColumn::make('express_check', 'Express?')
                ->value(static fn (Order $order): bool => ($order->metadata['priority_tier'] ?? null) === 'express')
                ->component(
                    CheckboxCell::make()
                        ->label('Express')
                        ->authorize($canMutate)
                        ->saveUsing(static function (Order $order, bool $enabled): void {
                            $meta = is_array($order->metadata) ? $order->metadata : [];
                            $meta['priority_tier'] = $enabled ? 'express' : 'standard';
                            $order->forceFill(['metadata' => $meta])->save();
                        }),
                ),

            BadgeColumn::make('status', 'Status (Select)')
                ->sortable()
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

            TextColumn::make('quick_complete', 'Quick Action')
                ->value(static fn (Order $order): string => $order->status->value)
                ->component(
                    ActionButtonCell::make()
                        ->label('Complete')
                        ->variant(ActionVariant::Primary)
                        ->fallbackText('Done')
                        ->hiddenWhen(static fn (Order $order): bool => in_array($order->status, [OrderStatus::Completed, OrderStatus::Cancelled], true))
                        ->authorize($canMutate)
                        ->handle(static function (Order $order): ComponentInteractionResult {
                            $order->forceFill([
                                'status' => OrderStatus::Completed,
                                'shipped_at' => $order->shipped_at ?? now()->toImmutable(),
                            ])->save();

                            $fresh = $order->fresh(['customer', 'team', 'tags']) ?? $order;

                            return ComponentInteractionResult::updated($fresh)
                                ->message("Completed {$order->order_number}.");
                        }),
                ),
        ];
    }

    public function filters(): array
    {
        return $this->orderStatusCategoryFilters();
    }
}
