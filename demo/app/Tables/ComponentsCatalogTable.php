<?php

declare(strict_types=1);

namespace App\Tables;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use App\Models\Order;
use App\Tables\Components\QuantityStepperCell;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Tabula\AbstractTable;
use Tabula\Columns\BadgeColumn;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\EnumColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\ActionButtonCell;
use Tabula\Components\Cells\AvatarCell;
use Tabula\Components\Cells\BadgeCell;
use Tabula\Components\Cells\BooleanCell;
use Tabula\Components\Cells\CheckboxCell;
use Tabula\Components\Cells\CodeCell;
use Tabula\Components\Cells\DateCell;
use Tabula\Components\Cells\EditableDateCell;
use Tabula\Components\Cells\EditableMoneyCell;
use Tabula\Components\Cells\EditableNumberCell;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Components\Cells\EnumCell;
use Tabula\Components\Cells\LinkCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\Cells\MoneyCell;
use Tabula\Components\Cells\NumberCell;
use Tabula\Components\Cells\ProgressCell;
use Tabula\Components\Cells\SelectCell;
use Tabula\Components\Cells\StackCell;
use Tabula\Components\Cells\StatusDotCell;
use Tabula\Components\Cells\TagListCell;
use Tabula\Components\Cells\TextCell;
use Tabula\Components\Cells\ToggleCell;
use Tabula\Components\Cells\TruncatedTextCell;
use Tabula\Components\ComponentInteraction;
use Tabula\Components\ComponentInteractionResult;
use Tabula\Components\CustomCell;
use Tabula\Enums\ActionVariant;
use Tabula\Enums\FullTextDisplay;
use Tabula\Enums\PaginationMode;
use Tabula\Enums\TransportMode;
use Tabula\Filters\SelectFilter;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;

/**
 * M2 showcase table demonstrating all 24 built-in tabula:* cell components plus custom extensions.
 *
 * @extends AbstractTable<Order>
 */
