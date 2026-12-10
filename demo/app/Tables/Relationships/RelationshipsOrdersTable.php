<?php

declare(strict_types=1);

namespace App\Tables\Relationships;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use App\Models\CatalogLabel;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderComment;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Tag;
use App\Models\Team;
use App\Tables\OrderLineItemsTable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Tabula\AbstractTable;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\CodeCell;
use Tabula\Components\Cells\EditableDateCell;
use Tabula\Components\Cells\EditableMoneyCell;
use Tabula\Components\Cells\EditableNumberCell;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Components\Cells\SelectCell;
use Tabula\Components\Cells\TagListCell;
use Tabula\Components\Cells\ToggleCell;
use Tabula\Components\ExpandableRow;
use Tabula\Components\RowComponent;
use Tabula\Details\DetailStat;
use Tabula\Details\RowDetail;
use Tabula\Enums\ExecutionMode;
use Tabula\Enums\ExpandMode;
use Tabula\Enums\PaginationMode;
use Tabula\Enums\TransportMode;
use Tabula\Enums\XlsxMultiSelectMode;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\XlsxLookupSheet;
use Tabula\Imports\ImportColumn;
use Tabula\Imports\ImportConfig;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;

/**
 * Showcase table covering 9 Eloquent relationship types x 3 live columns/cells = 27 relation columns on Order.
 *
 * @extends AbstractTable<Order>
 */
