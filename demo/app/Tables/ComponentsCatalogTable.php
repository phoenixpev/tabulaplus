<?php

declare(strict_types=1);

namespace App\Tables;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Tabula\Columns\BadgeColumn;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\EnumColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\AvatarCell;
use Tabula\Components\Cells\BadgeCell;
use Tabula\Components\Cells\BooleanCell;
use Tabula\Components\Cells\CodeCell;
use Tabula\Components\Cells\DateCell;
use Tabula\Components\Cells\EnumCell;
use Tabula\Components\Cells\LinkCell;
use Tabula\Components\Cells\MoneyCell;
use Tabula\Components\Cells\NumberCell;
use Tabula\Components\Cells\ProgressCell;
use Tabula\Components\Cells\StackCell;
use Tabula\Components\Cells\StatusDotCell;
use Tabula\Components\Cells\TagListCell;
use Tabula\Components\Cells\TextCell;
use Tabula\Components\Cells\TruncatedTextCell;
use Tabula\Enums\FullTextDisplay;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;

/**
 * Showcase table for read-only built-in display cell components.
 */
final class ComponentsCatalogTable extends AbstractDemoOrderTable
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
            ->inertiaPropName('componentsCatalogTable')
            ->routeNamePrefix('demo.components');
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make()
            ->columns(['order_number', 'customer_name', 'customer_email', 'notes'])
            ->placeholder('Search order #, customer, email, or notes...');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #')
                ->sortable()
                ->searchable()
                ->component(
                    CodeCell::make()
                        ->copyable(true)
                        ->prefix('ID-')
                        ->mask(4),
                ),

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

            TextColumn::make('customer_stack', 'Contact')
                ->attribute('customer_name')
                ->component(
                    StackCell::make()
                        ->subtitle('customer_email')
                        ->subtitleMonospace(true),
                ),

            TextColumn::make('team_region', 'Region')
                ->attribute('team.region')
                ->with(['team'])
                ->component(TextCell::make()),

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

            NumberColumn::make('sort_order', 'Seq #')
                ->sortable()
                ->component(NumberCell::make()->prefix('#')),

            MoneyColumn::make('amount_display', 'Amount (Display)')
                ->attribute('amount_cents')
                ->alignRight()
                ->component(
                    MoneyCell::make()
                        ->currencyColumn('currency')
                        ->inCents(true),
                ),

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

            DateColumn::make('ordered_at', 'Ordered')
                ->sortable()
                ->defaultSort('desc')
                ->component(DateCell::make()->format('datetime')),

            BooleanColumn::make('has_shipped', 'Dispatched?')
                ->value(static fn (Order $order): bool => $order->shipped_at !== null)
                ->component(BooleanCell::make()->trueLabel('Yes')->falseLabel('No')),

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
        ];
    }

    public function filters(): array
    {
        return $this->orderStatusCategoryFilters();
    }
}