final class ComponentsCatalogTable extends AbstractTable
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
        return Order::query()->with(['customer', 'team', 'tags']);
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->paginationMode(PaginationMode::Offset)
            ->transport(TransportMode::TanStackQuery)
            ->inertiaPropName('componentsCatalogTable')
            ->routeNamePrefix('demo.components')
            ->allowGuestMutations()
            ->allowMultiSort(true, maxColumns: 3)
            ->perPageOptions([10, 25, 50])
            ->defaultPerPage(10)
            ->debug(true);
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make()
            ->columns(['order_number', 'customer_name', 'customer_email', 'notes'])
            ->placeholder('Search order #, customer, email, or notes...');
    }

    public function columns(): array
    {
        $canMutate = static fn (Request $request): bool => $request->user()?->role?->canMutate() === true;

        return [
            // 1. CodeCell (tabula:code)
            TextColumn::make('order_number', 'Order #')
                ->sortable()
                ->searchable()
                ->component(
                    CodeCell::make()
                        ->copyable(true)
                        ->prefix('ID-')
                        ->mask(4),
                ),

            // 2. QuantityStepperCell (custom demo:quantity-stepper)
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

            // 3. MaskedTextCell (tabula:masked-text) with audited reveal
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

            // 4. AvatarCell (tabula:avatar)
            TextColumn::make('customer_avatar', 'Customer')
                ->attribute('customer.name')
                ->with(['customer'])
                ->component(
                    AvatarCell::make()
                        ->image('customer.avatar_url')
                        ->subtitle('customer.company')
                        ->size('sm')
                        ->shape('rounded'),
                ),

            // 5. StackCell (tabula:stack)
            TextColumn::make('customer_stack', 'Contact')
                ->attribute('customer_name')
                ->component(
                    StackCell::make()
                        ->subtitle('customer_email')
                        ->subtitleMonospace(true),
                ),

            // 6. TextCell (tabula:text)
            TextColumn::make('team_region', 'Region')
                ->attribute('team.region')
                ->with(['team'])
                ->component(TextCell::make()),

            // 7. TruncatedTextCell (tabula:truncated-text) — Hover info mode
            TextColumn::make('notes', 'Notes (Hover)')
                ->value(static function (Order $order): string {
                    $prefix = $order->notes !== null && trim($order->notes) !== ''
                        ? trim($order->notes).' — '
                        : '';

                    return $prefix.sprintf(
                        'Priority fulfillment memo for %s (%s): verify customs clearance, carrier handoff, and SLA notification.',
                        $order->order_number,
                        $order->customer_name,
                    );
                })
                ->component(
                    TruncatedTextCell::make()
                        ->maxLength(28)
                        ->tooltip(true)
                        ->infoButton(true)
                        ->showFullTextIn(FullTextDisplay::Hover),
                ),

            // 8. TruncatedTextCell (tabula:truncated-text) — Popover info mode
            TextColumn::make('shipping_instructions', 'Shipping (Popover)')
                ->value(static fn (Order $order): string => sprintf(
                    'Route %s via %s hub (%s tier): palletize fragile items, require signature on delivery, and scan tracking at dock gate.',
                    $order->order_number,
                    (string) ($order->metadata['warehouse'] ?? 'us-east-1'),
                    (string) ($order->metadata['priority_tier'] ?? 'standard'),
                ))
                ->component(
                    TruncatedTextCell::make()
                        ->maxLength(28)
                        ->infoButton(true)
                        ->showFullTextIn(FullTextDisplay::Popover)
                        ->modalTitle('Shipping Instructions'),
                ),

            // 9. TruncatedTextCell (tabula:truncated-text) — Modal info mode
            TextColumn::make('contract_terms', 'Terms (Modal)')
                ->value(static fn (Order $order): string => sprintf(
                    'Master supply agreement for %s (%s): Net-30 invoicing in %s, automated SLA credit coverage, and dedicated escalation channel for %s.',
                    $order->order_number,
                    $order->category->label(),
                    $order->currency,
                    $order->customer_name,
                ))
                ->component(
                    TruncatedTextCell::make()
                        ->maxLength(28)
                        ->infoButton(true)
                        ->showFullTextIn(FullTextDisplay::Modal)
                        ->modalTitle('Full Order Details'),
                ),

            // 8. LinkCell (tabula:link)
            TextColumn::make('team_link', 'Team Portal')
                ->attribute('team.name')
                ->with(['team'])
                ->component(
                    LinkCell::make()
                        ->url(static fn (Order $order): string => $order->team !== null
                            ? "https://example.test/teams/{$order->team->slug}"
                            : 'https://example.test/teams')
                        ->external(true),
                ),

            // 9. NumberCell (tabula:number)
            NumberColumn::make('sort_order', 'Seq #')
                ->sortable()
                ->component(NumberCell::make()->prefix('#')),

            // 10. MoneyCell (tabula:money) multi-currency
            MoneyColumn::make('amount_display', 'Amount (Display)')
                ->attribute('amount_cents')
                ->alignRight()
                ->component(
                    MoneyCell::make()
                        ->currencyColumn('currency')
                        ->inCents(true),
                ),

            // 11. ProgressCell (tabula:progress)
            NumberColumn::make('fulfillment_pct', 'Fulfillment %')
                ->value(static fn (Order $order): int => match ($order->status) {
                    OrderStatus::Completed => 100,
                    OrderStatus::Processing => $order->shipped_at !== null ? 75 : 45,
                    OrderStatus::Pending => 20,
                    OrderStatus::Cancelled => 0,
                })
                ->component(
                    ProgressCell::make()
                        ->min(0)
                        ->max(100)
                        ->thresholds([
                            0 => 'danger',
                            40 => 'warning',
                            85 => 'success',
                        ]),
                ),

            // 12. DateCell (tabula:date)
            DateColumn::make('ordered_at', 'Ordered')
                ->sortable()
                ->defaultSort('desc')
                ->component(DateCell::make()->format('datetime')),

            // 13. BooleanCell (tabula:boolean)
            BooleanColumn::make('has_shipped', 'Dispatched?')
                ->value(static fn (Order $order): bool => $order->shipped_at !== null)
                ->component(BooleanCell::make()->trueLabel('Yes')->falseLabel('No')),

            // 14. BadgeCell (tabula:badge)
            BadgeColumn::make('warehouse', 'Warehouse')
                ->jsonPath('metadata->warehouse')
                ->component(
                    BadgeCell::make()->colors([
                        'us-east-1' => 'info',
                        'eu-central-1' => 'success',
                        'ap-northeast-1' => 'warning',
                        'sa-east-1' => 'neutral',
                    ]),
                ),

            // 15. EnumCell (tabula:badge via EnumCell)
            EnumColumn::make('category', 'Category')
                ->sortable()
                ->component(
                    EnumCell::make()
                        ->enum(OrderCategory::class)
                        ->colors([
                            'electronics' => 'info',
                            'software' => 'success',
                            'furniture' => 'warning',
                            'services' => 'neutral',
                        ]),
                ),

            // 16. StatusDotCell (tabula:status-dot)
            BadgeColumn::make('status_dot', 'Live Status')
                ->attribute('status')
                ->component(
                    StatusDotCell::make()
                        ->colors([
                            'pending' => 'warning',
                            'processing' => 'info',
                            'completed' => 'success',
                            'cancelled' => 'danger',
                        ])
                        ->labels([
                            'pending' => 'Pending',
                            'processing' => 'Processing',
                            'completed' => 'Completed',
                            'cancelled' => 'Cancelled',
                        ])
                        ->pulse([OrderStatus::Processing]),
                ),

            // 17. TagListCell (tabula:tag-list)
            TextColumn::make('tags', 'Tags')
                ->with(['tags'])
                ->value(static fn (Order $order): mixed => $order->tags->isNotEmpty()
                    ? $order->tags
                    : 'standard, web')
                ->component(
                    TagListCell::make()
                        ->labelAttribute('name')
                        ->valueAttribute('slug')
                        ->separator(',')
                        ->maxVisible(2)
                        ->colors(static function (string $slug, mixed $item): string {
                            $color = is_object($item) && isset($item->color) ? (string) $item->color : '';

                            return match ($color) {
                                'amber', 'orange', 'yellow' => 'warning',
                                'rose', 'red', 'pink' => 'danger',
                                'emerald', 'teal', 'lime' => 'success',
                                'sky', 'indigo', 'cyan', 'blue', 'violet', 'purple' => 'info',
                                default => 'neutral',
                            };
                        }),
                ),

            // 18. CustomCell (demo:channel-pill)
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

            // 19. EditableTextCell (tabula:editable-text)
            TextColumn::make('customer_name', 'Edit Name')
                ->sortable()
                ->component(
                    EditableTextCell::make()
                        ->multiline(true)
                        ->authorize($canMutate)
                        ->rules(['required', 'string', 'max:120'])
                        ->placeholder('Customer name'),
                ),

            // 19b. EditableTextCell (tabula:editable-text) — Related Customer model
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

            // 20. EditableNumberCell (tabula:editable-number)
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

            // 21. EditableMoneyCell (tabula:editable-money)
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

            // 22. EditableDateCell (tabula:editable-date)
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

            // 23. ToggleCell (tabula:toggle)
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

            // 24. CheckboxCell (tabula:checkbox)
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

            // 25. SelectCell (tabula:select)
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

            // 26. ActionButtonCell (tabula:action-button)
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

                            return ComponentInteractionResult::updated($order->fresh())
                                ->message("Completed {$order->order_number}.");
                        }),
                ),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status', 'Status')
                ->options(OrderStatus::options()),

            SelectFilter::make('category', 'Category')
                ->options(OrderCategory::options()),
        ];
    }
}
