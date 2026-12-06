<?php

declare(strict_types=1);

namespace App\Tables;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Actions\ActionField;
use Tabula\Actions\ActionResult;
use Tabula\Actions\CompareRowsAction;
use Tabula\Actions\FunctionAction;
use Tabula\Columns\BadgeColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\CodeCell;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Components\Cells\EnumCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Enums\PaginationMode;
use Tabula\Enums\TransportMode;
use Tabula\Filters\SelectFilter;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;

/**
 * Extensions & Public Embed showcase table demonstrating clipboard copy, signed read-only publicEmbed(),
 * taggable response caching, row comparison (CompareRowsAction), and sensitive column stripping on embeds.
 *
 * @extends AbstractTable<Order>
 */
final class ExtensionsShowcaseTable extends AbstractTable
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
        return Order::query()->with(['team', 'customer']);
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->paginationMode(PaginationMode::Offset)
            ->transport(TransportMode::TanStackQuery)
            ->inertiaPropName('extensionsTable')
            ->routeNamePrefix('demo.extensions')
            ->allowClipboardCopy(true)
            ->publicEmbed(enabled: true, defaultTtlMinutes: 60, stripSensitiveColumns: true)
            ->cache(ttlSeconds: 60, tags: ['orders', 'demo-extensions'], varyByUser: true)
            ->allowGuestMutations()
            ->perPageOptions([10, 25, 50])
            ->defaultPerPage(10);
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make()
            ->columns(['order_number', 'customer_name', 'customer_email', 'notes'])
            ->placeholder('Search order #, customer, or notes...');
    }

    public function columns(): array
    {
        $canMutate = static fn (Request $request): bool => $request->user()?->role?->canMutate() === true;

        return [
            TextColumn::make('order_number', 'Order #')
                ->sortable()
                ->searchable()
                ->component(CodeCell::make()->copyable(true)),

            TextColumn::make('customer_name', 'Customer')
                ->sortable()
                ->searchable(),

            TextColumn::make('tax_id', 'Customer Tax ID')
                ->attribute('customer.tax_id')
                ->with(['customer'])
                ->component(
                    MaskedTextCell::make()
                        ->revealable(authorize: $canMutate, autoHideSeconds: 15, auditEvent: true)
                        ->copyable(false),
                ),

            BadgeColumn::make('status', 'Status')
                ->sortable()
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

            TextColumn::make('category', 'Category')
                ->sortable()
                ->component(EnumCell::make()->enum(OrderCategory::class)),

            MoneyColumn::make('amount_cents', 'Amount')
                ->sortable()
                ->alignRight()
                ->currencyColumn('currency')
                ->inCents(true),

            TextColumn::make('notes', 'Notes')
                ->component(
                    EditableTextCell::make()
                        ->nullable(true)
                        ->authorize($canMutate)
                        ->rules(['nullable', 'string', 'max:500'])
                        ->placeholder('Add note...'),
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
            SelectFilter::make('status', 'Status')
                ->options(OrderStatus::options()),

            SelectFilter::make('category', 'Category')
                ->options(OrderCategory::options()),
        ];
    }

    public function rowActions(): array
    {
        $canMutate = static fn (Request $request): bool => $request->user()?->role?->canMutate() === true;

        return [
            FunctionAction::make('touch_note', 'Flag Audited Note')
                ->icon('pencil')
                ->authorize($canMutate)
                ->fields([
                    ActionField::text('note', 'Audit Note')
                        ->default('Reviewed under response-cached view')
                        ->required()
                        ->rules(['required', 'string', 'max:255']),
                ])
                ->handle(static function (Order $order, array $input): ActionResult {
                    $order->forceFill([
                        'notes' => (string) ($input['note'] ?? 'Reviewed under response-cached view'),
                    ])->save();

                    return ActionResult::success("Updated note on {$order->order_number}.")
                        ->refreshRow($order->fresh(['team', 'customer']) ?? $order);
                }),
        ];
    }

    public function bulkActions(): array
    {
        return [
            CompareRowsAction::make('compare', 'Compare Selected')
                ->minRows(2)
                ->maxRows(4)
                ->columns([
                    'order_number',
                    'customer_name',
                    'status',
                    'category',
                    'amount_cents',
                    'ordered_at',
                ])
                ->highlightDifferencesOnly(false),
        ];
    }
}
