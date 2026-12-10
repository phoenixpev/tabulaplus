<?php

declare(strict_types=1);

namespace App\Tables\Relationships;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Tag;
use App\Models\Team;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Columns\BadgeColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\BadgeCell;
use Tabula\Components\Cells\CodeCell;
use Tabula\Components\Cells\TagListCell;
use Tabula\Enums\ExecutionMode;
use Tabula\Enums\XlsxMultiSelectMode;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\XlsxChildColumn;
use Tabula\Exports\XlsxChildSheet;
use Tabula\Exports\XlsxLookupSheet;
use Tabula\Filters\SelectFilter;
use Tabula\Imports\ImportColumn;
use Tabula\Imports\ImportConfig;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;

/**
 * Showcases FEAT-11: Fine-tuned XLSX multi-selection & normalized 1:N layouts
 * (Slots, ChildSheet via XlsxChildSheet, Matrix + Ref_* lookup sheets & round-trip import).
 *
 * @extends AbstractTable<Order>
 */
final class RelationshipsXlsxModesTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return true;
    }

    public function name(): string
    {
        return 'relationships_xlsx_modes';
    }

    /**
     * @return Builder<Order>
     */
    public function query(): Builder
    {
        return Order::query()->with(['team', 'customer', 'tags', 'items']);
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->inertiaPropName('relationshipsXlsxModesTable')
            ->routeNamePrefix('demo.relationships.xlsx-modes')
            ->urlParamPrefix('rel_xlsx')
            ->defaultPerPage(6)
            ->perPageOptions([6, 12, 24])
            ->allowGuestMutations(false);
    }

    public function search(): SearchConfig
    {
        return SearchConfig::make()
            ->columns(['order_number', 'customer_name', 'customer_email'])
            ->minLength(1);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #')
                ->sortable()
                ->searchable()
                ->component(CodeCell::make()),

            TextColumn::make('team_id', 'Team')
                ->attribute('team.name')
                ->with(['team'])
                ->exportFormat(static fn (mixed $value, Order $order): string => (string) ($order->team?->slug ?? ''))
                ->sortable(),

            TextColumn::make('customer.name', 'Customer')
                ->sortable(),

            BadgeColumn::make('status', 'Status')
                ->sortable()
                ->component(
                    BadgeCell::make()
                        ->labels([
                            OrderStatus::Pending->value => 'Pending',
                            OrderStatus::Processing->value => 'Processing',
                            OrderStatus::Completed->value => 'Completed',
                            OrderStatus::Cancelled->value => 'Cancelled',
                        ])
                        ->colors([
                            OrderStatus::Pending->value => 'warning',
                            OrderStatus::Processing->value => 'info',
                            OrderStatus::Completed->value => 'success',
                            OrderStatus::Cancelled->value => 'danger',
                        ]),
                ),

            MoneyColumn::make('amount_cents', 'Amount')
                ->inCents()
                ->currency('USD')
                ->sortable(),

            TextColumn::make('tags', 'Order Tags')
                ->attribute('tags')
                ->with(['tags'])
                ->exportFormat(static fn (mixed $value, Order $order): string => $order->tags->pluck('slug')->implode(', '))
                ->exportMatrix(sheetName: 'Matrix_Tags')
                ->exportChildSheet('tags', 'slug', 'Rel_OrderTags')
                ->exportSlots(minSlots: 3, maxSlots: 5, autoExpand: true, headerPattern: '{label} [{n}]')
                ->component(TagListCell::make()->maxVisible(4)),
        ];
    }

    public function filters(): array
    {
        return [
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

    public function export(): ExportConfig
    {
        return ExportConfig::make()
            ->formats(['xlsx', 'csv'])
            ->mode(ExecutionMode::Sync)
            ->filename('tabula-relationships-xlsx-modes')
            ->authorize(true)
            ->includeRelationLookups(true)
            ->freezeHeaderRow(true)
            ->autoFilter(true)
            ->multiSelectMode(XlsxMultiSelectMode::Slots)
            ->allowMultiSelectModeSelection([
                XlsxMultiSelectMode::Slots,
                XlsxMultiSelectMode::ChildSheet,
                XlsxMultiSelectMode::Matrix,
                XlsxMultiSelectMode::Delimited,
            ])
            ->childSheets([
                self::orderItemsChildSheet(),
            ])
            ->lookupSheets($this->sharedLookupSheets());
    }

    public function import(): ImportConfig
    {
        $canMutate = static fn (Request $request): bool => $request->user()?->role?->canMutate() === true;

        return ImportConfig::make()
            ->formats(['xlsx', 'csv'])
            ->mode(ExecutionMode::Sync)
            ->includeRelationLookups(true)
            ->withTemplateExampleRow(true)
            ->authorize($canMutate)
            ->parentKey('order_number')
            ->multiSelectMode(XlsxMultiSelectMode::Slots)
            ->upsertBy(['order_number'])
            ->lookupSheets($this->sharedLookupSheets())
            ->childSheets([
                self::orderItemsChildSheet(),
                self::orderTagsChildSheet(),
            ])
            ->matrixSheet('tags', sheetName: 'Matrix_Tags')
            ->columns([
                ImportColumn::make('order_number', 'Order #')
                    ->aliases(['order_no', 'Order Number'])
                    ->required()
                    ->rules(['required', 'string', 'max:32'])
                    ->example('ORD-2026-0001'),

                ImportColumn::make('team_id', 'Team')
                    ->aliases(['team_slug'])
                    ->nullable()
                    ->belongsTo(Team::class, 'slug', 'team_id')
                    ->example('north-america'),

                ImportColumn::make('customer_name', 'Customer')
                    ->nullable()
                    ->rules(['nullable', 'string', 'max:120'])
                    ->example('Acme Robotics'),

                ImportColumn::make('customer_email', 'Customer Email')
                    ->nullable()
                    ->rules(['nullable', 'email', 'max:160'])
                    ->example('ops@tabula.test'),

                ImportColumn::make('category', 'Category')
                    ->nullable()
                    ->rules(['nullable', 'string', 'max:32'])
                    ->example('software'),

                ImportColumn::make('status', 'Status')
                    ->nullable()
                    ->rules(['nullable', 'in:pending,processing,completed,cancelled'])
                    ->example(OrderStatus::Processing->value),

                ImportColumn::make('items_count', 'Items Count')
                    ->nullable()
                    ->rules(['nullable', 'integer', 'min:1'])
                    ->example(2),

                ImportColumn::make('amount_cents', 'Amount')
                    ->aliases(['amount'])
                    ->nullable()
                    ->rules(['nullable', 'integer', 'min:100'])
                    ->example(25000),

                ImportColumn::make('tags', 'Order Tags')
                    ->nullable()
                    ->belongsToMany('tags', Tag::class, 'slug')
                    ->slots(minSlots: 3, maxSlots: 5, headerPattern: '{label} [{n}]', autoExpand: true)
                    ->matrix(sheetName: 'Matrix_Tags')
                    ->example('vip, urgent'),
            ])
            ->handleRow(static function (array $attributes, Request $request, ?Order $existing): Order {
                if ($existing instanceof Order) {
                    $updates = array_filter([
                        'team_id' => $attributes['team_id'] ?? null,
                        'customer_name' => $attributes['customer_name'] ?? null,
                        'customer_email' => $attributes['customer_email'] ?? null,
                        'category' => $attributes['category'] ?? null,
                        'status' => $attributes['status'] ?? null,
                        'items_count' => $attributes['items_count'] ?? null,
                        'amount_cents' => $attributes['amount_cents'] ?? null,
                        'currency' => $attributes['currency'] ?? null,
                    ], static fn (mixed $value): bool => $value !== null);

                    if ($updates !== []) {
                        $existing->forceFill($updates)->save();
                    }

                    return $existing;
                }

                $teamId = $attributes['team_id']
                    ?? $request->user()?->team_id
                    ?? Team::query()->orderBy('id')->value('id');

                return Order::query()->create([
                    'order_number' => trim((string) $attributes['order_number']),
                    'team_id' => $teamId,
                    'customer_name' => (string) ($attributes['customer_name'] ?? 'Imported Account'),
                    'customer_email' => (string) ($attributes['customer_email'] ?? 'ops@tabula.test'),
                    'category' => (string) ($attributes['category'] ?? 'software'),
                    'status' => (string) ($attributes['status'] ?? OrderStatus::Pending->value),
                    'items_count' => (int) ($attributes['items_count'] ?? 1),
                    'amount_cents' => (int) ($attributes['amount_cents'] ?? 10000),
                    'currency' => (string) ($attributes['currency'] ?? 'USD'),
                    'ordered_at' => now()->toImmutable(),
                    'sort_order' => ((int) Order::withTrashed()->max('sort_order')) + 1,
                ]);
            });
    }

    private static function orderItemsChildSheet(): XlsxChildSheet
    {
        return XlsxChildSheet::make('items', 'items', 'Rel_OrderItems')
            ->label('Order Line Items')
            ->parentKey('order_number', 'Order #')
            ->syncMode('replace')
            ->columns([
                XlsxChildColumn::make('product_id', 'Product')
                    ->required()
                    ->belongsTo(Product::class, 'sku', 'product_id', lookupLabelColumn: 'name')
                    ->exportFormat(static fn (mixed $value, OrderItem $item): string => $item->sku)
                    ->rules(['required', 'string', 'max:64'])
                    ->example('SKU-0001'),

                XlsxChildColumn::make('sku', 'Item SKU')
                    ->required()
                    ->rules(['required', 'string', 'max:64'])
                    ->example('SKU-0001'),

                XlsxChildColumn::make('name', 'Item Name')
                    ->required()
                    ->rules(['required', 'string', 'max:160'])
                    ->example('Enterprise Rack'),

                XlsxChildColumn::make('quantity', 'Quantity')
                    ->required()
                    ->rules(['required', 'integer', 'min:1'])
                    ->example(2),

                XlsxChildColumn::make('unit_price_cents', 'Unit Price (Cents)')
                    ->required()
                    ->rules(['required', 'integer', 'min:100'])
                    ->example(12500),
            ]);
    }

    private static function orderTagsChildSheet(): XlsxChildSheet
    {
        return XlsxChildSheet::fromValues('tags', 'tags', 'slug', 'Rel_OrderTags')
            ->label('Order Tags')
            ->parentKey('order_number', 'Order #')
            ->withColumns([
                XlsxChildColumn::make('slug', 'Slug')
                    ->required()
                    ->rules(['required', 'string', 'max:64'])
                    ->example('vip'),
            ]);
    }

    /**
     * @return list<callable(): XlsxLookupSheet>
     */
    private function sharedLookupSheets(): array
    {
        return [
            static fn (): XlsxLookupSheet => XlsxLookupSheet::fromQuery(
                columnKey: 'team_id',
                sheetName: 'Ref_Teams',
                query: Team::query()->orderBy('name'),
                valueColumn: 'slug',
                labelColumn: 'name',
            ),
            static fn (): XlsxLookupSheet => XlsxLookupSheet::fromQuery(
                columnKey: 'tags',
                sheetName: 'Ref_Tags',
                query: Tag::query()->orderBy('name'),
                valueColumn: 'slug',
                labelColumn: 'name',
                allowMultiple: true,
            ),
        ];
    }
}