final class RelationshipsOrdersTable extends AbstractTable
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
        return Order::query()->with([
            'team',
            'customer',
            'shipmentProfile',
            'accountManager',
            'primaryAttachment',
            'items',
            'tags',
            'products',
            'comments',
            'morphLabels',
        ]);
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->paginationMode(PaginationMode::Offset)
            ->transport(TransportMode::TanStackQuery)
            ->inertiaPropName('relationshipsOrdersTable')
            ->routeNamePrefix('demo.relationships')
            ->urlParamPrefix('rel_orders')
            ->allowGuestMutations()
            ->perPageOptions([10, 25, 50])
            ->defaultPerPage(10);
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make()
            ->columns(['order_number', 'customer_name', 'customer_email'])
            ->placeholder('Search order #, customer, or email...');
    }

    public function rowComponent(): ?RowComponent
    {
        return ExpandableRow::make()
            ->mode(ExpandMode::Lazy)
            ->allowMultiple(true)
            ->detail(static function (RowDetail $detail, Order $order): void {
                $detail
                    ->heading("Order {$order->order_number}")
                    ->stats([
                        DetailStat::make('Items', $order->items_count),
                        DetailStat::make('Tags', $order->tags->count()),
                        DetailStat::make('Comments', $order->comments->count()),
                    ])
                    ->subTable('items', OrderLineItemsTable::class, heading: 'Order Line Items');
            });
    }

    public function columns(): array
    {
        $canMutate = static fn (Request $request): bool => $request->user()?->role?->canMutate() === true;

        return [
            TextColumn::make('order_number', 'Order #')
                ->sortable()
                ->defaultSort('asc')
                ->searchable()
                ->mobilePrimary()
                ->component(CodeCell::make()->copyable(true)),

            // 1-3. HasOne (shipmentProfile) — 3 live inline editable cells with createIfMissing()
            TextColumn::make('shipment_tracking', 'Tracking Code')
                ->attribute('shipmentProfile.tracking_code')
                ->with(['shipmentProfile'])
                ->component(
                    EditableTextCell::make()
                        ->placeholder('Add tracking #...')
                        ->allowRelationSave()
                        ->createIfMissing(['carrier' => 'UPS'])
                        ->rules(['required', 'string', 'max:64'])
                        ->authorize($canMutate),
                ),

            DateColumn::make('shipment_eta', 'Shipment ETA')
                ->attribute('shipmentProfile.estimated_delivery_at')
                ->with(['shipmentProfile'])
                ->component(
                    EditableDateCell::make()
                        ->format('date')
                        ->nullable(true)
                        ->allowRelationSave()
                        ->createIfMissing(['carrier' => 'UPS'])
                        ->authorize($canMutate),
                ),

            BooleanColumn::make('shipment_signature', 'Signature Req.')
                ->attribute('shipmentProfile.signature_required')
                ->with(['shipmentProfile'])
                ->component(
                    ToggleCell::make()
                        ->onLabel('Yes')
                        ->offLabel('No')
                        ->allowRelationSave()
                        ->createIfMissing(['carrier' => 'UPS'])
                        ->authorize($canMutate),
                ),

            // 4-6. BelongsTo (customer, team) — 3 live inline editable cells
            TextColumn::make('customer_company', 'Customer Company')
                ->attribute('customer.company')
                ->with(['customer'])
                ->component(
                    EditableTextCell::make()
                        ->allowRelationSave()
                        ->rules(['required', 'string', 'max:120'])
                        ->messages(['required' => 'Please enter a company name.'])
                        ->authorize($canMutate),
                ),

            TextColumn::make('team_name', 'Team')
                ->attribute('team.slug')
                ->with(['team'])
                ->exportFormat(static fn (mixed $value, Order $order): string => (string) ($order->team?->slug ?? ''))
                ->component(
                    SelectCell::make()
                        ->saveForeignKey('team', lookupColumn: 'slug')
                        ->options(static fn (): array => Team::query()
                            ->orderBy('name')
                            ->pluck('name', 'slug')
                            ->all())
                        ->authorize($canMutate),
                ),

            TextColumn::make('customer_email_rel', 'Customer Email')
                ->attribute('customer.email')
                ->with(['customer'])
                ->component(
                    EditableTextCell::make()
                        ->saveRelation('customer', 'email')
                        ->rules(static fn (Order $order): array => [
                            'required',
                            'email',
                            'max:160',
                            Rule::unique('customers', 'email')->ignore($order->customer_id),
                        ])
                        ->messages([
                            'email' => 'Please enter a valid customer email address.',
                            'unique' => 'That email address is already used by another customer.',
                        ])
                        ->authorize($canMutate),
                ),

            // 7-9. HasMany (items) — 2 editable + 1 wildcard
            NumberColumn::make('primary_item_qty', 'Primary Item Qty')
                ->value(static fn (Order $order): ?int => $order->items->sortBy('id')->first()?->quantity)
                ->with(['items'])
                ->alignRight()
                ->component(
                    EditableNumberCell::make()
                        ->min(1)
                        ->max(99)
                        ->authorize($canMutate)
                        ->saveUsing(static function (Order $order, mixed $value): void {
                            $item = $order->items()->orderBy('id')->first();

                            if (! $item instanceof OrderItem) {
                                throw ValidationException::withMessages([
                                    'value' => ['This order has no line items to update.'],
                                ]);
                            }

                            $item->forceFill(['quantity' => (int) $value])->save();
                            self::recalculateOrderTotals($order);
                        }),
                ),

            TextColumn::make('quick_add_item_sku', 'Quick Add Item SKU')
                ->value(static fn (): string => '')
                ->with(['items'])
                ->component(
                    EditableTextCell::make()
                        ->placeholder('Enter SKU (e.g. SKU-0001)...')
                        ->rules(['required', 'string', 'max:64'])
                        ->authorize($canMutate)
                        ->saveUsing(static function (Order $order, mixed $value): void {
                            $sku = strtoupper(trim((string) $value));
                            $product = Product::query()->where('sku', $sku)->first();

                            if (! $product instanceof Product) {
                                throw ValidationException::withMessages([
                                    'value' => ["Unknown product SKU '{$sku}'."],
                                ]);
                            }

                            $order->items()->create([
                                'product_id' => $product->id,
                                'sku' => $product->sku,
                                'name' => $product->name,
                                'quantity' => 1,
                                'unit_price_cents' => $product->unit_price_cents,
                                'currency' => $order->currency,
                            ]);

                            self::recalculateOrderTotals($order);
                        }),
                ),

            TextColumn::make('item_skus', 'Item SKUs')
                ->attribute('items.*.sku')
                ->exportSeparator(' | ')
                ->component(TagListCell::make()->maxVisible(4)),

            // 10-12. BelongsToMany (tags) — 2 editable + 1 wildcard pivot
            TextColumn::make('tags', 'Tags')
                ->attribute('tags')
                ->with(['tags'])
                ->exportFormat(static fn (mixed $value, Order $order): string => $order->tags->pluck('slug')->implode(', '))
                ->component(
                    SelectCell::make()
                        ->multiple()
                        ->maxVisibleTags(2)
                        ->syncRelation('tags', lookupColumn: 'slug')
                        ->options(static fn (): array => Tag::query()
                            ->orderBy('name')
                            ->pluck('name', 'slug')
                            ->all())
                        ->authorize($canMutate),
                ),

            TextColumn::make('primary_tag_role', 'Primary Tag Role')
                ->value(static fn (Order $order): ?string => $order->tags->sortBy('id')->first()?->pivot?->role)
                ->with(['tags'])
                ->component(
                    EditableTextCell::make()
                        ->placeholder('Set pivot role...')
                        ->rules(['required', 'string', 'max:40'])
                        ->authorize($canMutate)
                        ->saveUsing(static function (Order $order, mixed $value): void {
                            $firstTag = $order->tags()->orderBy('tags.id')->first();

                            if (! $firstTag instanceof Tag) {
                                throw ValidationException::withMessages([
                                    'value' => ['Attach at least one tag before editing the pivot role.'],
                                ]);
                            }

                            $order->tags()->updateExistingPivot($firstTag->id, [
                                'role' => trim((string) $value),
                            ]);
                        }),
                ),

            TextColumn::make('tag_pivot_roles', 'Tag Pivot Roles')
                ->attribute('tags.*.pivot.role')
                ->exportSeparator(', ')
                ->component(TagListCell::make()->maxVisible(4)),

            // 13-15. HasOneThrough (accountManager) — 3 live inline editable cells
            TextColumn::make('manager_name', 'Account Manager')
                ->attribute('accountManager.name')
                ->with(['accountManager'])
                ->component(
                    EditableTextCell::make()
                        ->allowRelationSave()
                        ->rules(['required', 'string', 'max:120'])
                        ->authorize($canMutate),
                ),

            TextColumn::make('manager_region', 'Manager Region')
                ->attribute('accountManager.region')
                ->with(['accountManager'])
                ->component(
                    SelectCell::make()
                        ->saveRelation('accountManager', 'region')
                        ->options([
                            'North America' => 'North America',
                            'Europe' => 'Europe',
                            'APAC' => 'APAC',
                            'LATAM' => 'LATAM',
                        ])
                        ->authorize($canMutate),
                ),

            BooleanColumn::make('manager_vip', 'VIP Handler')
                ->attribute('accountManager.is_vip_handler')
                ->with(['accountManager'])
                ->component(
                    ToggleCell::make()
                        ->onLabel('VIP')
                        ->offLabel('Standard')
                        ->allowRelationSave()
                        ->authorize($canMutate),
                ),

            // 16-18. HasManyThrough (products) — 2 editable + 1 wildcard
            TextColumn::make('primary_product_name', 'Primary Product')
                ->value(static fn (Order $order): ?string => $order->products->sortBy('id')->first()?->name)
                ->with(['products'])
                ->component(
                    EditableTextCell::make()
                        ->rules(['required', 'string', 'max:160'])
                        ->authorize($canMutate)
                        ->saveUsing(static function (Order $order, mixed $value): void {
                            $product = $order->products()->orderBy('products.id')->first();

                            if (! $product instanceof Product) {
                                throw ValidationException::withMessages([
                                    'value' => ['This order has no linked products.'],
                                ]);
                            }

                            $product->forceFill(['name' => trim((string) $value)])->save();
                        }),
                ),

            MoneyColumn::make('primary_product_price', 'Primary Product Price')
                ->value(static fn (Order $order): ?int => $order->products->sortBy('id')->first()?->unit_price_cents)
                ->with(['products'])
                ->alignRight()
                ->component(
                    EditableMoneyCell::make()
                        ->currency('USD')
                        ->inCents(true)
                        ->min(100)
                        ->authorize($canMutate)
                        ->saveUsing(static function (Order $order, mixed $value): void {
                            $product = $order->products()->orderBy('products.id')->first();

                            if (! $product instanceof Product) {
                                throw ValidationException::withMessages([
                                    'value' => ['This order has no linked products.'],
                                ]);
                            }

                            $product->forceFill(['unit_price_cents' => (int) $value])->save();
                        }),
                ),

            TextColumn::make('product_skus', 'Product SKUs')
                ->attribute('products.*.sku')
                ->exportSeparator(' | ')
                ->component(TagListCell::make()->maxVisible(4)),

            // 19-21. MorphOne (primaryAttachment) — 3 live inline editable cells with createIfMissing()
            TextColumn::make('attachment_label', 'Attachment Label')
                ->attribute('primaryAttachment.label')
                ->with(['primaryAttachment'])
                ->component(
                    EditableTextCell::make()
                        ->placeholder('Add attachment label...')
                        ->allowRelationSave()
                        ->createIfMissing(['url' => 'https://example.test/doc'])
                        ->rules(['required', 'string', 'max:160'])
                        ->authorize($canMutate),
                ),

            TextColumn::make('attachment_url', 'Attachment URL')
                ->attribute('primaryAttachment.url')
                ->with(['primaryAttachment'])
                ->component(
                    EditableTextCell::make()
                        ->placeholder('https://...')
                        ->allowRelationSave()
                        ->createIfMissing(['label' => 'Packing Slip'])
                        ->rules(['required', 'url', 'max:500'])
                        ->authorize($canMutate),
                ),

            BooleanColumn::make('attachment_public', 'Public Doc')
                ->attribute('primaryAttachment.is_public')
                ->with(['primaryAttachment'])
                ->component(
                    ToggleCell::make()
                        ->onLabel('Public')
                        ->offLabel('Private')
                        ->allowRelationSave()
                        ->createIfMissing(['label' => 'Packing Slip', 'url' => 'https://example.test/doc'])
                        ->authorize($canMutate),
                ),

            // 22-24. MorphMany (comments) — 2 editable + 1 wildcard
            TextColumn::make('latest_comment', 'Latest Comment')
                ->value(static fn (Order $order): ?string => $order->comments->sortByDesc('id')->first()?->body)
                ->with(['comments'])
                ->component(
                    EditableTextCell::make()
                        ->placeholder('No comments yet')
                        ->rules(['required', 'string', 'max:500'])
                        ->authorize($canMutate)
                        ->saveUsing(static function (Order $order, mixed $value, Request $request): void {
                            $latest = $order->comments()->orderByDesc('id')->first();
                            $body = trim((string) $value);

                            if ($latest instanceof OrderComment) {
                                $latest->forceFill(['body' => $body])->save();

                                return;
                            }

                            $order->comments()->create([
                                'author_name' => $request->user()?->name ?? 'Operations',
                                'body' => $body,
                            ]);
                        }),
                ),

            TextColumn::make('quick_add_comment', 'Quick Add Comment')
                ->value(static fn (): string => '')
                ->with(['comments'])
                ->component(
                    EditableTextCell::make()
                        ->placeholder('Append comment...')
                        ->rules(['required', 'string', 'max:500'])
                        ->authorize($canMutate)
                        ->saveUsing(static function (Order $order, mixed $value, Request $request): void {
                            $order->comments()->create([
                                'author_name' => $request->user()?->name ?? 'Operations',
                                'body' => trim((string) $value),
                            ]);
                        }),
                ),

            TextColumn::make('all_comments', 'All Comments')
                ->attribute('comments.*.body')
                ->exportSeparator(' · ')
                ->component(TagListCell::make()->maxVisible(3)),

            // 25-27. MorphToMany (morphLabels) — 2 editable + 1 wildcard pivot
            TextColumn::make('morph_labels', 'Catalog Labels')
                ->attribute('morphLabels')
                ->with(['morphLabels'])
                ->exportFormat(static fn (mixed $value, Order $order): string => $order->morphLabels->pluck('slug')->implode(', '))
                ->component(
                    SelectCell::make()
                        ->multiple()
                        ->maxVisibleTags(2)
                        ->syncRelation('morphLabels', lookupColumn: 'slug')
                        ->options(static fn (): array => CatalogLabel::query()
                            ->orderBy('name')
                            ->pluck('name', 'slug')
                            ->all())
                        ->authorize($canMutate),
                ),

            NumberColumn::make('primary_label_priority', 'Label Priority')
                ->value(static fn (Order $order): ?int => $order->morphLabels->sortBy('id')->first()?->pivot?->priority)
                ->with(['morphLabels'])
                ->alignRight()
                ->component(
                    EditableNumberCell::make()
                        ->min(1)
                        ->max(10)
                        ->authorize($canMutate)
                        ->saveUsing(static function (Order $order, mixed $value): void {
                            $firstLabel = $order->morphLabels()->orderBy('catalog_labels.id')->first();

                            if (! $firstLabel instanceof CatalogLabel) {
                                throw ValidationException::withMessages([
                                    'value' => ['Attach at least one catalog label before setting priority.'],
                                ]);
                            }

                            $order->morphLabels()->updateExistingPivot($firstLabel->id, [
                                'priority' => (int) $value,
                            ]);
                        }),
                ),

            TextColumn::make('morph_label_priorities', 'Label Priorities')
                ->attribute('morphLabels.*.pivot.priority')
                ->exportSeparator(', ')
                ->component(TagListCell::make()->maxVisible(4)),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->mode(ExecutionMode::Sync)
            ->includeRelationLookups(true)
            ->freezeHeaderRow(true)
            ->autoFilter(true)
            ->allowMultiSelectModeSelection([
                XlsxMultiSelectMode::Delimited,
                XlsxMultiSelectMode::Slots,
                XlsxMultiSelectMode::ChildSheet,
                XlsxMultiSelectMode::Matrix,
            ])
            ->filename('tabula-relationships-orders')
            ->lookupSheets($this->sharedLookupSheets())
            ->authorize(true);
    }

    public function import(): ?ImportConfig
    {
        $canMutate = static fn (Request $request): bool => $request->user()?->role?->canMutate() === true;

        return ImportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->mode(ExecutionMode::Sync)
            ->includeRelationLookups(true)
            ->withTemplateExampleRow(true)
            ->authorize($canMutate)
            ->upsertBy(['order_number'])
            ->lookupSheets($this->sharedLookupSheets())
            ->columns([
                ImportColumn::make('order_number', 'Order #')
                    ->aliases(['order_no'])
                    ->required()
                    ->rules(['required', 'string', 'max:32'])
                    ->example('ORD-2026-0001'),

                ImportColumn::make('team_name', 'Team')
                    ->aliases(['team', 'team_slug'])
                    ->nullable()
                    ->belongsTo(Team::class, 'slug', 'team_id')
                    ->example('north-america'),

                ImportColumn::make('customer_email_rel', 'Customer Email')
                    ->aliases(['customer_email'])
                    ->nullable()
                    ->belongsTo(Customer::class, 'email', 'customer_id')
                    ->example('customer-001@tabula-demo.test'),

                ImportColumn::make('shipment_tracking', 'Tracking Code')
                    ->aliases(['tracking_code'])
                    ->nullable()
                    ->hasOne('shipmentProfile', 'tracking_code', ['carrier' => 'UPS'])
                    ->example('TRK-UPS-900001'),

                ImportColumn::make('attachment_label', 'Attachment Label')
                    ->aliases(['label'])
                    ->nullable()
                    ->morphOne('primaryAttachment', 'label', ['url' => 'https://example.test/doc'])
                    ->example('Packing Slip'),

                ImportColumn::make('tags', 'Tags')
                    ->nullable()
                    ->belongsToMany('tags', Tag::class, 'slug')
                    ->example('vip, urgent'),

                ImportColumn::make('morph_labels', 'Catalog Labels')
                    ->nullable()
                    ->morphToMany('morphLabels', CatalogLabel::class, 'slug')
                    ->example('express-sla, vip-account'),

                ImportColumn::make('item_skus', 'Item SKUs')
                    ->nullable()
                    ->hasMany(
                        'items',
                        'sku',
                        '|',
                        'replace',
                        static function (mixed $sku, array $rowAttributes): array {
                            $cleanSku = strtoupper(trim((string) $sku));
                            $product = Product::query()->where('sku', $cleanSku)->first();

                            if (! $product instanceof Product) {
                                throw ValidationException::withMessages([
                                    'item_skus' => ["Unknown product SKU '{$cleanSku}'."],
                                ]);
                            }

                            return [
                                'product_id' => $product->id,
                                'name' => $product->name,
                                'quantity' => 1,
                                'unit_price_cents' => $product->unit_price_cents,
                                'currency' => (string) ($rowAttributes['currency'] ?? 'USD'),
                            ];
                        },
                    )
                    ->example('SKU-0001 | SKU-0002'),

                ImportColumn::make('all_comments', 'All Comments')
                    ->nullable()
                    ->morphMany('comments', 'body', '·', 'replace', ['author_name' => 'CSV Import'])
                    ->example('Verified dock manifest'),
            ])
            ->handleRow(static function (array $attributes, Request $request, ?Order $existing): Order {
                $customerId = $attributes['customer_id'] ?? null;
                $customer = $customerId !== null ? Customer::query()->find($customerId) : null;
                $teamId = $attributes['team_id']
                    ?? $customer?->team_id
                    ?? $request->user()?->team_id
                    ?? Team::query()->orderBy('id')->value('id');

                if ($existing instanceof Order) {
                    $updates = [];

                    if ($attributes['team_id'] !== null) {
                        $updates['team_id'] = $attributes['team_id'];
                    }

                    if ($customer instanceof Customer) {
                        $updates['customer_id'] = $customer->id;
                        $updates['customer_name'] = $customer->name;
                        $updates['customer_email'] = $customer->email;
                    }

                    if ($updates !== []) {
                        $existing->forceFill($updates)->save();
                    }

                    return $existing;
                }

                return Order::query()->create([
                    'order_number' => trim((string) $attributes['order_number']),
                    'team_id' => $teamId,
                    'customer_id' => $customer?->id,
                    'customer_name' => $customer?->name ?? 'Imported Customer',
                    'customer_email' => $customer?->email ?? 'imported@tabula.test',
                    'category' => OrderCategory::Software->value,
                    'status' => OrderStatus::Pending->value,
                    'items_count' => 1,
                    'amount_cents' => 10000,
                    'currency' => 'USD',
                    'ordered_at' => now()->toImmutable(),
                    'sort_order' => ((int) Order::withTrashed()->max('sort_order')) + 1,
                ]);
            });
    }

    /**
     * @return list<callable(Request): XlsxLookupSheet>
     */
    private function sharedLookupSheets(): array
    {
        return [
            static fn (): XlsxLookupSheet => XlsxLookupSheet::fromQuery(
                columnKey: 'team_name',
                sheetName: 'Ref_Teams',
                query: Team::query()->orderBy('name'),
                valueColumn: 'slug',
                labelColumn: 'name',
            ),
            static fn (): XlsxLookupSheet => XlsxLookupSheet::fromQuery(
                columnKey: 'customer_email_rel',
                sheetName: 'Ref_Customers',
                query: Customer::query()->orderBy('email'),
                valueColumn: 'email',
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
            static fn (): XlsxLookupSheet => XlsxLookupSheet::fromQuery(
                columnKey: 'morph_labels',
                sheetName: 'Ref_Labels',
                query: CatalogLabel::query()->orderBy('name'),
                valueColumn: 'slug',
                labelColumn: 'name',
                allowMultiple: true,
            ),
        ];
    }

    private static function recalculateOrderTotals(Order $order): void
    {
        $items = $order->items()->get(['quantity', 'unit_price_cents']);
        $itemsCount = (int) $items->sum('quantity');
        $amountCents = (int) $items->sum(
            static fn (OrderItem $item): int => $item->quantity * $item->unit_price_cents,
        );

        $order->forceFill([
            'items_count' => max(1, $itemsCount),
            'amount_cents' => $amountCents,
        ])->save();
    }
}
